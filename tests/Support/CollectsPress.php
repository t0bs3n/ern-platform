<?php

namespace Tests\Support;

use App\Models\PressSource;
use App\Press\HostResolver;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Helpers for the press collection tests (R6-03): invented hosts under example.org, fixture feeds, a fake lookup, a fixed clock. */
trait CollectsPress
{
    use MakesPressSources;

    public const PUBLIC_V4 = '93.184.215.14';

    public const PUBLIC_V6 = '2606:2800:21f:cb07:6820:80da:af6b:8b2c';

    protected FakeHostResolver $resolver;

    /** @var array<string, mixed> host => what the fake outside server answers (a response, a failed connection or a closure) */
    protected array $answers = [];

    /** @var list<array<string, mixed>> the request options of every request the fake outside server got */
    protected array $sentOptions = [];

    protected function setUpPress(): void
    {
        Carbon::setTestNow('2027-01-20 06:00:00 UTC');
        CarbonImmutable::setTestNow('2027-01-20 06:00:00 UTC');
        $this->resolver = new FakeHostResolver;
        $this->app->instance(HostResolver::class, $this->resolver);
        // One stub for every invented host (the first stub that matches wins, so answers are changed here and not by faking again).
        Http::fake(['https://*.example.org/*' => function (Request $request, array $options) {
            $this->sentOptions[] = $options;
            $answer = $this->answers[parse_url($request->url(), PHP_URL_HOST)] ?? Http::response('', 404);

            return is_callable($answer) ? $answer($request) : $answer;
        }]);
    }

    protected function tearDownPress(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    /** A source on host `$host` whose lookup answers with public addresses. */
    protected function sourceOn(string $host, array $attributes = []): PressSource
    {
        $this->resolver->set($host, [self::PUBLIC_V4]);

        return $this->makeSource($attributes + [
            'feed_url' => 'https://'.$host.'/feed',
            'site_url' => 'https://'.$host,
        ]);
    }

    protected function fixture(string $name, string $host): string
    {
        return str_replace('{HOST}', $host, (string) file_get_contents(base_path('tests/fixtures/press/'.$name)));
    }

    /** @param array<string, string> $headers */
    protected function feedAnswers(string $host, string $body, int $status = 200, array $headers = ['Content-Type' => 'application/rss+xml']): void
    {
        $this->answers[$host] = Http::response($body, $status, $headers);
    }
}
