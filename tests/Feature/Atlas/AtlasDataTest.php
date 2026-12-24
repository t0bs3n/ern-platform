<?php

namespace Tests\Feature\Atlas;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-17: the addresses of the generated files. */
class AtlasDataTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
    }

    private function address(string $build, string $file = 'meta.json'): string
    {
        return '/atlas/data/'.$build.'/'.$file;
    }

    public function test_each_file_comes_plain_and_packed_with_the_same_content_and_no_cookie(): void
    {
        $this->person('Alex Example');
        $build = $this->built();
        foreach (AtlasFiles::NAMES as $name) {
            $plain = $this->get($this->address($build, $name), ['Accept-Encoding' => 'identity'])->assertOk();
            $packed = $this->get($this->address($build, $name), ['Accept-Encoding' => 'gzip, deflate, br'])->assertOk();
            $this->assertNotEmpty(json_decode($plain->getContent(), true));
            $this->assertSame($plain->getContent(), gzdecode($packed->getContent()));
            $plain->assertHeaderMissing('Content-Encoding');
            $packed->assertHeader('Content-Encoding', 'gzip');
            foreach ([$plain, $packed] as $response) {
                $response->assertHeader('Content-Type', 'application/json')->assertHeader('Vary', 'Accept-Encoding')
                    ->assertHeader('Content-Length', (string) strlen($response->getContent()));
                $this->assertEqualsCanonicalizing(['max-age=300', 'private'], explode(', ', $response->headers->get('Cache-Control')));
                $this->assertStringContainsString('noindex', $response->headers->get('X-Robots-Tag'));
                $this->assertSame([], $response->headers->getCookies());
            }
        }
        $this->get($this->address($build), ['Accept-Encoding' => 'gzip;q=0'])->assertOk()->assertHeaderMissing('Content-Encoding');
        $length = strlen((string) file_get_contents(AtlasFiles::path($build, 'meta.json')));
        $this->head($this->address($build), ['Accept-Encoding' => 'identity'])->assertOk()->assertHeader('Content-Length', (string) $length);

        $member = $this->actingAs(User::factory()->create())->get($this->address($build))->assertOk();
        $this->assertSame([], $member->headers->getCookies());
        $this->assertEqualsCanonicalizing(['max-age=300', 'private'], explode(', ', $member->headers->get('Cache-Control')));
    }

    public function test_the_live_site_keeps_them_out_of_search_engines_too(): void
    {
        $build = $this->built();
        $this->app->detectEnvironment(fn () => 'production');
        $this->get($this->address($build))->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
    }

    public function test_an_objection_closes_every_file_at_once_also_when_the_folder_is_still_there(): void
    {
        $person = $this->person('Alex Example');
        $old = $this->built();
        $this->travel(1)->minutes();
        $new = $this->built();
        $this->get($this->address($old))->assertOk();
        $this->get($this->address($new))->assertOk()->assertSee('Alex Example');
        $kept = array_map(fn (string $name) => file_get_contents(AtlasFiles::path($new, $name)), AtlasFiles::NAMES);

        Objection::store($person);
        AtlasFiles::make($new);
        foreach (AtlasFiles::NAMES as $at => $name) {
            AtlasFiles::write($new, $name, $kept[$at]);
            $this->get($this->address($old, $name))->assertNotFound();
            $this->get($this->address($new, $name))->assertNotFound()->assertDontSee('Alex Example');
        }
    }

    public function test_the_build_before_answers_for_a_quarter_of_an_hour(): void
    {
        $old = $this->built();
        $this->travel(1)->hours();
        $new = $this->built();
        $this->travel(BuildStatus::PREVIOUS_MINUTES - 1)->minutes();
        $this->get($this->address($old))->assertOk();
        $this->travel(2)->minutes();
        $this->get($this->address($old))->assertNotFound();
        $this->get($this->address($new))->assertOk();
    }

    public function test_a_folder_that_was_never_opened_and_a_missing_file_answer_404(): void
    {
        $build = $this->built();
        $other = AtlasFiles::newName();
        AtlasFiles::make($other);
        AtlasFiles::write($other, 'meta.json', '{"secret":1}');
        $this->get($this->address($other))->assertNotFound();
        unlink(AtlasFiles::path($build, 'works.json'));
        $this->get($this->address($build, 'works.json'), ['Accept-Encoding' => 'identity'])->assertNotFound();
    }

    public function test_no_other_name_or_path_leads_to_a_file(): void
    {
        $build = $this->built();
        AtlasFiles::write($build, 'people.json', '{"secret":1}');
        foreach (['works.json.gz', 'build.lock', 'people.json', 'META.json', 'meta.json%0A', '..%2Fbuild.lock', '../build.lock', '%2e%2e/build.lock', '', '..%5Cmeta.json'] as $file) {
            $this->get('/atlas/data/'.$build.'/'.$file)->assertNotFound();
        }
        foreach (['..', '%2e%2e', '1-'.str_repeat('a', 24), $build.'%00', strtolower($build).'x', '../atlas/'.$build] as $folder) {
            $this->get('/atlas/data/'.$folder.'/meta.json')->assertNotFound();
        }
        $this->post($this->address($build))->assertMethodNotAllowed();
    }

    public function test_nothing_answers_before_the_first_build(): void
    {
        $this->get($this->address(AtlasFiles::newName()))->assertNotFound();
    }
}
