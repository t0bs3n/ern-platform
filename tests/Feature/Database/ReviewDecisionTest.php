<?php

namespace Tests\Feature\Database;

use App\Admin\LogLines;
use App\Database\PublicationMerger;
use App\Database\ReviewList;
use App\Enums\Role;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use App\Support\SeenStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-12: deciding, the second person, and the undo. Invented works only. */
class ReviewDecisionTest extends TestCase
{
    use RefreshDatabase;

    private const SOMEBODY_ELSE = 'Nothing changed: somebody else decided this work.';

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->actingAs($this->lead);
    }

    private function work(string $state = 'unclear', array $topics = ['mental-health']): Publication
    {
        $work = Publication::factory()->literature()->{$state}()->create(['title' => 'Review test work (example)', 'checked_at' => null]);
        $work->setTopics($topics);

        return $work->refresh();
    }

    /** What the page sends for the work as it is now. */
    private function form(Publication $work, string $decision, ?array $topics = null): array
    {
        return ['decision' => $decision, 'topics' => $topics ?? $work->topicKeys(), 'seen' => ReviewList::stamp($work), 'seen_topics' => ReviewList::topicsStamp($work)];
    }

    private function decide(Publication $work, string $decision, ?array $topics = null): TestResponse
    {
        return $this->send($work, $this->form($work->fresh(), $decision, $topics));
    }

    private function send(Publication $work, array $form, string $query = ''): TestResponse
    {
        return $this->post('/admin/database/review/'.$work->id.$query, $form)->assertRedirect();
    }

    private function undo(Publication $work): TestResponse
    {
        return $this->post('/admin/database/review/'.$work->id.'/undo', ['seen' => ReviewList::stamp($work->fresh())])->assertRedirect();
    }

    private function assertState(string $review, string $status, Publication $work): void
    {
        $this->assertSame([$review, $status], [$work->fresh()->review, $work->fresh()->status]);
    }

    private function publicStatus(Publication $work): int
    {
        auth()->logout();
        $status = $this->get('/database/'.$work->slug)->getStatusCode();
        $this->actingAs(User::factory()->create());
        $this->assertSame($status, $this->get('/database/'.$work->slug)->getStatusCode());
        $this->actingAs($this->lead);

        return $status;
    }

    public function test_belongs_publishes_an_unclear_work_with_its_address_and_topics(): void
    {
        $work = $this->work();
        $this->assertSame(404, $this->publicStatus($work));
        $this->decide($work, 'belongs', ['', 'mental-health', 'gender-and-inclusion'])->assertSessionHas('status', 'Belongs. The work is public and counts as reviewed.');

        $this->assertState('reviewed', 'published', $work);
        $fresh = $work->fresh();
        $this->assertSame([$this->lead->id, $work->slug, null], [$fresh->reviewed_by, $fresh->slug, $fresh->added_at]);
        $this->assertNotNull($fresh->reviewed_at);
        $this->assertNotNull($fresh->checked_at);
        $this->assertEqualsCanonicalizing(['mental-health', 'gender-and-inclusion'], $fresh->topicKeys());
        $this->assertSame(200, $this->publicStatus($work));
    }

    public function test_belongs_on_a_public_work_removes_the_mark(): void
    {
        $work = $this->work('open');
        $this->get('/database/'.$work->slug)->assertSee('Not reviewed yet');
        $this->decide($work, 'belongs');
        $this->get('/database/'.$work->slug)->assertOk()->assertDontSee('Not reviewed yet');
    }

    public function test_does_not_belong_and_unclear_hide_a_public_work(): void
    {
        foreach (['out' => 'Does not belong. The work is hidden.', 'unclear' => 'Unclear. The work is hidden and stays in the review list.'] as $decision => $message) {
            $work = $this->work('open');
            $this->decide($work, $decision)->assertSessionHas('status', $message);
            $this->assertState($decision, 'hidden', $work);
            $this->assertSame(404, $this->publicStatus($work));
        }
    }

    public function test_unclear_again_moves_the_work_to_the_end(): void
    {
        $first = $this->work();
        $second = $this->work();
        $this->decide($first, 'unclear');
        $this->assertState('unclear', 'hidden', $first);
        $this->assertSame([$second->id, $first->id], $this->get('/admin/database/review')->viewData('works')->pluck('id')->all());
    }

    public function test_an_unknown_decision_changes_nothing(): void
    {
        $work = $this->work();
        foreach (['x', '', ['belongs'], null] as $decision) {
            $this->send($work, ['decision' => $decision] + $this->form($work, 'out'))->assertSessionHas('status', 'Nothing changed: this decision does not exist.');
        }
        $this->assertState('unclear', 'hidden', $work);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_more_than_three_or_unknown_topics_are_refused_at_the_work(): void
    {
        $work = $this->work();
        $other = $this->work();
        $four = ['mental-health', 'gender-and-inclusion', 'education', 'integrity'];
        // Read from the page: looking into the session first would use the message up.
        $this->decide($work, 'belongs', $four);
        $page = $this->get('/admin/database/review')->assertSee('Choose at most three topics.')->getContent();
        // The ticks stay at this work only.
        $this->assertSame(1, substr_count($page, 'Choose at most three topics.'));
        $this->assertMatchesRegularExpression('/id="r'.$work->id.'-gender-and-inclusion"[^>]*checked/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="r'.$other->id.'-gender-and-inclusion"[^>]*checked/', $page);

        $this->decide($work, 'belongs', ['invented'])->assertSessionHasErrors(['topics' => 'Please choose from the list.'], null, 'work'.$work->id);
        $this->decide($work, 'belongs', [['nested']])->assertSessionHasErrors('topics', null, 'work'.$work->id);
        $this->send($work, ['topics' => 'text'] + $this->form($work, 'belongs'))->assertSessionHasErrors('topics', null, 'work'.$work->id);
        $this->get('/admin/database/review')->assertOk();
        $this->assertState('unclear', 'hidden', $work);
        $this->assertSame(['mental-health'], $work->fresh()->topicKeys());
    }

    public function test_belongs_without_a_topic_is_allowed_and_only_belongs_saves_topics(): void
    {
        $work = $this->work();
        $form = $this->form($work, 'belongs');
        unset($form['topics']);
        $this->send($work, $form);
        $this->assertState('reviewed', 'published', $work);
        $this->assertSame([], $work->fresh()->topicKeys());

        foreach (['out', 'unclear'] as $decision) {
            $work = $this->work();
            $this->decide($work, $decision, ['gender-and-inclusion']);
            $this->assertSame(['mental-health'], $work->fresh()->topicKeys());
        }
    }

    public function test_the_second_person_is_refused_and_changes_nothing(): void
    {
        foreach (['out', 'unclear', 'belongs'] as $first) {
            $work = $this->work();
            $old = $this->form($work, 'belongs', ['gender-and-inclusion']);
            $this->decide($work, $first);
            $state = $work->fresh()->getAttributes();
            $this->actingAs(User::factory()->withRoles(Role::Admin)->create());
            $this->send($work, $old)->assertSessionHas('status', self::SOMEBODY_ELSE);
            $this->assertSame($state, $work->fresh()->getAttributes());
            $this->assertSame(['mental-health'], $work->fresh()->topicKeys());
            $this->actingAs($this->lead);
        }
        $this->assertDatabaseCount('database_log', 3);
    }

    public function test_a_missing_or_wrong_mark_is_refused(): void
    {
        $work = $this->work();
        foreach ([null, 'x', ['x']] as $seen) {
            $this->send($work, ['seen' => $seen] + $this->form($work, 'out'))->assertSessionHas('status', self::SOMEBODY_ELSE);
        }
        $this->assertState('unclear', 'hidden', $work);
    }

    public function test_changed_topics_refuse_belongs_but_not_the_other_two(): void
    {
        $work = $this->work();
        $old = $this->form($work, 'belongs');
        $work->setTopics(['gender-and-inclusion']);
        $this->send($work, $old)->assertSessionHasErrors(['topics' => SeenStamp::STALE], null, 'work'.$work->id);
        $this->assertState('unclear', 'hidden', $work);
        $this->assertSame(['gender-and-inclusion'], $work->fresh()->topicKeys());
        $this->send($work, ['decision' => 'out'] + $old)->assertSessionHas('status', 'Does not belong. The work is hidden.');
    }

    public function test_reviewed_merged_and_hidden_open_works_cannot_be_decided(): void
    {
        $merged = $this->work('open');
        $merged->forceFill(['status' => Publication::MERGED])->save();
        $hidden = $this->work('open');
        $hidden->forceFill(['status' => Publication::HIDDEN])->save();
        foreach ([$merged, $hidden, $this->work('out'), Publication::factory()->create()] as $work) {
            $before = $work->fresh()->getAttributes();
            $this->decide($work, 'belongs')->assertSessionHas('status', self::SOMEBODY_ELSE);
            $this->assertSame($before, $work->fresh()->getAttributes());
        }
        $this->assertDatabaseCount('database_log', 0);
    }

    /** @return array<string, array{string, string}> */
    public static function decisions(): array
    {
        return ['belongs, unclear' => ['belongs', 'unclear'], 'out, unclear' => ['out', 'unclear'], 'unclear, unclear' => ['unclear', 'unclear'],
            'belongs, open' => ['belongs', 'open'], 'out, open' => ['out', 'open'], 'unclear, open' => ['unclear', 'open']];
    }

    #[DataProvider('decisions')]
    public function test_undo_restores_review_status_and_topics(string $decision, string $state): void
    {
        $work = $this->work($state);
        $this->decide($work, $decision, ['gender-and-inclusion']);
        $this->get('/admin/database/review')->assertSee('Decided in the last 7 days');
        $this->undo($work)->assertSessionHas('status', 'Undone. The work is as it was before.');

        $fresh = $work->fresh();
        $this->assertState($work->review, $work->status, $work);
        $this->assertSame([null, null, null, ['mental-health']], [$fresh->reviewed_at, $fresh->reviewed_by, $fresh->review_before, $fresh->topicKeys()]);
        $this->get('/admin/database/review')->assertDontSee('Decided in the last 7 days');
        $this->undo($work)->assertSessionHas('status', 'Not undone: the entry was changed since. Open it under Entries.');
        $this->assertSame(2, DatabaseLog::count());
    }

    public function test_undo_of_the_second_look_brings_back_the_day_of_the_first(): void
    {
        $work = $this->work();
        $work->forceFill(['reviewed_at' => '2026-12-01 10:00:00', 'reviewed_by' => $this->lead->id])->save();
        $this->decide($work, 'out');
        $this->undo($work);
        $this->assertSame('2026-12-01 10:00:00', $work->fresh()->reviewed_at->toDateTimeString());
    }

    /** An old page must not undo the later decision of a colleague. */
    public function test_an_old_undo_is_refused(): void
    {
        $work = $this->work('open');
        $this->decide($work, 'unclear');
        $old = ReviewList::stamp($work->fresh());
        $this->travel(1)->minutes();
        $this->undo($work);
        $this->decide($work, 'out');
        foreach ([$old, null, ['x']] as $seen) {
            $this->post('/admin/database/review/'.$work->id.'/undo', ['seen' => $seen])->assertSessionHas('status', 'Not undone: the entry was changed since. Open it under Entries.');
        }
        $this->assertState('out', 'hidden', $work);
        $this->get('/admin/database/review')->assertSee('name="seen" value="'.ReviewList::stamp($work->fresh()).'"', false);
    }

    /** Unclear and out are both hidden: "Show again" on an old page must not publish what a colleague took out. */
    public function test_an_old_show_again_publishes_nothing(): void
    {
        $work = $this->work();
        $old = ReviewList::stamp($work);
        $this->get('/admin/database/entries/'.$work->id)->assertSee('name="seen_review" value="'.$old.'"', false);
        $this->decide($work, 'out');
        foreach ([$old, null] as $seen) {
            $this->post('/admin/database/entries/'.$work->id.'/show', ['seen_review' => $seen])
                ->assertSessionHas('status', 'Nothing changed: somebody else decided this work since you opened the page. Look at its review below, then press again.');
        }
        $this->assertState('out', 'hidden', $work);
        $this->assertNotNull($work->fresh()->review_before);
        $this->post('/admin/database/entries/'.$work->id.'/show', ['seen_review' => ReviewList::stamp($work->fresh())])->assertSessionHas('status', 'Shown in the database again.');
        $this->assertState('reviewed', 'published', $work);
    }

    public function test_undo_keeps_topics_changed_since(): void
    {
        $work = $this->work();
        $this->decide($work, 'belongs');
        $work->fresh()->setTopics(['gender-and-inclusion']);
        $this->undo($work)->assertSessionHas('status', 'Undone. The topics stay, because somebody changed them since.');
        $this->assertState('unclear', 'hidden', $work);
        $this->assertSame(['gender-and-inclusion'], $work->fresh()->topicKeys());
    }

    public function test_undo_after_7_days_after_hide_show_and_merge_is_refused(): void
    {
        $changed = 'Not undone: the entry was changed since. Open it under Entries.';
        $old = $this->work();
        $this->decide($old, 'belongs');
        $this->travel(8)->days();
        $this->undo($old)->assertSessionHas('status', 'Not undone: a decision can be undone for 7 days. Use Entries to hide or show the entry.');
        $this->assertState('reviewed', 'published', $old);

        $hidden = $this->work();
        $this->decide($hidden, 'belongs');
        $this->post('/admin/database/entries/'.$hidden->id.'/hide');
        $this->post('/admin/database/entries/'.$hidden->id.'/show', ['seen_review' => ReviewList::stamp($hidden->fresh())]);
        $this->undo($hidden)->assertSessionHas('status', $changed);
        $this->assertState('reviewed', 'published', $hidden);

        $shown = $this->work();
        $this->decide($shown, 'out');
        $this->post('/admin/database/entries/'.$shown->id.'/show', ['seen_review' => ReviewList::stamp($shown->fresh())]);
        $this->undo($shown)->assertSessionHas('status', $changed);
        $this->assertState('reviewed', 'published', $shown);

        // The kept entry has taken over saves and lists: it stays public.
        [$kept, $duplicate] = [$this->work(), $this->work()];
        $this->decide($kept, 'belongs');
        $this->decide($duplicate, 'belongs');
        $this->assertNull(app(PublicationMerger::class)->merge($duplicate->id, $kept->id, $this->lead));
        $this->undo($kept)->assertSessionHas('status', $changed);
        $this->undo($duplicate)->assertSessionHas('status', $changed);
        $this->assertState('reviewed', 'published', $kept);
        $this->assertSame(Publication::MERGED, $duplicate->fresh()->status);
    }

    public function test_an_accepted_work_is_in_no_feed_no_mail_and_not_new(): void
    {
        $work = $this->work();
        $this->decide($work, 'belongs');
        $this->assertNull($work->fresh()->added_at);
        $this->get('/feed/database.xml')->assertOk()->assertDontSee('Review test work (example)');
        $this->get('/database?reviewed=1')->assertOk()->assertSee('Review test work (example)');

        // The e-mails about saved searches ask this.
        $search = app(PublicationSearch::class);
        $this->assertCount(0, $search->addedBetween(PublicationQuery::fromArray([]), now()->subYear(), now()->addDay(), 50));
        $this->assertSame(0, $search->count(PublicationQuery::fromArray(['new' => '1'], member: true)));
    }

    public function test_filters_and_page_stay_after_a_decision(): void
    {
        $work = $this->work();
        $this->send($work, $this->form($work, 'out'), '?list=unclear&q=test&topic=mental-health&year=2020&page=3&decided=2&next=https://example.org')
            ->assertRedirect(route('admin.database.review', ['list' => 'unclear', 'q' => 'test', 'topic' => 'mental-health', 'year' => 2020, 'page' => 3, 'decided' => 2]));
        // The last page is gone by then: the message comes along to the page before it.
        $this->followingRedirects()->get('/admin/database/review?page=3')->assertOk()->assertSee('Does not belong. The work is hidden.');
    }

    private function entry(Publication $work, array $more = []): array
    {
        return $more + ['do' => 'belongs', 'seen_review' => ReviewList::stamp($work), 'type' => 'article', 'title' => 'Corrected title (example)', 'authors' => $work->authors,
            'year' => $work->year, 'venue' => $work->venue, 'doi' => $work->doi, 'language' => 'en', 'topics' => ['gender-and-inclusion']];
    }

    public function test_save_and_belongs_in_the_editor_is_one_step(): void
    {
        $work = $this->work();
        $this->get('/admin/database/entries/'.$work->id)->assertSee('Save, this work belongs')->assertSee('Review: Unclear.');
        $this->put('/admin/database/entries/'.$work->id, $this->entry($work))->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved. The work is public and counts as reviewed.');
        $this->assertState('reviewed', 'published', $work);
        $this->assertSame('Corrected title (example)', $work->fresh()->title);
        $this->get('/admin/database/entries/'.$work->id)->assertDontSee('Save, this work belongs')->assertSee('Review: Reviewed.');

        // The undo brings back the topics too; the corrected title stays.
        $this->undo($work)->assertSessionHas('status', 'Undone. The work is as it was before.');
        $this->assertSame([['mental-health'], 'Corrected title (example)'], [$work->fresh()->topicKeys(), $work->fresh()->title]);
    }

    public function test_an_old_editor_page_saves_and_decides_nothing(): void
    {
        $work = $this->work();
        $form = $this->entry($work);
        $this->decide($work, 'out');
        $this->put('/admin/database/entries/'.$work->id, $form)->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        $this->assertState('out', 'hidden', $work);
        $this->assertSame('Review test work (example)', $work->fresh()->title);

        // A plain save decides nothing.
        $plain = $this->work();
        $this->put('/admin/database/entries/'.$plain->id, $this->entry($plain, ['do' => '']))->assertSessionHasNoErrors();
        $this->assertState('unclear', 'hidden', $plain);
    }

    public function test_the_log_line_holds_ids_only_and_reads_in_plain_words(): void
    {
        $words = ['belongs' => 'Decided that {entry} belongs', 'out' => 'Decided that {entry} does not belong', 'unclear' => 'Marked {entry} as unclear'];
        foreach ($words as $decision => $text) {
            $work = $this->work();
            $this->decide($work, $decision);
            $row = DatabaseLog::latest('id')->first();
            $this->assertSame([$this->lead->id, $work->id, null], [$row->actor_id, $row->publication_id, $row->detail]);
            $this->assertSame($text, LogLines::describe('database', $row));
            $this->undo($work);
        }
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system/logs/database')->assertOk()
            ->assertSee('Undid the decision on')->assertDontSee('review_out');
    }

    public function test_review_before_never_leaves_through_json(): void
    {
        $work = $this->work();
        $this->decide($work, 'out');
        $this->assertNotNull($work->fresh()->review_before);
        $this->assertArrayNotHasKey('review_before', $work->fresh()->toArray());
    }
}
