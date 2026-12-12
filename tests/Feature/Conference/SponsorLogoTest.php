<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceSponsor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesSponsors;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R4-18: the public address of a sponsor logo. */
class SponsorLogoTest extends TestCase
{
    use MakesSponsors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function conference(): Conference
    {
        return Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
    }

    public function test_a_shown_logo_is_served_with_its_headers(): void
    {
        $sponsor = $this->makeSponsor($this->conference(), [], withFile: true);

        $response = $this->get('/conferences/ernc27/sponsors/'.$sponsor->id.'/logo')->assertOk();

        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $cache = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cache);
        $this->assertStringContainsString('max-age=86400', $cache);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame([], $response->headers->getCookies(), 'No cookie: a shared cache may keep the answer.');
        $this->assertNull($response->headers->get('Set-Cookie'));
        $this->assertSame(Storage::disk('local')->get($sponsor->logo_path), $response->getContent());
        $this->assertSame([300, 100], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
    }

    /**
     * Each case is made by a closure that gets the conference and returns the address to ask for.
     *
     * @return array<string, array{\Closure}>
     */
    public static function refusedCases(): array
    {
        $own = fn (Conference $c, array $attributes = [], bool $file = true) => (new class
        {
            use MakesSponsors;

            public function make(Conference $c, array $a, bool $f): ConferenceSponsor
            {
                return $this->makeSponsor($c, $a, $f);
            }
        })->make($c, $attributes, $file);

        return [
            'an unknown id' => [fn (Conference $c) => '/conferences/ernc27/sponsors/9999/logo'],
            'an unknown conference' => [fn (Conference $c) => '/conferences/ernc00/sponsors/'.$own($c)->id.'/logo'],
            'a sponsor of another conference' => [function (Conference $c) use ($own) {
                $other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);

                return '/conferences/ernc27/sponsors/'.$own($other)->id.'/logo';
            }],
            'not shown' => [fn (Conference $c) => '/conferences/ernc27/sponsors/'.$own($c, ['shown' => false])->id.'/logo'],
            'no logo' => [fn (Conference $c) => '/conferences/ernc27/sponsors/'.$own($c, [], false)->id.'/logo'],
            'a draft conference' => [function (Conference $c) use ($own) {
                $sponsor = $own($c);
                $c->forceFill(['status' => Conference::DRAFT])->save();

                return '/conferences/ernc27/sponsors/'.$sponsor->id.'/logo';
            }],
            'a missing file' => [function (Conference $c) use ($own) {
                $sponsor = $own($c);
                Storage::disk('local')->delete($sponsor->logo_path);

                return '/conferences/ernc27/sponsors/'.$sponsor->id.'/logo';
            }],
            'a path of another shape' => [function (Conference $c) use ($own) {
                Storage::disk('local')->put('photos/'.str_repeat('a', 40).'.jpg', TestImages::pngBytes(TestImages::draw(10, 10)));

                return '/conferences/ernc27/sponsors/'.$own($c, ['logo_path' => 'photos/'.str_repeat('a', 40).'.jpg'], false)->id.'/logo';
            }],
            'a path of another conference' => [function (Conference $c) use ($own) {
                $other = Conference::factory()->create();
                Storage::disk('local')->put('sponsors/'.$other->id.'/'.str_repeat('c', 40).'.png', TestImages::pngBytes(TestImages::draw(10, 10)));

                return '/conferences/ernc27/sponsors/'.$own($c, ['logo_path' => 'sponsors/'.$other->id.'/'.str_repeat('c', 40).'.png'], false)->id.'/logo';
            }],
        ];
    }

    #[DataProvider('refusedCases')]
    public function test_404_alike_for_every_case_that_must_not_show_a_logo(\Closure $case): void
    {
        $conference = $this->conference();
        $address = $case($conference);
        $unknown = $this->get('/conferences/ernc27/sponsors/9999/logo');

        $response = $this->get($address)->assertNotFound();

        $this->assertSame($unknown->getContent(), $response->getContent());
        $this->assertNotSame('image/png', $response->headers->get('Content-Type'));
    }

    public function test_a_past_conferences_logo_is_still_served(): void
    {
        $past = Conference::factory()->create(['slug' => 'ernc26', 'name' => 'ERNC26', 'status' => Conference::PAST]);
        $sponsor = $this->makeSponsor($past, [], withFile: true);

        $this->get('/conferences/ernc26/sponsors/'.$sponsor->id.'/logo')->assertOk();
    }

    public function test_a_non_numeric_id_answers_404(): void
    {
        $this->conference();

        $this->get('/conferences/ernc27/sponsors/abc/logo')->assertNotFound();
    }
}
