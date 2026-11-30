<?php

namespace Tests\Feature\Database\Sources;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Shared set-up for the source clients (R2-15): no test reaches the internet or really waits. */
abstract class SourceTestCase extends TestCase
{
    protected const EMAIL = 'ern-test@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['services.sources' => ['contact_email' => self::EMAIL, 'openalex_key' => null, 'ncbi_key' => null]]);
    }

    protected function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/fixtures/sources/'.$name));
    }

    /** @return array<mixed> */
    protected function fixtureJson(string $name): array
    {
        return json_decode($this->fixture($name), true);
    }

    /**
     * @param  iterable<mixed>  $works
     * @return list<mixed>
     */
    protected function all(iterable $works): array
    {
        return is_array($works) ? $works : iterator_to_array($works, false);
    }

    /** The query of a sent request as an array. */
    protected static function sentQuery(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }
}
