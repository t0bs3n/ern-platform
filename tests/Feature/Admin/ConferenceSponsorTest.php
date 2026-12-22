<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceSponsor;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesSponsors;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R4-18: the conference team adds, changes and removes the sponsors of a conference. Invented sponsors and drawn logos only. */
class ConferenceSponsorTest extends TestCase
{
    use MakesSponsors;
    use RefreshDatabase;

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return $override + ['name' => 'Example Games (example)', 'level' => 'main', 'link' => 'https://example.org/games', 'position' => '0'];
    }

    private function logo(int $width = 1600, int $height = 400, string $name = 'my-secret-company-logo.png'): UploadedFile
    {
        return TestImages::upload(TestImages::pngBytes(TestImages::draw($width, $height)), $name);
    }

    private function add(array $override = [])
    {
        return $this->actingAs($this->team)->post('/admin/conference/ernc27/sponsors', $this->payload($override));
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk('local')->allFiles('sponsors');
    }

    private function sponsor(): ConferenceSponsor
    {
        return ConferenceSponsor::firstOrFail();
    }

    /** @return list<string> kind, action pairs as "kind:action", oldest first */
    private function log(): array
    {
        return ContentLog::orderBy('id')->get()->map(fn ($l) => $l->kind.':'.$l->action)->all();
    }

    public function test_the_team_adds_a_sponsor_with_a_logo_and_it_is_logged(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/new')->assertOk()
            ->assertSee('Link to the sponsor&#039;s website', false)
            ->assertSee('PNG or JPEG, at most 2 MB. It is shown at most 800 by 400 pixels.')
            ->assertSee('The sponsor agreed to be shown on')
            ->assertSee('Show on the site')
            ->assertSee('Order inside the level, smallest first')
            ->assertSee('Needed before you can tick "Show on the site".')
            ->assertDontSee('&amp;quot;', false)
            ->assertSee('Add the sponsor');

        $this->add(['logo' => $this->logo(), 'agreed_on' => '2026-11-30', 'shown' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect('/admin/conference/ernc27/sponsors')
            ->assertSessionHas('status', 'Added: Example Games (example).');

        $sponsor = $this->sponsor();
        $this->assertSame(['Example Games (example)', 'main', 'https://example.org/games', '2026-11-30', true], [$sponsor->name, $sponsor->level, $sponsor->link, $sponsor->agreed_on->toDateString(), $sponsor->shown]);
        $this->assertSame([800, 200], [$sponsor->logo_width, $sponsor->logo_height]);
        $this->assertSame(['sponsor:created', 'sponsor:agreement', 'sponsor:published'], $this->log());
        $line = ContentLog::where('action', 'created')->sole();
        $this->assertSame([$this->team->id, $sponsor->id], [$line->actor_id, $line->item_id]);
        $this->assertSame('Added sponsor '.$sponsor->id, LogLines::describe('content', $line));
        $this->assertSame('Recorded the agreement of sponsor '.$sponsor->id, LogLines::describe('content', ContentLog::where('action', 'agreement')->sole()));
        $this->assertSame('Showed sponsor '.$sponsor->id, LogLines::describe('content', ContentLog::where('action', 'published')->sole()));
    }

    public function test_adding_without_showing_says_so(): void
    {
        $this->add()->assertSessionHas('status', 'Added: Example Games (example). It is not shown on the site yet.');

        $this->assertFalse($this->sponsor()->shown);
        $this->assertSame(['sponsor:created'], $this->log());
    }

    public function test_the_stored_logo_is_a_png_under_private_storage_with_a_random_name(): void
    {
        $this->add(['logo' => $this->logo()]);

        $files = $this->files();
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('#^sponsors/'.$this->conference->id.'/[A-Za-z0-9]{40}\.png$#', $files[0]);
        $this->assertSame($files[0], $this->sponsor()->logo_path);
        $bytes = Storage::disk('local')->get($files[0]);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8));
        $this->assertSame('image/png', getimagesizefromstring($bytes)['mime']);
        $this->assertSame([800, 200], array_slice(getimagesizefromstring($bytes), 0, 2));
        // Private: nothing under the public folder.
        $this->assertSame([], glob(public_path('sponsors*')) ?: []);
    }

    public function test_the_original_file_name_appears_nowhere(): void
    {
        $this->add(['logo' => $this->logo(name: 'my-secret-company-logo.png'), 'agreed_on' => '2026-11-30', 'shown' => '1']);

        $needle = 'my-secret-company-logo';
        foreach (DB::select('select * from conference_sponsors') as $row) {
            $this->assertStringNotContainsString($needle, json_encode($row));
        }
        $this->assertStringNotContainsString($needle, json_encode(ContentLog::all()->toArray()));
        foreach ($this->files() as $path) {
            $this->assertStringNotContainsString($needle, $path);
            $this->assertStringNotContainsString($needle, Storage::disk('local')->get($path));
        }
        $sponsor = $this->sponsor();
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors')->assertDontSee($needle);
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertDontSee($needle);
        $this->get('/conferences/ernc27/sponsors/'.$sponsor->id.'/logo')->assertOk();
        $this->assertStringNotContainsString($needle, (string) $this->get('/conferences/ernc27/sponsors/'.$sponsor->id.'/logo')->getContent());
    }

    public function test_editing_saves_and_logs_edited(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['name' => 'Old Name (example)', 'level' => 'sponsor']);

        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertOk()->assertSee('Old Name (example)')->assertSee('Save');
        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['name' => 'New Name (example)', 'level' => 'partner', 'agreed_on' => '2026-10-01', 'shown' => '1', 'position' => '3']))
            ->assertSessionHasNoErrors()->assertRedirect('/admin/conference/ernc27/sponsors')->assertSessionHas('status', 'Saved: New Name (example).');

        $sponsor->refresh();
        $this->assertSame(['New Name (example)', 'partner', 3], [$sponsor->name, $sponsor->level, $sponsor->position]);
        $this->assertSame(['sponsor:edited'], $this->log());
        $this->assertSame('Edited sponsor '.$sponsor->id, LogLines::describe('content', ContentLog::firstOrFail()));
    }

    public function test_order_by_level_then_position_then_name(): void
    {
        foreach ([
            ['Zed Supporter (example)', 'supporter', 0], ['Beta Sponsor (example)', 'sponsor', 1], ['Alpha Sponsor (example)', 'sponsor', 1],
            ['Early Sponsor (example)', 'sponsor', 0], ['Main One (example)', 'main', 0], ['Host One (example)', 'host', 0], ['Partner One (example)', 'partner', 0],
        ] as [$name, $level, $position]) {
            $this->makeSponsor($this->conference, ['name' => $name, 'level' => $level, 'position' => $position]);
        }
        $this->makeSponsor($this->conference, ['name' => 'Hidden Host (example)', 'level' => 'host', 'position' => 9, 'shown' => false]);

        $this->assertSame(
            ['Host One (example)', 'Partner One (example)', 'Main One (example)', 'Early Sponsor (example)', 'Alpha Sponsor (example)', 'Beta Sponsor (example)', 'Zed Supporter (example)'],
            $this->conference->sponsorsInOrder()->pluck('name')->all(),
        );
        $this->assertSame('Hidden Host (example)', $this->conference->sponsorsInOrder(false)->get(1)->name);

        $page = $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors')->assertOk()->assertSee('Sponsors of ERNC27');
        $page->assertSeeInOrder(['Host', 'Host One (example)', 'Partner', 'Partner One (example)', 'Main sponsor', 'Main One (example)', 'Sponsors', 'Early Sponsor (example)', 'Supporters', 'Zed Supporter (example)']);
    }

    public function test_the_list_says_when_there_is_nothing_and_when_the_conference_is_a_draft(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors')->assertOk()->assertSee('No sponsors yet.')->assertDontSee('This conference is a draft');

        $draft = Conference::factory()->draft()->create(['slug' => 'ernc99', 'name' => 'ERNC99']);
        $this->actingAs($this->team)->get('/admin/conference/ernc99/sponsors')->assertOk()
            ->assertSee('This conference is a draft. Nothing shows on the site until it is published.');
        $this->assertSame('ernc99', $draft->slug);
    }

    public function test_showing_needs_the_agreement_date(): void
    {
        $this->add(['shown' => '1'])->assertSessionHasErrors(['agreed_on' => 'Enter the day the sponsor agreed before you tick "Show on the site".']);

        $this->assertSame(0, ConferenceSponsor::count());
        $this->assertSame([], $this->log());
    }

    public function test_an_agreement_date_in_the_future_is_refused(): void
    {
        $this->add(['agreed_on' => '2026-12-13'])->assertSessionHasErrors(['agreed_on' => 'The date of the agreement cannot be in the future.']);
        $this->add(['agreed_on' => '2026-12-12'])->assertSessionHasNoErrors();
    }

    public function test_unticking_keeps_the_date_and_logs_hidden(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['agreed_on' => '2026-10-01', 'shown' => true]);

        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['agreed_on' => '2026-10-01']))->assertSessionHasNoErrors();

        $sponsor->refresh();
        $this->assertFalse($sponsor->shown);
        $this->assertSame('2026-10-01', $sponsor->agreed_on->toDateString());
        $this->assertSame(['sponsor:edited', 'sponsor:hidden'], $this->log());
        $this->assertSame('Hid sponsor '.$sponsor->id, LogLines::describe('content', ContentLog::where('action', 'hidden')->sole()));
    }

    public function test_changing_the_date_logs_agreement(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['agreed_on' => '2026-10-01', 'shown' => true]);

        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['agreed_on' => '2026-10-05', 'shown' => '1']))->assertSessionHasNoErrors();

        $this->assertSame(['sponsor:edited', 'sponsor:agreement'], $this->log());

        // The same date again writes no agreement line.
        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['agreed_on' => '2026-10-05', 'shown' => '1']));
        $this->assertSame(['sponsor:edited', 'sponsor:agreement', 'sponsor:edited'], $this->log());
    }

    public function test_an_svg_is_refused(): void
    {
        $svg = TestImages::upload('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>', 'logo.svg');

        $this->add(['logo' => $svg])->assertSessionHasErrors(['logo' => 'The logo must be a PNG or JPEG file. SVG files are not accepted.']);
    }

    public function test_an_html_file_named_png_is_refused(): void
    {
        $html = TestImages::upload('<!doctype html><html><body><script>alert(1)</script></body></html>', 'logo.png');

        $this->add(['logo' => $html])->assertSessionHasErrors(['logo' => 'The logo must be a PNG or JPEG file. SVG files are not accepted.']);
    }

    public function test_a_file_over_2_mb_is_refused(): void
    {
        $this->add(['logo' => UploadedFile::fake()->create('big.png', 2100, 'image/png')])
            ->assertSessionHasErrors(['logo' => 'The logo is too large. Choose one under 2 MB.']);
    }

    public function test_a_logo_with_too_many_pixels_is_refused(): void
    {
        $big = TestImages::upload(TestImages::pngBytes(imagecreatetruecolor(4001, 10)));

        $this->add(['logo' => $big])->assertSessionHasErrors(['logo' => 'The logo is too large. Choose one up to 4,000 by 4,000 pixels.']);
    }

    public function test_a_refused_logo_stores_no_file_and_no_row(): void
    {
        $this->add(['logo' => TestImages::upload('not a picture', 'logo.png')])->assertSessionHasErrors('logo');
        $this->add(['logo' => UploadedFile::fake()->create('big.png', 2100, 'image/png')])->assertSessionHasErrors('logo');

        $this->assertSame([], $this->files());
        $this->assertSame(0, ConferenceSponsor::count());
        $this->assertSame(0, ContentLog::count());
    }

    /** @return array<string, array{string}> */
    public static function badLinks(): array
    {
        return [
            'http' => ['http://example.org/x'],
            'javascript' => ['javascript:alert(1)'],
            'a user part' => ['https://user@example.org/x'],
            'a user part with a password' => ['https://user:secret@example.org/x'],
            'no scheme' => ['example.org/x'],
            'with a space' => ['https://example.org/a b'],
        ];
    }

    #[DataProvider('badLinks')]
    public function test_http_javascript_and_user_part_links_are_refused(string $link): void
    {
        $this->add(['link' => $link])->assertSessionHasErrors(['link' => "Enter the address of the sponsor's website. It must start with https:// and have no user name in it."]);

        $this->assertSame(0, ConferenceSponsor::count());
    }

    public function test_the_fields_need_a_name_and_a_level(): void
    {
        $this->add(['name' => '', 'level' => ''])->assertSessionHasErrors(['name' => 'Enter the name of the sponsor.', 'level' => 'Please choose the level.']);
        $this->add(['level' => 'platinum'])->assertSessionHasErrors(['level' => 'Please choose the level.']);
    }

    public function test_replacing_the_logo_deletes_the_old_file_after_the_commit(): void
    {
        $sponsor = $this->makeSponsor($this->conference, [], withFile: true);
        $old = $sponsor->logo_path;
        $this->assertTrue(Storage::disk('local')->exists($old));
        $seen = null;
        // At the moment the log line is written (inside the transaction) the old file is still there.
        ContentLog::creating(function () use ($old, &$seen) {
            $seen = Storage::disk('local')->exists($old);
        });

        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['logo' => $this->logo(400, 400), 'agreed_on' => '2026-10-01', 'shown' => '1']))->assertSessionHasNoErrors();

        $this->assertTrue($seen);
        $this->assertFalse(Storage::disk('local')->exists($old));
        $files = $this->files();
        $this->assertCount(1, $files);
        $sponsor->refresh();
        $this->assertSame($files[0], $sponsor->logo_path);
        $this->assertSame([400, 400], [$sponsor->logo_width, $sponsor->logo_height]);
    }

    public function test_saving_without_a_new_file_keeps_the_logo(): void
    {
        $sponsor = $this->makeSponsor($this->conference, [], withFile: true);

        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['agreed_on' => '2026-10-01', 'shown' => '1']))->assertSessionHasNoErrors();

        $this->assertSame($sponsor->logo_path, $sponsor->fresh()->logo_path);
        $this->assertTrue(Storage::disk('local')->exists($sponsor->logo_path));
    }

    public function test_a_failed_save_keeps_the_old_file_and_deletes_the_new_one(): void
    {
        $sponsor = $this->makeSponsor($this->conference, [], withFile: true);
        $old = $sponsor->logo_path;
        ContentLog::creating(fn () => throw new RuntimeException('The log is broken.'));
        $this->withoutExceptionHandling();

        try {
            $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['logo' => $this->logo(), 'agreed_on' => '2026-10-01', 'shown' => '1']));
            $this->fail('The save did not fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('The log is broken.', $e->getMessage());
        }

        $this->assertSame([$old], $this->files());
        $this->assertSame($old, $sponsor->fresh()->logo_path);
    }

    public function test_removing_the_logo_deletes_the_file(): void
    {
        $sponsor = $this->makeSponsor($this->conference, [], withFile: true);
        $path = $sponsor->logo_path;

        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertOk()
            ->assertSee('A logo is stored (300 by 100 pixels).')->assertSee('Remove the logo');
        $this->actingAs($this->team)->delete('/admin/conference/ernc27/sponsors/'.$sponsor->id.'/logo')
            ->assertRedirect('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertSessionHas('status', 'Logo removed.');

        $sponsor->refresh();
        $this->assertSame([null, null, null], [$sponsor->logo_path, $sponsor->logo_width, $sponsor->logo_height]);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(['sponsor:edited'], $this->log());
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertDontSee('Remove the logo');
    }

    public function test_removing_a_sponsor_deletes_its_logo_and_logs_deleted(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['name' => 'Gone Sponsor (example)'], withFile: true);
        $path = $sponsor->logo_path;

        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/'.$sponsor->id.'/delete')->assertOk()
            ->assertSee('Remove Gone Sponsor (example)? Its logo is deleted. This cannot be undone.')->assertSee('Remove the sponsor')->assertSee('Cancel');
        $this->actingAs($this->team)->delete('/admin/conference/ernc27/sponsors/'.$sponsor->id)
            ->assertRedirect('/admin/conference/ernc27/sponsors')->assertSessionHas('status', 'Removed: Gone Sponsor (example).');

        $this->assertSame(0, ConferenceSponsor::count());
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(['sponsor:deleted'], $this->log());
        $this->assertSame('Removed sponsor '.$sponsor->id, LogLines::describe('content', ContentLog::firstOrFail()));
    }

    public function test_a_path_of_another_shape_is_never_deleted(): void
    {
        Storage::disk('local')->put('photos/'.str_repeat('a', 40).'.jpg', 'a profile photo');
        $other = Conference::factory()->create();
        Storage::disk('local')->put('sponsors/'.$other->id.'/'.str_repeat('b', 40).'.png', 'another conference');
        $sponsor = $this->makeSponsor($this->conference, ['logo_path' => 'photos/'.str_repeat('a', 40).'.jpg']);
        $this->actingAs($this->team)->delete('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertRedirect();

        $sponsor = $this->makeSponsor($this->conference, ['logo_path' => 'sponsors/'.$other->id.'/'.str_repeat('b', 40).'.png']);
        $this->actingAs($this->team)->delete('/admin/conference/ernc27/sponsors/'.$sponsor->id)->assertRedirect();

        $this->assertTrue(Storage::disk('local')->exists('photos/'.str_repeat('a', 40).'.jpg'));
        $this->assertTrue(Storage::disk('local')->exists('sponsors/'.$other->id.'/'.str_repeat('b', 40).'.png'));
    }

    /** @return array<string, array{string, string}> */
    public static function adminAddresses(): array
    {
        return [
            'edit' => ['get', '/admin/conference/ernc27/sponsors/{id}'],
            'save' => ['put', '/admin/conference/ernc27/sponsors/{id}'],
            'remove the logo' => ['delete', '/admin/conference/ernc27/sponsors/{id}/logo'],
            'confirm' => ['get', '/admin/conference/ernc27/sponsors/{id}/delete'],
            'remove' => ['delete', '/admin/conference/ernc27/sponsors/{id}'],
        ];
    }

    #[DataProvider('adminAddresses')]
    public function test_a_sponsor_of_another_conference_answers_404(string $method, string $address): void
    {
        $other = Conference::factory()->create(['slug' => 'exother', 'name' => 'EXOTHER']);
        $foreign = $this->makeSponsor($other, ['name' => 'Foreign (example)'], withFile: true);
        $before = [ConferenceSponsor::count(), $foreign->fresh()->toArray(), $this->files()];

        $this->actingAs($this->team)->{$method}(str_replace('{id}', (string) $foreign->id, $address), $this->payload())->assertNotFound();

        $this->assertSame($before, [ConferenceSponsor::count(), $foreign->fresh()->toArray(), $this->files()]);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_an_unknown_sponsor_answers_404(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors/9999')->assertNotFound();
        $this->actingAs($this->team)->get('/admin/conference/ernc00/sponsors')->assertNotFound();
    }

    public function test_the_card_links_to_the_newest_conferences_sponsors(): void
    {
        Conference::factory()->draft()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'start_date' => '2029-06-01', 'end_date' => '2029-06-03']);
        Conference::factory()->create(['slug' => 'exold', 'name' => 'EXOLD', 'start_date' => '2020-01-01', 'end_date' => '2020-01-02']);

        $page = $this->actingAs($this->team)->get('/admin/conference')->assertOk()
            ->assertSee('Add a logo, choose the level and set the link of the sponsor.')
            ->assertSee('Manage sponsors');
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="'.url('/admin/conference/ernc28/sponsors').'"'.'>Manage sponsors'));
        $page->assertSee(url('/admin/conference/ernc27/sponsors'), false)->assertSee(url('/admin/conference/exold/sponsors'), false);
    }

    public function test_a_missing_file_is_named_in_the_list(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['name' => 'Lost Logo (example)'], withFile: true);
        $this->makeSponsor($this->conference, ['name' => 'No Logo (example)']);
        Storage::disk('local')->delete($sponsor->logo_path);

        $this->assertFalse($sponsor->fresh()->hasLogoFile());
        $this->actingAs($this->team)->get('/admin/conference/ernc27/sponsors')->assertOk()
            ->assertSee('Logo file missing: upload it again')->assertSee('No logo')->assertSee('Shown');
    }

    public function test_the_logo_address_changes_when_the_logo_is_replaced(): void
    {
        $sponsor = $this->makeSponsor($this->conference, [], withFile: true);
        $first = $sponsor->logoUrl();
        $this->assertMatchesRegularExpression('#/conferences/ernc27/sponsors/'.$sponsor->id.'/logo\?v=[0-9a-f]{8}$#', $first);

        $this->actingAs($this->team)->put('/admin/conference/ernc27/sponsors/'.$sponsor->id, $this->payload(['logo' => $this->logo(300, 300), 'agreed_on' => '2026-10-01', 'shown' => '1']));

        $this->assertNotSame($first, $sponsor->fresh()->logoUrl());
    }

    public function test_an_unticked_box_stays_unticked_after_an_error(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['shown' => true]);
        $edit = '/admin/conference/ernc27/sponsors/'.$sponsor->id;

        $this->actingAs($this->team)->from($edit)->put($edit, $this->payload(['name' => '']))->assertRedirect($edit);

        $page = $this->actingAs($this->team)->get($edit)->assertOk();
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*id="f-shown"[^>]*checked/', $page->getContent());
        $this->assertTrue($sponsor->fresh()->shown);
    }

    public function test_a_jpeg_is_stored_as_a_png(): void
    {
        $jpeg = TestImages::upload(TestImages::jpegBytes(TestImages::draw(500, 200)), 'logo.jpg');

        $this->add(['logo' => $jpeg])->assertSessionHasNoErrors();

        $bytes = Storage::disk('local')->get($this->sponsor()->logo_path);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8));
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($bytes)[2]);
    }

    public function test_bytes_appended_after_a_png_are_not_stored(): void
    {
        $png = TestImages::pngBytes(TestImages::draw(300, 100)).'<html><script>alert(1)</script></html>';

        $this->add(['logo' => TestImages::upload($png, 'logo.png')])->assertSessionHasNoErrors();

        $bytes = Storage::disk('local')->get($this->sponsor()->logo_path);
        $this->assertStringNotContainsString('<script>', $bytes);
        $this->assertStringNotContainsString('<html>', $bytes);
        $this->assertStringEndsWith("IEND\xAE\x42\x60\x82", $bytes);
    }

    /** R4-40: an old page does not put a sponsor back on the site, and its new logo file is not left behind. */
    public function test_an_old_page_does_not_show_a_hidden_sponsor_again(): void
    {
        $sponsor = $this->makeSponsor($this->conference, ['name' => 'Old Name (example)', 'agreed_on' => '2026-10-01', 'shown' => true]);
        $url = '/admin/conference/ernc27/sponsors/'.$sponsor->id;
        $page = $this->actingAs($this->team)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->put($url, $this->payload(['name' => 'Old Name (example)', 'agreed_on' => '', 'seen' => $m[1]]))->assertSessionHasNoErrors();
        $files = $this->files();

        $this->put($url, $this->payload(['name' => 'New Name (example)', 'agreed_on' => '2026-10-01', 'shown' => '1', 'logo' => $this->logo(), 'seen' => $m[1]]))
            ->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        $this->assertFalse((bool) $sponsor->fresh()->shown);
        $this->assertSame('Old Name (example)', $sponsor->fresh()->name);
        $this->assertSame($files, $this->files());
    }
}
