<?php

namespace Tests\Feature;

use App\Database\DigestStopLink;
use App\Database\SavedSearches;
use App\Enums\Role;
use App\Mail\SavedSearchDigest;
use App\Models\ContentLog;
use App\Models\PressItem;
use App\Models\Publication;
use App\Models\SystemValue;
use App\Models\User;
use App\Search\PublicationQuery;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/**
 * R6-10: a restore switches saved-search e-mails off again that a member stopped after the backup, takes press headlines down again
 * that an editor took down after it, and lets no e-mail go out on the markers of the backup. The clock is pinned to 1 December 2028,
 * 12:00 UTC (the backup is made at that time). Invented members, searches and headlines only. The restore runs the real commands.
 */
class RestoreDigestsAndPressTest extends TestCase
{
    use DatabaseMigrations;
    use MakesPressItems;

    private const COUNTS_LINE = 'Saved-search e-mails stopped again: %d searches, %d members. Press headlines taken down again: %d.';

    private const FIXED_WARNING = 'Press and saved searches: changes made after the backup date are lost. Headlines shown, left out or collected after it, and press sources added, changed or removed after it, are back as they were: the editors check "Press headlines" and "Press sources" before the next collection at 05:30 UTC. Saved searches made or switched on after it are gone or off again. Links in saved-search e-mails sent after it no longer work. See docs/DEPLOY.md.';

    private const OLD_SENTENCE = 'The backup is older than the record of stopped saved-search e-mails and taken-down press headlines. Ask the editors which headlines they took down and take them down again. A member who gets an unwanted saved-search e-mail can stop it with the link in that e-mail.';

    private User $member;

