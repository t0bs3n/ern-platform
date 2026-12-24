<?php

namespace Tests\Feature\Database;

use App\Database\Citation;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-06: the kinds "Thesis" and "Working paper": citations, chips and the editor. */
class PublicationTypesTest extends TestCase
{
    use RefreshDatabase;

    private function thesis(array $change = []): Publication
    {
        return Publication::factory()->make($change + [
            'type' => 'thesis', 'authors' => 'Example, A.', 'year' => 2017, 'title' => 'An invented doctoral thesis',
            'venue' => 'Doctoral dissertation, University of Example (example)', 'doi' => null, 'url' => 'https://example.org/theses/six',
        ]);
    }

    private function paper(array $change = []): Publication
    {
        return Publication::factory()->make($change + [
            'type' => 'working_paper', 'authors' => 'Test, C.', 'year' => 2024, 'title' => 'An invented working paper',
            'venue' => 'Example Institute (example)', 'doi' => '10.1234/wp.eight', 'url' => null,
        ]);
    }

    public function test_a_thesis_is_cited_with_its_kind_in_brackets(): void
    {
        $this->assertSame('Example, A. (2017). An invented doctoral thesis [Doctoral dissertation, University of Example (example)]. https://example.org/theses/six', Citation::apa($this->thesis()));
        $this->assertSame('Example, A. (2017). An invented doctoral thesis [Doctoral dissertation, University of Example (example)]. https://doi.org/10.1234/thesis', Citation::apa($this->thesis(['doi' => '10.1234/thesis', 'url' => null])));
        $this->assertSame('Example, A. (2017). Why? [Doctoral dissertation, University of Example (example)].', Citation::apa($this->thesis(['title' => 'Why?', 'url' => null])));
    }

    public function test_a_working_paper_is_cited_with_its_kind_in_brackets(): void
    {
        $this->assertSame('Test, C. (2024). An invented working paper [Working paper]. Example Institute (example). https://doi.org/10.1234/wp.eight', Citation::apa($this->paper()));
        $this->assertSame('Test, C. (2024). An invented working paper [Working paper]. Example Institute (example). https://example.org/wp', Citation::apa($this->paper(['doi' => null, 'url' => 'https://example.org/wp'])));
    }

    public function test_bibtex_of_a_thesis(): void
    {
        $this->assertSame("@phdthesis{example2017,\n  author = {Example, A.},\n  title = {An invented doctoral thesis},\n  school = {University of Example (example)},\n  year = {2017}\n}", Citation::bibtex($this->thesis()));
        $master = Citation::bibtex($this->thesis(['venue' => "Master's thesis, Sample College (example)"]));
        $this->assertStringStartsWith('@mastersthesis{example2017,', $master);
        $this->assertStringContainsString('school = {Sample College (example)}', $master);
        $this->assertStringStartsWith('@mastersthesis{', Citation::bibtex($this->thesis(['venue' => "Bachelor's thesis, Sample College (example)"])));
    }

    public function test_bibtex_of_a_working_paper(): void
    {
        $this->assertSame("@techreport{test2024,\n  author = {Test, C.},\n  title = {An invented working paper},\n  institution = {Example Institute (example)},\n  year = {2024},\n  type = {Working paper},\n  doi = {10.1234/wp.eight}\n}", Citation::bibtex($this->paper()));
    }

    public function test_the_citations_of_the_five_older_kinds_are_unchanged(): void
    {
        $article = Publication::factory()->make(['type' => 'article', 'authors' => 'Ann, A.', 'year' => 2020, 'title' => 'A title', 'venue' => 'Journal X, 1(1)', 'doi' => '10.1/x', 'url' => 'https://example.org/x']);
        $this->assertSame('Ann, A. (2020). A title. Journal X, 1(1). https://doi.org/10.1/x', Citation::apa($article));
        $report = Publication::factory()->make(['type' => 'report', 'authors' => 'Ann, A.', 'year' => 2020, 'title' => 'A title', 'venue' => 'Institute Y, 1', 'doi' => null, 'url' => 'https://example.org/x']);
        $this->assertSame('Ann, A. (2020). A title. Institute Y, 1.', Citation::apa($report));
        $this->assertStringContainsString('institution = {Institute Y, 1}', Citation::bibtex($report));
        $this->assertStringNotContainsString('type = {', Citation::bibtex($report));
    }

    public function test_the_chips_offer_theses_and_put_working_papers_under_reports_and_papers(): void
    {
        $this->assertSame([['thesis'], 'Theses'], PublicationQuery::TYPE_GROUPS['thesis']);
        $this->assertSame([['report', 'proceedings', 'working_paper', 'preprint', 'abstract', 'other'], 'Reports and papers'], PublicationQuery::TYPE_GROUPS['other']);
        Publication::factory()->create(['title' => 'An invented doctoral thesis', 'type' => 'thesis', 'venue' => 'Doctoral dissertation, University of Example (example)']);
        Publication::factory()->create(['title' => 'An invented working paper', 'type' => 'working_paper']);
        Publication::factory()->create(['title' => 'An invented article', 'type' => 'article']);

        $this->get('/database')->assertOk()->assertSee('Theses');
        $this->get('/database?type=thesis')->assertSee('An invented doctoral thesis')->assertDontSee('An invented working paper')->assertDontSee('An invented article');
        $this->get('/database?type=other')->assertSee('An invented working paper')->assertDontSee('An invented doctoral thesis');
    }

