<?php

namespace Tests\Feature\Database\Sources;

use App\Database\Sources\Crossref;
use App\Database\Sources\DoiAbstract;
use App\Database\Sources\OpenAlex;
use App\Database\Sources\SourceError;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;

/** R2-27: asking one DOI for its title and abstract. The OpenAlex documentation was not looked at again. */
class AbstractByDoiTest extends SourceTestCase
{
    public function test_crossref_returns_title_and_plain_abstract(): void
    {
        Http::fake(['api.crossref.org/*' => $this->fixtureJson('crossref-work-abstract.json')]);

        $work = (new Crossref)->abstractByDoi('https://doi.org/10.5555/EXAMPLE.2026.020');

        $this->assertInstanceOf(DoiAbstract::class, $work);
        // A preprint type is accepted too: only the abstract is wanted.
        $this->assertSame('Sleep and stress in invented esports players: A diary study (example)', $work->title);
        $this->assertSame('Invented players reported less sleep & more stress during the invented season. We followed them for twelve invented weeks.', $work->abstract);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://api.crossref.org/works/10.5555/example.2026.020?'));
    }

    public function test_crossref_without_abstract_returns_null_abstract(): void
    {
        $body = $this->fixtureJson('crossref-work.json');
        Http::fake(['api.crossref.org/*' => $body]);

        $work = (new Crossref)->abstractByDoi('10.5555/example.2026.010');

        $this->assertSame('Toxicity in team chat', $work->title);
        $this->assertNull($work->abstract);
    }

    public function test_crossref_404_returns_null(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('', 404)]);

        $this->assertNull((new Crossref)->abstractByDoi('10.5555/unknown'));
    }

    public function test_crossref_sends_mailto_user_agent_and_waits_one_second_between_requests(): void
    {
        Http::fake(['api.crossref.org/*' => $this->fixtureJson('crossref-work-abstract.json')]);
        $crossref = new Crossref;

        $crossref->abstractByDoi('10.5555/a');
        $crossref->abstractByDoi('10.5555/b');

        Http::assertSent(fn (Request $request) => (self::sentQuery($request)['mailto'] ?? null) === self::EMAIL
            && str_contains($request->header('User-Agent')[0] ?? '', 'mailto:'.self::EMAIL));
        Sleep::assertSleptTimes(1);
        Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds === 1000.0, 1);
    }

    public function test_openalex_rebuilds_the_abstract(): void
    {
        Http::fake(['api.openalex.org/*' => $this->fixtureJson('openalex-work.json')]);

        $work = (new OpenAlex)->abstractByDoi('10.5555/Example.2026.020');

        $this->assertSame('Sleep and stress in invented esports players', $work->title);
        $this->assertSame('Invented players reported less sleep and more stress during and stress the invented season', $work->abstract);
    }

    public function test_openalex_asks_by_doi_with_select_and_the_key_only_when_set(): void
    {
        Http::fake(['api.openalex.org/*' => $this->fixtureJson('openalex-work.json')]);

        (new OpenAlex)->abstractByDoi('10.5555/example.2026.020');
        Http::assertSent(function (Request $request) {
            $query = self::sentQuery($request);

            return str_starts_with($request->url(), 'https://api.openalex.org/works/doi:10.5555/example.2026.020?')
                && $query['select'] === 'id,display_name,abstract_inverted_index'
                && ! isset($query['api_key']) && ! isset($query['mailto']);
        });

        config(['services.sources.openalex_key' => 'test-key-123']);
        (new OpenAlex)->abstractByDoi('10.5555/example.2026.020');
        Http::assertSent(fn (Request $request) => (self::sentQuery($request)['api_key'] ?? null) === 'test-key-123');
    }

    public function test_openalex_404_returns_null(): void
    {
        Http::fake(['api.openalex.org/*' => Http::response('', 404)]);

        $this->assertNull((new OpenAlex)->abstractByDoi('10.5555/unknown'));
    }

    /** @return array<string, array{class-string, string}> */
    public static function sources(): array
    {
        return ['Crossref' => [Crossref::class], 'OpenAlex' => [OpenAlex::class]];
    }

    /** @param  class-string<Crossref|OpenAlex>  $class */
    #[DataProvider('sources')]
    public function test_a_malformed_doi_sends_no_request(string $class): void
    {
        Http::fake();

        foreach (['not a doi', '', '10.1/short', 'https://example.org/10.5555/x'] as $doi) {
            $this->assertNull((new $class)->abstractByDoi($doi));
        }
        Http::assertNothingSent();
    }

    /** @param  class-string<Crossref|OpenAlex>  $class */
    #[DataProvider('sources')]
    public function test_nothing_is_asked_without_the_contact_address(string $class): void
    {
        config(['services.sources.contact_email' => null]);
        Http::fake();

        try {
            (new $class)->abstractByDoi('10.5555/example.2026.020');
            $this->fail('A source error was expected.');
        } catch (SourceError $error) {
            $this->assertStringContainsString('contact address', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    /** @param  class-string<Crossref|OpenAlex>  $class */
    #[DataProvider('sources')]
    public function test_a_503_is_retried_and_a_long_retry_after_gives_up(string $class): void
    {
        $body = $class === Crossref::class ? $this->fixtureJson('crossref-work-abstract.json') : $this->fixtureJson('openalex-work.json');
        Http::fake(['*' => Http::sequence()->push('', 503)->push($body)]);

        $this->assertNotNull((new $class)->abstractByDoi('10.5555/example.2026.020'));
        Http::assertSentCount(2);
    }

    /** @param  class-string<Crossref|OpenAlex>  $class */
    #[DataProvider('sources')]
    public function test_a_long_retry_after_gives_up_at_once(string $class): void
    {
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => '3600'])]);

        $this->expectException(SourceError::class);
        (new $class)->abstractByDoi('10.5555/example.2026.020');
    }

    /** @param  class-string<Crossref|OpenAlex>  $class */
    #[DataProvider('sources')]
    public function test_error_messages_hold_no_address_or_key(string $class): void
    {
        config(['services.sources.openalex_key' => 'test-key-123']);
        Http::fake(['*' => Http::response('', 500)]);

        try {
            (new $class)->abstractByDoi('10.5555/example.2026.020');
            $this->fail('A source error was expected.');
        } catch (SourceError $error) {
            foreach ([self::EMAIL, 'test-key-123', '10.5555', 'http'] as $secret) {
                $this->assertStringNotContainsString($secret, $error->getMessage());
            }
        }
    }

    /** R1-95, seen on staging: Crossref leads from a replaced DOI to the new one. */
    public function test_a_replaced_doi_at_crossref_is_not_followed_and_counts_as_not_there(): void
    {
        Http::fake(['api.crossref.org/*' => Http::response('', 301, ['Location' => 'https://api.crossref.org/works/10.5555/new'])]);

        $this->assertNull((new Crossref)->abstractByDoi('10.5555/old'));
        Http::assertSentCount(1);
    }

    /** Then the same DOI stands in the new address, and it must not count as asked. */
    public function test_when_the_register_itself_moved_it_is_an_error(): void
    {
        foreach (['https://api.crossref.example/v2/works/10.5555/old', 'https://api.crossref.example/works/10.5555%2FOLD', 'https://www.crossref.example/', ''] as $location) {
            Http::swap(new Factory);
            Http::fake(['api.crossref.org/*' => Http::response('', 301, ['Location' => $location])]);
            try {
                (new Crossref)->abstractByDoi('10.5555/old');
                $this->fail('No error for '.$location);
            } catch (SourceError $e) {
                $this->assertSame('Crossref answered with error 301.', $e->getMessage());
            }
        }
    }
}
