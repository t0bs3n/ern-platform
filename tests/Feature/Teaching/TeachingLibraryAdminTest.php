<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-02: the teaching library list and "New teaching unit". */
class TeachingLibraryAdminTest extends TestCase
{
    use RefreshDatabase;

    private function team(): User
    {
        return User::factory()->withRoles(Role::LectureTeam)->create();
    }

    /** @param  array<string, mixed>  $forced */
    private function unit(string $title, array $forced = []): TeachingUnit
    {
        $unit = TeachingUnit::factory()->create(['title' => $title]);
        $unit->forceFill($forced + ['status' => TeachingUnit::DRAFT])->save();

        return $unit;
    }

    /** The text of the row of one unit, whitespace folded. */
    private function row(string $html, string $title): string
    {
        $this->assertSame(1, preg_match('#<tr>\s*<td><strong>'.preg_quote(e($title), '#').'</strong>.*?</tr>#s', $html, $m), 'row of '.$title);

        return rtrim(trim((string) preg_replace('/\s+/', ' ', strip_tags(str_replace('</td>', ' | ', $m[0])))), ' |');
    }

    public function test_the_list_shows_the_mockup_columns_and_values(): void
    {
        $this->unit('A draft lecture');
        $this->unit('B recording lecture', ['status' => TeachingUnit::RECORDING, 'permission_recording' => true, 'recording_id' => 'exampleA01', 'recording_minutes' => 40, 'version_minor' => 2]);
        $this->unit('C ready lecture', ['status' => TeachingUnit::READY, 'permission_recording' => true, 'recording_id' => 'exampleB02', 'recording_minutes' => 50, 'version_minor' => 0]);
        $this->unit('D unpermitted lecture', ['status' => TeachingUnit::READY, 'permission_recording' => false, 'version_minor' => 1]);

        $response = $this->actingAs($this->team())->get('/admin/teaching/library')->assertOk();
        foreach (['Teaching unit', 'Recording', 'Guide and handout', 'Permissions', 'Version', 'Status', 'New teaching unit', 'Create the teaching unit'] as $text) {
            $response->assertSee($text);
        }
        $html = $response->getContent();

        $this->assertSame('A draft lecture | Not yet | In preparation | Asked | Draft | Draft | Edit A draft lecture', $this->row($html, 'A draft lecture'));
        $this->assertSame('B recording lecture | Ready | In preparation | Signed | 1.2 | Recording only | Edit B recording lecture', $this->row($html, 'B recording lecture'));
        $this->assertSame('C ready lecture | Ready | Ready | Signed | 1.0 | Published | Edit C ready lecture', $this->row($html, 'C ready lecture'));
        $this->assertSame('D unpermitted lecture | Not yet | Ready | Asked | 1.1 | Offline | Edit D unpermitted lecture', $this->row($html, 'D unpermitted lecture'));
    }

    public function test_version_shows_draft_and_draft_saved(): void
    {
        $this->unit('A never published', ['draft' => ['title' => 'A never published'], 'draft_saved_at' => now()]);
        $this->unit('B published with draft', ['status' => TeachingUnit::READY, 'permission_recording' => true, 'version_minor' => 3, 'draft' => ['title' => 'x'], 'draft_saved_at' => now()]);

        $html = $this->actingAs($this->team())->get('/admin/teaching/library')->getContent();

        $this->assertStringContainsString('| Draft | Draft |', $this->row($html, 'A never published'));
        $this->assertStringContainsString('| 1.3, draft saved |', $this->row($html, 'B published with draft'));
    }

    public function test_an_empty_library_says_so(): void
    {
        $this->actingAs($this->team())->get('/admin/teaching/library')->assertSee('No teaching units yet.');
    }

    public function test_the_list_pages_at_50(): void
    {
        foreach (range(1, 52) as $n) {
            TeachingUnit::factory()->create(['title' => sprintf('Unit %02d invented', $n)]);
        }

        $this->actingAs($this->team())->get('/admin/teaching/library')
            ->assertSee('Unit 50 invented')->assertDontSee('Unit 51 invented')->assertSee('rel="next"', false);
        $this->actingAs($this->team())->get('/admin/teaching/library?page=2')
            ->assertSee('Unit 51 invented')->assertDontSee('Unit 50 invented');
    }

    public function test_the_list_does_not_load_the_draft_or_the_transcript(): void
    {
        $this->unit('A lecture', ['draft' => ['title' => 'SECRET-DRAFT-TEXT'], 'draft_saved_at' => now(), 'transcript' => 'SECRET-TRANSCRIPT']);

        $this->actingAs($this->team())->get('/admin/teaching/library')->assertOk()
            ->assertDontSee('SECRET-DRAFT-TEXT')->assertDontSee('SECRET-TRANSCRIPT');

        // The query itself leaves both columns out.
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $this->actingAs($this->team())->get('/admin/teaching/library')->assertOk();
        $listing = array_values(array_filter($queries, fn ($sql) => str_contains($sql, 'from `teaching_units`') || str_contains($sql, 'from "teaching_units"')));
        $this->assertNotEmpty($listing);
        foreach ($listing as $sql) {
            $this->assertStringNotContainsString('draft`', str_replace('draft_saved_at', '', $sql));
            $this->assertStringNotContainsString('transcript', $sql);
            $this->assertStringNotContainsString('select *', $sql);
        }
    }

