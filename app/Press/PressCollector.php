<?php

namespace App\Press;

use App\Models\PressItem;
use App\Models\PressSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collects one press source from start to end (R6-03). The command and "Collect now" both call collect(), so the safety chain is one piece of code:
 * lock, the letter check of both addresses, one name lookup, a check of every address it returned, one pinned request, the parser, the store.
 * Nothing from outside is kept except five values per headline and the two header values ETag and Last-Modified.
 * A problem is one fixed word on the source's row and in one log line with the source id only (never an address, a header, a body or an error text).
 */
class PressCollector
{
    public const MAX_NEW_PER_RUN = 50;

    public function __construct(
        private readonly HostResolver $resolver,
        private readonly FeedFetcher $fetcher,
        private readonly FeedParser $parser,
    ) {}

    public function collect(int $sourceId): CollectResult
    {
        // One run per source at a time ("Collect now" while the daily run is on that source).
        $lock = Cache::lock('press-fetch:'.$sourceId, 60);
        if (! $lock->get()) {
            return CollectResult::busy();
        }

        try {
            $source = PressSource::query()->find($sourceId);
            if ($source === null) {
                return CollectResult::gone();
            }
            if ($source->isPaused()) {
                return CollectResult::paused();
            }

            try {
                return $this->run($source);
            } catch (Throwable $e) {
                // Never report($e): a message from outside can hold an address. The class says enough.
                return $this->fail($source, 'failed', CarbonImmutable::now(), $e::class);
            }
        } finally {
            $lock->release();
        }
    }

    private function run(PressSource $source): CollectResult
    {
        $now = CarbonImmutable::now();

        // A changed APP_URL or a restored row can make a stored address wrong: check the letters again before every fetch.
        if (FeedAddress::check((string) $source->feed_url) !== null || FeedAddress::check((string) $source->site_url) !== null) {
            return $this->fail($source, 'address-refused', $now);
        }

        // One lookup. Every address it returned must be public (a name such as 127.0.0.1.nip.io passes the letter check), and
        // exactly these addresses are pinned for the request, so a name switched after the check changes nothing.
        $addresses = $this->resolver->addresses($source->feedHost());
        if ($addresses === []) {
            return $this->fail($source, 'address-refused', $now);
        }
        foreach ($addresses as $address) {
            if (! PublicAddress::isPublic($address)) {
                return $this->fail($source, 'address-refused', $now);
            }
        }

        $fetched = $this->fetcher->fetch((string) $source->feed_url, $addresses, $source->etag, $source->last_modified);
        if (! $fetched->ok) {
            return $this->fail($source, (string) $fetched->problem, $now, $fetched->exception);
        }
        if ($fetched->notModified) {
            $this->succeed($source, $now, $source->etag, $source->last_modified);

            return CollectResult::collected(0, 0, 0);
        }

        $parsed = $this->parser->parse((string) $fetched->body, $source->allowedLinkHosts(), $now);
        if ($parsed->problem !== null) {
            // The new validators are not stored: the next run would get a 304 and hide the problem.
            return $this->fail($source, $parsed->problem, $now);
        }

        [$new, $known, $over] = $this->store($source, $parsed->items, $now);
        // Headlines are left over: without the validators the next run gets the whole feed again and stores the rest (R2-29).
        $this->succeed($source, $now, $over > 0 ? null : $fetched->etag, $over > 0 ? null : $fetched->lastModified);

        return CollectResult::collected($new, $known, $parsed->skippedCount() + $over);
    }

    /**
     * Inserts the headlines that are not stored yet (never an update of a stored row).
     *
     * @param  list<FeedItem>  $items
     * @return array{int, int, int} new, known, left over for another day
     */
    private function store(PressSource $source, array $items, CarbonImmutable $now): array
    {
        $guids = PressItem::query()->where('press_source_id', $source->id)->whereIn('guid_hash', array_map(fn (FeedItem $i) => $i->guidHash, $items))->pluck('guid_hash')->all();
        $urls = PressItem::query()->where('press_source_id', $source->id)->whereIn('url_hash', array_map(fn (FeedItem $i) => $i->urlHash, $items))->pluck('url_hash')->all();
        $seenGuid = array_flip($guids);
        $seenUrl = array_flip($urls);

        $new = 0;
        $known = 0;
        $over = 0;
        foreach ($items as $item) {
            if (isset($seenGuid[$item->guidHash]) || isset($seenUrl[$item->urlHash])) {
                $known++;

                continue;
            }
            if ($new >= self::MAX_NEW_PER_RUN) {
                $over++;

                continue;
            }
            try {
                (new PressItem)->forceFill([
                    'press_source_id' => $source->id,
                    'guid_hash' => $item->guidHash,
                    'url_hash' => $item->urlHash,
                    'title' => $item->title,
                    'url' => $item->url,
                    'category' => $item->category,
                    'published_at' => $item->publishedAt,
                    'found_at' => $now,
                    'status' => PressItem::WAITING,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // Another run was faster: the headline is known.
                $known++;

                continue;
            }
            $seenGuid[$item->guidHash] = true;
            $seenUrl[$item->urlHash] = true;
            $new++;
        }

        return [$new, $known, $over];
    }

    private function succeed(PressSource $source, CarbonImmutable $now, ?string $etag, ?string $lastModified): void
    {
        $source->forceFill([
            'last_fetched_at' => $now,
            'last_success_at' => $now,
            'last_problem' => null,
            'failures' => 0,
            'etag' => $etag,
            'last_modified' => $lastModified,
        ])->save();
    }

    private function fail(PressSource $source, string $word, CarbonImmutable $now, ?string $exception = null): CollectResult
    {
        // Days in a row: a second failure on the same UTC day (a "Collect now" after the morning run) is not counted again.
        $sameDay = $source->last_problem !== null && $source->last_fetched_at !== null
            && $source->last_fetched_at->utc()->toDateString() === $now->utc()->toDateString();
        $source->forceFill([
            'last_fetched_at' => $now,
            'last_problem' => $word,
            'failures' => $sameDay ? (int) $source->failures : min(255, (int) $source->failures + 1),
        ])->save();

        $context = ['source' => $source->id, 'problem' => $word];
        if ($exception !== null) {
            $context['exception'] = $exception;
        }
        Log::warning('Press feed not collected', $context);

        return CollectResult::problem($word);
    }
}