    public function test_the_pages_name_the_new_kinds(): void
    {
        $thesis = Publication::factory()->create(['type' => 'thesis', 'authors' => 'Example, A.', 'year' => 2017, 'venue' => 'Doctoral dissertation, University of Example (example)']);

        $this->get('/database/'.$thesis->slug)->assertOk()->assertSee('Thesis · 2017 · Doctoral dissertation, University of Example (example)')
            ->assertSee('Thesis, published');
    }

    public function test_the_editor_offers_the_ten_kinds(): void
    {
        $entry = Publication::factory()->create();
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $html = (string) $this->actingAs($lead)->get('/admin/database/entries/'.$entry->id)->assertOk()->getContent();

        foreach (Publication::TYPES as $key => $label) {
            $this->assertStringContainsString('value="'.$key.'"', $html);
            $this->assertStringContainsString($label, $html);
        }
        $this->assertCount(10, Publication::TYPES);
    }

    /** @param  array<string, mixed>  $change */
    private function work(string $type, array $change = []): Publication
    {
        return Publication::factory()->make($change + ['type' => $type, 'authors' => 'Example, A.', 'year' => 2024, 'title' => 'A title', 'venue' => 'Venue V (example)', 'doi' => '10.1234/x', 'url' => null]);
    }

    public function test_citations_of_the_three_new_kinds_with_and_without_a_venue(): void
    {
        foreach (['preprint' => 'A title [Preprint].', 'abstract' => 'A title [Conference abstract].', 'other' => 'A title.'] as $type => $title) {
            $this->assertSame('Example, A. (2024). '.$title.' Venue V (example). https://doi.org/10.1234/x', Citation::apa($this->work($type)));
            $this->assertSame('Example, A. (2024). '.$title.' https://example.org/x', Citation::apa($this->work($type, ['venue' => '', 'doi' => null, 'url' => 'https://example.org/x'])));
        }
        $this->assertSame("@misc{example2024,\n  author = {Example, A.},\n  title = {A title},\n  howpublished = {Venue V (example)},\n  year = {2024},\n  note = {Preprint},\n  doi = {10.1234/x}\n}", Citation::bibtex($this->work('preprint')));
        $this->assertSame("@inproceedings{example2024,\n  author = {Example, A.},\n  title = {A title},\n  booktitle = {Venue V (example)},\n  year = {2024},\n  note = {Conference abstract},\n  doi = {10.1234/x}\n}", Citation::bibtex($this->work('abstract')));
        $this->assertSame("@misc{example2024,\n  author = {Example, A.},\n  title = {A title},\n  year = {2024},\n  note = {Conference abstract},\n  url = {https://example.org/x}\n}", Citation::bibtex($this->work('abstract', ['venue' => '', 'doi' => null, 'url' => 'https://example.org/x'])));
        $this->assertStringNotContainsString('note', Citation::bibtex($this->work('other')));
    }

    public function test_an_empty_venue_leaves_no_double_point_and_no_empty_field_in_any_kind(): void
    {
        foreach (array_keys(Publication::TYPES) as $type) {
            $this->assertStringNotContainsString('. .', Citation::apa($this->work($type, ['venue' => ''])), $type);
            $this->assertStringNotContainsString('{}', Citation::bibtex($this->work($type, ['venue' => ''])), $type);
        }
        $this->assertSame('Example, A. (2024). Why? https://doi.org/10.1234/x', Citation::apa($this->work('article', ['venue' => '', 'title' => 'Why?'])));
        $this->assertSame('Example, A. (2024). A title [Thesis]. https://doi.org/10.1234/x', Citation::apa($this->work('thesis', ['venue' => ''])));
    }

    public function test_a_thesis_of_an_unknown_degree_is_not_called_a_masters_thesis(): void
    {
        $bibtex = Citation::bibtex($this->work('thesis', ['venue' => 'Thesis, Sample College (example)']));
        $this->assertStringStartsWith('@misc{', $bibtex);
        $this->assertStringContainsString("howpublished = {Thesis, Sample College (example)},\n  year = {2024},\n  note = {Thesis}", $bibtex);
        $this->assertStringStartsWith('@mastersthesis{', Citation::bibtex($this->work('thesis', ['venue' => 'Master’s thesis, Sample College (example)'])));
    }

    public function test_the_pages_leave_out_an_empty_venue(): void
    {
        $entry = Publication::factory()->withoutVenue()->create(['title' => 'An invented work without a venue', 'authors' => 'Example, A.', 'year' => 2024, 'summary' => null]);

        $this->get('/database/'.$entry->slug)->assertOk()->assertSee('Journal article · 2024</p>', false);
        // A filter, not a word: the full-text index of the server does not see rows of an open transaction.
        $this->get('/database?type=article')->assertOk()->assertSee('An invented work without a venue')->assertDontSee(' · </span>', false);
    }
}
