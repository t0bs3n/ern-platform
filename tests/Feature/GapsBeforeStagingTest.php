<?php

namespace Tests\Feature;

use App\Atlas\PersonMatch;
use App\Atlas\SimilarPeople;
use App\Backup\UnfinishedRestore;
use App\Calendar\EventCalendar;
use App\Conference\SponsorLogo;
use App\Conference\SubmissionForm;
use App\Database\SearchDigest;
use App\Enums\Role;
use App\Http\Controllers\AtlasReportController;
use App\Members\AnonymizeMember;
use App\Members\ErasureList;
use App\Members\ProfilePhoto;
use App\Models\Event;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\PressItem;
use App\Models\Researcher;
use App\Models\SavedSearch;
use App\Models\SeriesLecture;
use App\Models\TeamMember;
use App\Models\User;
use App\Press\PressRetention;
use App\Support\Highlight;
use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-87: places where a mistake built in on purpose was noticed by no test (check of 25 December 2026). */
class GapsBeforeStagingTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '<script>alert(1)</script>';

    public function test_only_declined_applications_are_deleted_after_30_days(): void
    {
        $ids = [];
        foreach ([MembershipApplication::DECLINED, 'approved'] as $status) {
            $application = MembershipApplication::factory()->create();
            $application->forceFill(['status' => $status, 'decided_at' => now()->subDays(40)])->save();
            $ids[$status] = $application->id;
        }

        $this->artisan('ern:delete-declined-applications')->assertSuccessful();

        $this->assertSame([$ids['approved']], MembershipApplication::query()->pluck('id')->all());
    }

    public function test_the_institution_of_a_former_board_member_goes_with_the_account(): void
    {
        $member = User::factory()->create();
        $entry = TeamMember::create(['group' => 'board', 'name' => $member->full_name, 'role_title' => 'Board Member', 'affiliation' => 'University of Nowhere (example)', 'position' => 1]);
        $entry->forceFill(['user_id' => $member->id])->save();
        $member->forceFill(['membership_ended_at' => now()->subMonths(2), 'membership_end_requested_at' => now()->subMonths(2)])->save();

        app(AnonymizeMember::class)($member->fresh(), now());

        $this->assertNull($entry->fresh()->affiliation);
        $this->assertNull($entry->fresh()->user_id);
    }

    public function test_a_key_for_the_list_of_ended_memberships_needs_32_characters(): void
    {
        $member = User::factory()->create();
        config(['ern.erasure_key' => str_repeat('k', 31)]);
        $this->assertNull(app(ErasureList::class)->hash($member));
        config(['ern.erasure_key' => str_repeat('k', 32)]);
        $this->assertNotNull(app(ErasureList::class)->hash($member));
    }

    public function test_press_headlines_shown_for_a_year_end_on_the_last_day_of_february(): void
    {
        $limit = PressRetention::limits(CarbonImmutable::parse('2028-02-29 12:00:00', 'UTC'))[PressItem::SHOWN];

        $this->assertSame('2027-02-28 12:00:00', $limit->format('Y-m-d H:i:s'));
    }

    public function test_the_download_holds_an_address_that_waits_for_its_confirmation(): void
    {
        $member = User::factory()->create(['pending_email' => 'new.address@example.test', 'pending_email_requested_at' => now()]);

        $answer = $this->actingAs($member)->withSession(['auth.password_confirmed_at' => now()->unix()])->get(route('members.profile.data'))->assertOk();

        $this->assertStringContainsString('new.address@example.test', (string) $answer->getContent());
    }

    public function test_the_clean_ups_run_every_day(): void
    {
        $times = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [trim((string) preg_replace('/^.*artisan\S*\s+/', '', (string) $e->command), " '\"") => $e->expression]);

        $this->assertSame('0 0 * * *', $times['ern:clear-expired-email-changes']);
        $this->assertSame('0 0 * * *', $times['ern:delete-declined-applications']);
    }

    public function test_the_page_of_a_member_and_marked_words_are_escaped(): void
    {
        $listed = User::factory()->create(['first_name' => 'Lia', 'interests' => 'play '.self::SCRIPT.', teams', 'institution' => 'Uni '.self::SCRIPT.' (example)', 'listed_in_directory' => true]);
        $html = (string) $this->actingAs(User::factory()->create())->get(route('members.show', $listed->slug))->assertOk()->getContent();
        $this->assertStringNotContainsString(self::SCRIPT, $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);

        foreach ([[], ['title'], ['script'], ['<script>']] as $words) {
            $this->assertStringNotContainsString('<script', (string) Highlight::mark('A title '.self::SCRIPT, $words));
        }
    }

    public function test_no_picture_of_another_website_is_shown(): void
    {
        foreach (['https://evil.example/a.png', '//evil.example/a.png', 'http://evil.example/a.png'] as $address) {
            $html = (string) Markdown::toHtml('![A picture]('.$address.')');
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringContainsString('A picture', $html);
        }
        $this->assertStringContainsString('<img', (string) Markdown::toHtml('![A picture](/img/a.png)'));
        $this->assertStringNotContainsString('<img', (string) Markdown::forEmail('![A picture](/img/a.png)'));
    }

    /** What people write in confidence is never kept in the session after a refused form. */
    public function test_confidential_fields_are_never_flashed(): void
    {
        $handler = app(ExceptionHandler::class);
        while (! property_exists($handler, 'dontFlash') && method_exists($handler, 'getOriginalHandler')) {
            $handler = $handler->getOriginalHandler();
        }
        $fields = (new \ReflectionProperty($handler, 'dontFlash'))->getValue($handler);

        foreach (['contact_message', 'searches', 'slugs', 'ids', 'concern_event_other', 'concern_type_other', 'concern_description', 'concern_more', 'concern_first', 'concern_last', 'concern_email',
            'ballot_answer', 'ballot_candidates', 'ballot_abstain', 'ballot_end', 'password', 'password_confirmation', 'current_password', ...SubmissionForm::allFields(), ...AtlasReportController::FIELDS] as $field) {
            $this->assertContains($field, $fields);
        }
    }

    /** @return array<string, array{string}> */
    public static function foreignPaths(): array
    {
        $name = str_repeat('a', 40).'.png';

        return ['another conference' => ['sponsors/8/'.$name], 'out of the folder' => ['sponsors/7/../'.$name], 'a line break behind it' => ['sponsors/7/'.$name."\n"], 'another folder' => ['x/sponsors/7/'.$name], 'another kind' => ['sponsors/7/'.str_repeat('a', 40).'.php']];
    }

    #[DataProvider('foreignPaths')]
    public function test_only_a_logo_of_this_conference_is_read(string $path): void
    {
        $this->assertTrue(SponsorLogo::isStoredPath('sponsors/7/'.str_repeat('a', 40).'.png', 7));
        $this->assertFalse(SponsorLogo::isStoredPath($path, 7));
    }

    public function test_an_ended_or_unapproved_account_gets_no_photo(): void
    {
        Storage::fake('local');
        foreach (['membership_ended_at' => now(), 'approved_at' => null] as $column => $value) {
            $member = User::factory()->create();
            DB::table('users')->where('id', $member->id)->update([$column => $value]);
            try {
                app(ProfilePhoto::class)->save($member, UploadedFile::fake()->image('me.jpg', 300, 300));
                $this->fail('The photo was stored.');
            } catch (\RuntimeException) {
                $this->assertNull(DB::table('users')->where('id', $member->id)->value('photo_path'));
                $this->assertSame([], Storage::disk('local')->allFiles());
            }
        }
    }

    public function test_the_directory_rule_for_one_member_needs_every_part(): void
    {
        $member = User::factory()->create(['listed_in_directory' => true]);
        $this->assertTrue($member->isInDirectory());
        foreach (['listed_in_directory' => false, 'membership_end_requested_at' => now(), 'approved_at' => null, 'membership_ended_at' => now()] as $column => $value) {
            $other = User::factory()->create(['listed_in_directory' => true]);
            $other->forceFill([$column => $value])->save();
            $this->assertFalse($other->fresh()->isInDirectory(), $column);
        }
    }

    public function test_private_files_are_not_kept_by_the_browser(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('news/a.png', 'x');
        $news = new News(['title' => 'A draft (example)', 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::DRAFT]);
        $news->slug = 'a-draft';
        $news->save();
        $news->forceFill(['image_path' => 'news/a.png'])->save();

        $draft = $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get(route('news.image', $news))->assertOk();
        $this->assertStringContainsString('no-store', (string) $draft->headers->get('Cache-Control'));

        $list = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs(User::factory()->withRoles(Role::Admin)->create())->post(route('admin.members.export'))->assertOk();
        $this->assertStringContainsString('no-store', (string) $list->headers->get('Cache-Control'));
    }

    public function test_the_mark_of_a_restore_that_cannot_be_deleted_stops_it(): void
    {
        $mark = app(UnfinishedRestore::class);
        $mark->begin(null);
        $this->assertTrue($mark->exists());
        $mark->finish();
        $this->assertFalse($mark->exists());

        $stuck = new class extends UnfinishedRestore
        {
            public function exists(): bool
            {
                return true;
            }
        };
        $this->expectException(\RuntimeException::class);
        $stuck->finish();
    }

    public function test_the_upload_cannot_be_cut_off_while_the_site_is_down(): void
    {
        $script = File::get(base_path('scripts/server.sh'));
        $down = strpos($script, "\n    artisan down --retry=60");
        foreach (['trap on_failed_activation EXIT', "trap 'exit 1' HUP INT TERM", "trap '' PIPE"] as $trap) {
            $this->assertNotFalse(strpos($script, $trap));
            $this->assertLessThan($down, strpos($script, $trap), $trap);
        }
    }

    public function test_an_event_of_several_days_stays_in_the_calendar_until_it_ends_and_a_lecture_starts_on_the_second(): void
    {
        $from = CarbonImmutable::parse('2027-03-10 12:00:00', 'UTC');
        foreach (['Running (example)' => '2027-03-11 18:00:00', 'Over (example)' => '2027-03-09 18:00:00'] as $title => $end) {
            $event = new Event;
            $event->forceFill(['title' => $title, 'kind' => 'Association', 'date' => '2027-03-08', 'all_day' => false, 'starts_at' => '2027-03-08 09:00:00', 'ends_at' => $end, 'timezone' => 'Europe/Berlin'])->save();
        }
        $titles = app(EventCalendar::class)->all($from)->pluck('title')->all();
        $this->assertContains('Running (example)', $titles);
        $this->assertNotContains('Over (example)', $titles);

        $lecture = new SeriesLecture;
        $lecture->forceFill(['starts_at' => '2027-03-10 12:00:00']);
        $this->assertTrue($lecture->hasStarted($from));
        $this->assertFalse($lecture->hasStarted($from->subSecond()));
    }

    public function test_a_monthly_search_counts_one_calendar_month_also_at_the_end_of_february(): void
    {
        $member = User::factory()->create();
        $id = DB::table('saved_searches')->insertGetId(['user_id' => $member->id, 'params' => '{}', 'params_hash' => str_repeat('a', 64), 'email_frequency' => SavedSearch::MONTH, 'digest_checked_at' => '2027-03-01 08:00:00', 'created_at' => now(), 'updated_at' => now()]);

        // One month before 31 March is 28 February, never 3 March.
        $this->assertSame([], app(SearchDigest::class)->due(CarbonImmutable::parse('2027-03-31 09:00:00', 'UTC'))->pluck('id')->all());
        $this->assertSame([$id], app(SearchDigest::class)->due(CarbonImmutable::parse('2027-04-01 09:00:00', 'UTC'))->pluck('id')->all());
    }

    /** @return array<string, array{string, string, bool}> */
    public static function spellings(): array
    {
        return [
            'both letters written out differently' => ['Jens Nørgård', 'Jens Norgaard', true],
            'the other way round' => ['Jens Noergaard', 'Jens Nørgård', true],
            'one of two' => ['Jens Norgård', 'Jens Noergaard', true],
            'a letter with a stroke' => ['Mila Đorđević', 'Mila Djordjevic', true],
            'a letter with a stroke, only half written out' => ['Mila Đorđević', 'Mila Djordevic', true],
            'another family name' => ['Jens Bauer', 'Jens Baur', false],
            'another person' => ['Jens Nørgård', 'Jens Nordgren', false],
        ];
    }

    #[DataProvider('spellings')]
    public function test_a_name_in_mixed_spelling_is_perhaps_the_same_person(string $one, string $other, bool $similar): void
    {
        $a = new Researcher;
        $a->forceFill(['name' => $one, 'family_name' => explode(' ', $one)[1]]);
        $b = new Researcher;
        $b->forceFill(['name' => $other, 'family_name' => explode(' ', $other)[1]]);

        $result = PersonMatch::compare($a, $b);
        $this->assertSame($result, PersonMatch::compare($b, $a));
        $this->assertSame($similar, in_array($result, [PersonMatch::PERHAPS, PersonMatch::SAME], true), $result);
    }

    /** The hint after "Take out" finds a letter that is written in another way, also in a very short name. */
    public function test_the_list_of_similar_people_finds_every_spelling(): void
    {
        $make = fn (string $name) => Researcher::factory()->create(['name' => $name, 'family_name' => explode(' ', $name)[1], 'match_name' => PersonMatch::matchName($name, explode(' ', $name)[1])]);
        $groups = [['Ida Nørgård', 'Ida Norgaard', 'Ida Noergaard', 'Ida Norgard'], ['Mila Đorđević', 'Mila Djordjevic', 'Mila Dordevic'], ['Jens Müllfeld', 'Jens Muellfeld', 'Jens Mullfeld'], ['Ida Ås', 'Ida Aas'], ['Ida Bø', 'Ida Boe'], ['Ida Đo', 'Ida Djo']];
        $people = array_map(fn (array $names) => array_map($make, $names), $groups);
        $make('Ida Nordgren');

        foreach ($people as $group) {
            foreach ($group as $person) {
                $expected = collect($group)->where('id', '!=', $person->id)->pluck('name')->sort()->values()->all();
                $this->assertSame($expected, SimilarPeople::othersLike($person)->pluck('name')->sort()->values()->all(), $person->name);
            }
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function doubleSaves(): array
    {
        return [
            'a review' => ['admin/conference/reviews/7', false],
            'a decision' => ['admin/conference/ernc27/submissions/7/decision', false],
            'a member' => ['admin/members/7', false],
            'news' => ['admin/content/news', true],
        ];
    }

    /** After two saves at one moment the form shows its text again, but a review or a decision never goes into the session. */
    #[DataProvider('doubleSaves')]
    public function test_a_double_save_never_keeps_a_review_in_the_session(string $path, bool $kept): void
    {
        $request = Request::create('/'.$path, 'POST', ['text' => 'Quokka words']);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);
        $twice = new UniqueConstraintViolationException('sqlite', 'insert', [], new \Exception('twice'));

        $this->assertSame(302, app(ExceptionHandler::class)->render($request, $twice)->getStatusCode());

        $this->assertStringContainsString('Not saved.', (string) session('status'));
        $this->assertSame($kept, str_contains((string) json_encode(session()->all()), 'Quokka words'));
    }
}
