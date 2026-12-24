<?php

use App\Database\Classifier;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Remove expired password reset links (they hold the e-mail address) every day.
Schedule::command('auth:clear-resets')->daily();

// Proof that the hosting's cron entry runs the scheduler (shown on the admin System page).
Schedule::command('ern:heartbeat')->everyMinute();

// Delete declined membership applications 30 days after the decision (R1-10).
Schedule::command('ern:delete-declined-applications')->daily();

// Forget new e-mail addresses that were not confirmed within 24 hours (R1-12).
Schedule::command('ern:clear-expired-email-changes')->daily();

// Save the database every night into private storage, keeping 30 days (R0-12, docs/DEPLOY.md).
// The scheduler starts only what is due in the minute it runs, so the hosting's cron job must
// run every minute (or at least at minute 0 of each hour), see docs/DEPLOY.md. The lock frees
// itself after an hour at most.
Schedule::command('ern:backup-database')->dailyAt('03:00')->withoutOverlapping(60);

// Send the newest encrypted backup copy to the off-site storage (R1-34). The command itself sends only when the last
// successful send is 6 days 12 hours old or more, so a failed week is tried again the next night. Its own minute, so it
// does not share the 600-second budget of the web scheduler address with the backup at 03:00. Without settings it does nothing.
Schedule::command('ern:send-backup-copy')->dailyAt('03:30')->withoutOverlapping(30);

// Delete log lines after their keeping period and technical log files after 14 days (R1-39, docs/DATA_MODEL.md).
Schedule::command('ern:delete-old-logs')->daily();

// Delete refused author claims 90 days after the decision (R4-35).
Schedule::command('ern:delete-old-claims')->daily();

// Delete problem reports 30 days after they were marked done (R2-14).
Schedule::command('ern:delete-closed-reports')->daily();

// Delete lecture proposals that ran out of their keeping period (R3-26, question 4 in docs/DECISIONS.md).
Schedule::command('ern:delete-old-proposals')->daily();

// Delete leftover temporary teaching package files older than one hour (R3-09).
Schedule::command('ern:delete-package-temp')->daily();

// Delete expired rows of the cache table (the limit counters) every day (R1-37).
Schedule::command('ern:clear-expired-cache')->daily();

// Look for new esports articles in Crossref, OpenAlex and PubMed. They only reach a queue (R2-16).
// 04:00 UTC, after the backup at 03:00 (on the hour, so the hosting's 15, 30 or 60 minute cron fallbacks still start it). The run stops itself after 5 minutes; the lock frees itself after an hour.
Schedule::command('ern:find-new-articles')->dailyAt('04:00')->withoutOverlapping(60);

// Suggest esports or not, and a topic, for found articles (R2-18). Off without a key. At most 20 a run, 3 minutes
// at most (the web scheduler address allows 600 seconds for all jobs of a minute); the lock frees itself after 30 minutes.
Schedule::command('ern:classify-candidates')->hourly()->withoutOverlapping(30)->when(fn () => Classifier::enabled());

// Delete decided candidates 180 days after the decision (R2-16).
Schedule::command('ern:prune-candidates')->daily();

// Delete members' conference agenda rows 90 days after the conference's last day (R4-14, question 4 in docs/DECISIONS.md).
Schedule::command('ern:delete-old-agendas')->daily();

// Delete e-mails to all members 2 years after they finished, and their lists of members who could not be reached 90 days after (R8-06).
Schedule::command('ern:delete-old-mailings')->daily();

// Send the e-mails to all members in small batches (R8-06). A run takes 50 seconds at most; the lock frees itself after 10 minutes.
// Without the smtp mailer and a from address the command does nothing.
Schedule::command('ern:send-member-mailings')->everyMinute()->withoutOverlapping(10);

// Send the decisions that "Send all saved decisions" marked, in small batches (R5-11). A run takes 30 seconds at most. Without the
// smtp mailer and a from address the command does nothing.
Schedule::command('ern:send-decisions')->everyMinute()->withoutOverlapping(10);

// Delete submissions, their reviews and decisions that ran out of their keeping period (R5-18, question 4 of release 5).
Schedule::command('ern:delete-old-submissions')->daily();

// Delete press headlines that ran out of their keeping period (R6-09, question 5 of release 6).
Schedule::command('ern:delete-old-press')->daily();

// Delete the stop links of saved-search e-mails 180 days after they were sent (R6-09, question 5 of release 6).
Schedule::command('ern:delete-old-stop-links')->daily();

// Delete researchers who have had no work for 90 days, never one who objected (R9-08).
Schedule::command('ern:delete-old-researchers')->daily();

// Photo files that no account names, for example after a restore, after 60 days (R1-59).
Schedule::command('ern:delete-unnamed-photos')->daily();

// The same for slides that no lecture proposal names (R1-59).
Schedule::command('ern:delete-leftover-slides')->daily();

// Read the feeds of the active press sources and keep their new headlines for the editors' check (R6-03). 05:30 UTC, in its own minute (after
// the new-article search at 04:00), so it does not share the 600-second budget of the web scheduler address. The run stops itself after
// 2 minutes; the lock frees itself after 30 minutes.
Schedule::command('ern:fetch-press')->dailyAt('05:30')->withoutOverlapping(30);

// Send the saved-search e-mails that are due, in small batches (R6-08). A run takes 30 seconds at most. It waits while an e-mail to all
// members or a decision is going out. Without the smtp mailer and a from address the command does nothing.
Schedule::command('ern:send-search-digests')->everyMinute()->withoutOverlapping(10);

// Make the files that the atlas page reads (R9-15). 04:30 UTC, between the article search and the press, and on the half hour so
// that a cron job of 15 or 30 minutes meets it too. Both entries share one lock inside the command.
Schedule::command('ern:build-atlas')->dailyAt('04:30');

// Within a minute after somebody or an abstract was taken out, and at most every 15 minutes after another change. Nothing to do
// takes one look at the stored values.
Schedule::command('ern:build-atlas --if-stale')->everyMinute();