    public function test_a_withheld_row_written_raw_is_marked_in_the_list(): void
    {
        DB::table('teaching_units')->insert([
            'slug' => 'raw-row', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $html = $this->actingAs($this->team())->get('/admin/teaching/library')->assertOk()->getContent();

        $this->assertStringContainsString(e(WithheldTalks::MESSAGE), $this->row($html, 'Equality Work in Esports'));
        $this->assertStringNotContainsString('Published', $this->row($html, 'Equality Work in Esports'));
    }

    public function test_creating_a_unit_opens_the_editor_and_logs_unit_created_with_the_actor(): void
    {
        $user = $this->team();

        $response = $this->actingAs($user)->post('/admin/teaching/library', ['title' => 'A brand new invented lecture']);

        $unit = TeachingUnit::firstOrFail();
        $response->assertRedirect('/admin/teaching/units/'.$unit->id)->assertSessionHas('status', 'The teaching unit is created. Nothing is public until you publish.');
        $this->assertSame('A brand new invented lecture', $unit->title);
        $this->assertSame('a-brand-new-invented-lecture', $unit->slug);
        $this->assertSame(TeachingUnit::DRAFT, $unit->status);
        $this->assertNull($unit->draft);
        $this->assertNull($unit->draft_saved_at);
        $this->assertNull($unit->version_minor);
        $this->assertSame(0, TeachingUnit::public()->count());

        $log = TeachingLog::firstOrFail();
        $this->assertSame(TeachingLog::UNIT_CREATED, $log->action);
        $this->assertSame($user->id, $log->actor_id);
        $this->assertSame($unit->id, $log->teaching_unit_id);
        $this->assertNull($log->detail);
        $this->actingAs($user)->get('/admin/teaching/units/'.$unit->id)->assertOk()->assertSee('The teaching unit is created.', false);
    }

    /** @return array<string, array{string}> */
    public static function withheldTitles(): array
    {
        return [
            'first' => ['Being an Esports Fan Across Borders'],
            'second' => ['Equality Work in Esports'],
            'full title with subtitle' => ['Equality Work in Esports: Between Inclusion, Tokenism, and Structural Change'],
            'other case and quotes' => ['“EQUALITY  work in e-sports”'],
        ];
    }

    #[DataProvider('withheldTitles')]
    public function test_withheld_titles_and_variants_are_refused_on_create(string $title): void
    {
        $this->actingAs($this->team())->from('/admin/teaching/library')->post('/admin/teaching/library', ['title' => $title])
            ->assertRedirect('/admin/teaching/library')->assertSessionHasErrors(['title' => WithheldTalks::MESSAGE]);

        $this->assertSame(0, TeachingUnit::count());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_an_empty_or_too_long_title_is_refused(): void
    {
        $user = $this->team();

        $this->actingAs($user)->post('/admin/teaching/library', ['title' => '  '])->assertSessionHasErrors(['title' => 'Enter a title.']);
        $this->actingAs($user)->post('/admin/teaching/library', ['title' => str_repeat('a', 251)])->assertSessionHasErrors('title');
        $this->actingAs($user)->post('/admin/teaching/library', [])->assertSessionHasErrors('title');
        $this->assertSame(0, TeachingUnit::count());
        $this->assertSame(0, TeachingLog::count());

        $this->actingAs($user)->post('/admin/teaching/library', ['title' => str_repeat('a', 250)])->assertSessionHasNoErrors();
        $this->assertSame(1, TeachingUnit::count());
    }

    public function test_a_forged_list_as_title_gives_a_field_error(): void
    {
        $this->actingAs($this->team())->post('/admin/teaching/library', ['title' => ['a', 'b']])->assertSessionHasErrors('title')->assertRedirect();
        $this->assertSame(0, TeachingUnit::count());
    }

    public function test_the_refused_page_shows_the_error_on_the_title(): void
    {
        $this->actingAs($this->team())->from('/admin/teaching/library')->followingRedirects()
            ->post('/admin/teaching/library', ['title' => 'Equality Work in Esports'])
            ->assertSee('Not saved.')->assertSee('Please check the marked field.')->assertSee(e(WithheldTalks::MESSAGE), false);
    }

    public function test_escaping_of_a_title_with_markup_in_list_and_datalist(): void
    {
        $unit = TeachingUnit::factory()->create(['title' => '<script>alert(1)</script> lecture', 'topic' => '"><img src=x onerror=alert(2)>']);
        $team = $this->team();

        $this->actingAs($team)->get('/admin/teaching/library')->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)', false);
        $this->actingAs($team)->get('/admin/teaching/units/'.$unit->id)->assertDontSee('<img src=x', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;img src=x', false);
    }
}
