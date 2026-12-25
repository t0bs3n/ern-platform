<?php

namespace Tests\Feature;

use App\Models\Conference;
use App\Models\Page;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-89: the board of 2027, the full summaries of the past conferences and the sentence on who sees a report. */
class BoardAndSummariesTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_BOARD = [
        ['Tobias Scholz', 'University of Agder, NO', 'Chair'], ['Brian McCauley', 'Jönköping University, SE', 'Vice Chair'],
        ['Seth Jenny', 'Slippery Rock University, US', 'Board Member'], ['Nico Besombes', 'University of Paris, FR', 'Board Member'],
        ['Julia Hiltscher', 'Birkenstock', 'Board Member'], ['Joanne Donoghue', 'New York Institute of Technology, US', 'Board Member'],
        ['Yaewon Jin', 'Ewha Womans University, KR', 'Board Member'], ['Tom Brock', 'Manchester Metropolitan University, UK', 'Board Member'],
        ['Amanda Cote', 'Michigan State University, US', 'Board Member'],
    ];

    private const NEW_BOARD = ['Tobias Scholz', 'Seth Jenny', 'Amanda Cote', 'Yaewon Jin', 'Tsubasa Shinohara', 'Cameron Vanloo', 'Brian McCauley', 'Danielle Rourke', 'David Micallef'];

    public function test_about_us_shows_the_board_of_2027_and_the_four_who_stepped_down_as_former(): void
    {
        $this->seed(ContentSeeder::class);

        $this->assertNewBoard();
        $this->get('/about')->assertOk()->assertSeeInOrder([...self::NEW_BOARD, 'Former ERN Board Members', 'Nico Besombes, Tom Brock, Joanne Donoghue, Usva Friman, Julia Hiltscher']);
    }

    /** @return array<string, array{string, string, string}> */
    public static function summaries(): array
    {
        return [
            'ERNC21' => ['ernc21', 'Social health, education, and governance perspectives', 'Sylvain Laborde (University of Cologne, Germany)'],
            'ERNC22' => ['ernc22', 'Environmental sustainability emerged', 'Philippa Berglund (Jönköping University)'],
            'ERNC24' => ['ernc24', 'Organizational Context', 'Russell Campion (Staffordshire University)'],
            'ERNC25' => ['ernc25', 'Production and Support', 'Matt Knutson (University of North Dakota, United States)'],
        ];
    }

    #[DataProvider('summaries')]
    public function test_a_past_conference_shows_its_full_summary_without_a_link_to_the_old_site(string $slug, string $topic, string $committee): void
    {
        $this->seed(ContentSeeder::class);

        $this->get('/conferences/'.$slug)->assertOk()->assertSeeInOrder(['<h3>Theme and Contributions</h3>', '<h3>Organizing Committee</h3>'], false)
            ->assertSee($topic)->assertSee($committee)->assertSee('<h3>Scientific Committee</h3>', false)
            ->assertDontSee('**')->assertDontSee('Full summary on the current site')->assertDontSee('Herunterladen');
    }

    public function test_a_server_that_loaded_the_old_content_gets_the_new(): void
    {
        $this->loadOldContent();
        $new = json_decode(file_get_contents(database_path('seeders/content/conferences.json')), true);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertNewBoard();
        $this->assertStringStartsWith('Nico Besombes, Tom Brock', Page::where('slug', 'about-former-board')->value('body'));
        foreach (array_keys($this->oldSummaries()) as $slug) {
            $row = Conference::where('slug', $slug)->firstOrFail();
            $this->assertSame(array_column($new, 'summary', 'slug')[$slug], $row->summary, $slug);
            $this->assertNull($row->facts, $slug);
            $this->assertNull($row->old_summary_url, $slug);
        }
        $this->assertSame(3, TeamMember::where('group', 'governance')->count());
    }

    public function test_what_somebody_has_changed_stays(): void
    {
        $this->loadOldContent();
        Conference::where('slug', 'ernc21')->update(['summary' => 'Changed by the team.']);
        TeamMember::where('name', 'Julia Hiltscher')->update(['affiliation' => 'Another Institute (example)']);
        $this->migration()->up();
        $this->assertSame('Changed by the team.', Conference::where('slug', 'ernc21')->value('summary'));
        $this->assertDatabaseHas('team_members', ['name' => 'Tom Brock']);
        $this->assertStringStartsWith('Usva Friman', Page::where('slug', 'about-former-board')->value('body'));

        // Also an entry that belongs to a member account.
        $this->loadOldContent();
        TeamMember::where('name', 'Tom Brock')->update(['user_id' => User::factory()->create()->id]);
        $this->migration()->up();
        $this->assertDatabaseHas('team_members', ['name' => 'Tom Brock']);
        $this->assertDatabaseMissing('team_members', ['name' => 'Danielle Rourke']);

        // Also an entry with a term, and a list whose text about the former board is somebody's work.
        $this->loadOldContent();
        TeamMember::where('name', 'Tom Brock')->update(['term_from' => '2024-01-01']);
        $this->migration()->up();
        $this->assertDatabaseMissing('team_members', ['name' => 'Danielle Rourke']);
        $this->loadOldContent();
        Page::where('slug', 'about-former-board')->update(['body' => 'Written by the team.']);
        $this->migration()->up();
        $this->assertDatabaseHas('team_members', ['name' => 'Tom Brock']);
        $this->assertDatabaseMissing('team_members', ['name' => 'Danielle Rourke']);
        $this->assertSame('Written by the team.', Page::where('slug', 'about-former-board')->value('body'));
    }

    public function test_the_scientific_committee_of_ernc27_names_only_the_board_of_2027_as_board(): void
    {
        $this->seed(ContentSeeder::class);
        $page = Page::where('slug', 'ernc27-call-for-abstracts')->firstOrFail();
        $new = $page->body;
        $this->assertStringContainsString('and Tobias M. Scholz (ERN Board); Nicolas Besombes, Tom Brock, Joanne Donoghue, and Oliver Leis (ERN);', $new);

        $old = str_replace('Amanda C. Cote, Seth E. Jenny, Yaewon Jin, Brian McCauley, and Tobias M. Scholz (ERN Board); Nicolas Besombes, Tom Brock, Joanne Donoghue, and Oliver Leis (ERN);', 'Nicolas Besombes, Tom Brock, Amanda C. Cote, Joanne Donoghue, Seth E. Jenny, Yaewon Jin, Brian McCauley, and Tobias M. Scholz (ERN Board); Oliver Leis (ERN);', $new);
        $this->assertNotSame($new, $old);
        $page->update(['body' => $old]);
        $this->migration()->up();
        $this->assertSame($new, $page->fresh()->body);

        $page->update(['body' => 'Written by the team.']);
        $this->migration()->up();
        $this->assertSame('Written by the team.', $page->fresh()->body);
    }

    public function test_an_empty_database_stays_empty(): void
    {
        $this->migration()->up();

        $this->assertDatabaseCount('team_members', 0);
        $this->assertDatabaseCount('conferences', 0);
    }

    public function test_the_chair_does_not_run_into_the_university(): void
    {
        $this->seed(ContentSeeder::class);
        foreach (['ernc21' => 'Nicolas Besombes', 'ernc22' => 'Brian McCauley', 'ernc24' => 'Cameron Vanloo', 'ernc25' => 'Seth E. Jenny', 'ernc26' => 'Tsubasa Shinohara'] as $slug => $chair) {
            $this->get('/conferences/'.$slug)->assertSee('<strong>'.$chair.'</strong>, ', false);
        }
    }

    public function test_the_concern_page_says_who_sees_a_report(): void
    {
        // 503 while no mailbox is set; the text stands above the form either way.
        $this->get('/report-a-concern')
            ->assertSee('The Ombudsperson shares your report with the ERN executive committee or with authorities only if you agree, or if the law requires it.')
            ->assertDontSee('may be shared with');
    }

    private function assertNewBoard(): void
    {
        $board = TeamMember::where('group', 'board')->orderBy('position')->get();
        $this->assertSame(self::NEW_BOARD, $board->pluck('name')->all());
        $this->assertSame(['Chair', 'Vice Chair', 'Board Member'], $board->pluck('role_title')->unique()->values()->all());
        $this->assertSame([10, 20, 30, 40, 50, 60, 70, 80, 90], $board->pluck('position')->all());
    }

    private function loadOldContent(): void
    {
        $this->seed(ContentSeeder::class);
        TeamMember::where('group', 'board')->delete();
        foreach (self::OLD_BOARD as $at => [$name, $affiliation, $role]) {
            TeamMember::create(['group' => 'board', 'name' => $name, 'affiliation' => $affiliation, 'role_title' => $role, 'position' => ($at + 1) * 10]);
        }
        Page::where('slug', 'about-former-board')->update(['body' => "Usva Friman, Martin Maties, Craig McNulty, Stephanie Orme, Maria Ruotsalainen, Maria Törhönen\n"]);
        foreach ($this->oldSummaries() as $slug => $old) {
            Conference::where('slug', $slug)->firstOrFail()->forceFill($old)->save();
        }
    }

    /** @return array<string, array<string, mixed>> The summaries as they were loaded before R1-89. */
    private function oldSummaries(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/old-summaries.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_02_15_100000_load_the_board_of_2027_and_the_old_summaries.php');
    }
}
