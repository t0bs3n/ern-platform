<?php

namespace Tests\Feature\Database;

use App\Database\SavedSearches;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\SavedSearch;
use App\Models\User;
use App\Search\PublicationQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R6-06: how often a member gets an e-mail about a saved search. Nothing is sent in this task. */
class SavedSearchEmailsTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'UTC'));
        $this->member = User::factory()->create();
    }

    /** A search made directly in the state it has before the member chooses (no e-mail, never looked). */
    private function search(?User $user = null, string $word = 'stress', string $frequency = 'none', ?string $checked = null): SavedSearch
    {
        $user ??= $this->member;
        $params = PublicationQuery::fromArray(['q' => $word])->toParams();
        $id = DB::table('saved_searches')->insertGetId([
            'user_id' => $user->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => $frequency, 'digest_checked_at' => $checked,
            'created_at' => '2027-01-15 08:00:00', 'updated_at' => '2027-01-15 08:00:00',
        ]);

        return SavedSearch::findOrFail($id);
    }

    private function choose(SavedSearch|int $search, mixed $value, ?User $as = null)
    {
        $id = $search instanceof SavedSearch ? $search->id : $search;

        return $this->actingAs($as ?? $this->member)->put('/saved/searches/'.$id.'/emails', ['emails' => $value]);
    }

    private function recordFile(): string
    {
        return config('ern.withdrawal_folder').'/searches-2027-02.txt';
    }

    public function test_the_row_shows_the_select_with_the_stored_choice_and_a_save_button(): void
    {
        $search = $this->search(frequency: 'month', checked: '2027-01-20 00:00:00');

        $html = $this->actingAs($this->member)->get('/saved')->assertOk()
            ->assertSee('id="search-'.$search->id.'"', false)
            ->assertSee('action="'.url('/saved/searches/'.$search->id.'/emails').'"', false)
            ->assertSee('name="_method" value="PUT"', false)
            ->assertSee('<label class="x-vh" for="emails-'.$search->id.'">How often</label>', false)
            ->assertSee('You get an e-mail when new entries match.')
            ->assertSee('data-live-filter-hide', false)
            ->getContent();

        $this->assertMatchesRegularExpression('/<option value="week" >Every week<\/option>\s*<option value="month" selected>Every month<\/option>\s*<option value="none" >No e-mail<\/option>/', $html);
        $this->assertStringNotContainsString('E-mails for new matches come later.', $html);
    }

    public function test_a_row_without_e_mail_says_so(): void
    {
        $this->search();

        $html = $this->actingAs($this->member)->get('/saved')->assertOk()->assertSee('No e-mail for new matches.')->getContent();
        $this->assertStringNotContainsString('You get an e-mail when new entries match.', $html);
        $this->assertMatchesRegularExpression('/<option value="none" selected>No e-mail<\/option>/', $html);
    }

    public function test_each_choice_saves_and_shows_its_message_and_line(): void
    {
        $search = $this->search();
        foreach ([['week', 'Saved: every week.'], ['month', 'Saved: every month.'], ['none', 'Saved: no e-mail.']] as [$value, $message]) {
            $this->choose($search, $value)->assertRedirect(url('/saved').'#emails-'.$search->id)->assertSessionHas('searches_status', $message);
            $this->assertSame($value, $search->fresh()->email_frequency);
        }
        $this->choose($search, 'week');
        $this->actingAs($this->member)->get('/saved')->assertSee('You get an e-mail when new entries match.');
    }

    public function test_switching_on_from_no_email_sets_the_checked_time_to_now(): void
    {
        $search = $this->search();
        $this->assertNull($search->digest_checked_at);

        $this->choose($search, 'week');

        $this->assertSame('2027-02-01 10:00:00', $search->fresh()->digest_checked_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_week_to_month_and_back_keeps_the_checked_time(): void
    {
        $search = $this->search(frequency: 'week', checked: '2027-01-20 06:00:00');

        $this->choose($search, 'month');
        $this->assertSame('month', $search->fresh()->email_frequency);
        $this->assertSame('2027-01-20 06:00:00', $search->fresh()->digest_checked_at->utc()->format('Y-m-d H:i:s'));
        $this->choose($search, 'week');
        $this->assertSame('2027-01-20 06:00:00', $search->fresh()->digest_checked_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_an_empty_checked_time_of_a_row_with_e_mail_on_is_filled_when_the_frequency_changes(): void
    {
        $search = $this->search(frequency: 'week', checked: null);

        $this->choose($search, 'month');

        $this->assertSame('2027-02-01 10:00:00', $search->fresh()->digest_checked_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_no_email_empties_the_checked_time_and_writes_one_record_line(): void
    {
        $search = $this->search(word: 'secret words', frequency: 'month', checked: '2027-01-20 06:00:00');
        $created = CarbonImmutable::parse('2027-01-15 08:00:00', 'UTC')->getTimestamp();

        $this->choose($search, 'none')->assertSessionHas('searches_status', 'Saved: no e-mail.');

        $this->assertNull($search->fresh()->digest_checked_at);
        $now = CarbonImmutable::parse('2027-02-01 10:00:00', 'UTC')->getTimestamp();
        $this->assertSame($now.' search '.$search->id.' '.$created." emails-off\n", file_get_contents($this->recordFile()));
        $this->assertStringNotContainsString('secret', file_get_contents($this->recordFile()));
    }

    public function test_a_second_no_email_writes_no_line_and_switching_on_writes_no_line(): void
    {
        $search = $this->search();

        $this->choose($search, 'none');
        $this->choose($search, 'week');
        $this->choose($search, 'month');
        $this->assertFileDoesNotExist($this->recordFile());

        $this->choose($search, 'none');
        $this->choose($search, 'none');
        $this->assertCount(1, file($this->recordFile()));
    }

    public function test_removing_a_search_with_e_mail_on_writes_one_record_line_and_without_none(): void
    {
        $on = $this->search(word: 'one', frequency: 'week', checked: '2027-01-20 06:00:00');
        $off = $this->search(word: 'two');

        $this->actingAs($this->member)->delete('/saved/searches/'.$off->id)->assertRedirect();
        $this->assertFileDoesNotExist($this->recordFile());

        $this->actingAs($this->member)->delete('/saved/searches/'.$on->id)
            ->assertRedirect(url('/saved').'#searches')->assertSessionHas('searches_status', 'Search removed from your library.');

        $this->assertNull(SavedSearch::find($on->id));
        $created = CarbonImmutable::parse('2027-01-15 08:00:00', 'UTC')->getTimestamp();
        $this->assertSame(CarbonImmutable::now('UTC')->getTimestamp().' search '.$on->id.' '.$created." emails-off\n", file_get_contents($this->recordFile()));
        $this->assertStringNotContainsString('one', file_get_contents($this->recordFile()));
    }

    public function test_a_failing_record_write_still_saves(): void
    {
        // A file where the folder should be: nothing can be written.
        $folder = config('ern.withdrawal_folder');
        File::deleteDirectory($folder);
        file_put_contents($folder, 'in the way');
        Log::spy();
        $search = $this->search(frequency: 'week', checked: '2027-01-20 06:00:00');

        $this->choose($search, 'none')->assertSessionHas('searches_status', 'Saved: no e-mail.');

        $this->assertSame('none', $search->fresh()->email_frequency);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m, $c) => $m === 'A stopped saved-search e-mail could not be recorded.' && array_keys($c) === ['error']);
        @unlink($folder);
    }

    public function test_a_value_other_than_the_three_is_refused_with_a_message_under_the_field(): void
    {
        $search = $this->search(frequency: 'week', checked: '2027-01-20 06:00:00');

        foreach (['daily', 'WEEK', '', 'weekly', ['week']] as $value) {
            $this->choose($search, $value)
                ->assertRedirect(url('/saved').'#emails-'.$search->id)
                ->assertSessionHasErrors(['emails' => 'Choose "Every week", "Every month" or "No e-mail".'], null, 'emails-'.$search->id)
                ->assertSessionMissing('_old_input')->assertSessionMissing('searches_status');
        }
        $this->assertSame('week', $search->fresh()->email_frequency);

        $this->choose($search, 'daily');
        $html = $this->actingAs($this->member)->get('/saved')->assertOk()
            ->assertSee('<span class="x-err" id="emails-'.$search->id.'-err">Choose &quot;Every week&quot;', false)
            ->assertSee('aria-describedby="emails-'.$search->id.'-err"', false)
            ->assertSee('Not saved.')
            ->assertSee('href="#emails-'.$search->id.'"', false)
            ->getContent();
        $this->assertStringNotContainsString('daily', $html);
    }

    public function test_a_missing_value_is_refused(): void
    {
        $search = $this->search();

        $this->actingAs($this->member)->put('/saved/searches/'.$search->id.'/emails')
            ->assertSessionHasErrors('emails', null, 'emails-'.$search->id);
        $this->assertSame('none', $search->fresh()->email_frequency);
    }

    public function test_the_form_works_without_scripts(): void
    {
        $search = $this->search();

        // What a browser without scripts sends: a plain POST with the method field.
        $this->actingAs($this->member)->post('/saved/searches/'.$search->id.'/emails', ['_method' => 'PUT', 'emails' => 'month'])
            ->assertRedirect(url('/saved').'#emails-'.$search->id);

        $this->assertSame('month', $search->fresh()->email_frequency);
        $html = $this->actingAs($this->member)->get('/saved')->getContent();
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-outline x-btn-sm" data-live-filter-hide>Save<\/button>/', $html);
    }

    public function test_the_script_submits_the_form_on_change_and_refocuses_the_field(): void
    {
        $js = file_get_contents(public_path('js/ern.js'));

        $this->assertStringContainsString('form[data-live-filter]', $js);
        $this->assertStringContainsString('/^#emails-\\d+$/.test(location.hash)', $js);
    }

    public function test_a_new_save_starts_at_every_week_with_the_mockup_message(): void
    {
        $this->actingAs($this->member)->post('/saved/searches', ['q' => 'stress'])
            ->assertSessionHas('status', 'Search saved in your library. You get an e-mail when new entries match.');

        $row = SavedSearch::firstOrFail();
        $this->assertSame('week', $row->email_frequency);
        $this->assertSame('2027-02-01 10:00:00', $row->digest_checked_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_saving_the_same_search_again_keeps_its_choice(): void
    {
        $this->actingAs($this->member)->post('/saved/searches', ['q' => 'stress']);
        $row = SavedSearch::firstOrFail();
        $this->choose($row, 'none');

        $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00:00', 'UTC'));
        $this->actingAs($this->member)->post('/saved/searches', ['q' => 'stress'])
            ->assertSessionHas('status', 'This search is already in your library.');

        $this->assertSame('none', $row->fresh()->email_frequency);
        $this->assertNull($row->fresh()->digest_checked_at);
    }

    public function test_a_search_moved_from_the_browser_starts_at_no_email(): void
    {
        app(SavedSearches::class)->addMany($this->member, ['k' => PublicationQuery::fromArray(['q' => 'moved'])]);

        $row = SavedSearch::firstOrFail();
        $this->assertSame('none', $row->email_frequency);
        $this->assertNull($row->digest_checked_at);
    }

    public function test_the_guest_browser_list_says_sign_in_to_get_an_e_mail(): void
    {
        $this->get('/saved')->assertOk()->assertSee('Sign in to get an e-mail when new entries match.')
            ->assertDontSee('E-mails for new matches come later.');
    }

    public function test_the_download_holds_emails_and_emails_checked_at(): void
    {
        $this->search(word: 'one', frequency: 'month', checked: '2027-01-20 06:00:00');
        $this->search(word: 'two');

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json('saved_searches');

        $this->assertCount(2, $data);
        $this->assertSame('Every month', $data[0]['emails']);
        $this->assertSame('2027-01-20T06:00:00+00:00', $data[0]['emails_checked_at']);
        $this->assertSame('No e-mail', $data[1]['emails']);
        $this->assertNull($data[1]['emails_checked_at']);
    }

    public function test_the_label_is_escaped_in_the_row_and_in_aria(): void
    {
        $this->search(word: '"><script>alert(1)</script>');

        $html = $this->actingAs($this->member)->get('/saved')->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)', $html);
    }

    public function test_nothing_is_logged(): void
    {
        Log::spy();
        $counts = fn () => [DatabaseLog::count(), MemberAdminLog::count(), ContentLog::count()];
        $before = $counts();
        $search = $this->search(word: 'secret words');

        $this->choose($search, 'week');
        $this->choose($search, 'daily');
        $this->choose($search, 'none');
        $this->actingAs($this->member)->get('/saved');

        foreach (['info', 'debug', 'notice', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        $this->assertSame($before, $counts());
    }

    public function test_no_e_mail_is_sent(): void
    {
        Mail::fake();
        $this->choose($this->search(), 'week');
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_scope_and_the_labels(): void
    {
        $this->search(word: 'a', frequency: 'week', checked: '2027-01-01 00:00:00');
        $this->search(word: 'b', frequency: 'month', checked: '2027-01-01 00:00:00');
        $this->search(word: 'c');

        $this->assertSame(2, SavedSearch::query()->emailsOn()->count());
        $this->assertSame(['Every week', 'Every month', 'No e-mail'], SavedSearch::orderBy('id')->get()->map->frequencyLabel()->all());
        $this->assertSame([true, true, false], SavedSearch::orderBy('id')->get()->map->emailsOn()->all());
        $this->assertSame(['params', 'params_hash'], (new SavedSearch)->getFillable());
    }

    public function test_the_session_ends_cleanly_with_a_database_session_and_a_control_row(): void
    {
        // The stored session must carry the message, not the typed value: read it back from the sessions table.
        config(['session.driver' => 'database', 'session.encrypt' => false]);
        DB::table('sessions')->insert(['id' => 'control', 'payload' => base64_encode('control'), 'last_activity' => now()->getTimestamp()]);
        $search = $this->search();

        $this->choose($search, 'daily-secret');

        $rows = DB::table('sessions')->where('id', '!=', 'control')->get();
        $this->assertNotEmpty($rows, 'the database session driver was not in use');
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('daily-secret', (string) base64_decode((string) $row->payload));
        }
        $this->assertSame(1, DB::table('sessions')->where('id', 'control')->count());
    }

    // Access

    public function test_a_guest_is_sent_to_sign_in_and_nothing_changes(): void
    {
        $search = $this->search();

        $this->put('/saved/searches/'.$search->id.'/emails', ['emails' => 'week'])->assertRedirect('/members/sign-in');
        $this->assertSame('none', $search->fresh()->email_frequency);
    }

    public function test_a_user_without_the_member_role_gets_403(): void
    {
        $search = $this->search();

        $this->choose($search, 'week', User::factory()->unapproved()->create())->assertForbidden();
        $this->assertSame('none', $search->fresh()->email_frequency);
    }

    public function test_an_ended_account_is_refused(): void
    {
        $ended = User::factory()->create(['membership_ended_at' => now()]);
        $mine = $this->search($ended, 'mine');

        $this->choose($mine, 'week', $ended)->assertForbidden();

        $this->assertSame('none', $mine->fresh()->email_frequency);
    }

    public function test_another_members_search_answers_404_and_stays(): void
    {
        $other = User::factory()->create();
        $theirs = $this->search($other, 'theirs', 'week', '2027-01-20 06:00:00');

        $this->choose($theirs, 'none')->assertNotFound();
        $this->choose($theirs, 'bad value')->assertNotFound();
        $this->assertSame('week', $theirs->fresh()->email_frequency);
        $this->assertNotNull($theirs->fresh()->digest_checked_at);
        $this->actingAs($this->member)->delete('/saved/searches/'.$theirs->id)->assertNotFound();
        $this->assertNotNull(SavedSearch::find($theirs->id));
        $this->assertSame('week', $theirs->fresh()->email_frequency);
        $this->assertFileDoesNotExist($this->recordFile());
    }

    public function test_an_unknown_and_a_removed_id_answer_404(): void
    {
        $search = $this->search();
        $this->choose(999999, 'week')->assertNotFound();

        $search->delete();
        $this->choose($search, 'week')->assertNotFound();
    }

    public function test_a_non_numeric_id_answers_404(): void
    {
        $this->actingAs($this->member)->put('/saved/searches/abc/emails', ['emails' => 'week'])->assertNotFound();
        $this->actingAs($this->member)->put('/saved/searches/1.5/emails', ['emails' => 'week'])->assertNotFound();
    }

    public function test_the_change_needs_the_csrf_token(): void
    {
        $search = $this->search();
        $this->app->instance('env', 'staging');

        $this->choose($search, 'week')->assertStatus(419);
        $this->assertSame('none', $search->fresh()->email_frequency);
    }

    public function test_the_change_is_throttled_with_the_library_limit(): void
    {
        $search = $this->search();
        for ($i = 0; $i < 60; $i++) {
            $this->choose($search, 'week')->assertRedirect();
        }

        $this->choose($search, 'week')->assertStatus(429);
    }

    public function test_get_on_the_address_answers_405(): void
    {
        $search = $this->search();

        $this->actingAs($this->member)->get('/saved/searches/'.$search->id.'/emails')->assertStatus(405);
        $this->actingAs($this->member)->post('/saved/searches/'.$search->id.'/emails', ['emails' => 'week'])->assertStatus(405);
        $this->assertSame('none', $search->fresh()->email_frequency);
    }
}