    private User $other;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->travelTo(CarbonImmutable::parse('2028-12-01 12:00:00', 'UTC'));
        $this->member = User::factory()->create(['first_name' => 'Quillon', 'last_name' => 'Brambleford', 'email' => 'quillon.brambleford@example.test', 'created_at' => '2028-06-01 08:00:00']);
        $this->other = User::factory()->create(['email' => 'other.person@example.test', 'created_at' => '2028-06-02 08:00:00']);
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
    }

    // Helpers

    private function search(User $user, string $word, string $frequency = 'week', ?string $checked = '2028-11-20 00:00:00', string $created = '2028-11-15 08:00:00'): int
    {
        $params = PublicationQuery::fromArray(['q' => $word])->toParams();

        return DB::table('saved_searches')->insertGetId([
            'user_id' => $user->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => $frequency, 'digest_checked_at' => $frequency === 'none' ? null : $checked,
            'created_at' => $created, 'updated_at' => '2028-11-15 09:00:00',
        ]);
    }

    /** @return array{string, ?string} */
    private function state(int $id): array
    {
        $row = DB::table('saved_searches')->where('id', $id)->first();

        return [$row->email_frequency, $row->digest_checked_at];
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        return collect(Storage::disk('backups')->files())->sort()->last();
    }

    private function restore(string $file): string
    {
        $this->travel(1)->minutes();
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        return $buffer->fetch();
    }

    private function backupTime(string $file): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
    }

    private function searchRecord(): string
    {
        return config('ern.withdrawal_folder').'/searches-2028-12.txt';
    }

    private function pressRecord(): string
    {
        return config('ern.withdrawal_folder').'/press-2028-12.txt';
    }

    private function readRecord(string $path): string
    {
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @param list<string> $lines */
    private function writeFile(string $path, array $lines): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode("\n", $lines)."\n");
    }

    private function member_switches(int $id, string $value, ?User $as = null): void
    {
        $this->actingAs($as ?? $this->member)->put('/saved/searches/'.$id.'/emails', ['emails' => $value])->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    private function press(string $name, PressItem $item): void
    {
        $this->actingAs($this->editor)->post(route($name, $item->id))->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    private function shown(array $more = []): PressItem
    {
        return $this->makeItem($this->makeSource(), $more + ['status' => PressItem::SHOWN, 'found_at' => '2028-11-30 07:00:00', 'published_at' => '2028-11-30 06:00:00', 'decided_by' => $this->editor->id, 'decided_at' => '2028-11-30 09:00:00']);
    }

    // The three lines of the record, through the real routes

    public function test_a_search_switched_off_after_the_backup_is_off_again(): void
    {
        $off = $this->search($this->member, 'burnout');
        $stays = $this->search($this->member, 'stress');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($off, 'none');
        $this->assertSame(['none', null], $this->state($off));

        $output = $this->restore($file);

        $this->assertSame('none', $this->state($off)[0]);
        $this->assertNull($this->state($off)[1]);
        $this->assertSame('week', $this->state($stays)[0]);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 1, 0, 0), $output);
    }

    public function test_a_search_removed_after_the_backup_comes_back_without_emails(): void
    {
        $removed = $this->search($this->member, 'burnout', 'month');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->actingAs($this->member)->delete('/saved/searches/'.$removed)->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->assertFalse(DB::table('saved_searches')->where('id', $removed)->exists());

        $this->restore($file);

        $this->assertSame('none', $this->state($removed)[0]);
        $this->assertNull($this->state($removed)[1]);
    }

    public function test_the_stop_link_used_after_the_backup_stops_all_searches_of_that_member_and_none_of_another(): void
    {
        $token = DigestStopLink::issue($this->member);
        $a = $this->search($this->member, 'burnout');
        $b = $this->search($this->member, 'stress', 'month');
        $theirs = $this->search($this->other, 'burnout');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->post('/saved/stop-emails/'.$token)->assertOk();
        $this->assertSame('none', $this->state($a)[0]);

        $output = $this->restore($file);

        $this->assertSame('none', $this->state($a)[0]);
        $this->assertSame('none', $this->state($b)[0]);
        $this->assertSame('week', $this->state($theirs)[0]);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 1, 0), $output);
    }

    public function test_a_take_down_after_the_backup_is_applied_again(): void
    {
        $item = $this->shown();
        $untouched = $this->shown();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->press('admin.content.press.take-down', $item);

        $output = $this->restore($file);

        $row = $item->fresh();
        $this->assertSame(PressItem::LEFT_OUT, $row->status);
        $this->assertNull($row->decided_by);
        $this->assertSame('2028-12-01 12:10:00', $row->decided_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(PressItem::SHOWN, $untouched->fresh()->status);
        $this->assertSame(1, ContentLog::query()->where('kind', ContentLog::KIND_PRESS)->where('action', ContentLog::HIDDEN)->whereNull('actor_id')->where('item_id', $item->id)->count());
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 1), $output);
    }

    // What is applied, and what is not

    public function test_a_switch_off_before_the_backup_changes_nothing(): void
    {
        $id = $this->search($this->member, 'burnout');
        $item = $this->shown();
        $this->travelTo(CarbonImmutable::parse('2028-12-01 11:00:00', 'UTC'));
        $this->member_switches($id, 'none');
        $this->press('admin.content.press.take-down', $item);
        $this->travelTo(CarbonImmutable::parse('2028-12-01 11:30:00', 'UTC'));
        $this->member_switches($id, 'week');
        $this->press('admin.content.press.show', $item);
        $this->travelTo(CarbonImmutable::parse('2028-12-01 12:00:00', 'UTC'));
        $file = $this->backup();
        $this->assertSame('week', $this->state($id)[0]);

        $output = $this->restore($file);

        $this->assertSame('week', $this->state($id)[0]);
        $this->assertSame(PressItem::SHOWN, $item->fresh()->status);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 0), $output);
    }

    public function test_a_line_six_minutes_before_the_backup_is_ignored_and_one_four_minutes_before_is_applied(): void
    {
        $oldSearch = $this->search($this->member, 'one');
        $newSearch = $this->search($this->member, 'two');
        $oldMember = User::factory()->create(['created_at' => '2028-06-03 08:00:00']);
        $newMember = User::factory()->create(['created_at' => '2028-06-04 08:00:00']);
        $oldMemberSearch = $this->search($oldMember, 'three');
        $newMemberSearch = $this->search($newMember, 'four');
        $oldItem = $this->shown();
        $newItem = $this->shown();
        $file = $this->backup();
        $time = $this->backupTime($file);
        $old = $time->subMinutes(6)->getTimestamp();
        $new = $time->subMinutes(4)->getTimestamp();
        $row = fn (int $id) => DB::table('saved_searches')->where('id', $id)->value('created_at');
        $stamp = fn (string $value) => CarbonImmutable::parse($value, 'UTC')->getTimestamp();
        $this->writeFile($this->searchRecord(), [
            $old.' search '.$oldSearch.' '.$stamp($row($oldSearch)).' emails-off',
            $new.' search '.$newSearch.' '.$stamp($row($newSearch)).' emails-off',
            $old.' member '.$oldMember->id.' '.$oldMember->created_at->getTimestamp().' emails-off',
            $new.' member '.$newMember->id.' '.$newMember->created_at->getTimestamp().' emails-off',
        ]);
        $this->writeFile($this->pressRecord(), [
            $old.' press '.$oldItem->id.' '.$oldItem->found_at->getTimestamp().' hidden',
            $new.' press '.$newItem->id.' '.$newItem->found_at->getTimestamp().' hidden',
        ]);

        $output = $this->restore($file);

        $this->assertSame('week', $this->state($oldSearch)[0]);
        $this->assertSame('none', $this->state($newSearch)[0]);
        $this->assertSame('week', $this->state($oldMemberSearch)[0]);
        $this->assertSame('none', $this->state($newMemberSearch)[0]);
        $this->assertSame(PressItem::SHOWN, $oldItem->fresh()->status);
        $this->assertSame(PressItem::LEFT_OUT, $newItem->fresh()->status);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 1, 1, 1), $output);
    }

    public function test_a_search_line_with_another_creation_time_is_left_alone(): void
    {
        $id = $this->search($this->member, 'one');
        $file = $this->backup();
        $created = CarbonImmutable::parse(DB::table('saved_searches')->where('id', $id)->value('created_at'), 'UTC')->getTimestamp();
        $this->writeFile($this->searchRecord(), [$this->backupTime($file)->addMinutes(3)->getTimestamp().' search '.$id.' '.($created + 1).' emails-off']);

        $output = $this->restore($file);

        $this->assertSame('week', $this->state($id)[0]);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 0), $output);
    }

    public function test_a_member_line_with_another_account_creation_time_is_left_alone(): void
    {
        $id = $this->search($this->member, 'one');
        $file = $this->backup();
        $this->writeFile($this->searchRecord(), [$this->backupTime($file)->addMinutes(3)->getTimestamp().' member '.$this->member->id.' '.($this->member->created_at->getTimestamp() + 1).' emails-off']);

        $output = $this->restore($file);

        $this->assertSame('week', $this->state($id)[0]);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 0), $output);
    }

    public function test_a_waiting_headline_with_a_take_down_line_is_left_out_and_a_left_out_one_keeps_its_date(): void
    {
        $waiting = $this->makeItem($this->makeSource(), ['status' => PressItem::WAITING, 'found_at' => '2028-11-30 07:00:00']);
        $left = $this->makeItem($this->makeSource(), ['status' => PressItem::LEFT_OUT, 'found_at' => '2028-11-29 07:00:00', 'decided_at' => '2028-11-29 09:00:00', 'decided_by' => $this->editor->id]);
        $file = $this->backup();
        $time = $this->backupTime($file)->addMinutes(3)->getTimestamp();
        $this->writeFile($this->pressRecord(), [
            $time.' press '.$waiting->id.' '.$waiting->found_at->getTimestamp().' hidden',
            $time.' press '.$left->id.' '.$left->found_at->getTimestamp().' hidden',
        ]);

        $output = $this->restore($file);

        $this->assertSame(PressItem::LEFT_OUT, $waiting->fresh()->status);
        $this->assertNull($waiting->fresh()->decided_by);
        $this->assertSame('2028-11-29 09:00:00', $left->fresh()->decided_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame($this->editor->id, $left->fresh()->decided_by);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 1), $output);
    }

    public function test_a_headline_with_another_found_time_or_missing_is_left_alone(): void
    {
        $item = $this->shown();
        $file = $this->backup();
        $time = $this->backupTime($file)->addMinutes(3)->getTimestamp();
        $this->writeFile($this->pressRecord(), [
            $time.' press '.$item->id.' '.($item->found_at->getTimestamp() + 1).' hidden',
            $time.' press 999999 '.$item->found_at->getTimestamp().' hidden',
        ]);

        $output = $this->restore($file);

        $this->assertSame(PressItem::SHOWN, $item->fresh()->status);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 0), $output);
    }

    public function test_the_restore_never_switches_emails_on_and_never_shows_a_headline(): void
    {
        $none = $this->search($this->member, 'one', 'none');
        $left = $this->makeItem($this->makeSource(), ['status' => PressItem::LEFT_OUT, 'found_at' => '2028-11-29 07:00:00', 'decided_at' => '2028-11-29 09:00:00']);
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($none, 'week');
        $this->press('admin.content.press.show', $left);
        $this->assertSame('shown', $left->fresh()->status);
        $created = CarbonImmutable::parse(DB::table('saved_searches')->where('id', $none)->value('created_at'), 'UTC')->getTimestamp();
        $time = $this->backupTime($file)->addMinutes(3)->getTimestamp();
        $this->writeFile($this->searchRecord(), [$time.' search '.$none.' '.$created.' emails-off', $time.' member '.$this->member->id.' '.$this->member->created_at->getTimestamp().' emails-off']);
        $this->writeFile($this->pressRecord(), [$time.' press '.$left->id.' '.$left->found_at->getTimestamp().' hidden']);

        $output = $this->restore($file);

        $this->assertSame(['none', null], $this->state($none));
        $this->assertSame(PressItem::LEFT_OUT, $left->fresh()->status);
        $this->assertSame('2028-11-29 09:00:00', $left->fresh()->decided_at->utc()->format('Y-m-d H:i:s'));
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 0, 0, 0), $output);
    }

    // After the restore: markers and e-mails

    public function test_every_search_with_emails_on_is_checked_now_and_off_searches_stay_empty(): void
    {
        $week = $this->search($this->member, 'one', 'week', '2028-11-20 00:00:00');
        $month = $this->search($this->other, 'two', 'month', '2028-10-01 00:00:00');
        $none = $this->search($this->other, 'three', 'none');
        $file = $this->backup();

        $this->restore($file);

        $now = now()->utc()->format('Y-m-d H:i:s');
        $this->assertSame(['week', $now], $this->state($week));
        $this->assertSame(['month', $now], $this->state($month));
        $this->assertSame(['none', null], $this->state($none));
    }

    public function test_no_saved_search_email_goes_out_right_after_the_restore(): void
    {
        $this->search($this->member, 'esports', 'week', '2028-11-10 00:00:00');
        $before = Publication::factory()->create(['title' => 'Esports before the backup (example)', 'added_at' => '2028-11-25 12:00:00', 'summary' => null, 'language' => 'en', 'type' => 'article', 'topic' => 'Psychology', 'open_access' => false, 'year' => 2028]);
        $file = $this->backup();
        $this->restore($file);
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'board@example.test', 'mail.from.name' => 'ERN', 'app.url' => 'https://ern.test']);

        // The restore ran at 12:01. Right away, and a day later, nothing is due.
        $this->assertSame(0, Artisan::call('ern:send-search-digests'));
        $this->travel(1)->days();
        Artisan::call('ern:send-search-digests');
        Mail::assertNothingSent();

        // A week after the restore the entries added since the restore go out, and not the older one.
        $newer = Publication::factory()->create(['title' => 'Esports after the restore (example)', 'added_at' => now()->addHour(), 'summary' => null, 'language' => 'en', 'type' => 'article', 'topic' => 'Psychology', 'open_access' => false, 'year' => 2028]);
        $this->travel(7)->days();
        Artisan::call('ern:send-search-digests');

        Mail::assertSentCount(1);
        Mail::assertSent(SavedSearchDigest::class, function ($mail) use ($newer, $before) {
            $text = $mail->render();

            return str_contains($text, $newer->title) && ! str_contains($text, $before->title);
        });
    }

    public function test_the_digest_pause_and_refusal_values_are_not_kept(): void
    {
        SystemValue::put(SystemValue::DIGESTS_PAUSED_AT, '2028-11-30T10:00:00+00:00');
        SystemValue::put(SystemValue::DIGESTS_REFUSED_USER, (string) $this->member->id);
        SystemValue::put(SystemValue::DIGESTS_REFUSED_RUNS, '2');
        SystemValue::put('last_scheduled_run', '2028-11-30T10:00:00+00:00');
        $file = $this->backup();

        $this->restore($file);

        $this->assertSame(0, SystemValue::query()->whereIn('key', [SystemValue::DIGESTS_PAUSED_AT, SystemValue::DIGESTS_REFUSED_USER, SystemValue::DIGESTS_REFUSED_RUNS])->count());
        $this->assertNotNull(SystemValue::query()->find('last_scheduled_run'));
    }

    // Output, record, damaged files

    public function test_the_output_line_holds_counts_only(): void
    {
        $id = $this->search($this->member, 'burnout');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($id, 'none');

        $output = $this->restore($file);

        $this->assertStringContainsString("Saved-search e-mails stopped again: 1 searches, 0 members. Press headlines taken down again: 0.\n", $output);
        $this->assertStringContainsString(self::FIXED_WARNING, $output);
    }

    public function test_the_record_and_the_output_hold_no_search_word_title_name_or_address(): void
    {
        $logged = [];
        Events::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = [$e->message, $e->context];
        });
        $id = $this->search($this->member, 'Zanzibarword');
        $item = $this->shown(['title' => 'Marzipantitle headline (example)']);
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($id, 'none');
        $this->press('admin.content.press.take-down', $item);

        $output = $this->restore($file);

        foreach ([$this->readRecord($this->searchRecord()), $this->readRecord($this->pressRecord())] as $record) {
            $this->assertNotSame('', $record);
            foreach (explode("\n", trim($record)) as $line) {
                $this->assertMatchesRegularExpression('/^\d+ (search|member|press) \d+ \d+ (emails-off|hidden)$/', $line);
            }
        }
        foreach (['Zanzibarword', 'Marzipantitle', 'Quillon', 'Brambleford', 'quillon.brambleford', 'example.org', $item->url] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
            $this->assertStringNotContainsString($secret, json_encode($logged));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function damagedFiles(): array
    {
        return [
            'garbage in the searches file' => ['searches', 'this is not a line'],
            'a press line in the searches file' => ['searches', '1797160000 press 1 1797000000 hidden'],
            'garbage in the press file' => ['press', 'this is not a line'],
            'a search line in the press file' => ['press', '1797160000 search 1 1797000000 emails-off'],
        ];
    }

    #[DataProvider('damagedFiles')]
    public function test_a_damaged_record_file_stops_the_restore_before_anything_changes(string $kind, string $bad): void
    {
        $id = $this->search($this->member, 'burnout');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($id, 'none');
        $this->writeFile(config('ern.withdrawal_folder').'/'.$kind.'-2028-12.txt', [$bad, '1797160000 '.($kind === 'press' ? 'press' : 'search').' 2 1797000000 '.($kind === 'press' ? 'hidden' : 'emails-off')]);

        $buffer = new BufferedOutput;
        $code = Artisan::call('ern:restore-backup', ['file' => $file], $buffer);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The list of withdrawn permissions is damaged. Nothing was changed. Tell the person who maintains the platform.', $buffer->fetch());
        $this->assertFalse($this->app->isDownForMaintenance());
        $this->assertSame('none', $this->state($id)[0]);
    }

    public function test_a_cut_off_last_line_is_skipped_and_the_rest_is_applied(): void
    {
        $id = $this->search($this->member, 'burnout');
        $item = $this->shown();
        $file = $this->backup();
        $time = $this->backupTime($file)->addMinutes(3)->getTimestamp();
        $created = CarbonImmutable::parse(DB::table('saved_searches')->where('id', $id)->value('created_at'), 'UTC')->getTimestamp();
        File::ensureDirectoryExists(dirname($this->searchRecord()));
        File::put($this->searchRecord(), $time.' search '.$id.' '.$created." emails-off\n".$time.' sea');
        File::put($this->pressRecord(), $time.' press '.$item->id.' '.$item->found_at->getTimestamp()." hidden\n".$time.' press 9 17');

        $output = $this->restore($file);

        $this->assertSame('none', $this->state($id)[0]);
        $this->assertSame(PressItem::LEFT_OUT, $item->fresh()->status);
        $this->assertStringContainsString(sprintf(self::COUNTS_LINE, 1, 0, 1), $output);
    }

    public function test_the_old_backup_sentence_and_none_for_a_recent_backup(): void
    {
        $file = $this->backup();

        $recent = $this->restore($file);
        $this->assertStringNotContainsString(self::OLD_SENTENCE, $recent);

        $this->travel(46)->days();
        $old = $this->restore($file);
        $this->assertStringContainsString(self::OLD_SENTENCE, $old);
    }

    public function test_a_taken_down_headline_counts_its_30_days_from_the_line_and_is_deleted_by_the_rule_in_the_same_restore(): void
    {
        $item = $this->shown();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->press('admin.content.press.take-down', $item);

        // 29 days later: taken down again, and the 30 days have not run out.
        $this->travelTo(CarbonImmutable::parse('2028-12-30 12:20:00', 'UTC'));
        $this->restore($file);
        $this->assertSame(PressItem::LEFT_OUT, $item->fresh()->status);

        // The line is at 12:10, so at 12:20 on 31 December its 30 days are over: it is deleted by the rule in this very restore, which
        // runs the take-down first. (Before it, the backup's "shown" row would still be in the database and would stay.)
        $this->travelTo(CarbonImmutable::parse('2028-12-31 12:20:00', 'UTC'));
        $this->restore($file);
        $this->assertNull(PressItem::query()->find($item->id));
    }

    public function test_the_restore_writes_nothing_to_the_record_files(): void
    {
        $id = $this->search($this->member, 'burnout');
        $item = $this->shown();
        $token = DigestStopLink::issue($this->other);
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->member_switches($id, 'none');
        $this->press('admin.content.press.take-down', $item);
        $this->post('/saved/stop-emails/'.$token)->assertOk();
        $snapshot = fn () => collect(File::files(config('ern.withdrawal_folder')))->mapWithKeys(fn ($f) => [$f->getFilename() => md5_file($f->getPathname())])->sort()->all();
        $before = $snapshot();
        $this->assertNotSame([], $before);

        $this->restore($file);

        $this->assertSame($before, $snapshot());
    }

    public function test_the_digest_and_press_jobs_do_not_run_while_the_site_is_down(): void
    {
        foreach (['ern:send-search-digests', 'ern:fetch-press'] as $command) {
            $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, $command));
            $this->assertNotNull($event);
            $this->assertFalse($event->runsInMaintenanceMode(), $command);
        }
    }
}
