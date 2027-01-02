# Data model

The tables of the platform and how they connect, written release by release. The tables of release 0 and 1 are in "Release 0 and 1: base tables" at the end of this file (added by R0-13), their exact types in the migrations under `database/migrations`.

Times are UTC. Where a table below says "timestamp", the column is a `DATETIME` with UTC text since R1-60 (`docs/DECISIONS.md`). New columns use `dateTime()`.

## Release 1: concern reports (R1-17)

Concern reports: nothing stored. No table, no column, no session entry, no queued job, no log line with content. The report exists only in the Ombudsperson's mailbox. The only trace of a send is the rate limiter's counters (keyed by a hash of a coded value of the network, value: a count), which expire within a day and are deleted by the daily cache clean-up.

## Release 1: users, two-factor columns (R1-29)

Three columns on `users`, the same as Fortify's own: `two_factor_secret` (text, nullable), `two_factor_recovery_codes` (text, nullable) and `two_factor_confirmed_at` (timestamp, nullable). The first two are encrypted with the application key (Fortify's design; the codes are encrypted, not hashed). Nobody sees them: they are hidden on the model and never in "Download my data" (only the "on since" time is), the member export, an admin page, a log or an e-mail. They are emptied when the member switches two-factor off, when an admin removes it, when the reset command runs and (R1-31) when a membership ends. Backups keep them for 30 days like every other column. The members log (`member_admin_log`) gets two action words, without a migration: `two_factor_removed` (actor: the admin, member: the member) and `two_factor_reset` (no actor, member: the admin; written by the command). Ids only.

## Release 1: member import (R1-19)

Two columns on `users`, both timestamps and explicitly nullable (so a MySQL or MariaDB with `explicit_defaults_for_timestamp` off does not fill them): `imported_at` (indexed), the time the import created the account, and `invited_at`, the time the invitation e-mail went out. They are the only personal data of the import beyond the profile fields: that the person came from the old member list, and when the invitation was sent. Both are in "Download my data" (`imported_from_old_member_list_at`, `invitation_sent_at`), are emptied when a membership ends (`AnonymizeMember`) and stay in backups for 30 days like the row. They are not fillable: only the import and the invitation command set them.

`system_values.members_imported_at` holds the date of the import. Its presence makes a second import refuse. `member_admin_log` gets two action words, without a migration: `members_imported` and `invitations_sent` (no actor, no member, detail `rows:N`, counts only).

The member file itself lives only on the live server, placed by Tobi, at `storage/app/private/imports/members.csv`. The import deletes it right after the commit. It is never in the repository, a log or a backup of the repository.

## Release 1: ending a membership (R1-31)

Security decision SEC-09: a membership ends by anonymizing, not by deleting the row, so that ids in logs stay valid. A member leaves with "End my membership" (statutes § 6: no agreement and no notice period needed), the board confirms by e-mail, then an admin presses "End membership" within one month (gate `administer`, fresh password check). Since R1-53 `users.membership_end_requested_at` means the day the member left by the platform request (the date the declaration arrived); the column and its name are unchanged. The profile shows "You left ERN on <date>." instead of the form while it is set. An admin can also end a membership when the request came by letter or e-mail. One transaction does everything; `App\Members\AnonymizeMember` does the work (R1-32 runs it again after a restore) and `App\Members\EndMembership` checks the rules and writes the log line. Nothing is sent to the former member.

A new column `users.membership_ended_at` (timestamp, nullable, indexed) holds the time. An ended account also has `approved_at` empty, so every query and gate that needs an approved member leaves it out (directory, member list, export, counts, messages, sign-in, activation, password reset). `User::isApproved()` is false while `membership_ended_at` is set, even if `approved_at` is ever restored.

What happens to the `users` row:

| Columns | After ending |
|---|---|
| id, created_at | kept |
| updated_at | now |
| first_name, last_name | empty text (the columns are not null) |
| slug | `ended-{id}` |
| email | `ended-{id}@members.invalid` (`.invalid` can never receive mail, and the launch check allows it) |
| password | a new hash of a random value that is never stored: nobody knows it, every running session fails its hash check |
| remember_token | new random value |
| email_verified_at, institution, country, city, career_stage, interests, orcid, discord_name | empty |
| listed_in_directory, open_to_collaboration, members_may_write, show_discord_in_directory | false |
| pending_email, pending_email_requested_at, membership_end_requested_at | empty |
| two_factor_secret, two_factor_recovery_codes, two_factor_confirmed_at | empty |
| approved_at | empty |
| membership_ended_at | the time of ending |
| imported_at, invited_at, membership_kind, invite_by_post_at, photo_path, photo_updated_at | empty (the photo file is deleted after the commit) |
| honorary, invite_by_post, show_photo_on_about | false |

Other places:

| Place | What happens |
|---|---|
| `user_roles`, `saved_publications`, `conference_agenda_items` (R4-14) | the member's rows are deleted |
| `digest_stop_links` (R6-07) | the member's rows are deleted (`AnonymizeMember::REFERENCES`: `delete`), also after a restore (R1-32) |
| `submissions` (R5-02) | the member's submissions stay, unlinked (`user_id` empty), with their own name and address until their normal deletion; the private link keeps working; `updated_at` is not touched |
| `submission_reviews` (R5-08) | `reviewer_id` is emptied (`updated_at` is not touched). An open row then counts as a free place and the team page says "The reviewer left: choose another."; a finished review stays and shows as "Reviewer <n>" with its recommendation and comments. `assigned_by` stays as an id |
| `submission_decisions` (R5-10) | `decided_by` stays as an id (the key empties it when the account is deleted); the decision and its feedback stay with their submission |
| `conference_abstract_claims` (R4-35) | the member's author claims are deleted, with their notes and every link on an abstract page or researcher page; also after a restore (R1-32) |
| `sessions` | the member's rows are deleted (`EndSessions`). `ip_address` and `user_agent` stay empty (R1-37) |
| `password_reset_tokens` | the member's row is deleted, before the address is overwritten |
| `member_admin_log`, `database_log`, `content_log`, `teaching_log` | kept 2 years (R1-39, R3-01), ids and action words only. `press_sources.created_by` and `press_items.decided_by` (R6-02, R6-04) stay as ids (team work; `AnonymizeMember::REFERENCES`: `keep`) |
| `teaching_units.draft_saved_by` | kept: an id only (R3-01). Set to null if the user row is ever deleted |
| `saved_searches`, `member_mailing_failures` | the member's rows are deleted |
| `lecture_proposals.user_id`, `assembly_attendance.user_id`, `assembly_votes.subject_user_id`, `assembly_candidates.user_id`, `conference_abstract_agreements.changed_by`, `member_mailings.refused_user_id` | the link to the account is emptied; copied names stay where the minutes or the proposal need them |
| `team_members.user_id` | a board entry is unlinked and keeps the name as text; a volunteer entry is deleted (R8-33) |
| `assembly_voters`, `assembly_vote_exclusions` | kept until the vote is confirmed or canceled, then deleted for everybody |
| `restore_role_differences` | kept (ids and role words) until the next restore |
| `publication_reports` | kept: ids and action words only (own rule) |
| `team_sign_ins` | deleted after 90 days (R1-39): member id, time and a keyed hash of the network |
| `membership_decisions` | kept: the board's record (application date, agreement time, deciding admin, member id). It names nobody. |
| `membership_applications` | nothing: an application is deleted when it is approved |
| cache, jobs, log files | nothing holds the person (limit keys are keyed hashes (HMAC with the app key), expired rows are deleted daily, no queued e-mails, ids only) |
| nightly backups | keep the old row up to 30 days; R1-32 applies the anonymization again after any restore |

`AnonymizeMember::CLEARED_COLUMNS` and `REPLACED_COLUMNS` together name every column of `users`, and `REFERENCES` names every foreign key to `users`. A test fails when a new column or key is in none of them, so whoever adds one has to decide what ending a membership does to it. Member ids without a foreign key are listed in `WITHOUT_FOREIGN_KEY` (`member_mailings.refused_user_id`); a test checks that they exist and have no key.

The members log also knows `atlas_link_removed` (R9-35, actor: the admin, member: the id). Before that it got two action words, without a migration: `membership_ended` (actor: the admin, member: the id) and `end_request_closed` ("Mark as handled"). Ids only. A repeat request to end the membership keeps the first date and sends no second e-mail, so the one-month clock cannot be reset by the member.

## Release 1: logs and the team sign-in record (R1-38)

Two new tables and one new action word. Ids, words, times and one coded value; never a name, an address, a title or a text.

`content_log` (who saved or deleted what in the Content and Conference tabs)

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| actor_id | foreign key to `users`, nullable, set to null if the user row is ever deleted | the editor |
| kind | string(20) | `page`, `news`, `person`, `notice`, `event`, `conference`, `sponsor` (R4-18), `abstract` (R4-04), `program` (R4-11), `abstract_claim` (R4-35), `submission` (R5-08), `press_source` (R6-02: `created`, `edited` for a change, a pause and a resume, and `deleted`), `press` (R6-04: `published` for "Show to members", `left_out` for "Leave out" and `hidden` for "Take down"; item = the headline; `deleted_by_rule` is used by R6-09: the count of headlines deleted by the daily rule, no actor) |
| item_id | unsigned bigint | no foreign key: the item may be deleted, the line stays |
| action | string(20) | `created`, `edited`, `deleted`, `published`, `hidden`, `agreement` (the last three added by R4-18; `abstract` uses `created`, `edited`, `published`, `hidden` and `deleted`, R4-04; `confirmed` and `refused` for `abstract_claim`, R4-35; `assigned` and `unassigned` for `submission`, R5-08; `reviewed` and `conflict`, R5-09; `decided`, `decision_removed`, `editor_conflict` and `editor_cleared`, R5-10; `sent`, R5-11; `deleted_by_rule` for `submission`, a count in `item_id` and no actor, R5-18; `left_out`, R6-04; `linked` and `unlinked` belong to other tasks; `imported` for `conference`, no actor, R4-08) The program editor also writes `room_added`, `room_edited`, `room_removed`, `slot_added`, `slot_edited` and `slot_removed`; submissions `contact_changed`, `link_renewed` and `copied`; a restore `agreement_again` and `hidden_again`. The full list is in `App\Models\ContentLog`. |
| created_at | timestamp | rows are never changed; index for the listing and the deleting job (R1-39) |

Every successful save and every delete writes one line, in the same database transaction as the change. A preview, a refused request and a form with errors write nothing. Saving without changing anything still writes a line: the editor pressed Save. The privacy policy, the imprint and the code of conduct are pages. A new controller in these tabs has to write its line too (`ContentLog::write`).

`team_sign_ins` (pseudonymous personal data)

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| member_id | foreign key to `users` | cascade on delete; accounts are anonymized, not deleted |
| network_hash | string(64) | `LimitKey::hash('team-sign-in', network)`: an HMAC with the application key of the address (IPv4) or the /56 block (IPv6) |
| created_at | timestamp | index |

A row is written when a session is really signed in (the framework's `Login` event) for an account with any role besides member: after a correct two-factor code or recovery code, after a sign-in without two-factor, and after the activation sign-in. A correct password alone, a wrong password or code, and plain members write nothing. Failed sign-ins are not recorded (the limits count them). The hash still counts as personal data, because anyone who holds the application key could try every IPv4 address. It is used only to see that two sign-ins came from the same network, and it is never shown as a value. The purpose is inside the hash, so it never equals the key of a limit in the cache. A new application key makes old and new values incomparable, which is harmless. Behind a hosting proxy that hides the real address (SEC-10) every sign-in shows the same network.

Keeping periods (built by R1-39, see "Release 1: keeping periods" below): `content_log` 2 years, `team_sign_ins` 90 days. When a membership ends, both tables keep their rows (ids only) until their period runs out, like `member_admin_log`. A restored backup can bring older rows back; the daily job deletes them again by age.

`member_admin_log` gets a new action word, without a migration: `admin_created` (no actor, member: the new admin, role `admin`), written by `ern:create-admin`.

The admin role alert (a fixed e-mail to every approved admin and to the person) has no table. It is sent after the database change is final; a failing e-mail is logged with ids only and never undoes the change.

## Release 1: the mark of an unfinished restore (R1-62)

`shared/storage/app/restore-unfinished.txt` (`ern.restore_mark`, `App\Backup\UnfinishedRestore`): not a table, because the database is empty at that moment. Line 1 is the file name of the first safety copy, the name of the backup being restored when there was no table or no member before (R1-86), or `unknown` when the site was down before without a mark. Line 2 is a fixed sentence. No personal data, readable by the owner only. Written by `ern:restore-backup` right before the database is emptied, never overwritten, deleted as the last step of a restore that succeeded. Read by `ern:restore-backup`, `ern:check-launch` and `scripts/server.sh`: while it is there, nothing ends the maintenance page. Beside it lies `restore.lock` (`ern.restore_lock`), an empty file that a running restore, upload or going back holds.

## Release 1: switches that stay off after a restore (R1-63)

`shared/storage/app/restore-before.txt` (`ern.restore_before`, `App\Backup\BeforeRestore`, R1-65): JSON with the next submission number per conference (id, creation time) and the watched roles per member id, for a second restore after a failed one. Counts only together with the mark. Deleted when the restore succeeds, or by the nightly backup after a day. No name, no address.

`ern:restore-backup` reads `users.show_photo_on_about`, `users.listed_in_directory`, `users.show_discord_in_directory` and `users.members_may_write` before it empties the database, and switches off afterwards what was off, only where id and creation time both match, after the ended memberships and before the site comes back. It never switches one of these on and leaves `updated_at` alone. A request to end the membership and the choice of invitations by post are put back if they are newer than the backup (R1-83). In between, the list lies in `shared/storage/app/restore-switches.txt` (`ern.restore_switches`, `App\Members\MemberSwitches`): one line per member, `<id> <creation time> <photo,directory,discord,messages,atlas,left,post>`, where `left` (request to end the membership) and `post` (invitations by post) carry their time, or `on` for a member with nothing off. A member of the restored backup who is not on the list is hidden: the four columns off, `researcher_id` null (R1-75). No name and no address, readable by the owner only, not in the off-site copy. It counts only together with the mark of an unfinished restore, so that a second restore after a failed one does not believe the half-filled database. Deleted by the restore that succeeds, after the mark, or by the nightly backup when it is older than a day and no mark is there. `restore-switches-kept.txt` beside it holds the same lines for members who are missing in the restored backup: the next restore uses them, the nightly backup deletes the file after 31 days.

## Release 3: withdrawn permissions after a restore (R3-32)

**The record.** Text files outside the database, so that a restore cannot remove them: `storage/app/erasures/withdrawals-YYYY-MM.txt` (one file per UTC month; on the server `ern-next/shared/storage/app/erasures/`). Same folder as the list of ended memberships: mode 700, files 600, never served. Only `App\Teaching\WithdrawalRecord` writes them (it also writes and reads `submissions-YYYY-MM.txt` since R5-13 and R5-19, and writes and reads `searches-YYYY-MM.txt` (R6-06, R6-07) and `press-YYYY-MM.txt` (both read by R6-10) (R6-04)), only by adding lines (`a+`, one write under an exclusive lock, never truncated; a cut-off last line is ended with a line break before the next write). No key and no check line: the lines hold numbers, not something to hide.

- A line: `<unix seconds> <unit|proposal> <id> <created_at of the row, unix seconds> <rec|share|adapt> <speaker|team>`, for example `1797160000 unit 12 1795000000 share speaker`. One line per row and per permission that was on and is off after the change. Taking sharing away always also takes adapting away, and both are recorded. The creation time keeps a database that started fresh (ids reused) from matching an old line.
- No name, address, title, text, token, file path or member id. With the database an id points to a speaker, so the lines are pseudonymous data.
- Written after the commit, never for a change that was rolled back, and never for a give, a refused or stale save, or "Nothing changed". Speaker path (`SpeakerPermissions::submit`, member route and private link): proposal lines, and unit lines when the unit was written (not withheld), by `speaker`. Lecture team path (`TeachingUnitPermissionsController`): unit lines, and proposal lines when a linked proposal was mirrored, by `team`. A write that fails is reported with the class of the exception only and never blocks the withdrawal.
- The restore (`ern:restore-backup`) reads all files before anything changes (a damaged line stops it: "The list of withdrawn permissions is damaged. Nothing was changed."; a missing folder or an empty file means none; a cut-off last line is skipped). After `migrate` and before the clean-ups, `App\Teaching\ReapplyWithdrawals` applies the lines with a time of at least the backup time minus 5 minutes. Each proposal with its unit is one transaction (lock order: proposal, then unit); a row that is missing or whose creation time differs is left alone; a unit with a withheld title is not saved. The flags go to false (sharing also adapting); by `speaker` `permission_withdrawn_at` becomes the later of the stored time and the line's time, by `team` it is left alone (as on the live site). Sharing off clears the unit's slides (published and draft) and the proposal's `slides_path`, `slides_ext` and `slides_uploaded_at`, and deletes the files after the commit. Recording off leaves `status` as it is (the unit is not public through `scopePublic()`). One `teaching_log` line `permissions_again` (actor empty, unit and proposal ids, the flags as in `permissions`) per group where a flag changed.
- A permission given back after the backup and after a withdrawal is withdrawn again by the restore (decided in the plan: a withdrawal is always safe).
- Output: "Permissions withdrawn again: N units, M proposals." Numbers only. When the backup is older than 45 days: "The backup is older than the record of withdrawn permissions. Ask the lecture team which speakers withdrew a permission and check those units."
- Keeping: the nightly backup deletes a whole month file when its month ended more than 45 days ago (`WithdrawalRecord::KEEP_DAYS`, backups 30 days plus 15). Nothing is ever rewritten, and no other file in the folder is touched. A failure of this clean-up is logged with the exception class and never fails the backup.
- No migration. New action word in `teaching_log`: `permissions_again`.

## Release 4: withdrawn agreements and hidden abstracts after a restore (R4-37)

**The record.** The same folder, the same class (`App\Teaching\WithdrawalRecord`) and the same rules as the withdrawn permissions of release 3 (written only after the commit, added only, one write under a lock, mode 700 and 600, never served, no key, same 45-day keeping, same off-site copy), but in their own month files: `storage/app/erasures/abstracts-YYYY-MM.txt`. Own files, so that a version of the platform from before R4-37 (after "going back") reads only `withdrawals-*` and never meets a line it does not know.

- A line: `<unix seconds> abstract <id> <created_at of the row, unix seconds> <word>`, for example `1800000000 abstract 31 1797000000 hidden`. The word is `withdrawn` (the agreement was unticked), `agreed` (it was ticked when it was not), `hidden` (the status changed to hidden), `shown` (published from hidden) or `deleted` (an admin deleted the abstract).
- No name, title, author, conference, source, date of the agreement, member id or team id. With the database the id points to authors, so the lines are pseudonymous data. The creation time keeps a database that started fresh (ids reused) from matching.
- Written after the commit by the actions that already check the role: "Hide" and "Publish" (`can:manage-conference`), the recording form (`can:manage-conference`, only when the box itself changes, not a new source or date), and the delete action (admin and fresh password). Never for "Publish all drafts", a stale or refused save, or "already hidden". A write that fails is reported with the class of the exception only and never blocks the action.
- The restore reads the lines in record order. Per abstract (id and creation time) and per part, the last line decides: for the agreement `withdrawn` or `agreed`, for the visibility `hidden` or `shown`. It is applied only when it takes something away (`withdrawn`, `hidden`) and its time is at or after the backup time minus 5 minutes. A `deleted` line at or after that time wins over every other line. The restore never ticks an agreement and never publishes: what was given after the backup date is lost like any other change, and the conference team does it again (decided by Tobi on 13 December 2026).
- Per abstract, in its own transaction, with the row locked: `withdrawn` sets `recording_agreed` to false through the model (link, transcript, source and date stay) and adds a row to `conference_abstract_agreements` (agreed false, source and date empty, `changed_by` empty, `created_at` the time of the line); `hidden` hides through `App\Conference\AbstractTakeDown` (on a withheld title the recording fields are emptied); `deleted` deletes the row through the model (slot, agenda rows, claims and agreements go by their keys). A missing row, or one with another creation time, is left alone.
- Output: "Presenters' agreements withdrawn again: N. Abstracts hidden again: M. Abstracts deleted again: K." Numbers only. When the backup is older than 45 days: "The backup is older than the record of withdrawn agreements and hidden abstracts. Ask the conference team which presenters withdrew their agreement and which abstracts were hidden or deleted, and check those abstracts."
- A damaged or unreadable abstract file stops the restore before anything changes, with the same fixed text as the teaching record. A cut-off last line is skipped.
- No migration. New `content_log` action words, written by the restore without an actor: `agreement_again` and `hidden_again`. A deletion by the restore reuses `deleted` without an actor.
- The table `conference_abstract_agreements` has a second writer: the restore (see that table).

Release 5 adds its own month files `submissions-YYYY-MM.txt` (see "Release 5: The record after a restore"). Release 6 adds `searches-YYYY-MM.txt` and `press-YYYY-MM.txt` (R6-06, R6-04, see "Release 6: The records after a restore"; written by `WithdrawalRecord::appendSearchSafely()` and, for the stop link, `appendSearchMemberSafely()` (R6-07)).

## Release 1: ended memberships after a restore (R1-32)

**Since R1-65** an ending writes one more line of the same form for the application the member came from: a keyed hash of the application's id and `agreed_at` (both from `membership_decisions`). A restore deletes a restored application whose hash is on the list.

**The list.** A text file outside the database, so that a restore cannot remove it: `storage/app/erasures/ended-memberships.txt`, which on the server is `ern-next/shared/storage/app/erasures/`. The folder has mode 700 and the file 600. It is never served. Only `App\Members\ErasureList` writes it, and only by adding lines (no truncating mode, no delete).

- Line 1: `ern-ended-memberships v1 <check>`, where the check is an HMAC-SHA256 of a fixed text with the key `ERN_ERASURE_KEY`. A wrong or missing key is noticed from this line, so a restore stops instead of skipping endings.
- An ending: `<hash> <YYYY-MM-DD>`. The hash is an HMAC-SHA256 with the same key of `member|<id>|<creation time in UTC>`. The date is the day of ending in `ern.event_timezone` (Europe/Berlin); lines written before R8-34 hold the UTC day. The restore reads the date as the start of that day in the event time zone, so a board term ends on the same day as before the restore. The creation time is in the hash so that a database that starts fresh (ids begin at 1 again) cannot match a line of an older account.
- A withdrawal: `<hash> <YYYY-MM-DD> withdrawn`. Written only when the database change failed after the line was written. Applied in order: an ending adds the hash, a withdrawal removes it.
- No plain id, name, address or role. An outsider sees the number of lines and the dates.
- The key is its own (`ERN_ERASURE_KEY`, 32 characters or more, the upload makes 64), never `APP_KEY`. A new application key changes nothing.
- Kept for good. The lines name nobody without the key and the database, they are tiny, and an old backup (the host's own, the off-site copy of R1-34) may still hold the person.

**Table `restore_role_differences`** (R1-32): `id`, `member_id` (foreign key to `users`, cascade), `roles_before`, `roles_after` (comma-separated role words, may be empty), `created_at`. Ids and role words only. Every restore deletes all rows and writes the members whose roles, other than Member, differ (every role since R1-83) between the state before the restore and the restored database. `AnonymizeMember::REFERENCES` keeps the rows.

**New action word** in `member_admin_log`, without a migration: `ended_again` (actor empty, member: the id). Written by a restore for each member it ended again that was not yet ended in the restored database.

**New keys in `system_values`**: `last_restore_at` (ISO time), `last_restore_file` (the backup file name), `last_restore_reapplied` (a number).

## Release 2: Database

Planned on 30 November 2026 by `/plan-release 2`. Eight new tables, one search interface, no change to existing tables. All migrations run on SQLite and MySQL. Times in UTC.

### Overview

```
users ─┬─< saved_publications >── publications ──< reading_list_publication >── reading_lists
       ├─< saved_searches                │  └── merged_into_id → publications
       └─(actor)─< database_log          ├──< publication_reports
                                         └──< publication_candidates (publication_id, once published)
```

Release 6 adds two columns to `saved_searches`, the table `digest_stop_links` (on `users`) and the press tables, see "Release 6".

Personal data in this release: `saved_publications` and `saved_searches` (what a member reads and looks for), the free text of `publication_reports` (a reporter may write their own name into it), and actor ids in `database_log`. Authors of publications are real, public bibliographic data, not member data.

### publications

One entry of the database. Never deleted by the application: hidden or merged instead, so that shared links keep working.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(120), unique | The address `/database/{slug}`, made once from first author's surname and year (`thillier-2026`, then `thillier-2026-b` up to `-z`, then `-27`, `-28` and so on; `entry-<year>` when the surname has no Latin letters). Never changes after creation, not even when the author is corrected. |
| legacy_id | string(64), nullable, unique | The id on papers.esportsresearch.net, for later redirects. Null for new entries. |
| type | string(16) | `article`, `book`, `chapter`, `proceedings`, `report` (labels as in the mockup's `TYPE`), and since R2-06 `thesis` ("Thesis") and `working_paper` ("Working paper"), since R9-03 `preprint` ("Preprint"), `abstract` ("Conference abstract") and `other` ("Other"): ten keys. |
| title | text | |
| authors | text | The author line in APA form, as in the mockup's `au` (`Thillier, C., Besombes, N., & Vitiello, D.`). |
| year | smallint unsigned | |
| venue | string(500) | Journal with volume, publisher or book title (mockup `v`). |
| doi | string(255), nullable, unique | Stored in lower case without `https://doi.org/`. |
| url | string(2048), nullable | Only when there is no DOI. https only. |
| language | string(8), default `en` | ISO 639-1 code. |
| topic | string(40), nullable | One of the six topics of the mockup (`Topics::EARLIER`). Since R9-05 no form writes it, see "Release 9". |
| open_access | boolean, default false | |
| summary | text, nullable | Written by the ERN database team. Plain text, never the publisher's abstract. |
| abstract | text, nullable | From the publication. Plain text. Shown to signed-in members only; never in feeds, citations, meta description, JSON or e-mails. Added by R2-06. Hidden from `toArray()` and JSON on the model. The search matches its words for everyone (DECISIONS, R2-06), but a hit never shows it. |
| keywords | string(1000), nullable | The authors' own keywords, one text in the form `a; b; c` (R2-27): at most 12, each at most 60 characters, no comma inside a keyword. Normalized by `App\Database\Keywords` in the import and in the editor (spaces folded, empty parts and repeats dropped, order kept). Shown to everyone; found by the search. Not in feeds, BibTeX, digests or search rows. |
| abstract_source | string(16), nullable | Where the abstract came from (R2-27): `table` (the import), `crossref`, `openalex`, `editor` (written or changed by the team), or null. Shown to members as "via Crossref" or "via OpenAlex" under the abstract. Hidden from `toArray()` and JSON. |
| abstract_loaded_at | timestamp, nullable | When the abstract was set or asked for (R2-27). When it is set, `ern:load-abstracts` leaves the entry alone. Asked and nothing found: abstract and source null, the date set. Emptied by the team: abstract null, source `editor`, the date set; neither the loader nor the import fills it again. A saved abstract that differs only in CRLF line breaks counts as unchanged. Cleared when the DOI of an entry without an abstract is changed. Hidden from `toArray()` and JSON. |
| status | string(12), default `published` | `published`, `hidden`, `merged`. Only `published` is public. |
| merged_into_id | foreignId, nullable, → publications, nullOnDelete | Set when merged. `/database/{slug}` of a merged entry redirects (301) to the kept one. |
| source | string(16) | `import`, `crossref`, `openalex`, `pubmed`, `manual`. Feeds "Details from" in "About this entry". |
| source_id | string(64), nullable | Id at the source (OpenAlex work id, PubMed id). |
| added_at | timestamp, nullable | When it became public. Null for the first import ("With the first import"). |
| checked_at | timestamp, nullable | "Last checked": set by import, by every edit and by a publish from the queue. |
| created_at, updated_at | timestamps | |

Indexes: `slug` unique, `doi` unique, `legacy_id` unique, `(status, added_at)`, `(status, year)`, `(status, topic)`, `(status, language)`, `(status, checked_at)`, `(source, source_id)`. On MySQL only, a FULLTEXT index `publications_search` on `(title, authors, venue, summary, abstract, keywords)` (six columns since R2-27; five since R2-06; four before); the migration checks the driver and skips it on SQLite.

### reading_lists and reading_list_publication

| reading_lists | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(80), unique | `/database/lists/{slug}` |
| name | string(150) | |
| note | string(500) | The line under the name. |
| order | string(12), default `newest_first` | `oldest_first` or `newest_first` (the starter list is oldest first). |
| status | string(12), default `draft` | `draft` or `published`. Drafts are seen only in the admin area. |
| position | unsigned int, default 0 | Order on `/database/lists`. |
| timestamps | | |

Merging duplicates (R2-20, `App\Database\PublicationMerger`; since R9-05 a merge fills more, see "Release 9"): only two published, different entries can be merged. In one transaction the merge moves saved rows and reading list rows (a member or list that has both keeps the kept entry's row), problem reports, found articles with the status `duplicate`, and the readings of teaching units (the published rows and `draft.publication_ids`, order kept, without doubles). Found articles with the status `published` stay on the merged entry on purpose, so the queue's undo is refused and never hides the kept entry. Older merges into the merged entry are changed to point to the kept entry, so every old address is one step. Empty `doi`, `topic`, `summary` and (without a DOI) `url` of the kept entry are filled from the other one; the other entry gives up its DOI. The other entry becomes `merged`. Nothing is deleted except the second row of a member's or list's double. There is no undo.

`reading_list_publication`: `reading_list_id` (cascadeOnDelete), `publication_id` (cascadeOnDelete), `added_at` (nullable); primary key `(reading_list_id, publication_id)`. Hidden or merged entries are left out when a list is shown; a merge moves the rows to the kept entry (R2-20: a member or list that had both keeps one row, the kept entry's row and date).

### saved_publications (personal data)

| Field | Type | Notes |
|---|---|---|
| user_id | foreignId → users, cascadeOnDelete | |
| publication_id | foreignId → publications, cascadeOnDelete | |
| created_at | timestamp | |

Primary key `(user_id, publication_id)`. At most 500 per member. Seen only by the member. In "Download my data". Deleted when the member removes it, and with the user row (cascade). A merge moves rows to the kept entry without duplicates.

### saved_searches (personal data)

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | foreignId → users, cascadeOnDelete | |
| params | json | The normalized `PublicationQuery` (q, type, topic, years, oa, author, lang, theme, reviewed). Never a page number or sort. |
| params_hash | char(64) | sha256 of the normalized params. Unique with `user_id`, so the same search is saved once. |
| created_at, updated_at | timestamps | |

At most 50 per member. Seen only by the member. In "Download my data". Deleted on "Remove" and with the user row. The search terms never go into a log line. The saved-search e-mail of release 6 names a member's own search in its body, sent only to the member's account address, never in the subject (question 2 of release 6). Release 6 adds `email_frequency` and `digest_checked_at` (see "Release 6"). Built by R2-12: the label is made from the parameters each time and is not stored; the hash is made from the cleaned parameters in a fixed order (never from JSON read back from the database); a member can also be refused at 50 ("Your library is full"); a membership that ends deletes the rows (`AnonymizeMember`).

Guests: saved publications and searches of a visitor without an account live in the browser's local storage only (key `ern.saved.v1`, written only when the visitor presses a save button; the value is `{"publications":[{"slug","title","authors","meta","reference"}],"searches":[{"key","label","params"}]}`, newest first, publications at most 200, searches at most 50 (`key` is the 64-character hash of the cleaned parameters, `params` holds only q, type, topic, years, oa, author, lang, theme, reviewed), public data only). The server never stores them until a signed-in member presses "Move the N items saved in this browser into your account".

### publication_reports (may hold personal data in the text)

"Report a problem with this entry". No reporter data is stored: no user id, no name, no e-mail, no internet address (the rate limit lives in the cache and expires by itself).

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| publication_id | foreignId → publications, nullable, cascadeOnDelete | The entry, or null when the note is about the atlas or a person. |
| about | string(10), default `entry` | Since R9-24. `entry` (from the page of an entry), `wrong`, `missing`, `mixed` (works of different people) or `objection` (does not want to be listed). |
| researcher_id | foreignId → researchers, nullable, cascadeOnDelete | Since R9-24. The person the note is about, never the sender. |
| note | text, nullable | At most 1,000 characters. Null only for an objection with a chosen person. |
| status | string(8), default `open` | `open` or `done`. |
| closed_by | foreignId → users, nullable, nullOnDelete | |
| closed_at | timestamp, nullable | |
| created_at | timestamp | |

Index `(status, created_at)`. Deleted by a daily job 30 days after `closed_at`.

Since R9-24: taking the person out (`App\Atlas\Objection`) closes their open `objection` notes without a text in the same step. One with a text and all other notes about them stay open until somebody has read them. A held person with an open objection cannot be shown. A person with an open note is not deleted by `ern:delete-old-researchers`. The log of a closed note holds the kind and ids, never the text or a name.

### publication_candidates (built in R2-16)

The queue of articles found automatically. Nothing here is public.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| source | string(16) | `crossref`, `openalex`, `pubmed` |
| source_id | string(64) | Unique with `source`. |
| doi | string(255), nullable, unique | Lower case. Many rows may have no DOI. |
| type, title, authors, year, venue, language, open_access, url | as in publications | As delivered by the source, cleaned. |
| abstract | text, nullable | The source's abstract, for the Database Lead and the classifier only. Never published. |
| status | string(12), default `new` | `new`, `published`, `rejected`, `duplicate` |
| esports | boolean, nullable | Classifier's answer. Null: not classified. |
| suggested_topic | string(40), nullable | One of the six earlier topics (`Topics::EARLIER`), otherwise null. Not written since R9-06: see `suggested_topics` under "Release 9". |
| classifier_note | string(255), nullable | One short reason from the classifier. |
| classify_attempts | unsigned tinyint, default 0 | Stops after 3. |
| classified_at | timestamp, nullable | |
| publication_id | foreignId → publications, nullable, nullOnDelete | Set when published. |
| decided_by | foreignId → users, nullable, nullOnDelete | Set by R2-17. Kept when a membership ends (`AnonymizeMember::REFERENCES`); goes with the row 180 days after `decided_at`. |
| decided_at | timestamp, nullable | |
| found_at | timestamp | |

As built: the table has no `created_at` or `updated_at`; `found_at` has a default of now, so the other timestamps are nullable (MySQL and MariaDB trap, see `2026_11_27_000000_make_agreed_at_safe_on_mysql.php`). A work with no language is stored as `en`; the Database Lead corrects it when publishing. Indexes: `(source, source_id)` unique, `doi` unique, `(status, found_at)`, `decided_at`. A daily job deletes candidates 180 days after `decided_at`, so the queue does not grow forever; the publications keep `source` and `source_id`.

### database_log

Who did what in the Database tab. Ids and an action word only, like `member_admin_log`.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| actor_id | foreignId → users, nullable, nullOnDelete | Null for the scheduler. |
| action | string(24) | `published`, `rejected`, `undone`, `edited`, `hidden`, `shown`, `added`, `merged`, `imported` (R2-06: no actor, no entry, the detail is the number of entries created), `completed` (R2-27: the import filled an empty abstract or empty keywords of entries that were there already; no actor, no entry, the detail is the number of entries), `abstracts_loaded` (R2-27: `ern:load-abstracts` found abstracts; no actor, no entry, the detail is the number found), `literature_imported` (R9-09: no actor, no entry, the detail is the part and the numbers), `report_closed`, `list_changed`, `duplicate` (a found article that the database had already, R2-17) |
| publication_id | foreignId, nullable, nullOnDelete | |
| candidate_id | unsigned bigint, nullable | No foreign key, the candidate may be pruned. |
| detail | string(60), nullable | For example the kept id of a merge, or a count. Never free text from a person. |
| created_at | timestamp | |

Kept 2 years (R1-39).

### Values in `system_values` (no new table)

`db_fetch.<source>.last_success` (time), `db_fetch.<source>.last_error` (short text without addresses or keys), `db_fetch.<source>.failures` (count of days in a row), `db_fetch.<source>.last_found` (count), `db_fetch.<source>.last_attempt` (time of the last attempt, so a second run on the same day does not count a second failing day). `<source>` is `crossref`, `openalex` or `pubmed`. Only `App\Database\SearchStatus` reads and writes them (R2-16).

`system_values` also holds one note per import file after a green trial run (R1-92, no migration, `App\Members\TrialRun`): the key is `trial_run.` and the place of the file (such as `trial_run.imports/members.csv`), the value two SHA-256 checksums: one of the file and the version of the platform, one of what the rows lead to (row numbers and ids of members, people, entries or talks; for the kinds of membership also the present kind and honorary mark, R1-93). Nothing from the file and no id can be read in it. Written by the trial run, deleted by the next trial run of the same kind, by the import and by a restore.

`system_values` also holds, on staging only, what the button "Example data" made (R1-96, no migration, `App\ExampleData\ExampleData`): `example.conference`, `example.units`, `example.events` and `example.members`, each with the ids of the records, separated by commas, then `@` and the time of loading in seconds. "Remove" deletes a record only when its id stands there and its slug, title or address is still the one of the example data. It leaves the conference when it has a submission, when it or one of its sessions, slots, rooms, sponsors or abstracts was added or changed after loading, or when an abstract has a claim, an agreement or a teaching unit. It leaves a unit or an event that was changed after loading, a unit with a linked lecture or publication, and a member whose record was changed after loading, who got a role, or who stands on an attendance list, in a vote, on About Us or in a declared conflict. `ern:check-launch` refuses live while one of the keys exists, and while the conference, a unit, an event or a member of the example data is left over under its first name or address. A record that a tester renamed is theirs, and the check does not find it.

`system_values` also holds the keys of the encrypted backup copy (R1-34, no migration): `backup_copy_sent_at` and `backup_copy_sent_file` (the last successful send: ISO time and the copy's file name, which holds only a date), `backup_copy_send_problem` and `backup_copy_seal_problem` (a fixed word such as `sign-in` or `answer-502`, never a message), their `_at` times, and `backup_copy_cleanup_problem_at`. Never the address, user or password of the storage. Not kept across a restore: the restore brings back the values of the backup, which at worst causes one extra send.

`system_values` also holds the article check's keys (R2-18): `classifier.day` (UTC date of the count), `classifier.calls` (requests sent that day), `classifier.last_error` (one fixed text, never an answer, an address or a key), `classifier.last_run` (time). Only `App\Database\ClassifierStatus` reads and writes them. The check writes `esports`, `suggested_topics`, `classifier_note`, `classified_at` and `classify_attempts` of a candidate and nothing else. `suggested_topics` is filled only when the answer is esports.

`system_values` also holds five keys of the saved-search e-mails (R6-08, no migration): `digests_paused_at` (ISO time of the first refusal of a run that has not been followed by a sent e-mail), `digests_refused_user` and `digests_refused_runs` (the member whose e-mail the mail server refused for good, 550 to 554, and in how many runs in a row; numbers only). `digests_last_skipped` (R6-22): the member skipped last while nothing was sent since; it keeps a second one from being skipped. `digests_tried_at` (R6-22): the last refused try in that state; the next one is 15 minutes later, with the next member. Since R1-86 an e-mail that the mail server took but did not confirm sets the same values, except the count of refusals, and the time of the pause is emptied when nobody waits for an e-mail. Only `App\Database\SearchDigestSender` writes them.

### Code that connects it

- `App\Search\PublicationSearch` (interface), `App\Search\FulltextPublicationSearch` (MySQL, MATCH ... AGAINST in boolean mode), `App\Search\LikePublicationSearch` (SQLite, uses `App\Support\Like`). Bound by database driver in `AppServiceProvider`. Release 4 adds ERNC abstracts behind the same interface. Release 6 (R6-08) adds `addedBetween()` and `countAddedBetween()`: the published entries matching a search that were added after one time and up to and including another, newest first (the saved-search e-mail); both drivers share them, only the word search differs.
- `App\Search\PublicationQuery`: one validated value object for the search page, the saved searches and the feeds. URL parameters: `q`, `type`, `topic`, `years`, `oa`, `author`, `lang`, `theme`, `reviewed`, `sort`, `new`, `more`.
- `App\Database\Citation`: APA line and BibTeX entry, as `apa()` and `bibtex()` in `js/30-db.js`.
- `App\Database\ArticleSearch` (the nightly search, R2-16) and the commands `ern:find-new-articles` and `ern:prune-candidates`.
- `App\Database\Sources\{Crossref,OpenAlex,PubMed}`: the framework's HTTP client with timeouts and polite headers. `App\Database\Classifier` (R2-18): Haiku through the framework's HTTP client, no extra package.
- Gates: `manage-database` (Database Lead, Admin) for everything under `/admin/database`; `use-member-area` for everything under `/saved/*` that writes. Saved rows are always looked up through `$request->user()`, so another member's id answers 404.

## Release 3: Teaching library

Planned on 5 December 2026 by `/plan-release 3`. Seven new tables, no change to existing tables. All migrations run on SQLite and MySQL. Times in UTC, shown in the time zone of the series (Europe/Oslo) with the zone named.

### Overview

```
users ─┬─< lecture_proposals (user_id: a member's own proposal; owner_id: ERN owner) ──< proposal_feedback
       ├─(actor)─< teaching_log
       └─(draft_saved_by)─< teaching_units
lecture_series ──< series_lectures ──(proposal_id: draft, public_proposal_id: published)──> lecture_proposals
                         └── teaching_unit_id → teaching_units
lecture_proposals.lecture_series_id → lecture_series
teaching_units ──< teaching_unit_publication >── publications (release 2)
teaching_units.lecture_proposal_id → lecture_proposals
```

Personal data in this release:
- `lecture_proposals` holds name, e-mail address, expertise, availability, time zone, the proposal's texts, the speaker's permissions and materials.
- `proposal_feedback` holds the lecture team's words about a person's proposal.
- Slides files hold the speaker's own work.
- Actor ids in `teaching_log`.

Public by the speaker's choice: `teaching_units.speaker_line`, the transcript (the speaker's words), and `series_lectures.public_speaker`. No internet address and no browser data is stored anywhere (R1-37: the session table columns stay empty). Rate limits live in the cache only. A member's rows in `sessions` are deleted when the password is reset, changed, or "Sign out my other sessions" is used (R1-30, except the own session), and when the membership ends (R1-31).

### lecture_series

One autumn series. The dates and topics become public when the series is published. Speakers become public only with the program publication (see `series_lectures`).

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| year | smallint unsigned, unique | The address `/teaching/series/{year}/{n}` (open question 1). |
| schedule_note | string(120) | For example "Wednesdays, 16:00 (Oslo time), live on ERN Live". |
| timezone | string(64), default `Europe/Oslo` | The zone in which every lecture of the series is shown. |
| status | string(10), default `draft` | `draft` or `published`. |
| takes_proposals | boolean, default false | At most one series at a time. Its call dates appear on `/teaching/propose`. |
| call_closes_on | date, nullable | "Proposals: Until ..." |
| selection_period | string(60), nullable | "March 2027, all proposals together" |
| answer_by | date, nullable | "Your answer: By ..." |
| dates_agreed_by | string(60), nullable | "We agree a date with you by ..." |
| across_questions | text, nullable | "Across the series: questions for the essay", one per line, at most 10. |
| published_at | timestamp, nullable | |
| created_at, updated_at | timestamps | |

### series_lectures

One lecture date of a series. It holds a draft (the scheduled proposal) and a published copy (the `public_*` fields). Public pages read only the published copy.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| lecture_series_id | foreignId → lecture_series, cascadeOnDelete | |
| number | tinyint unsigned | Unique with `lecture_series_id`. "Lecture n of 6". |
| starts_at | dateTime | UTC. Entered and shown in the series time zone. A `dateTime`, not a `timestamp` (decided in R3-11): MySQL's TIMESTAMP ends in January 2038 and is converted through the session time zone, while a `dateTime` keeps the UTC value as written. |
| minutes | smallint unsigned, default 45 | |
| topic | string(200) | The title of an open slot ("Open slot: ..."). |
| topic_description | string(500), nullable | The one-line description. |
| questions | text, nullable | "Questions to discuss" for an open slot, one per line, at most 5. |
| proposal_id | foreignId → lecture_proposals, nullable, unique, nullOnDelete | The draft: which proposal is scheduled here. Added by the migration of R3-14. |
| public_proposal_id | foreignId → lecture_proposals, nullable, nullOnDelete | Who was listed at the last publication. Used to find speakers who are newly listed. Added by the migration of R3-14. |
| public_title, public_speaker, public_description, public_level | string(200), string(300), text, string(30), all nullable | Copied at "Publish the program". Empty means an open slot. |
| teaching_unit_id | foreignId → teaching_units, nullable, nullOnDelete | The unit made from this lecture. |
| created_at, updated_at | timestamps | |

Indexes: unique `(lecture_series_id, number)`, `starts_at`, `proposal_id` unique (one date per proposal).

### lecture_proposals (personal data)

A proposal from `/teaching/propose`, or one the lecture team entered by hand. Seen by its speaker (by the private link, or as a member) and by the lecture team.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| lecture_series_id | foreignId → lecture_series, nullable, nullOnDelete | The series that took proposals when it was sent. |
| user_id | foreignId → users, nullable, nullOnDelete | Set when a signed-in member proposes. Null means "not a member". |
| source | string(8), default `form` | `form` or `manual`. |
| publish_agreed_at | timestamp, nullable | When the speaker agreed that name, title and description are published (R3-34). Set by the public form when it stores the proposal. For `manual` it is set when the lecture team ticked the box. Existing `form` rows got `created_at`. Empty only for a `manual` row from before R3-34. |
| token_hash | char(64), unique | sha256 of the private link's token, for lookup. |
| title | string(200) | |
| description | text | At most 2,000 characters. |
| level | string(30) | `Bachelor`, `Master`, `Bachelor and Master`, `Doctoral`. |
| format | string(60) | One of the four formats in the mockup. |
| outcomes | text, nullable | At most 1,500. |
| name | string(150) | |
| email | string(255), index | Lower case. |
| expertise, materials_offer, support_wish | text, nullable | At most 1,500 each. |
| availability | string(200), nullable | |
| timezone_note | string(100), nullable | Free text ("Eastern Time"). |
| step | tinyint unsigned, default 0 | 0 to 7: Proposed, Under review, Selected, Scheduled, Materials in preparation, Ready for live delivery, Recording ready, Teaching unit published. |
| outcome | string(16), nullable | `needs_changes`, `declined`, `deferred`, `withdrawn`, `canceled`. |
| outcome_at | timestamp, nullable | Retention counts from here. |
| step_changed_at | timestamp, nullable | The last change of step or outcome (R3-26). Set by one `saving` hook on the model: when the proposal is made, and whenever `step` or `outcome` changes (next, back, outcome, reopen, revise, withdraw). A renewed link, a changed address, notes, owner, feedback, permissions and materials leave it alone. A changed or cleared draft program date of the proposal (R3-15) also restarts it. The retention rules "unchanged for 12 months" count from it. Deleting a unit whose materials were accepted moves it forward to the time of that acceptance (R3-35). |
| owner_id | foreignId → users, nullable, nullOnDelete | The "ERN owner". |
| internal_notes | text, nullable | Lecture team only. Never shown to the speaker, never in an e-mail or a data download. |
| perm_recording, perm_slides_share, perm_slides_adapt | boolean, default false | The speaker's answer in "My lectures" (open question 2). |
| permissions_at | timestamp, nullable | |
| permissions_text_version | string(16), nullable | The version of the permission wording the speaker agreed to (R3-27). |
| permissions_source | string(8), nullable | `online` (given in "My lectures") or `paper` (recorded by the lecture team on the unit and copied here). A unit made from the proposal takes it over (R3-36). |
| permission_withdrawn_at | timestamp, nullable | When the speaker last withdrew a permission online; then only an admin can put one back (R3-05). |
| slides_path | string(255), nullable | Private disk, `teaching/proposals/{id}/slides-<random>.<ext>`. |
| slides_ext | string(5), nullable | `pdf`, `pptx`, `odp`. |
| slides_uploaded_at | timestamp, nullable | |
| mat_reading, mat_questions, mat_activity | text, nullable | "Reading list", "Two questions to prepare", "An idea for the activity". At most 3,000 each. |
| mat_reading_at, mat_questions_at, mat_activity_at | timestamp, nullable | When the speaker last saved that text (R3-23). Set only when the text changed, also when it was cleared. |
| materials_changed_at, materials_sent_at, materials_accepted_at | timestamp, nullable | `materials_changed_at`: the last upload or text save. `materials_sent_at`: "Submit changes for review". `materials_accepted_at`: "Accept the changes" in the teaching library (R3-24); never earlier than `materials_sent_at`; emptied when the unit is deleted (R3-35), so that a new unit can take the materials. |
| created_at, updated_at | timestamps | |

Indexes: `token_hash` unique, `email`, `(step, outcome)`, `user_id`.

As built by R3-14: `token_hash` and `internal_notes` are hidden on the model, so they never leave it through an array or JSON. Nothing is fillable; the controller sets the fields by name. A proposal from the form is stored with the series that takes proposals (or none), `user_id` only for a signed-in member, `source` `form`, step 0, and the typed texts. Not stored: internet address, browser, the token, the honeypot value. Limits (3 an hour per network, 3 a day per address and per member, 30 a day across the site, and a flood guard of 20 posts an hour per network) live in the cache only, keyed (R1-37).

As built by R3-15 (no migration): "My lectures" writes only `outcome` and `outcome_at` (withdraw), and the seven texts of parts 1 and 3 plus `outcome` null, `outcome_at` null and `step` 1 (revision), inside a transaction on the locked row, with a `withdrawn` or `revised` line in `teaching_log` (actor: the member, or empty through the private link; never a title or a token). A member's proposals are found only through `user_id`.

As built by R3-16 (no migration): "Send me my link again" writes only `token_hash` (and `updated_at`) of the proposals with the typed address, never a request row. A renewed link does not restart any retention clock: R3-26 must count from `outcome_at`, `created_at` and the step dates, never from `updated_at`. "Download my data" lists a member's proposals (found by `user_id`) from a fixed list of fields; it leaves out the id, `token_hash`, `internal_notes`, the owner, `source`, the slides path and file, and who wrote each feedback.

As built by R3-18 (no migration): "Make a new private link" writes `token_hash` only. A changed name or address writes `name` and `email` (trimmed, address in lower case) and, for a new address, `token_hash`; `user_id` and the member's own account address stay as they are. Both write `link_renewed` and `contact_changed` lines with ids only (`link_renewed` has the detail `address` after an address change). Deleting a proposal (step 0 without an outcome, or Declined or Withdrawn) removes the row; `proposal_feedback` goes with it, `series_lectures.proposal_id`, `series_lectures.public_proposal_id` and `teaching_units.lecture_proposal_id` become empty, and the slides file that the row names is deleted after the commit, with the folder `teaching/proposals/{id}` when it is empty then (R1-92: after a restore it can hold later slides, which go after 60 days). The `proposal_deleted` line holds the id only.

As built by R3-19 (no migration): the feedback form writes one `proposal_feedback` row (`body`, `sent_by`, `created_at`; the same text as the newest row of that proposal is stored once) and a `feedback` line in `teaching_log` without text. The news e-mail writes nothing: no token, no log line, no stored failure flag.

As built by R3-22 (no migration): a speaker's save writes the three `perm_*` flags and, when something is given, `permissions_at` and `permissions_text_version`; when something is taken away, `permission_withdrawn_at` (never cleared). Giving needs step 3 or later and no outcome; taking away works at any step. When "The slides may be shared" is off afterwards, `slides_path`, `slides_ext` and `slides_uploaded_at` are emptied and the file is deleted after the commit. A linked unit follows (flags, source `online`, time, version, withdrawal time, slides files). The other way round, a change the lecture team records on a linked unit is copied to the proposal's flags, `permissions_at` and version, never to `permission_withdrawn_at`. Lock order: proposal, then unit. The `permissions` line holds ids, the three flags, `online`, the day and the version; the new action word `paper_notice` (detail `sent` or `failed`) records the e-mail of the lecture team's paper permission.

As built by R3-20 (no migration): a proposal added by hand writes the ten texts, `name` and `email` (trimmed, the address in lower case), `source` `manual`, `step` 0, 2 or 3, `lecture_series_id` from the form, `outcome` and `owner_id` empty, and `user_id` empty (it is never linked to a member account). `token_hash` is set by the same transaction that issues the private link. One `teaching_log` line `added` holds the actor, the proposal and the detail `at 1`, `at 3` or `at 4`. Nothing else is stored: no token, no internet address, no browser and not the choice "Send the speaker the link now". When R3-26 adds `step_changed_at`, `App\Teaching\ManualProposal::add` sets it too.

As built by R3-34 (one migration, `publish_agreed_at`, filled for `form` rows from `created_at`): the form of a proposal added by hand needs the ticked box "The speaker agreed that name, title and description are published." and stores the time. `ProgramPlan` does not copy a `manual` proposal with an empty `publish_agreed_at` into the public program (a `form` proposal always counts as agreed); the preview, the lecture list and the date page say "The speaker's agreement to publish is missing." The lock order is unchanged; the fingerprint reads only the publishable proposal. "Download my data" lists `agreed_to_publish_at`. The text of the permissions (`PermissionTexts::EFFECTS`) has four more sentences, with the version unchanged.

As built by R3-23 (one migration, `2026_12_18_120000_add_material_times_to_lecture_proposals`: the three `mat_*_at` columns): a scheduled speaker (step 3 or later, no outcome) writes `slides_path`, `slides_ext` and `slides_uploaded_at` (only while "The slides may be shared" is on), the three `mat_*` texts (trimmed, an empty text is stored as null, at most 3,000 characters, line breaks stored as one line feed) with their `_at` time, and `materials_changed_at` on every upload or text save. "Submit changes for review" writes `materials_sent_at` and one `materials_sent` line (actor: the member, or empty through the private link; the detail is the item words `slides reading questions activity` of what changed since the last send; never a text, a name or a path). An item is "sent" when its time is not later than `materials_sent_at`. `materials_accepted_at` and the step are never written by the speaker. The slides lie on the private disk at `teaching/proposals/{id}/slides-<40 random characters>.<pdf|pptx|odp>`; the extension comes from the content and the name the speaker's computer gave is stored nowhere. A replaced file is deleted after the commit. "Download my data" lists the three times and `sent_for_review_at` next to the texts, never the path.

As built by R3-21 (no migration): the draft program is `series_lectures.proposal_id` (unique): a proposal has at most one date, a date at most one proposal. It is set when a proposal moves to "Scheduled" (the earliest free future lecture of the proposal's own series, if any) or by the lecture team in the proposal ("Date": any future lecture of any series, or "No date"). It is freed on a step back from "Scheduled", on every outcome, and by "No date"; a reopened proposal does not get it back. A lecture that has started keeps its date. All changes run under the proposal's row lock, then the lectures' row locks (by id), with a conditional update so that two teams cannot take one date. "Publish the program" locks the series, then the proposals its lectures list (by id), then the lectures (by id), the same proposal-before-lectures order as the changes, and retries up to three times if InnoDB still picks it as a deadlock victim. It writes `public_title` (the proposal's title), `public_speaker` (its name only, no institution), `public_description`, `public_level` and `public_proposal_id` for every lecture that lies ahead and whose draft differs from the public copy, and clears all five for an open slot. Past lectures are read (for the preview) but never written, so their public copies stay, also after the proposal was deleted by rule (R3-26). Deleting a proposal (R3-18) first clears the public copy of the lectures ahead that still name it, so a stepped back and then deleted proposal leaves nothing public; a past lecture keeps its copy. A page fingerprint (sha256 of the draft of the lectures ahead) must match, or the publication is refused. One exception to "only publishing writes the public copy" (decided by Claude on 8 December 2026 in the safe direction, Tobi to confirm): when a proposal gets the outcome Withdrawn or Canceled, or a speaker withdraws, the public copy of the lectures ahead that list this proposal (`public_proposal_id`) is cleared at once, in the same transaction. New `teaching_log` word `date` (detail `<year> lecture <n>`, `cleared` or `public cleared`; never a title or a name). `program_published` holds the year and two counts. The listing e-mail (`ProposalNews` kind `listed`) is sent after the commit, once per newly listed proposal, and stores nothing.

As built by R3-24 (no migration): "Create the teaching unit" (`POST /admin/teaching/proposals/{id}/unit`, from step 4 "Materials in preparation", no outcome, no unit yet) locks the proposal, then its lecture (`series_lectures.proposal_id`), then writes one `teaching_units` row: `title` (the proposal's), `status` `draft`, `lecture_proposal_id` (unique, so the database refuses a second unit too), the three `permission_*` flags, `permission_withdrawn_at`, and, only when the speaker ever gave something (`permissions_at` set), `permissions_source` `online`, `permissions_at` and `permissions_text_version`. `speaker_line`, `topic` and `level` stay empty strings. The draft gets `title`, `speaker_line` (the proposal's `name`, no institution), `level` and `outcomes`; the proposal's `description` is not copied. The lecture's `teaching_unit_id` is set, also for a past lecture; a lecture that already points to another unit refuses the creation. "Accept the changes" (`POST /admin/teaching/units/{id}/accept`, with the time `materials_sent_at` as the page showed it) locks the proposal, then the unit, and writes: the draft key `from_speaker` (`{reading, questions, activity, accepted_at}`: the speaker's own words, `accepted_at` in Unix seconds; it is not a content field, so publishing never copies it, and publishing clears the draft and with it the key); the draft keys `slides_path` and `slides_ext` when the slides changed since the last acceptance (`slides_uploaded_at` later than `materials_accepted_at`) and both the proposal and the unit have "The slides may be shared"; and the proposal's `materials_accepted_at` (whole seconds, never before `materials_sent_at`). The slides file is COPIED (never moved) from `teaching/proposals/{id}/` to `teaching/units/{unit}/slides-<40 random characters>.<ext>`, and its type is read from the content again. A copy that is not committed is deleted. A draft-only file that the copy replaces is deleted after the commit (the published file stays until publishing). Accepting is refused while the speaker has changes saved after the last "Submit changes for review", while the proposal has an outcome, and when the page is out of date. `SpeakerMaterials` now stores a change at least one second after the last send and the last acceptance, and a send at least one second after the last acceptance, so that nothing shares a second with an acceptance. An item is "accepted" when it has not changed since `materials_accepted_at`. `from_speaker` stays in the draft until the unit is next published, the next acceptance replaces it, or the unit is deleted; it is never public, never in a log and never in the package. The copied slides file belongs to the unit and follows the unit's slides rules (deleted when both slide permissions are withdrawn, when replaced, or with the unit). The `teaching_log` lines are `unit_created` (detail `from proposal`), `permissions` (only when the proposal held a record), `draft_saved` and `materials_accepted` (detail: the item words `slides reading questions activity` that were accepted). "Download my data" lists `accepted_at` in `materials`.

### proposal_feedback (personal data)

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| lecture_proposal_id | foreignId → lecture_proposals, cascadeOnDelete | |
| body | text | At most 3,000. Read by the speaker in "My lectures". Never in an e-mail. |
| sent_by | foreignId → users, nullable, nullOnDelete | Shown in the admin area only. |
| created_at | timestamp | |

### teaching_units

A teaching unit. The published content lives in the columns. The editor works on `draft` until "Publish version 1.N" copies it into the columns. Permissions are not part of the draft: a change takes effect at once.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(90), unique | Made once from the title, at most 80 characters, `-2` and up on a clash. Never `guide`, `propose`, `my-lectures` or `series`: a reserved word or a taken address moves on to the next number. |
| title | string(250) | Never one of the two withheld ERNC26 talks (see below). |
| speaker_line | string(500) | As the abstracts' "by" line: names and institutions. |
| topic | string(60) | Free text. The library's topic filter lists the topics of public units. |
| level | string(30) | As in proposals. |
| prerequisites | string(200), default `None` | |
| brief_start, brief_purpose, brief_conclusion | string(600), nullable | "In brief": Starting point, Purpose, Conclusion. |
| outcomes, questions_before, questions_seminar | text, nullable | One item per line, at most 10 lines of 300 characters. |
| activity | text, nullable | At most 1,500. |
| recording_provider | string(8), nullable | `youtube` or `twitch`. |
| recording_id | string(32), nullable | The video id only, never a free web address. |
| recording_minutes | smallint unsigned, nullable | 1 to 180. The class plans are built from it. |
| chapters | json, nullable | `[[seconds, "title"], ...]`, at most 30, ascending. |
| recorded_on | date, nullable | |
| recorded_where | string(150), nullable | "at ERNC26", "Autumn series 2027". |
| transcript | mediumText, nullable | Normalized lines `m:ss text`, at most 150,000 characters. |
| transcript_checked | boolean, default false | "made automatically, not yet checked by a person" or "checked by a person". |
| slides_path | string(255), nullable | Private disk, `teaching/units/{id}/slides-<random>.<ext>`. |
| slides_ext | string(5), nullable | |
| permission_recording | boolean, default false | Without it the unit is never public. |
| permission_slides_share | boolean, default false | Slides go into the package only with it. |
| permission_slides_adapt | boolean, default false | "Teachers may adapt the slides for their teaching, with credit to me" (approved in R3-27, 21 December 2026). |
| permissions_at | timestamp, nullable | When the permissions were given. For source `paper` it is the date on the paper, at midnight in Oslo, stored in UTC (R3-05). |
| permissions_text_version | string(16), nullable | The version of the permission wording the speaker agreed to (R3-27). R3-05 stores `PermissionTexts::VERSION` (now `b-2026-12-21`; permissions recorded before 21 December 2026 keep `q2-2026-12-07`). |
| permission_withdrawn_at | timestamp, nullable | When the speaker last withdrew a permission online; then only an admin can put one back, with a paper date on a later day (R3-05). Set by R3-22 only. |
| permissions_source | string(8), nullable | `online` (given in "My lectures") or `paper`. Taking a permission away keeps source, date and version. |
| status | string(10), default `draft` | `draft`, `recording` (recording, transcript, reading list), `ready` (the whole unit). |
| version_minor | smallint unsigned, nullable | Null means never published. Shown as "1.N". |
| published_at | timestamp, nullable | "reviewed <Month Year>". |
| draft | json, nullable | Every content field above, plus `publication_ids` (the essential readings, in order) and the keys `slides_path` and `slides_ext` (R3-05): absent means the published slides stay, null means remove them when publishing, a path means a new file. R3-24 adds the key `from_speaker` (the speaker's three texts and the time of the acceptance), which is not a content field: publishing never copies it and clears it with the draft. The status is chosen when publishing and is not stored in the draft. |
| draft_saved_at | timestamp, nullable | Also guards against two people saving over each other. |
| draft_saved_by | foreignId → users, nullable, nullOnDelete | |
| lecture_proposal_id | foreignId → lecture_proposals, nullable, nullOnDelete | Added by the migration of R3-14. Unique: one unit per proposal. |
| conference_abstract_id | foreignId → conference_abstracts, nullable, unique, nullOnDelete | Added by the migration of R4-21 (unique index `teaching_units_conference_abstract_id_unique`; it also serves the foreign key on MariaDB). Outside the draft: set and removed in the editor at once, never published or versioned. See "teaching_units: new column" in release 4. |
| created_at, updated_at | timestamps | |

Indexes: `slug` unique, `(status, topic)`, `(status, level)`, `lecture_proposal_id` unique, `conference_abstract_id` unique.

Public means: `status` is `recording` or `ready`, `permission_recording` is true, and the title is not withheld (`TeachingUnit::scopePublic`). Release 4 adds `conference_abstract_id` (see "Release 4: Conference pages").

### teaching_unit_publication

The essential readings: `teaching_unit_id` (cascadeOnDelete), `publication_id` (cascadeOnDelete), `position` (smallint unsigned, default 0). Primary key `(teaching_unit_id, publication_id)`, plus an index on `publication_id` (the cascade and the move of rows look up by publication). R2-20 moves these rows to the publication that is kept when it merges duplicates. Hidden or merged publications are left out when shown.

### teaching_log

Who did what in the Teaching tab and in "My lectures". Ids and an action word only, like `database_log`.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| actor_id | foreignId → users, nullable, nullOnDelete | Null for a speaker using the private link, and for the scheduler. |
| action | string(24) | `unit_created`, `draft_saved`, `published`, `offline`, `permissions`, `unit_deleted`, `proposed`, `added`, `revised`, `withdrawn`, `step`, `outcome`, `reopened`, `owner`, `feedback`, `notes`, `link_renewed`, `contact_changed`, `date`, `series_changed`, `program_published`, `materials_sent`, `materials_accepted`, `proposal_deleted`, `deleted_by_rule`, `paper_notice`, `permissions_again`, `abstract_linked` |
| lecture_proposal_id | unsigned bigint, nullable | No foreign key, because proposals are deleted by rule. |
| teaching_unit_id | unsigned bigint, nullable | No foreign key, for the same reason. |
| detail | string(60), nullable | A step name, a version "1.3", a count, or `abstract <id>` / `removed` for `abstract_linked`. Never free text from a person. |
| created_at | timestamp | |

Indexes: `created_at` (the 2-year job), `(teaching_unit_id, created_at)` (the "Versions" list), `lecture_proposal_id`. The action words are at most 20 characters and are listed in `TeachingLog::ACTIONS`. R3-01 builds the table and the model and writes no line.

As built by R3-26 (one migration, `step_changed_at`, filled for existing rows from `updated_at`): the daily command `ern:delete-old-proposals` uses `App\Teaching\ProposalRetention` (all UTC, "due" means on or before the limit). Withdrawn, declined and canceled: 90 days after `outcome_at`. Deferred: 18 months after it. Needs changes: 12 months after it. No outcome and step 0 to 2: 12 months after `step_changed_at`. No outcome, step 3 or later: 12 months after the lecture date. With no lecture date: 12 months after `step_changed_at`, and only when no activity time (`permissions_at`, `permission_withdrawn_at`, `slides_uploaded_at`, `materials_changed_at`, `materials_sent_at`, `materials_accepted_at`, `mat_reading_at`, `mat_questions_at`, `mat_activity_at`) is newer than the limit and no teaching unit links to the proposal (this last rule comes from the table below, to be confirmed by Tobi). For every rule without an outcome (steps 0 to 2 as well), a lecture ahead on the published program that names the proposal in `public_proposal_id` keeps it, however old it is. Each proposal goes in its own transaction (lock order: proposal, lectures, unit) through `ProposalDeleter::remove()`, which the spam delete uses too: lecture dates ahead lose their public copy, past ones keep it, `from_speaker` leaves the draft of the linked unit, the unit and its permission record stay, feedback goes with the row, the slides it names after the commit. One `deleted_by_rule` line holds the count, only when something was deleted. When a membership ends, `lecture_proposals.user_id` is set empty (the proposal stays, the private link works).

### Retention (question 4, answered 2026-12-07)

| What | Deleted |
|---|---|
| Proposal withdrawn, declined or canceled | 90 days after `outcome_at`, by the daily job `ern:delete-old-proposals` |
| Proposal deferred to next autumn | 18 months after `outcome_at`, unless reopened |
| Proposal still at "Proposed" or "Under review", unchanged for 12 months | Then |
| Proposal at "Selected" (not yet scheduled), unchanged for 12 months | Then |
| Proposal marked "Needs changes" that the speaker never revised | 12 months after `outcome_at` |
| Proposal scheduled or later | 12 months after the date of its lecture (or 12 months after its last change, if no lecture) |
| The speaker's texts in a unit draft (`from_speaker`, R3-24) | Until the unit is next published, the next acceptance replaces them, or the unit is deleted. The copy of the slides in the unit's folder follows the unit's slides rules. |
| Feedback, the proposal's slides file | With the proposal. The slides file also goes when the speaker withdraws both slide permissions (security decision 9). |
| Teaching unit | Never by rule. "Take offline" hides it at once. An admin can delete it (page, readings, slides). |
| Permission record on the unit | As long as the unit exists (proof of consent). After its proposal is deleted, the speaker changes or withdraws a permission by writing to the lecture team. |
| Public program copy (`public_*`) | Stays when the proposal is deleted: it is what was published |
| teaching_log | Ids and action words only. Kept 2 years, like the other record tables (decided 7 December 2026, built by R1-39). |
| Encrypted backup copy, on the server (R1-34) | `ern-backup-<date>.sealed` beside the backups. Made every night with the backup. Other copies are deleted after 2 days, the newest stays. Leftovers of a killed run (an unsealed zip, a half-written file) are deleted after a day. The server cannot open them. |
| Encrypted backup copy, at the storage (R1-34) | Sent once a week to ERN's Koofr folder. After every successful send the server deletes its own copies there that are older than 30 days. Koofr keeps deleted files in its trash for 7 days, then deletes them for good (Tobi, 21 December 2026). If sending stops, the old copies stay until someone deletes them by hand. |
| Record of withdrawn permissions (files, R3-32), of take-downs on abstracts (`abstracts-YYYY-MM.txt`, R4-37) of deleted submissions (`submissions-YYYY-MM.txt`, R5-13) of stopped saved-search e-mails (`searches-YYYY-MM.txt`, R6-06) of press headlines an editor took down (`press-YYYY-MM.txt`, R6-04) and of objections to the atlas (`researchers-YYYY-MM.txt`, R9-14) | A month file is deleted by the nightly backup when its month ended more than 45 days ago (30 days of backups plus 15 days for the safety copies and the weekly off-site copy). |
| A proposal spam-deleted by the lecture team | At once |

Deleting a user sets `user_id`, `owner_id`, `sent_by` and `actor_id` to null. The proposal keeps its own name and address and follows the rules above.

### Code that connects it

- `App\Teaching\WithheldTalks::isWithheld(?string $title): bool`. It folds the title: symbols and superscript digits become spaces, full-width letters and ligatures become plain letters (Unicode form KC), invisible format characters are removed, accents become ASCII, the text goes to lower case, every run of characters that is not a letter or digit becomes one space, and "e sports" becomes "esports". It refuses when the folded title *starts with* "being an esports fan across borders" or "equality work in esports" (a whole word ends the phrase), so the full titles with their subtitles, other case, quotes, dashes and trademark signs are caught, and "Inequality Work in Esports" is not. It is a safety net: admins do not upload these videos. It is used by a `saving` listener on `TeachingUnit` (which throws `WithheldTalkException`, for the title and for the draft title), by the editor's validation, and by `scopePublic()` and `isPublic()` as a second guard. Release 4 uses it to hide only recordings, transcripts and teaching units on abstract pages, never the abstract itself. Built in R4-03, R4-10 and R4-21 (the unit editor refuses to link a withheld abstract; the unit page and the abstract page show the link only when both sides are public and neither title is withheld, through `App\Teaching\AbstractLink`): `ConferenceAbstract` refuses a recording, transcript, "in preparation" or agreement on a withheld title when saving (`WithheldTalks::RECORDING_MESSAGE`), and `showsRecording()` checks again when a page is built. It quotes `docs/DECISIONS.md` section 3. It reads titles only: a unit about one of these talks under a neutral title is not caught.
- Teaching units are never written past the model: no `saveQuietly`, `updateQuietly`, `withoutEvents` and no query-builder `insert`, `update` or `upsert` on `teaching_units` in `app/` (a test enforces it). Deleting is allowed, so a stray row can be removed.
- What later tasks must do with units: (1) every public read starts from `TeachingUnit::public()` (library list, filter values, counts, unit page, teacher guide, package, single files, series lecture links, calendar, feeds, sitemap, member overview, search); a unit reached through a relation is checked with `isPublic()`. (2) Public routes never use implicit route-model binding for `TeachingUnit`; they look up `TeachingUnit::public()->where('slug', $slug)->firstOrFail()`, so a withheld, draft, offline or unpermitted unit gives the same 404 as an unknown address. (3) Admin lists may show a withheld row so that an admin can delete it, marked with `WithheldTalks::MESSAGE`; it can never be saved or published. (4) Every public teaching page keeps a test that a withheld row written with a raw query is absent or gives 404. (5) Log lines never hold a title: `detail` holds a version, a step word or a count.
- `App\Teaching\TranscriptSearch` (R3-07): `words($query)` folds the query like the mockup's `trHtml` (small letters, no accents, split on non-letters and non-digits, one-letter words dropped, at most 10 words, query cut at 100 characters) and `filter($passages, $words)` says which passages hold every word. The unit page (`GET /teaching/{slug}`) reads only published columns of a `public()` unit and answers 404 for anything else.
- `App\Teaching\Lines`: `split`, `join` and `fits` for the line fields (one item per line, empty lines dropped, at most 10 lines of 300 characters).
- `App\Teaching\Recording` (R3-04): `parse($address)` accepts only `https://www.youtube.com/watch?v=`, `https://youtu.be/`, `https://www.youtube.com/live/` and `https://www.twitch.tv/videos/<digits>` (printable ASCII, no `\`, `%`, `#`, `@`, no decoding) and keeps provider and id only. `fromStored($provider, $id)` re-checks the id shape (11 characters `[A-Za-z0-9_-]` for YouTube, 1 to 12 digits for Twitch). `watchUrl($seconds)`, `embedUrl($seconds)` (the Twitch `parent` is the host of `config('app.url')`), `canonicalUrl()`.
- `App\Teaching\Chapters` (R3-04): `parse($text, $minutes)` gives a list of `[seconds, title]` (ascending, inside the length, at most 30, titles of at most 80 characters) or throws `TeachingInputException` with the message for the field. `format()` writes them back as lines. `isValidStored()` is the guard that publishing uses.
- `App\Teaching\Transcript` (R3-04): `parse($text)` reads WebVTT, SRT or `m:ss text` lines and returns normalized `m:ss text` lines (at most 150,000 characters, input at most 2,000,000). `passages($stored)` reads the stored form back into `[seconds, text]` for the unit page (R3-07).
- `App\Teaching\UnitDraft` (R3-02): the draft of a unit. `FIELDS` are the twelve content keys of the editor (title, speaker line, topic, level, prerequisites, the three "In brief" texts, outcomes, the two question lists, activity). `current()` gives the draft if there is one, otherwise the published columns. `merge()` starts from the existing draft, or from every content column when there is none, and overwrites only the keys the editor owns, so keys of later tasks (readings, recording, slides) stay. `stamp()` is `draft_saved_at` as Unix seconds; without a draft it is `-1 - version_minor`, or null for a unit that was never published (R3-35). A save refuses a form whose stamp differs from the stored one (read under a row lock) and keeps the stored time strictly increasing. A new unit has empty strings in `speaker_line`, `topic` and `level` (the columns are NOT NULL) and no draft.
- Rule for R3-06 and later (public pages): a public "changed" date and the sitemap use `published_at`, never `updated_at`, because saving a draft changes `updated_at`.
- Rules for R3-03 (publishing): copy only the draft keys that are present; require `speaker_line`, `topic` and `level` to be filled; clear `draft`, `draft_saved_at` and `draft_saved_by` together; refuse to publish when the stamp of the page differs from the stored one ("Someone else saved this draft in the meantime. Reload the page."). R3-04 adds its keys as `UnitDraft::RECORDING_KEYS` and to the "Recording" column of the list, and keeps the merge rule.
- Readings in the draft (R3-03): `publication_ids` is a list of publication ids, unique, in order, at most `UnitDraft::READINGS_MAX` (10). A unit without the key shows its published readings (`UnitDraft::readingIds()`), and the first save of a new draft starts from them. Only published publications can be added. The table `teaching_unit_publication` is written only by publishing (`sync` with positions 1 to n, in the same transaction), and only when the draft has the key. Publishing copies the keys of `UnitDraft::copyKeys()` (the model's fillable columns), never the slug, the status, the permissions, the version, the slides or the draft columns. The chosen status, the version, `published_at` and the cleared draft are set by `UnitPublisher`. Taking a unit offline sets `status` to `draft` and keeps the version, the draft and the readings. Log lines: `draft_saved` for each change to the readings, `published` and `offline` with the version "1.N" as detail.
- `App\Teaching\Recording`: parses a YouTube or Twitch address into provider and id, and gives `watchUrl($seconds)` and `embedUrl($seconds, $host)` (youtube-nocookie.com, player.twitch.tv).
- `App\Teaching\Chapters`, `App\Teaching\Transcript`: parse the editor's text (WebVTT, SRT or `m:ss` lines) and search passages.
- `App\Teaching\ClassPlan`: the 45, 60 and 90 minute plans of the mockup's `planFor`.
- `App\Teaching\Package`: the files of a unit, as text, and the zip through PHP's `ZipArchive` (extension `zip`, no Composer package).
- `App\Teaching\ProposalLink`: issues the 48-character token, stores only its hash, and finds a proposal by token with `hash_equals`. "Send me my link again" issues a new token; the old link stops working (security decision 9).
- Mail classes with HTML and plain text: `ProposalReceived`, `ProposalAdded`, `MyLecturesLink`, `ProposalNews`. They are fixed texts and repeat nothing a person typed. Only the first three carry the private link. `ProposalNews` carries none and renews nothing (decided by Tobi on 8 December 2026); every later news to a speaker is one more kind of it, also "your lecture is listed" (kind `listed`, R3-21). There is no `LectureListed` class.
- Gates: `manage-teaching` (lecture team, admin) for everything under `/admin/teaching`; `administer` to delete a unit; `use-member-area` for a member's own proposals under `/teaching/my-lectures`, always looked up through `$request->user()`; the private link for speakers without an account.
- `App\Calendar\EventCalendar` adds the lectures of published series (kind `Lecture`). `App\Admin\Attention` adds the teaching queues.

## Release 1: keeping periods (R1-39)

The command `ern:delete-old-logs` runs every day and once after every restore (so a restored backup does not bring expired lines back). One constant per table, "older than" means `created_at` before now minus the period:

| What | Period | Constant |
|---|---|---|
| `member_admin_log` | 2 years | `MemberAdminLog::KEEP_YEARS` |
| `database_log` | 2 years | `DatabaseLog::KEEP_YEARS` |
| `content_log` | 2 years | `ContentLog::KEEP_YEARS` |
| `teaching_log` | 2 years | `TeachingLog::KEEP_YEARS` |
| `team_sign_ins` | 90 days | `TeamSignIn::KEEP_DAYS` |
| technical log files `laravel-YYYY-MM-DD.log` | 14 days | `LOG_DAILY_DAYS` (config `logging.channels.daily.max_files`) |

Refused author claims (release 4, R4-35) are deleted by their own daily job `ern:delete-old-claims` 90 days after the decision; it also runs after a restore.

Agenda rows (release 4, R4-14) are deleted by their own daily job `ern:delete-old-agendas`, which also runs after a restore.

Submissions, their reviews and decisions (release 5) are deleted by their own daily job `ern:delete-old-submissions`, which also runs after a restore.

Profile photo files that no account names (a restore can leave them) are deleted by the daily job `ern:delete-unnamed-photos` once they are 60 days old, and slides that no lecture proposal and no teaching unit (published or in its draft) names by `ern:delete-leftover-slides`, also after 60 days (R1-59, R1-92). Both do nothing while there is not a single account. Press headlines (release 6) are deleted by their own daily job `ern:delete-old-press`, and the stop links of saved-search e-mails by `ern:delete-old-stop-links`; both also run after a restore.

The framework's daily log driver keeps the newest 14 files, not 14 days, so with rare errors a file could stay for months. The job therefore also deletes files of that name that are older than the days, in the configured log folder only (never `laravel.log`, never another file). `teaching_log` joined the job in release 3 (R3-01). Since R1-72 the job also deletes rows of `membership_decisions`: an approval 3 years after the membership ended, a refusal 3 years after it. Never touched by the job: `restore_role_differences`, `publication_reports`, the erasure list and the backups.

The Logs list (admin area, System, Logs, `/admin/system/logs/{log}`) is read-only and shows four lists: members, database, content and sign-ins, newest first, 50 a page. It shows the names of the people in the lines while their account exists, and "A member who has since left" afterwards. It never shows the network value of a sign-in.

## Release 8: General Assembly and board

Planned on 9 December 2026 by `/plan-release 8`. Binding rules: `docs/STATUTES.md` and `docs/DECISIONS.md` section 4 ("General Assembly", "Answers of 9 December 2026 (later in the day)", "Photos and the board list"). Nine new tables, new columns on `users` and `team_members`. All migrations run on SQLite, MySQL and MariaDB. Times in UTC, shown in the assembly's time zone with the zone named. Every new foreign key to `users` goes into `AnonymizeMember::REFERENCES` and every new `users` column into `CLEARED_COLUMNS` or `REPLACED_COLUMNS` (the test of R1-31 enforces it). Open questions 1 to 5 at the top of release 8 in `docs/BACKLOG.md` can still change the parts marked "(question n)".

### Overview

```
users ─┬─ membership_kind, honorary, invite_by_post, photo_path (new columns)
       ├─< team_members.user_id (a board entry linked to an account; term_from, term_until)
       ├─< member_mailings (created_by, sent_by) ──< member_mailing_failures (user_id)
       ├─< assembly_attendance (user_id, name copied)
       ├─< assembly_candidates (user_id, name copied)
       ├─< assembly_vote_exclusions (user_id)       deleted when the result is confirmed
       └─< assembly_voters (user_id)                 deleted when the result is confirmed
assemblies ──< assembly_votes ──< assembly_candidates
     │                  ├──< assembly_vote_exclusions
     │                  ├──< assembly_voters   (who has voted: never linked to a ballot)
     │                  └──< assembly_ballots  (what was voted: never linked to a person)
     └── invitation_mailing_id → member_mailings
```

Personal data in this release: the kind of membership and the honorary mark (association data, statutes § 4 (5)); the switch for invitations by post and its time; the profile photo; attendance lists with names (kept as long as the association exists, decided 9 December 2026); candidate names and their counts; who has voted (until the result is confirmed); members left out of a vote (until the result is confirmed); members an e-mail could not be addressed to (90 days). Never stored anywhere: what a member voted, linked to that member.

### users: new columns

| Column | Type | Notes |
|---|---|---|
| membership_kind | string(14), nullable | `ordinary` or `extraordinary`. Empty means "Not set": such a member cannot vote or stand as a candidate (question 2). Not fillable: only the admin form (R8-01), the approval (R8-01), the kinds file (R8-02), the member import (R8-02) and a confirmed vote (R8-16) set it. |
| honorary | boolean, default false | Honorary member (§ 4 (3), (4)). Does not change the kind. Set only by an admin. |
| invite_by_post | boolean, default false | "Send assembly invitations by post, not by e-mail" (§ 13 (4)). Set by the member in the profile or by an admin when the member excluded e-mail by letter. |
| invite_by_post_at | timestamp, nullable | When the switch was last turned on: the proof that the member expressly excluded e-mail. Emptied when it is turned off. |
| photo_path | string(255), nullable | Private disk, `photos/<40 random characters>.jpg`. Never the name the member's computer gave. |
| photo_updated_at | timestamp, nullable | |
| show_photo_on_about | boolean, default false | "Show my photo on About Us". Has an effect only while a board or volunteer entry is linked to the account (R8-18). |

As built by R8-03: the member export (Admin only) holds `email`, `membership_kind`, `honorary` and `invite_by_post` for approved members whose membership has not ended and who have not asked to end it. Never `pending_email`. There is no column for a requested end of membership. The file is streamed and never stored.

Who reads them: the member (profile, "Download my data"); admins (member page, member list, export). `membership_kind` and `honorary` are never shown in the directory or on a public page. The photo is shown to signed-in members wherever the member's name is shown in the member area (directory and researcher page, only when listed), and publicly on About Us only with `show_photo_on_about` and a linked entry.

When the membership ends (`AnonymizeMember`): all seven are cleared (`CLEARED_COLUMNS`); the photo file is deleted after the commit. After a restore, the reapplied anonymization clears the columns again; a photo file that is already gone is not an error. Backups keep the old values 30 days like every other column; the photo files are not in the database backup.

As built by R8-17: migration `2026_12_28_100000_add_photo_to_users` adds `photo_path`, `photo_updated_at` (explicitly nullable) and `show_photo_on_about` (no switch yet: R8-18). None is fillable; `photo_path` is hidden from the model's array and JSON and is the only one of the three in `User::DIRECTORY_COLUMNS`, only so that a page knows there is a photo (the path is never printed). `App\Members\ProfilePhoto` is the only writer: it cleans the upload with `App\Support\CleanImage` (JPEG or PNG by content, at most 5 MB and 4,000 by 4,000 pixels checked before decoding, turned upright from the EXIF orientation, centered square, 400 by 400, new JPEG without metadata), writes `photos/<40 random characters>.jpg` on the private `local` disk, then in one transaction with the member row locked sets the columns and, after the commit, deletes the old file. A path that does not match `photos/<40 letters or digits>.jpg` is never read or deleted. The photo is served only by `ProfilePhotoController` (own photo; a listed member's photo through `User::inDirectory()`). `AnonymizeMember` reads the path inside its transaction and deletes the file after the commit; a missing file or a disk error is logged by class only and never stops the ending. "Download my data" has `photo` (a `data:image/jpeg;base64,...` value, or empty) and `photo_updated_at`.

Log lines in `member_admin_log` (ids and words only, kept 2 years): `kind_set` (actor: the admin, or empty for the kinds file; member; detail `ordinary`, `extraordinary`, `not set`, or `ordinary vote:<id>` when applied from a result), `honorary_set`, `honorary_removed`, `by_post_on`, `by_post_off` (actor empty when the member switched it), `kinds_imported` (detail `rows:N`). As built by R8-01: `kind_set` is also written by the approval of an application (actor: the admin, member: the new member, detail the kind); the card on the member page writes `kind_set` only when the kind changed, and `honorary_set` or `honorary_removed` only when the mark changed. `AnonymizeMember` sets `honorary` to `false` (the column is not nullable) and `membership_kind` to empty. As built by R8-02: `ern:import-membership-kinds` (live only, file `imports/membership-kinds.csv`, columns `email`, `kind`, optional `honorary`) sets `membership_kind` and `honorary` of approved members whose membership has not ended, in one transaction with the row locked, and writes `kind_set` and `honorary_set` or `honorary_removed` (actor empty, only for what changed) and one `kinds_imported` (detail `rows:N` = rows applied). An empty `honorary` cell means no, a missing column leaves the mark. The member import (R1-19) accepts the same two columns for new members and writes `kind_set` and `honorary_set` for them; members skipped as "already on the platform" keep what they have. No new table or column. As built by R8-04: `by_post_on` and `by_post_off` are written only when the switch changed (actor empty when the member switched it in the profile, the admin otherwise; no detail); the time is set only when the switch goes from off to on, so saving the profile again keeps the first time, and it is emptied when the switch goes off. `AnonymizeMember` sets `invite_by_post` to `false` and `invite_by_post_at` to empty.

As built by R8-16: no new column. The admin member page (card "Kind of membership") reads "Ordinary member since <date>, by the General Assembly of <date>." from the latest `assembly_votes` row of topic `make_ordinary` with `applied_at` for this member (`subject_user_id`), only while the kind is `ordinary` now and no later `kind_set` line for the member has another detail than `ordinary vote:<id>` (an admin changed the kind by hand since). Dates in the assembly's time zone. Nothing is added to the member's own profile.

### team_members: new columns (About Us)

| Column | Type | Notes |
|---|---|---|
| user_id | foreignId → users, nullable, nullOnDelete | The linked account. While linked, About Us shows the profile's name and institution and, with `show_photo_on_about`, the photo, and links to the researcher page for signed-in members when the member is listed. The typed `name` is kept as a copy, refreshed on every save and by "Update the board list". |
| term_from | date, nullable | Start of the term. |
| term_until | date, nullable | End of the term. A board entry whose `term_until` lies before today shows under "Former board members" with the years ("Board member 2024 to 2026"). |

When the membership of a linked member ends (question 5, recommended answer): the entry is unlinked (`user_id` empty), an open term ends on the day of ending (§ 9 (2)), the `name` copy and the years stay, the affiliation is emptied and no photo is shown. `AnonymizeMember::REFERENCES`: `team_members.user_id` => `unlink`. A linked volunteer entry (group `governance`) is deleted instead, with one content log line `deleted` and no actor (ids only), also after a restore (as built by R8-33). Changes are logged in `content_log` (kind `person`) as before.

As built by R8-18: migration `2026_12_29_100000_add_user_id_to_team_members` adds only `user_id`. It is not fillable: only `LinkTeamMember` (editor action, content log `linked` and `unlinked`, ids only) and `AnonymizeMember` set it. Linking empties `affiliation`, sets `name` to the account's full name and locks the member row before the entry row. While linked, `name` is refreshed from the account on every save and the posted name and institution are ignored; About Us reads the name and the institution live from the profile and shows the photo only with `users.show_photo_on_about` and a stored file. Only a current member can be linked (`MailingRecipients::query()`); one account may be linked to more than one entry. On unlinking by an editor, `show_photo_on_about` goes off when no other entry is linked. When the membership ends, every linked entry gets the member's current full name as `name`, `affiliation` null and `user_id` null, with one content log line `unlinked` (no actor) per entry; `AnonymizeMember::REFERENCES` has `team_members.user_id` => `unlink`. Changed by R8-33: this applies to board entries; a linked volunteer entry is deleted (content log `deleted`, no actor).

As built by R8-19: migration `2026_12_30_100000_add_terms_to_team_members` adds `term_from` and `term_until` (`date`, nullable, after `position`; SQLite, MySQL and MariaDB). Both are fillable and validated (`Y-m-d`, from 2000-01-01 to 2100-12-31, the end not before the start); they work on a linked entry too, because the term belongs to the entry. `term_until` is the last day in office. "Today" is the date in `ern.event_timezone` (Europe/Berlin), set in one place (`TeamMember::today()`): an entry whose term ends on day D shows under "Board Members" on D and under "Former ERN Board Members" from D+1. Only board entries are split; the terms of volunteers are stored and ignored. The former list shows "<name>, Board member 2024 to 2026" (one year when both are the same, "until 2026" without a start), newest end first, with no institution, photo or link; the photo address answers 404 once a board term has ended. When a membership ends, `AnonymizeMember` sets `term_until` of every linked board entry that is open (or ends later) to the day of ending in the event time zone; an earlier end stays, and a reapply after a restore with the original day gives the same date. The warning on the admin member page counts open terms only. No seeder change: `ContentSeeder` runs on the live site and holds no people.

### member_mailings (an e-mail to all members)

One message to all approved members (DECISIONS: "an admin can e-mail one message to all approved members"), or the invitation of an assembly. No address is stored: the recipients are read from `users` at sending time.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| kind | string(10) | `general` or `invitation` |
| assembly_id | foreignId → assemblies, nullable, **unique**, nullOnDelete | Set for `invitation`. Unique: a second invitation of the same assembly is impossible in the database too (several empty values are allowed). |
| subject | string(150) | Typed by the admin (`general`); fixed for `invitation`. |
| body | text | At most 10,000 characters, Markdown with raw HTML off. For `invitation` the board's optional words; the fixed parts come from the assembly. |
| status | string(10), default `draft` | `draft`, `waiting`, `sending`, `paused`, `sent`, `canceled` |
| created_by, sent_by | foreignId → users, nullable, nullOnDelete | `REFERENCES`: `keep`. |
| started_at, finished_at | timestamp, nullable | `started_at` is the day an invitation counts as sent (§ 13 (4)). |
| cursor_user_id | unsigned bigint, default 0 | The last member id handled. Sending goes on above it. |
| recipients_count | unsigned int, nullable | Members to receive it when sending started. |
| sent_count, failed_count, by_post_count | unsigned int, default 0 | `by_post_count`: members left out because of `invite_by_post` (invitations only). |
| pause_reason | string(20), nullable | A fixed word: `mail-server`, `unconfirmed` (an e-mail without an answer directly after another member who was listed, next try after an hour, R1-86), `limit`. Never an error text. |
| paused_at | timestamp, nullable | When the current pause began (R8-06). |
| refused_runs | tinyint unsigned, default 0 | How many runs in a row the mail server refused the same member (R8-06). |
| refused_user_id | unsigned bigint, nullable, no foreign key | The member these refusals are about. `REFERENCES`: `unlink`; listed in `WITHOUT_FOREIGN_KEY`. |
| created_at, updated_at | timestamps | |

At most one mailing is `sending` or `paused` at a time; others wait. Who reads and writes: admins (gate `manage-members`), and the sending command. Members never see this table.

Kept: `general` mailings 2 years after `finished_at` (or after `created_at` for drafts and canceled ones), deleted by the daily job of R8-06; `invitation` mailings as long as their assembly (the proof of the calling). Decided by Tobi on 26 December 2026.

As built by R8-05: the table has every column above except `assembly_id`. R8-08 adds it together with `assemblies.invitation_mailing_id` (the two keys point at each other, so one migration adds both). The timestamp columns are explicitly nullable (MySQL and MariaDB). Written only by R8-05: `kind` `general`, `status` `draft`, `subject`, `body`, `created_by`; the other columns wait for R8-06. A draft can be changed and deleted; any other status is read-only. A mailing of kind `invitation` is never shown or changed on the e-mail pages of R8-05. The recipients are chosen in one class, `App\Members\MailingRecipients`: approved members whose membership has not ended and who have not sent "End my membership" (decided by Tobi, 9 December 2026, the same rule as the export). `created_by` and `sent_by` are in `AnonymizeMember::REFERENCES` as `keep`.

As built by R8-06: two more columns, `paused_at` (timestamp, nullable: when the current pause began, set only if empty, cleared on the next success) and `refused_runs` (unsigned tiny int, default 0: how many runs in a row the mail server refused the address of the same member, SMTP 550 to 554 since R8-39; the third time the member gets a failure row and sending goes on, but when the answer does not name the address (an enhanced code 5.1.x other than 5.1.0, 5.1.7 and 5.1.8, or 5.2.1, with 550, 551 or 553) never for two members in a row: then sending stays paused, because our own e-mails may be blocked; any other outcome sets it to 0) and `refused_user_id` (unsigned big int, nullable, no foreign key: the member that count belongs to; another member starts the count at one; both `refused_user_id` and `refused_runs` are emptied when that member's membership ends (R8-33), the cursor stays). Written by "Send to all members" (`status` `waiting`, `sent_by`, `started_at`, `recipients_count`), by the job `ern:send-member-mailings` (every minute, one mailing at a time, oldest `started_at` first, at most 40 e-mails a run, 1 second apart: `sent_count`, `failed_count`, `cursor_user_id`, `status`, `pause_reason` `mail-server`, `paused_at`, `finished_at`) and by "Stop sending" (`canceled`, `finished_at`). The cursor is the id of the last member handled: the next recipient is the first one in `MailingRecipients::query()` with a higher id, read fresh for every e-mail under the row lock, so a member approved above the cursor during sending gets the e-mail and one below does not. Failure counts and the cursor change in the same commit as the e-mail was sent. A backup restore sets every `waiting`, `sending` or `paused` mailing to `canceled` (the cursor of the backup is out of date). Kept: `ern:delete-old-mailings` (daily) deletes `general` mailings that are not going out 2 years after `finished_at` (or `created_at`) and the failure rows of `general` mailings 90 days after `finished_at`; it never touches a mailing that is going out.

**For R8-08 (invitations):** failure rows of an invitation are kept until 90 days after the assembly date, not 90 days after sending (Tobi, 9 December 2026), because the list "Invite in writing" needs them. `ern:delete-old-mailings` leaves every row of kind `invitation` alone, mailings and failure rows; R8-08 adds its own rule there.

As built by R8-08: migration `2026_12_24_100000_link_assemblies_and_invitations` adds `member_mailings.assembly_id` (unique), `assemblies.invitation_mailing_id` and `member_mailing_failures.reason` (below). "Send the invitation" (`POST /admin/assembly/{id}/invite`) creates one `invitation` mailing in one transaction with the assembly row locked: `subject` is fixed then as "Invitation: <title> on <date>" (the title is cut if the subject would pass 150 characters) and `body` is the board's words at that moment (an empty string if none), so a later change of the title or the words (still allowed) never changes what members get; the rest of the e-mail comes from the assembly's locked fields. `recipients_count` is the number of members who get it by e-mail (`MailingRecipients::byEmail()`); members with `invite_by_post` are not in it. `started_at` is the day the invitation counts as sent. The sending job takes an `invitation` before any `general` mailing, so at most one mailing sends at a time per kind (the line above, "at most one is `sending` or `paused`", means one per kind). A member with the post switch on at the moment of their turn gets no e-mail: a failure row with reason `by_post` and `by_post_count` + 1. `failed_count` counts reason `unusable` only. If the assembly is canceled, the mailing is stopped in the same transaction (the same fields as "Stop sending", `MemberMailing::stopValues()`, log line `mailing_canceled`). A backup restore stops it too, and the assembly page then says so. Log lines: `assembly_invited` (actor, detail `assembly:<id> mailing:<id>`) and `invitation_sent` (detail `mailing:<id> sent:<n> post:<k>`). No title, no address in any line. `ern:delete-old-mailings` never deletes an `invitation` mailing; it deletes the failure rows of an invitation 90 days after the assembly's `starts_at` (never while the mailing is going out).

### member_mailing_failures (personal data)

`mailing_id` (foreignId, cascadeOnDelete), `user_id` (foreignId → users, cascadeOnDelete); primary key both; `reason` (string(8), default `unusable`, R8-08). A member whose address the mail library refused as unusable (never a temporary refusal of the mail server: then sending pauses and tries again). Shown to admins by name on the mailing page and, for an invitation, in the list "Invite in writing". Deleted 90 days after the mailing's `finished_at` (an invitation: 90 days after the assembly date, R8-08). `REFERENCES`: `delete`. As built by R8-05: the table exists. As built by R8-06: the sending job writes a row when the mail library refuses an address as unusable, or the mail server refuses it for good in 3 runs in a row (a row is written once, `insertOrIgnore`); the pages show the names, never an address. `AnonymizeMember` also deletes the member's rows in the same transaction, and the key cascades when a mailing is deleted.

As built by R8-08: one more column, `reason` (string(8), default `unusable`): `unusable` (the address could not be used, the R8-06 meaning, shown on the page of an ordinary e-mail) or `missed` (R8-39, invitations only: the member's request to end the membership was open when the e-mails went out and was marked as handled later; written by `App\Members\MissedInvitations`) or `by_post` (invitations only: the member was left out because of the post switch at the moment their turn came). This is a deliberate addition to the plan, in the safe direction: without it the list "Invite in writing" could only show the switch as it is now, and a member who was skipped and then switched it off again would never be invited at all. The list shows all reasons per assembly, by name only. The page of an ordinary e-mail reads reason `unusable` only.

### assemblies

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| title | string(150) | "General Assembly 2027" |
| format | string(10) | `in_person`, `hybrid`, `online` (§ 13 (6): the board decides) |
| starts_at | dateTime | UTC. A `dateTime`, not a `timestamp` (as `series_lectures.starts_at`). |
| timezone | string(64), default `Europe/Berlin` | |
| place | string(300), nullable | Required for `in_person` and `hybrid`. |
| video_link | string(500), nullable | `https://` only. Required for `hybrid` and `online`. Named in the invitation e-mail (§ 13 (5) names the place) and on the members' page; never on a public page. |
| agenda | text | One item per line, at most 30 lines of 300 characters. |
| names_statutes, names_dissolution, names_merger, names_legal_form | boolean, default false | The agenda names a change of the statutes, the dissolution, a merger or split, a change of legal form (§ 13 (5)). A vote on such a topic can only be made when the box was ticked before the invitation went out. |
| board_message | text, nullable | Optional words of the board in the invitation, at most 3,000. |
| status | string(10), default `draft` | `draft`, `invited`, `open`, `ended`, `canceled` |
| invitation_mailing_id | foreignId → member_mailings, nullable, nullOnDelete | |
| opened_at, ended_at | timestamp, nullable | "Start the assembly", "End the assembly". |
| chair_name, minute_taker_name | string(150), nullable | Typed for the record (§ 15 (6)). |
| minutes_path | string(255), nullable | The signed minutes as PDF, private disk `assemblies/{id}/minutes-<random>.pdf`. |
| minutes_uploaded_at | timestamp, nullable | |
| created_by | foreignId → users, nullable, nullOnDelete | `REFERENCES`: `keep`. |
| created_at, updated_at | timestamps | |

As built by R8-07: the table has every column above except `invitation_mailing_id`. As built by R8-08: that column is added together with `member_mailings.assembly_id` (the two keys point at each other, so one migration adds both); "Send the invitation" sets `status` `invited` and `invitation_mailing_id` in one step. The timestamp columns are explicitly nullable (MySQL and MariaDB). `assemblies.created_by` is in `AnonymizeMember::REFERENCES` as `keep`. Log lines `assembly_created` and `assembly_canceled` in `member_admin_log` (detail `assembly:<id>`, no title). As built by R8-09: no new column and no new reader of personal data. Members (approved, any kind) read the rows with status `invited`, `open` and `ended` through the one scope `Assembly::scopeVisibleToMembers()`; a draft and a canceled assembly are never read for members. The slug `assemblies` is reserved for member pages and a migration renames a member who had it to `assemblies-N`.

As built by R8-15: no new column on this table. `chair_name` and `minute_taker_name` are typed on the assembly page (invited, open or ended; one line, plain text, at most 150 characters, empty saved as null; no log line, like the title). `minutes_path` is `assemblies/{id}/minutes-<40 letters or digits>.pdf` on the private `local` disk, written only by `App\Assembly\SignedMinutes` (type judged by content, at most 10 MB, the uploaded name is never kept); in one transaction with the assembly row locked and the status `ended` read inside the lock the row gets the new path and `minutes_uploaded_at` (UTC) and the log line `minutes_uploaded` (actor, detail `assembly:<id>`); the old file is deleted after the commit, and only if its path matches the pattern for this assembly. A path that does not match is never read or deleted. The file is not in the database backup (decided 12 December 2026): after a restore the row may point to a missing file, and the pages then say "The signed minutes follow." (members) or "The file is missing. Upload the signed minutes again." (admins).

After the invitation went out, date, time, format, place, video link, agenda and the four topic boxes are locked. Only a `draft` can be deleted; a later assembly can only be canceled. Readers: admins (gate `run-assembly`); approved members from `invited` on (never a draft or a canceled one); guests never. Kept as long as the association exists (decided 9 December 2026).

### assembly_attendance (personal data, part of the minutes)

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| assembly_id | foreignId → assemblies, cascadeOnDelete | |
| user_id | foreignId → users, nullable, nullOnDelete | Unique with `assembly_id`. `REFERENCES`: `unlink`. |
| name | string(250) | Copied from the account at check-in: the minutes keep the name after the membership ends (§ 15 (6), decided 9 December 2026). |
| kind | string(14), nullable | The kind at check-in, copied, for "N ordinary and M extraordinary members present". |
| checked_in_at | timestamp, nullable in the database, always set by the code | |
| left_at | timestamp, nullable | "I am leaving the assembly", or an admin removed the member. Coming back clears it. |
| added_by | foreignId → users, nullable, nullOnDelete | Empty when the member checked in. `REFERENCES`: `keep`. |
| removed_by | foreignId → users, nullable, nullOnDelete | R8-15: the admin who pressed "Remove". Cleared by the next check-in. `REFERENCES`: `keep`. |

Written only while the assembly is `open`: by the member ("I am present", "I am leaving the assembly", question 3) and by an admin ("Add a member", "Remove"). Readers: admins, and approved members once the assembly has ended (names and numbers, § 15 (7)). Kept as long as the association exists. In "Download my data": the assemblies the member attended. The attendance times say nothing about a ballot, because ballots have no time.

As built by R8-10: migration `2026_12_26_100000_create_assembly_attendance_table` has exactly the columns above, with a unique key on `assembly_id` and `user_id`; `checked_in_at` is explicitly nullable in the schema (MySQL and MariaDB) and always set by the code. Written only by `App\Assembly\Attendance`, in a transaction with the assembly row locked and the status read inside the lock. Check-in creates the row, or for an existing row clears `left_at`, copies name and kind again, sets `added_by` (the admin, or empty for the member) and keeps the first `checked_in_at`. "I am leaving the assembly" and "Remove" set `left_at`; no row is deleted. Only current members are put on the list (approved, not ended, no "End my membership"). `AnonymizeMember` empties `user_id` and keeps name and kind. `AssemblyAttendance::present()` (`left_at` empty, `user_id` set) is what R8-11's `Eligibility` uses. Log lines `assembly_opened`, `assembly_ended` (actor, detail `assembly:<id>`), `attendance_added`, `attendance_removed` (actor, member, detail `assembly:<id>`). `PageState` counts the rows present and the rows left, never names. "Download my data" has `assemblies_attended`: assembly title, date, `checked_in_at`, `left_at` and a yes or no for "added by an admin".

As built by R8-15: migration `2026_12_31_100000_add_removed_by_to_assembly_attendance` adds `removed_by` (foreign key to `users`, nullable, null on delete, after `added_by`). `Attendance::leave()` sets it only when an admin removes (the member's own "I am leaving the assembly" leaves it empty); every check-in, by the member or an admin, sets it to empty again. The record (`App\Assembly\AssemblyRecord`) counts every row of the assembly whose `removed_by` is empty, whatever `user_id` is, so a member who left ERN later (`user_id` empty) stays in the count and the names; `AssemblyAttendance::present()` is not used for it. Rows with `removed_by` set appear on the admin's result sheet only, in a separate list. The admin who removed stays as an id if the account is anonymized.

### assembly_votes

One question or one election.

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| assembly_id | foreignId → assemblies, cascadeOnDelete | |
| position | smallint unsigned | Order on the page. |
| kind | string(10) | `question` or `election` |
| topic | string(16) | `general`, `discharge` (Discharge of the board, simple majority, R8-36), `statutes`, `dissolution`, `merger`, `legal_form`, `expulsion`, `honorary`, `make_ordinary`, `election`. A `question` with topic `election` is an unopposed election (R8-31): only opening a one-candidate, one-place election makes it; the question form can never set it. |
| title | string(300) | The wording of the question, or the office ("Board", "Auditor"). Shown to members; never names candidates. |
| places | tinyint unsigned, nullable | Elections only: places to fill and votes per voter, 1 to 9 (§ 9 (1), § 15 (1); question 4). An unopposed election keeps 1. |
| board_part | string(8), nullable | Elections only (R8-37): what the election is for in the board election of two steps: `whole` (at least two places), `chair1` or `chair2` (one place each), empty for "Not for the board". Set on the election form while the vote is a draft, never changed after it; a question always stores empty. An unopposed election (a question after opening) keeps it. Only "Update the board list" (preselect) and the warning on the draft of a chair election read it; counting never does. |
| majority | string(16) | `simple` (more than 50% of the votes cast) or `three_quarters` (`statutes`, `dissolution`, `merger`, `legal_form`, § 15 (5)). Set from the topic, never typed. |
| subject_user_id | foreignId → users, nullable, nullOnDelete | The member the vote is about (`expulsion`, `honorary`, `make_ordinary`). Left out of the vote (§ 7 (6), § 4 (4)). `REFERENCES`: `unlink`. |
| status | string(10), default `draft` | `draft`, `open`, `closed`, `confirmed`, `canceled` |
| opened_at, closed_at, confirmed_at | timestamp, nullable | |
| opened_by, closed_by, confirmed_by | foreignId → users, nullable, nullOnDelete | `REFERENCES`: `keep`. |
| present_count | smallint unsigned, nullable | Ordinary members present and not left out, at closing, plus members with a voter row in this vote who are no longer among them (they voted and then left). |
| present_all_count, present_ordinary_count | int unsigned, nullable | Dissolution votes only (R8-38), at closing: current members on the attendance list (all, and ordinary). Empty for every other topic and for a vote closed before R8-38. |
| members_count, ordinary_members_count | int unsigned, nullable | Dissolution votes only (R8-38), at closing: current members of ERN (all, and ordinary). |
| ballots_count | smallint unsigned, nullable | At closing. Always equals the count of `assembly_voters` at that moment (checked). |
| yes_count, no_count, abstain_count | smallint unsigned, nullable | Questions, at closing. |
| empty_count | smallint unsigned, nullable | Elections: ballots without a name ("Abstain"). |
| passed | boolean, nullable | Questions: the rule of `majority` on yes and no (abstentions not cast). |
| applied_at | timestamp, nullable | `make_ordinary`: when an admin changed the member's kind from the result (R8-16). |
| applied_by | foreignId → users, nullable, nullOnDelete | `REFERENCES`: `keep`. |
| created_at, updated_at | timestamps | Casting a ballot never writes this row, so `updated_at` says nothing about when anyone voted. |

Kept as long as the association exists. Readers: admins; approved members see a vote while it is open (wording and, for an election, the candidates, question 1) and its result once it is closed.

### assembly_candidates

| Column | Type | Notes |
|---|---|---|
| id | bigint | |
| vote_id | foreignId → assembly_votes, cascadeOnDelete | |
| user_id | foreignId → users, nullable, nullOnDelete | Only an approved ordinary member can be added (§ 9 (2)). Unique with `vote_id`. `REFERENCES`: `unlink`. |
| name | string(250) | Copied when added; the result keeps it (§ 15 (6): who was elected, the exact result). |
| position | tinyint unsigned | Order on the ballot: alphabetical by last name. |
| votes | smallint unsigned, nullable | At closing. |
| rank | tinyint unsigned, nullable | 1 for the most votes. Equal votes share a rank. |
| outcome | string(12), nullable | `elected`, `tie`, `not_elected` (question 4). For an unopposed election: `elected` (rank 1) when the question passed, otherwise `not_elected`; `votes` holds the Yes count (R8-31). |
| accepted_at | timestamp, nullable | The admin records that the elected person accepted (§ 15 (6)). |

Kept as long as the association exists. Never on a public page and never in an e-mail (question 1). After "Update the board list" (R8-20) the elected appear on About Us as the board, which is the published result.

### assembly_vote_exclusions

`vote_id` (foreignId, cascadeOnDelete), `user_id` (foreignId → users, cascadeOnDelete), `board` (boolean, default false, written when a discharge vote opens, R8-36); primary key `vote_id` and `user_id`. Members left out of one vote besides the subject: an admin may add them (for example if the board decides, in the statutes check R8-24, that board members do not vote on their own discharge). Deleted when the result is confirmed or the vote canceled; the vote keeps only `present_count`. `REFERENCES`: `keep` (deleted with the confirmation).

### Secret ballots: assembly_voters and assembly_ballots

Statutes § 15 (2) and DECISIONS: the platform records that someone voted, never what they voted, and nobody can link a ballot to a person. Two tables that share nothing but the vote id:

`assembly_voters` (who has voted, personal data)

| Column | Type | Notes |
|---|---|---|
| vote_id | foreignId → assembly_votes, cascadeOnDelete | |
| user_id | foreignId → users, cascadeOnDelete | |

Primary key `(vote_id, user_id)`. No id, no timestamps. The key stops a second vote, also from two open tabs at once. `REFERENCES`: `keep` (the rows go with the confirmation).

`assembly_ballots` (what was voted, anonymous)

| Column | Type | Notes |
|---|---|---|
| id | char(32), primary key | 16 bytes from `random_bytes()`, as hex. Never an auto-increment number, never a time-ordered id. |
| vote_id | foreignId → assembly_votes, cascadeOnDelete | Index. |
| answer | string(8), nullable | Questions: `yes`, `no`, `abstain`. |
| choices | string(120), nullable | Elections: the chosen candidate ids, sorted ascending, comma-separated; empty text for "Abstain". Sorted, so the order of ticking is not kept. |

No user id, no session id, no network value, no timestamp of any kind.

The design, and why:

1. **No shared key.** The two tables have no column in common except `vote_id`. Nothing in a ballot names, hashes or encodes a person or a session.
2. **No time.** Neither table has a time column, and casting does not touch `assembly_votes` (no counter, no `updated_at`), so no stored time can pair a voter with a ballot.
3. **No order.** `assembly_voters` has no id; on MariaDB and MySQL (InnoDB) its rows are stored in primary key order, that is by member id, not by the order of voting. `assembly_ballots` has a random primary key, so its rows are stored and read in random order. Laravel's `HasUuids` and `Str::orderedUuid()` / UUID version 7 contain the time and must never be used here; the model sets `$incrementing = false`, `$keyType = 'string'`, `$timestamps = false` and makes the id itself. Every read of ballots is an aggregate (`count` grouped by answer or by candidate); no screen, export or log lists single ballots. SQLite (development and tests only) keeps a hidden row number in insertion order; this does not matter there, because only invented members vote.
4. **One transaction.** Casting (`App\Assembly\CastBallot`) locks the vote row (`FOR UPDATE`, read only), checks that the vote is `open` and that the member may vote (`App\Assembly\Eligibility`: approved and not ended, `membership_kind` `ordinary`, present at this assembly and not left, not the subject, not on the exclusion list), inserts the `assembly_voters` row (a duplicate key means "You have voted already in this vote.") and the ballot, and commits. Either both rows exist or neither does, so the two counts always match.
5. **Nothing elsewhere.** The choice is never written to the session (no `withInput()`, no flash: the ballot fields are in `dontFlash`, and a refused ballot is shown again as plain page data in the answer, as the concern form does), never into a log (no log line at all for casting; a database error is caught and rethrown without its message or bindings, because the framework's error log adds the user id and a failed query's values; the choice parameters carry `#[\SensitiveParameter]`), never into the jobs table or the cache (the limit key is `LimitKey::for('ballot', member id)` and holds no choice), never into an address (POST body only), never into an e-mail. The confirmation reads "Your vote is counted." and repeats nothing.
6. **Nothing while open.** While a vote is open, admins see only "N of M have voted", never counts per answer or candidate; members see no count of any kind (decided by Tobi on 9 December 2026: the chair reads it out). Otherwise someone watching the screen could see which count moved after a person pressed the button.
7. **Deleted when confirmed.** The counts are written into `assembly_votes` and `assembly_candidates` when the vote is closed (R8-14), in the same transaction as the status change. "Confirm the result" counts the ballots again, compares them with the written counts and the number of voters, and only then deletes the vote's `assembly_voters`, `assembly_ballots` and `assembly_vote_exclusions` in the same transaction as setting `confirmed`. Canceling a draft or open vote deletes them too and counts nothing. An assembly cannot end while one of its votes is open or closed but not confirmed, so no record of who voted is forgotten. Between closing and confirming the rows stay, so the check can be repeated; the nightly backup leaves them out.

What this cannot prevent (accepted by the board in R8-24, 21 December 2026): a person with access to the database server itself while a vote is open could watch rows appear in real time, and a database transaction log kept by the hosting (binary log), if any, holds the two inserts next to each other. Admins in the platform have no such access; the hosting account does. `docs/HUMAN_TODO.md` (R8-25) asks all-inkl whether such logs exist and for how long. Also inherent in any secret vote: when everybody votes the same way, or only one person votes, the counts show what they voted.

An admin can also tell from the numbers whether one member has voted, never how: remove the member from the attendance list during an open vote, close it, and compare "entitled" with the number before. Members who voted and then left are counted on purpose (9 December 2026). The removal is in the admin log (accepted by Tobi, 22 December 2026).

Also decided by Tobi on 9 December 2026: the nightly backup, and so the encrypted weekly copy, leaves out the rows of `assembly_voters` and `assembly_ballots` (the table structures stay in the dump), so the record of who voted never sits in a backup for 30 days. A restore sets every vote that was `open` in the backup to `canceled`, deletes its voter, ballot and exclusion rows, and says how many votes it canceled ("Votes that were open in the backup and are canceled now: N. Hold them again."). The counts of a closed vote are written into the vote at closing (R8-14), so they survive a restore. The ballots of a closed vote that is not confirmed yet are not in the backup, so "Confirm the result" could never count them again. Decided by Tobi on 9 December 2026 ("restore confirms it"): a restore sets every vote that was `closed` and not confirmed to `confirmed` with the counts stored at closing (no recount), deletes its exclusions, sets `confirmed_at` to the time of the restore and leaves `confirmed_by` empty, and says how many ("Votes that were closed in the backup are confirmed now with their counts: N."). So an assembly can end after a restore.

One more limit of the database itself: InnoDB gives every row it writes a hidden transaction number, and the voter row and the ballot row of one cast get the same number. It is not a column and no query of the platform can read it, but a person with access to the database files could match the two rows of one cast with it until the rows are deleted and the space is reused (purge). It is the same kind of access as the binary log above, and the board accepts it with point 5 of R8-24.

**As built by R8-11.** Migration `2026_12_27_100000_create_assembly_votes_tables` creates the five tables exactly as above, with nothing added (`assembly_votes` and its timestamps explicitly nullable for MySQL and MariaDB). `AssemblyVote`, `AssemblyCandidate`, `AssemblyVoteExclusion`, `AssemblyVoter` and `AssemblyBallot` are guarded completely and filled with `forceFill` or a plain insert; the voter, ballot and exclusion models have no timestamps, no events, no observers and no `$touches`; the ballot model has a string key and no `HasUuids`. `App\Assembly\Eligibility::check()` answers `null` or the reason, in this order: not open (the vote or its assembly), voted already, not an ordinary member (read from the account now through `MembershipKind::mayVote()`, never from the copy in the attendance row), not on the attendance list (`AssemblyAttendance::present()` of this assembly), subject of the vote, left out. `Eligibility::entitled()` is the same rule as one query of members (without the vote's status and without "voted already"); R8-12 counts it for "M" and R8-14 for `present_count`. `App\Assembly\CastBallot::question()` and `::election()` run in one transaction (3 attempts on a deadlock): lock the vote row (read only, never saved, so `updated_at` never moves), check eligibility inside the lock, check the choice (a question takes exactly `yes`, `no` or `abstain`; an election takes 0 to `places` distinct ids of this vote's candidates, stored sorted, an empty list stored as an empty text), insert the voter row (a duplicate key means "You have voted already in this vote."), insert the ballot with `bin2hex(random_bytes(16))`. They answer `null` or the words of the refusal and never the ballot id. A database error becomes `App\Assembly\BallotNotStored`: fixed message, no previous exception, no bindings. The raw input is checked in `CastBallot` itself, not by the framework's validator. `App\Assembly\Tally::forVote()` runs a grouped count query on the ballots and returns numbers only. `UnfinishedVotes::count()` counts the votes with status `open` or `closed` of one assembly. `AnonymizeMember`: `assembly_votes.subject_user_id` and `assembly_candidates.user_id` are unlinked (the wording and the candidate's name stay, § 15 (6)), the admin columns, the exclusions and the voter rows are kept (a voter row is deleted only with the confirmation, so voters and ballots stay equal during an open vote).

**As built by R8-36.** Migration `2027_01_27_110000_add_board_to_assembly_vote_exclusions` adds `board` (boolean, default false). When a vote with the topic `discharge` opens, `VoteControl` writes, in the same transaction, one row marked `board = true` for every account linked to a board entry in office that day (`VoteTopic::boardAccountIds()`); an existing manual row for such a member becomes a board row. After that the board is fixed: a later change of the board changes neither who may vote nor "M". On a draft, `Eligibility::entitled()` leaves out the board in office now, so the draft page shows the number that opening will give. `Eligibility::check()` answers "Board members do not vote on the discharge of the board." for a board row and "You are left out of this vote." for a manual one. Board entries without an account are named on the draft page and can be left out by hand. The rows are deleted by cancel and by confirm like all left-out rows. The result card prints one fixed line and no names.

**As built by R8-12.** No migration. `App\Assembly\VoteSetup` writes drafts only (create, change, subject, candidates, left-out members): one transaction, the assembly row locked first, then the vote row, the status read inside the lock; it never names the voter and ballot tables. It writes `assembly_votes` `position` (largest plus one under the assembly lock), `kind`, `topic`, `title`, `places`, `majority` (from the topic, never typed), `subject_user_id` and `status`; `assembly_candidates` `user_id`, `name` (copy of the member's name, cut to 250) and `position` (numbered again on every add or remove by last name, first name and account id; a row without an account keeps its place); and `assembly_vote_exclusions` (never for the subject, who is left out by `Eligibility` itself). Changing the topic to one without a member, or to one the member does not fit, empties `subject_user_id`. At most 30 candidates per election. `App\Assembly\VoteControl` opens, closes and cancels (assembly row, then vote row; the assembly must be in session) and counts "N of M have voted": N is the number of voter rows, M is `Eligibility::entitled()`. It never calls `Tally`. Canceling a draft or open vote deletes its voters, ballots and left-out members in the same transaction, sets `canceled` and keeps candidates and subject (§ 15 (6)); a closed vote cannot be canceled. Opening sets `opened_at` and `opened_by`, closing `closed_at` and `closed_by` (R8-14 adds the counts in the same transaction). Log lines in `member_admin_log`: `vote_opened`, `vote_closed`, `vote_canceled` (actor: the admin, no member, detail `vote:<id>`; no wording, no name; nothing for drafts). `PageState` has a part `votes`: the id and status of every vote of the assembly, never a number of voters or a name.

### Code that connects it

- Gate `run-assembly` (Admin only, in `App\Auth\Permissions`) for everything under `/admin/assembly`; `manage-members` (Admin) for kinds, the mailings and the list "Invite in writing"; `administer` for "Update the board list"; `edit-content` for board entries as before; `use-member-area` for the members' pages. Casting is decided by `App\Assembly\Eligibility`, never by a hidden button.
- `App\Assembly\CastBallot`, `App\Assembly\Eligibility`, `App\Assembly\Tally` (grouped counts), `App\Assembly\Outcome` (majority rules, ranks and ties, no database), `App\Assembly\VoteResult` (counts and writes at closing), `App\Assembly\Confirm` (confirming a result, the acceptance of an elected candidate).
- `App\Mail\MemberMailingMail` and `App\Mail\AssemblyInvitation`, sent by `ern:send-member-mailings` (every minute) one by one to the bare address; never queued.
- `App\Support\CleanImage` (R8-17): reads a JPEG or PNG with GD and writes a new JPEG without metadata. R1-50 reuses it for news images.

### Retention (release 8)

| What | Deleted |
|---|---|
| Who has voted (`assembly_voters`), the ballots, the exclusions | When the result is confirmed, or the vote canceled |
| Assemblies, votes with their counts, candidates with names and counts, attendance with names, the signed minutes | As long as the association exists (decided 9 December 2026). Members read them (§ 15 (7)). |
| `general` mailings | 2 years after sending (decided 26 December 2026) |
| `invitation` mailings | With their assembly |
| `member_mailing_failures` | `general`: 90 days after the mailing finished; `invitation`: 90 days after the assembly date |
| Kind, honorary mark, invitation-by-post switch, photo | When the membership ends; the photo also when the member removes or replaces it |
| `member_admin_log` lines of this release | 2 years, as the table |

**As built by R8-13.** No migration. `POST /members/assemblies/{assembly}/votes/{vote}/ballot` (`App\Http\Controllers\MemberBallotController`, 10 a minute per member, key `LimitKey::for('ballot', member id)`) reads the raw input without the validator, calls `CastBallot::question()` or `::election()` by the vote's own kind (a post with the other kind's fields goes to the other method and is refused) and never names the voter or ballot tables. Success: redirect to the page with the one flash "Your vote is counted." A second try (`Eligibility::VOTED`): the same redirect without a flash. Any other refusal: the page answered directly with status 422 (503 for `BallotNotStored`, with the one log line "A ballot could not be stored." and no context), `Cache-Control: no-store, private`, the message as an error bag `vote_{id}` shared with the view (not the session), and for a refused choice the ticks as plain page data (only ids that are candidates of this vote). `ballot_answer`, `ballot_candidates`, `ballot_abstain` and `ballot_end` are in `dontFlash`. **Since R1-86:** `ballot_end` is the last field of the form. The page's script fills it up so that all ballots have the same length, and the server checks that it ends with `end`. Without that the form did not arrive whole, and nothing is counted (`CastBallot::NOT_COMPLETE`). In an election "Cast my vote" without a name is refused with a hint; only the button "Abstain" gives an empty ballot. `App\Assembly\OpenVotes::forMember()` gives the page one entry per open vote with the reason from `Eligibility::check()` and the candidates only for a member who may vote now in an election. `CastBallot::CHOICE_TOO_MANY_ONE` is the singular for one place. Nothing else is written: no log line, no session value besides the flash, no cache key besides the throttle counter, no job, no mail.

**As built by R8-14.** No migration: R8-11 made every column. `VoteControl::close()` calls `App\Assembly\VoteResult::record()` inside its transaction (assembly row locked, then the vote row, as casting does). `Tally::forVote()` gained one number, `unknown` (answers outside yes, no and abstain, or names that are no candidate of the vote). Closing is refused, and writes nothing, when the voter rows differ from the ballots, or `unknown` is not 0; it writes one technical warning "Vote counts did not match." with the vote id and no number. Otherwise it writes `present_count` (`Eligibility::entitled()` at that moment, plus the members of this vote's voter rows who are not among them; ids only), `ballots_count`, for a question `yes_count`, `no_count`, `abstain_count` and `passed`, for an election `empty_count`, `passed` null and per candidate `votes`, `rank` and `outcome` (`elected`, `tie`, `not_elected`). The rules are in `App\Assembly\Outcome` (integers only): votes cast are yes plus no; `simple` passes when `yes * 2 > cast`, `three_quarters` when `yes * 4 >= cast * 3`, no votes cast is not passed; in an election rank is 1 plus the number of candidates with more votes (equal votes share a rank, no vote means no rank), only candidates with at least one vote can be elected, and when equal votes at the last place would fill more places than are left, those candidates are `tie` and nobody among them is elected. A tie inside the elected places elects all of them with the shared rank. `Confirm::confirm()` (assembly row, then vote row; the assembly must be in session and the vote `closed`) counts again, compares with the stored numbers and the voters, refuses on a difference with its own words (`Confirm::MISMATCH`: "The counts do not match. Nothing was confirmed. Tell Tobi."; the vote is closed already, so it does not say "stays open"), then deletes ballots, voters and exclusions, sets `confirmed`, `confirmed_at`, `confirmed_by` and writes the log line `vote_confirmed` (detail `vote:<id>`). `Confirm::accept()` sets or clears `assembly_candidates.accepted_at` for an elected candidate of a closed or confirmed vote, also after the assembly ended; log lines `acceptance_set` and `acceptance_removed` (detail `vote:<id> candidate:<id>`), written only when something changed. The card `resources/views/assembly/_result.blade.php` is shown only when `AssemblyVote::hasResult()` (closed or confirmed), to admins and to every member who can open the assembly page; candidate names are in it and nowhere public. Small votes (one voter, or everyone voting alike) show what people voted: this is accepted.

**As built by R8-16.** No migration: `applied_at` and `applied_by` exist since R8-11. `App\Assembly\ApplyMakeOrdinary::apply()` (the one writer; assembly row, vote row and the subject's `users` row locked in that order, three attempts on a deadlock) sets `users.membership_kind` to `ordinary` (the honorary mark is untouched), `applied_at` (UTC) and `applied_by`, and writes `member_admin_log` `kind_set` (actor, member, detail `ordinary vote:<id>`, no name). The member is read only from the locked vote's `subject_user_id`. Refused, with nothing changed, in this order: assembly canceled or vote gone, topic not `make_ordinary`, not `confirmed`, not `passed`, `applied_at` set, no subject (account anonymized), not a current member (not approved, ended, or "End my membership" sent), already ordinary, kind not set. `LogLines::detail()` shows the detail as "(by a vote of a General Assembly, vote <id>)". No e-mail is sent.

**As built by R8-20 (two steps since R8-37, see below).** No migration. `App\Assembly\BoardUpdate::apply()` is the one writer of "Update the board list". It locks, in this order, the assembly row, the chosen `assembly_votes` rows (by id), their `assembly_candidates`, the elected `users` rows (by id) and every `team_members` row of group `board`; it builds the plan again inside the locks, compares the fingerprint of the preview and writes in one transaction (three attempts). `applied_at` and `applied_by` now also mean "the board list was updated from this election" for elections (they are set on every election used); they are the marker for "no update yet" in R8-21. Board entries: a new member gets `group` `board`, `name` the account's full name (up to 120 characters), `affiliation` empty, `user_id` the account, `role_title` "1st Chair", "2nd Chair" or "Deputy 1" to "Deputy 7" (from R8-37: the 1st Chair and the 2nd Chair come from their own elections, the deputies are the others elected to the whole-board election by their rank there), `position` 1 to n in the order of the result, `term_from` the assembly's date in its time zone, `term_until` empty. A re-elected member (a current board entry linked to the same account) keeps the entry and its `term_from` and gets the new `role_title`, `position`, the account's name and an open term. Every other current board entry (linked or typed) gets `term_until` the day before the assembly and stays as it is otherwise. "Current" is judged against the assembly's date. People are never matched by name. `group` `governance` and `user_roles` are never read or written. `team_members` writers: the editors' person form, `LinkTeamMember`, `AnonymizeMember` and `BoardUpdate`. Lock order: the candidates are locked before the `users` rows, while `AnonymizeMember` locks the user first. If the two ever meet on the same person, the database may stop one of them as a deadlock; `BoardUpdate` retries (three attempts) and then refuses cleanly with a sentence, and nothing is written. This is rare and accepted. Refusals also cover a second, different set from one assembly (any election of the same assembly already marked applied) and a later assembly that is applied already. Logs: `content_log` kind `person` (`created`, `linked`, `edited`; ids only) and `member_admin_log` `board_updated` (actor, no member, detail `assembly:<id>`; no name, role or count).

**As built by R8-38.** Migration `2027_01_29_100000_add_member_counts_to_assembly_votes` adds the four nullable columns `present_all_count`, `present_ordinary_count`, `members_count` and `ordinary_members_count` after `present_count`. `VoteResult::record()` fills them in the same transaction as `present_count`, only for the topic `dissolution`. "Current member" is `MailingRecipients::query()` (approved, membership not ended, no request to end it; a member who asked to end is not counted). "Present" is a current member with an attendance row of this assembly that has not left and was not removed (`AssemblyAttendance::present()`). "Ordinary" is read from the account at that moment. Numbers only, never recounted. The result card (and so the result sheet and the members' page) shows the line only when `members_count` is not empty.

**As built by R8-37.** Migration `2027_01_28_100000_add_board_part_to_assembly_votes` adds `assembly_votes.board_part` (see the table). `VoteSetup` writes it for an election only (a chair needs `places` 1, the whole board at least 2) and only on a draft; a question stores null. `BoardUpdate` takes exactly three confirmed elections of the assembly (one `whole`, one `chair1`, one `chair2`; the answer "Deputies" is gone). Refusals in order: not ended; nothing chosen; not confirmed; wrong shape; a chair election with more than one place; already applied; per election in the order whole, chair1, chair2 (tie at the last place, nobody elected, fewer than two elected to the whole board); an elected row without an account; a chair not among those elected to the whole board (by account, never by name); the same account as both chairs; equal ranks among the deputies (the others elected to the whole board; ties involving a chair are ignored); a missing acceptance on any elected row of the three elections; a person who is no longer an ordinary member. The snapshot (fingerprint) holds the rows of all three elections, and all three votes get `applied_at` and `applied_by`. The board form preselects the elections by `board_part` when the address holds no choice.

**As built by R8-31.** No migration. An election with one candidate and one place becomes a question when `VoteControl::open()` opens it (same save as `status` `open`): `kind` `question`, `topic` `election`, `majority` `simple`, `places` 1, `title` the office, one `assembly_candidates` row. `AssemblyVote::isElection()` still means "a ballot with names" (counting relies on it); `isUnopposed()` is kind question and topic election; `electsPeople()` is either; `scopeElectsPeople` is the same as a query. Casting, `Tally` and `Outcome::question()` are unchanged: ballots hold `answer` only, never a candidate. At closing `VoteResult` writes the one candidate with `Outcome::unopposed()` (elected with rank 1 and the Yes count as `votes` when the question passed, otherwise not elected); `Confirm` checks that `votes` equals `yes_count`. The acceptance tick, the record and "Update the board list" use `electsPeople()`, so an unopposed result can be a 1st Chair or 2nd Chair election, but never the whole board (it elects one person).

---

## Release 4: Conference pages

Planned on 12 December 2026 by `/plan-release 4`. Eight new tables (six planned; the presenters' agreements and the author claims came later), new columns on `conferences` and one on `teaching_units`. All migrations run on SQLite, MySQL and MariaDB. Times in UTC, shown in the conference's own time zone (`conferences.timezone`) with its name (`conferences.time_label`).

### Overview

```
conferences ─┬─< conference_abstracts ──(teaching_units.conference_abstract_id)── teaching_units (release 3)
             │                      ├─< conference_abstract_agreements >── users (who changed it)
             │                      └─< conference_abstract_claims >── users (the claimant)
             ├─< conference_rooms ───────┐
             ├─< conference_sessions ──< conference_slots >── conference_abstract_id (nullable, unique)
             │                              └─< conference_agenda_items >── users
             └─< conference_sponsors
```

Personal data in this release:
- `conference_agenda_items`: which talks a member plans to attend (seen only by the member).
- `conference_abstracts`: names and institutions of real authors, as published in a Book of Abstracts, and the recording and transcript of their talk (the presenters' words) with the record of their agreement. Public by publication; never an e-mail address, never a review, never an abstract that was not accepted.
- `conference_abstract_claims` (R4-35): a member's claim to be one of the authors of an abstract, with an optional note to the conference team. Seen by the member and the conference team; the link it makes is shown to signed-in members only.
- `conference_abstract_agreements` (R4-09): when the presenters' agreement was ticked or unticked, with source and date, and the id of the team member who changed it (emptied when that membership ends). No name, no e-mail address.
- `conference_slots.speaker_line`: the name of a keynote speaker or moderator, public by agreement with the conference team.
- `conference_sponsors`: company data; a sponsor's contact person is never stored.
- Actor ids in `content_log`.

Not stored anywhere: a visitor's agenda (browser only, key `ern.agenda.v1`), the slot ids a visitor sends for a calendar file, any presenter's e-mail address. No e-mail is sent by this release, and none about an author claim ever (decided by Tobi on 12 December 2026). Release 5 stores the corresponding author's address in `submissions` only, until the submission is deleted; it never reaches `conference_abstracts`.

### conferences: new columns

| Field | Type | Notes |
|---|---|---|
| status | (existing) string(16) | Gets the word `draft` (R4-01, built): not public anywhere, every public address answers 404. `upcoming` and `past` as before. |
| timezone | string(64), default `Europe/Berlin` | A PHP time zone name. ERNC27: `America/New_York`, ERNC26: `Asia/Tokyo`. Built in R4-01. |
| time_label | string(40), default `Berlin time` | Shown with times: "13:25 (Raleigh time)". ERNC27: "Raleigh time", ERNC26: "Tsukuba time". Built in R4-01. |
| hero_note | string(120), nullable | The short line under the title ("163 participants from 29 countries"). Built in R4-01; shown in the title area of the conference page. |
| program_note | text, nullable | Markdown, raw HTML off, at most 5000 characters, written in the conference's edit form. Shown on the Program tab of an upcoming conference before the program is published. Built in R4-13 (migration `2027_01_12_100000_add_program_note_to_conferences`). |
| program_published_at | timestamp, nullable | Null: the program is not public (question 5). Set once by "Publish the program", emptied by "Take the program offline". |
| registration_host | string(120), nullable | "NC State University". Without it there is no Registration tab. The five registration columns are built in R4-02. |
| registration_button | string(60), nullable | "Register at NC State". |
| registration_url | string(500), nullable | `https` only, no user part. The host's page; nothing about registration is stored here. |
| registration_opens_on | date, nullable | The button is a link from this day, in the conference's zone. |
| registration_facts | json, nullable | Up to eight `{label, text}` rows (Opens, Fees, Presenters, Online presenters); label at most 60, text at most 300 characters. |
| book_pdf_path | string(255), nullable | Private disk, `conferences/{id}/book-<random>.pdf`. Built in R4-19. |
| book_pdf_pages | smallint unsigned, nullable | Typed by the conference team (1 to 2,000). Built in R4-19. |
| book_pdf_bytes | unsigned int, nullable | Shown as the size. Built in R4-19. |

`book_pdf_url` (existing) stays as a fallback link until a file is uploaded.

### conference_abstracts

Built in R4-03. One entry of a Book of Abstracts. Kept for as long as the conference's archive exists; hidden at once on request, deleted by an admin (gate `administer`, fresh password check).

| Field | Type | Notes |
|---|---|---|
| id | bigint | The address `/conferences/{slug}/abstracts/{id}`. |
| conference_id | foreignId → conferences, cascadeOnDelete | Conferences are never deleted by the application. |
| ref | string(40), nullable | The reference number from the current site's export, or of the submission it was made from (R5-14). Unique with `conference_id`, so a second import skips it. Null for abstracts added by hand. |
| position | unsigned int, default 0 | Order in the book; previous and next follow it. |
| title | string(400) | |
| byline | string(1000) | "Authors as printed", with institutions. |
| authors | json | No database default (MySQL and MariaDB take none on json); the model sets `[]`. List of names, at most 30 of at most 120 characters. Feeds "More by" and related talks. |
| sections | json | `[{heading, text}]`, at most 10; heading at most 120, text at most 6,000 characters. Plain text, paragraphs separated by a blank line. A row without a heading that follows another row is joined to it as a new paragraph (`App\Conference\AbstractLists::sections()`); a first row without heading is kept. No default, the model sets `[]`. |
| keywords | json | At most 10 of at most 60 characters. No default, the model sets `[]`. |
| references | json | At most 80 lines of at most 1,000 characters. A DOI in a line is matched against `publications.doi` when shown; nothing is stored about the match. No default, the model sets `[]` (`references` is a reserved word in MySQL: never use it in raw SQL). |
| format | string(10) | `talk`, `online`, `panel`, `poster`, `workshop`. |
| book_page | smallint unsigned, nullable | "page N" in the citation. |
| status | string(10), default `draft` | `draft`, `published`, `hidden`. Only `published` of a conference that is not a draft is public. |
| recording_provider | string(8), nullable | `youtube` or `twitch` (`App\Teaching\Recording`). |
| recording_id | string(32), nullable | The video id only, never a free web address. |
| recording_minutes | smallint unsigned, nullable | 1 to 180. |
| recording_soon | boolean, default false | "The recording of this talk is in preparation". |
| transcript | mediumText, nullable | Normalized `m:ss text` lines (`App\Teaching\Transcript`), at most 150,000 characters. |
| transcript_checked | boolean, default false | |
| recording_agreed | boolean, default false | "The presenters agreed that this recording is shown" (question 2). Without it no recording and no transcript is shown. |
| recording_agreed_source | string(12), nullable | `registration` or `writing`. Kept when the box is unticked. |
| recording_agreed_on | date, nullable | The date of the agreement; not in the future. Kept when unticked. |
| created_at, updated_at | timestamps | |

Indexes: `(conference_id, status, position)`, unique `(conference_id, ref)`.

Rules (built in R4-03): a `saving` listener refuses seven fields on a withheld title (`App\Teaching\WithheldTalks`): `recording_provider`, `recording_id`, `transcript`, `recording_agreed`, `recording_soon`, `recording_agreed_source` and `recording_agreed_on`, with `WithheldTalks::RECORDING_MESSAGE`. It checks the values after the change, so renaming a recorded abstract to a withheld title is refused and clearing the fields of a bad row is allowed. `showsRecording()` needs a well-formed stored id (`Recording::fromStored()`), the agreement and a title that is not withheld, and is worked out on every call, so a row written past the model still shows nothing. `showsTranscript()` needs `showsRecording()` and a transcript. `showsRecordingSoon()` ("in preparation") needs `recording_soon`, the agreement, a title that is not withheld and no shown recording. The abstract of a withheld talk itself stays public, as printed. `public()` is an allow list: status `published` and a conference that is `upcoming` or `past`. Abstracts are never written past the model in `app/`: no quiet saves, no query-builder writes, no mass update through a query or the `abstracts()` relation (a test enforces it), so "Publish all drafts" (R4-04) saves each row through the model. A second writer since R5-14: `AbstractFromSubmission` creates drafts from accepted submissions through the model (never an e-mail address, a review or the days).

### conference_abstract_agreements

Built in R4-09, decided by Tobi on 12 December 2026: the history of the presenters' agreement. One row for each change of the agreement of an abstract (ticked with source and date, or unticked), written in the same transaction as the change by the recording action of the Conference tab only (never by a content save, publish or hide; and, since R4-37, by the restore when it withdraws an agreement again, with `changed_by` empty). The current agreement stays in `conference_abstracts`; this table is the record of how it came about. Read by the conference team and admins on the abstract editor ("Earlier agreements", one line per row, newest first, no names), never shown to visitors and never exported. Kept as long as the abstract: deleted with it. A withheld abstract never gets a row.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_abstract_id | foreignId → conference_abstracts, cascadeOnDelete | |
| agreed | boolean | True: ticked. False: unticked ("Withdrawn"). |
| source | string(12), nullable | `registration` or `writing`; null when unticked. |
| agreed_on | date, nullable | The date of the agreement; null when unticked. |
| changed_by | foreignId → users, nullable, nullOnDelete | The team member who saved the change. `AnonymizeMember::REFERENCES`: `unlink` (the row stays, the id is emptied). |
| created_at | timestamp, nullable | When the change was saved ("recorded"). No `updated_at`: rows are never changed. |

Index: `(conference_abstract_id, id)`. Migration `2027_01_05_100000_create_conference_abstract_agreements_table`.

As built by R4-09: the editor of an abstract (not of a new one) has the card "Recording" with its own form and button "Save the recording" at `PUT /admin/conference/{conference}/abstracts/{abstract}/recording`. It is the only writer of `recording_provider`, `recording_id`, `recording_minutes`, `recording_soon`, `transcript`, `transcript_checked`, `recording_agreed`, `recording_agreed_source` and `recording_agreed_on` (the content form still ignores them). The link is stored as provider and id only, the transcript as the normalized text. A saved link clears `recording_soon`. Unticking the agreement writes `recording_agreed` only: source and date stay (shown as "Recorded earlier"), and ticking again replaces them. A hidden fingerprint of the stored row refuses a save from a page that is out of date. For a withheld title the card shows `WithheldTalks::RECORDING_MESSAGE` and no form, and a post is refused before any validation, without keeping the input. Content log (ids only): `abstract` / `edited` when the recording fields changed and `abstract` / `agreement` when the agreement changed, plus a row of this table for the agreement.

### conference_rooms

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_id | foreignId → conferences, cascadeOnDelete | |
| name | string(80) | "Main Hall". Unique with `conference_id`. |
| position | smallint unsigned, default 0 | Order of the rooms side by side. |
| timestamps | | |

A room with slots cannot be removed.

### conference_sessions

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_id | foreignId → conferences, cascadeOnDelete | |
| title | string(120) | "Parallel session 1", "Keynote 3", "Lunch". |
| kind | string(10) | `parallel`, `plenary`, `keynote`, `panel`, `poster`, `workshop`, `break`. |
| starts_at, ends_at | timestamp | UTC. The end is after the start, on the same day in the conference's zone. |
| note | string(300), nullable | Shown under the session's title. |
| stream_url | string(300), nullable | The public stream ("Watch online"): the address built by `App\Conference\StreamLink` (YouTube, Twitch or the ERN Live page, https only), never the text that was typed. Meeting links are refused. |
| timestamps | | |

Index `(conference_id, starts_at)`.

As built by R4-11 (`starts_at` and `ends_at` are `datetime` columns holding UTC, as in the assembly tables, because a second NOT NULL `timestamp` column is refused by MariaDB with `explicit_defaults_for_timestamp` off): migrations `2027_01_06_100000_create_conference_rooms_table` (unique `(conference_id, name)`) and `2027_01_07_100000_create_conference_sessions_table`. The program editor (`/admin/conference/{conference}/program`) is the only writer. The day and the two times are typed in the conference's zone and stored in UTC; a time that does not exist on its day (the hour skipped when clocks go forward) is refused, and the end must be after the start. A session on a day outside the conference's dates is saved with a warning. Content log: kind `program`; sessions `created`, `edited`, `deleted` (the session id), rooms `room_added`, `room_edited`, `room_removed` (the room id). `ConferenceRoom::talkCount()` and `ConferenceSession::talkCount()` count the slots (built in R4-12).

### conference_slots

One talk or item at a time and place.

| Field | Type | Notes |
|---|---|---|
| id | bigint | The agenda's reference. |
| conference_session_id | foreignId → conference_sessions, cascadeOnDelete | |
| conference_room_id | foreignId → conference_rooms, nullable, restrictOnDelete | Null for an item in every room (a plenary). |
| conference_abstract_id | foreignId → conference_abstracts, nullable, unique, cascadeOnDelete | One slot per abstract. Deleting the abstract deletes its slot. |
| title | string(400), nullable | For an item without an abstract (a keynote, a break). |
| speaker_line | string(300), nullable | For such an item. Public; never goes into a calendar file. |
| starts_at, ends_at | timestamp | UTC. |
| timestamps | | |

A slot is public when the program is published and, when it has an abstract, the abstract is public. Index `(conference_session_id, starts_at)`.

As built by R4-12: migrations `2027_01_10_100000_create_conference_slots_table` (the foreign key to the room is `restrictOnDelete`, to the session and the abstract `cascadeOnDelete`, unique on the abstract) and `2027_01_11_100000_add_program_published_at_to_conferences` (`program_published_at`, nullable timestamp). `starts_at` and `ends_at` are `datetime` columns holding UTC (as for sessions). The two times of a slot are typed as hours and minutes in the conference's zone, on the day of its session; the end must be after the start and a time that does not exist (clocks going forward) is refused. A talk needs an abstract of its own conference that has no slot and a room; an item needs a title (at most 400 characters) and may have no room (in every room). Written by the program editor (`ConferenceProgramSlotController`) and, since R4-17, by the abstract import (`App\Conference\ImportPlaces`); log lines (kind `program`, the slot id only): `slot_added`, `slot_edited`, `slot_removed`; and `published` and `hidden` with the conference id for "Publish the program" and "Take the program offline". Warnings (`App\Conference\ProgramWarnings`, never refusals): two slots overlap in one room (an item without a room overlaps every room; slots that only touch do not overlap), a slot is outside the times of its session, a talk's abstract is not published. "Publish the program" sets `program_published_at` once (a second press changes nothing and logs nothing); "Take the program offline" empties it; slots and members' agenda rows stay. The foreign key from `conference_agenda_items` to the slot (cascade) is added by R4-14 with that table.

### conference_agenda_items (personal data)

| Field | Type | Notes |
|---|---|---|
| user_id | foreignId → users, cascadeOnDelete | |
| conference_slot_id | foreignId → conference_slots, cascadeOnDelete | |
| created_at | timestamp | |

Primary key `(user_id, conference_slot_id)`, index on `conference_slot_id`. At most 200 per member and conference. Seen only by the member: always read through `$request->user()`, never by an id in an address. In "Download my data" (`conference_agenda`: conference name, title of the talk or item, start in UTC, and when it was added (`added_at`); never an id, a room or an author). Deleted when the member removes a talk, when the slot or its abstract is deleted, when the membership ends (`AnonymizeMember::REFERENCES`: `delete`), and by the daily `ern:delete-old-agendas` 90 days after the conference's last day (question 4), which also runs after a restore. Never in a log line, an e-mail or the admin area. The calendar file made from it is built on request and not stored.

As built by R4-14: migration `2027_01_14_100000_create_conference_agenda_items_table` (key names at most 58 characters, a test checks 64). The table has no model of its own (R1-88); `App\Conference\MemberAgenda` is the one class that reads and writes the rows (add with the limit of 200 per member and conference under a lock on the member's row, remove, count, the clash rule, "Download my data", the daily deletion). A slot can be in an agenda when it lies in a session of this conference that is not of the kind "break" and is either an item without an abstract or a talk whose abstract is published, the conference is not a draft, the program is published and the conference's last day is not more than 90 days ago (decided by Tobi on 13 December 2026: items get the button too; the agenda closes after 90 days). Rows of slots that are not public any more are not shown and do not count toward the 200; they stay in "Download my data" (the member's own choice) until the slot goes or 90 days have passed. Download fields: `conference` (name), `title` (the talk's or the item's), `starts_at` and `added_at` (UTC, ISO 8601 with `Z`), ordered by the conference's start, then the slot's start. The clash rule: two agenda slots on the same day (in the conference's zone) overlap when each starts before the other ends; slots that only touch do not, and the room does not matter (an item without a room is named without one). `ern:delete-old-agendas` (daily, and after a restore) deletes the rows of conferences whose last day lies more than 90 days back, counted in UTC days, and prints only the number. Nothing is written to any log, and the agenda is not in the admin area or an e-mail.

As built by R4-16: the calendar file is made on request from these rows (`GET /conferences/{slug}/agenda.ics`, the member's own agenda through `MemberAgenda::slots()`) and is not stored, logged or cached; it holds the public slots' titles, times, rooms and links, and no name. A visitor's file is made from the ids in the posted body only and touches no row.

As built by R4-15: no migration and no new table. `MemberAgenda::publicIdsAmong($conference, $ids)` returns the given ids that are public slots of the conference, in the order given. `MemberAgenda::addMany($user, $conference, $slotIds)` works like `SavedLibrary::addMany`: one transaction and the lock on the member's row, the room is 200 minus the member's public rows of this conference, the first new ids in the order given are written with one `insertOrIgnore`, the rest are returned as `refused`; a second run changes nothing. `ConferenceAgendaController::move` is the only caller: it logs nothing, and the moved rows are ordinary rows that follow all rules above. A visitor's agenda is never stored on the server. Agenda lists of closed conferences stay in a browser until the visitor clears the site's data (R4-23 adds this to the privacy policy).

Guests: the agenda of a visitor without an account lives in the browser's local storage only, key `ern.agenda.v1`, value `{"<conference slug>": [slot ids]}` (numbers only, at most 200 per conference), written only when the visitor presses a plus. It is sent to ERN only by "Move the N talks saved in this browser into your account" (`POST /conferences/{slug}/agenda/move`, not logged) or, for a calendar file, by "Add my agenda to my calendar" (`POST /conferences/{slug}/agenda.ics`, nothing stored or logged).

### conference_abstract_claims (personal data)

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_abstract_id | foreignId → conference_abstracts, cascadeOnDelete | Deleting the abstract deletes its claims and links. |
| user_id | foreignId → users, cascadeOnDelete | The claimant. `AnonymizeMember::REFERENCES`: `delete`. |
| author_position | smallint unsigned | Index in the abstract's `authors` list (0-based; shown 1-based). |
| author_name | string(120) | Copy of `authors[author_position]` at claim time, set by the server, never typed. Used only to check that the list was not reordered since (same name at the same position). It is never compared with a member's name. |
| note | string(500), nullable | The member's note to the team. Emptied when the claim is decided. |
| status | string(10) | `open`, `confirmed`, `refused`. Not fillable: written only by `App\Conference\AuthorClaims`. |
| confirmed_position | smallint unsigned, nullable | Equal to `author_position` while confirmed, otherwise null. |
| refusal_reason | string(500), nullable | Shown to the member. A refused claim is never confirmed later: the member removes it and claims again. |
| decided_at | timestamp, explicitly nullable | |
| created_at, updated_at | timestamps | |

Unique `(user_id, conference_abstract_id)`: a member claims an abstract once. Unique `(conference_abstract_id, confirmed_position)`: one confirmed claim per author position (null values do not collide on SQLite, MySQL and MariaDB, so no partial index is needed). Index `(conference_abstract_id, status)`. There is no "decided by" column: `content_log` (kind `abstract_claim`, actions `confirmed` and `refused`, the claim id only) says who.

As built by R4-35: migration `2027_01_09_100000_create_conference_abstract_claims_table`. The member writes through `AbstractClaimController` (the claimant is always `$request->user()`, the abstract is found through `ConferenceAbstract::public()`, at most 20 open claims, 10 posts an hour), the conference team through `Admin\ConferenceClaimController` (a claim of another conference answers 404; confirm and refuse lock the claim row inside one transaction with the log line; nobody decides on their own claim). A link is never stored: `AuthorClaims::links()` and `confirmedFor()` work it out on every read from the confirmed claims of members who are listed in the directory, on public abstracts, whose author name is still at the claimed position. So unlisting a profile, hiding an abstract or reordering the author list removes the link at once, and the opposite brings it back. The link shows only to signed-in members; a guest sees plain names. No e-mail is sent. "Download my data" has `abstract_claims` (conference, abstract title, author as listed, note, status as "Waiting", "Confirmed" or "Not confirmed", reason, claimed and decided times; never an id, never who decided). The seeder makes two invented claims. A restore brings back a claim withdrawn after the backup: the conference team checks "Author claims" (docs/DEPLOY.md).

### conference_sponsors

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_id | foreignId → conferences, cascadeOnDelete | |
| name | string(120) | Also the `alt` text of the logo. |
| level | string(10) | `host`, `partner`, `main`, `sponsor`, `supporter` (labels: Host, Partner, Main sponsor, Sponsors, Supporters). |
| link | string(500), nullable | `https` only, no user part. |
| logo_path | string(255), nullable | Private disk, `sponsors/{conference id}/<random>.png`, re-drawn by GD (`CleanImage::fit`). The original file name is never stored. |
| logo_width, logo_height | smallint unsigned, nullable | For the page, so it does not jump. |
| agreed_on | date, nullable | The day the sponsor agreed to be shown. Required before `shown` can be true. |
| shown | boolean, default false | Only shown sponsors appear anywhere public. |
| position | smallint unsigned, default 0 | Order inside a level. |
| timestamps | | |

Removing a sponsor deletes its logo file after the commit. No contact person, address or contract is stored.

As built by R4-18: migration `2027_01_04_100000_create_conference_sponsors_table`, index `(conference_id, shown, level)`. The level order lives in code (`ConferenceSponsor::LEVELS`, the array order is the rank), not in the database; `Conference::sponsorsInOrder()` sorts by rank, then `position`, then name, in PHP. The logo is at most 800 by 400 pixels (never enlarged), PNG only, at most 2 MB uploaded (PNG or JPEG in, judged by content; SVG is refused). `ConferenceSponsor::logoUrl()` adds `?v=` and the first 8 characters of the sha1 of the path, so a replaced logo is not served from a browser's cache. Only a path of the shape `sponsors/<conference id>/<40 letters or digits>.png` for the sponsor's own conference is ever read or deleted. Log lines (kind `sponsor`, ids only): `created`, `edited` (also logo replaced or removed), `deleted`, plus `agreement` when `agreed_on` changes and `published` or `hidden` when `shown` changes, all in the same transaction. A restore brings back a sponsor removed since the backup (name and link; and `shown` as it was): the conference team checks the sponsor lists (docs/DEPLOY.md).

### teaching_units: new column

| Field | Type | Notes |
|---|---|---|
| conference_abstract_id | foreignId → conference_abstracts, nullable, unique, nullOnDelete | Set in the unit editor outside the draft (R4-21), logged as `abstract_linked`. The unit page links to a public abstract; the abstract page links to a public unit, and never when either title is withheld. |

### Files

| File | Where | Served | In the nightly backup |
|---|---|---|---|
| Book of Abstracts PDF (built in R4-19) | `conferences/{id}/book-<random>.pdf`, private disk | `GET /conferences/{slug}/book.pdf`, inline, `nosniff`, public cache 1 hour | No. The originals are kept in the ERN folder and uploaded again after a restore (they are public documents). |
| Sponsor logo | `sponsors/{conference id}/<random>.png`, private disk | `GET /conferences/{slug}/sponsors/{id}/logo`, `image/png`, `nosniff`, public cache 1 day | No. Uploaded again after a restore. A row whose file is missing shows the sponsor's name instead. |

As built by R5-11 (migration `add_sending_to_submission_decisions`): the two columns above, the key `sub_decisions_send_requested_by_fk` (set null) and the index `sub_decisions_send_requested_index` on `send_requested_at` (the every-minute query for the oldest waiting rows). Names are under 64 characters; no JSON column. The model casts `revisions_due_on` as a date and refuses a due date on any result but `revise`.

**When the mail server confirms nothing (R1-86).** `system_values` holds `decisions_unconfirmed_at` (the last e-mail without an answer) and `decisions_wait_until` (set by a second one in a row: one hour later). Times only. Both go with the next confirmed e-mail and after a restore. **States of a row.** Saved: no mark. Waiting: `send_requested_at` set, `sent_at` empty. Listed as "Could not be sent": both empty and `send_failures` 3 to 9. Listed as "Being sent, or not confirmed by the mail server": both empty and `send_failures` 10 or more, a new number for each sending (R1-90). Sent: `sent_at` set; `send_requested_at` and `send_requested_by` stay as history, so "Sending: <n> of <m>" can count (m = the rows marked since the oldest waiting mark, n = those already sent). No token is ever stored except as the sha256 of the submission; nothing about sending is kept in a job, the session or a log.

**Sending** (`App\Conference\DecisionSender`, the only place): `send()` for the button, `markAll()` for "Send all saved decisions", `run()` for `ern:send-decisions`, `mailFor()` for the e-mail and the preview (so they cannot differ). Two transactions per decision, each with the submission row locked first and the decision read and checked. The first takes the decision out of the queue and lists it (`send_requested_at` empty, `send_failures` 10 or more; for some seconds the card can list it and leaves it out of "Sending: x of y"). "Send all" never takes such a row. "Send to the author" and "Change the decision" take it only with its number in the form (`knows`), which the page carries together with the warning that the author may have the e-mail already. The second checks again, then: a new link (`SubmissionLink::issue`), `status` (`accept` gives `accepted`, `revise` gives `revising`, `reject` gives `rejected`), `sent_at`, `revisions_due_on` (for `revise`), `send_failures` 0, the `content_log` line `sent` (actor: the person who pressed the button, or `send_requested_by` for the job; item: the submission id), and last the e-mail to the stored address, bare and at once. An e-mail that surely did not go out rolls the second transaction back (the old link works, nothing says sent), puts the decision back as it was, and logs only the class of the error. When the mail server may have the e-mail (no confirmation, a lost database, a killed process), the decision stays listed, also after the button (R1-90). "Send to the author" for `revise` is refused when the date for revised abstracts is missing or before today in the conference's zone; the job lists such a row instead (unmarked, `send_failures` 3, no e-mail). "Send all" marks only rows the person may decide (not their own submission; for a holder of the final editor role no declared conflict) and only decisions of the submission's current round. "Change the decision" deletes a marked row with its mark. The job takes at most 20 rows a run, waits one second after each e-mail and stops after 30 seconds; an e-mail that surely did not go out stops the run, the row stays waiting and gets one failure, and after the third failed run it is unmarked and listed. Two runs, or a button and a run, never send twice (the row is read again under the lock). Only a person can send a listed decision again.

### Log lines (no new table)

`content_log` gets new kinds `abstract`, `program`, `sponsor` and `abstract_claim` and new action words `published`, `hidden`, `imported`, `agreement`, `confirmed` and `refused` (all within 20 characters; ids only, never a title or a name). The import writes one line `conference` / `imported` with no actor and the conference id. `teaching_log` gets the action word `abstract_linked`. R4-37 adds the `content_log` action words `agreement_again` and `hidden_again`, written by the restore without an actor.

### Retention (release 4)

| What | Deleted |
|---|---|
| A member's agenda rows | By the member; with the slot or abstract; when the membership ends; 90 days after the conference's last day (daily job, and after a restore) |
| A visitor's agenda | Never on the server; the visitor clears it in the browser |
| Abstracts, with recording link, transcript and agreement record | Kept with the conference's archive. Hidden at once on request ("Hide"); deleted by an admin on request. An abstract made from a submission stays when the submission is deleted. |
| The agreement record (source and date) | As long as the abstract exists, also after the box is unticked (proof) |
| The history of the agreement (`conference_abstract_agreements`, R4-09) | As long as the abstract exists; deleted with it. The id of who changed it is emptied when that membership ends |
| An author claim (`conference_abstract_claims`, R4-35) | Open and confirmed: as long as the membership and the abstract exist, no age limit. By the member at any time ("Withdraw my claim", "Remove the link", "Remove my claim"). A refused claim: 90 days after `decided_at`, by the daily `ern:delete-old-claims`, which also runs after a restore. With the abstract; when the membership ends. The note is emptied when the team decides |
| Program (rooms, sessions, slots) | Kept with the conference's archive; removed by the conference team |
| Sponsors and their logos | Kept with the conference's archive; removed by the conference team (the file goes with the row) |
| The abstracts import file | Deleted by the import right after the commit; never in the repository or a log |
| `content_log`, `teaching_log` lines | 2 years, as before |

### Code that connects it

- `App\Models\ConferenceAbstract::public()`, `showsRecording()`, `showsTranscript()`. Every public read starts from `public()`; public routes look up abstracts scoped to the conference (`$conference->abstracts()->public()->findOrFail($id)`), so a draft, hidden, foreign or unknown abstract gives the same 404.
- `App\Teaching\WithheldTalks`, `Recording`, `Transcript`, `TranscriptSearch` from release 3, reused unchanged.
- `App\Support\CleanImage::fit()` (new, beside `square()`): keeps proportions and transparency, writes PNG.
- `App\Calendar\IcsWriter` for the agenda file; `App\Calendar\EventCalendar` leaves draft conferences out (it already reads only `upcoming()`).
- `App\Members\AnonymizeMember::REFERENCES`: `conference_agenda_items.user_id => delete` and `conference_abstract_claims.user_id => delete`. "Download my data": `conference_agenda` and `abstract_claims`.
- The import: `ern:import-abstracts` (`RunsOnLiveOnly`), file `storage/app/private/imports/abstracts.csv`, layout in `docs/DEPLOY.md`.
- As built (R4-08): `ern:import-abstracts {conference} {--dry-run}` (`RunsOnLiveOnly`), `App\Conference\AbstractImportFile` (reads through `App\Members\StrictCsv`, at most 500 rows), `AbstractImportText` (byline and sections). It writes drafts through the model only, in one transaction with the conference row locked. Refs are compared without case and trailing spaces; an existing ref is skipped and never overwritten. Position is the row's place in the file. One `content_log` line `conference` / `imported` (no actor, the conference id) when at least one abstract was made. The CSV export of R5-15 writes the same layout.
- As built (R4-17): `App\Conference\ImportPlaces` reads "Session details" (`Session; day; start-end; room`, from the right, so a session name may hold a semicolon) and writes rooms, sessions and slots in the same transaction, with the conference, its rooms and its sessions locked. Names are compared without capitals and accents and with ß, œ and æ as two letters, close to the `utf8mb4_unicode_ci` of the database; a rare rest is refused by the unique key on rooms. An existing abstract without a slot gets its place, unless it is hidden; an existing slot, session or room is never changed. `program_published_at` is never touched. No table changes. The one line `conference` / `imported` is also written when only places were made.

---

### Changes to earlier sections (made by the release 4 task that builds each part)

1. **"Release 1: ending a membership (R1-31)", table "Other places", first row:** `user_roles`, `saved_publications` → add `conference_agenda_items` ("the member's rows are deleted"). *Done by R4-14.*
2. **"Release 1: logs and the team sign-in record (R1-38)", `content_log` table:** the `kind` row lists `page`, `news`, `person`, `notice`, `event`, `conference` → add `abstract`, `program`, `sponsor`. The `action` row lists `created`, `edited`, `deleted` → add `published`, `hidden`, `imported`, `agreement` (the code already has `linked` and `unlinked` from R8-18; the line can name them too). The sentence "who saved or deleted what in the Content and Conference tabs" stays true. *Done by R4-18 for `sponsor`, `published`, `hidden` and `agreement`, and by R4-04 for `abstract`; R4-09 uses `agreement` also for `abstract` (the presenters' agreement of an abstract); `imported` done by R4-08; `program` follows with its task.*
3. **"Release 3: Teaching library", `teaching_units`, the line under the table:** "Release 4 may add an `abstract_id` when abstracts exist." → "Release 4 adds `conference_abstract_id` (see "Release 4: Conference pages")." Also add the column to the table.
4. **"Release 3", `teaching_log`, row `action`:** add `abstract_linked` to the list.
5. **"Release 3", "Code that connects it", the `WithheldTalks` bullet:** "Release 4 uses it to hide only recordings, transcripts and teaching units on abstract pages, never the abstract itself." → keep, and add: "Built in R4-03, R4-10 and R4-21: `ConferenceAbstract` refuses a recording, transcript or agreement on a withheld title when saving, and `showsRecording()` checks again when a page is built."
6. **"Release 2: Database", `saved_publications`, paragraph "Guests":** no change to its content; add one sentence at its end: "The conference agenda of a visitor uses its own key `ern.agenda.v1` (release 4)." *Done by R4-15.*
7. **"Release 1: keeping periods (R1-39)":** no change to the table (it lists log tables); add one sentence after it: "Agenda rows (release 4) are deleted by their own daily job `ern:delete-old-agendas`, which also runs after a restore." *Done by R4-14.*
8. **The migration comment of `conferences` ("The full conference pages come in release 4.")** is in a migration and stays as it is (migrations that ran are never edited); the R4-01 migration's comment points to this section instead.

## Release 5: Submissions and review

Planned on 13 December 2026 by `/plan-release 5`. Three new tables and new columns on `conferences`. All migrations run on SQLite, MySQL and MariaDB (datetime columns that hold UTC where a second NOT NULL timestamp would be refused, as in R4-11). Times in UTC, shown in the conference's own time zone with its name. The keeping periods follow question 4 of release 5 and are built only after Tobi's answer.

### Overview

```
conferences ──< submissions ──┬─< submission_reviews >── users (reviewer_id, assigned_by)
                 │  │          └─< submission_decisions >── users (decided_by)
                 │  └── user_id → users (a member who submitted while signed in)
                 └── conference_abstract_id → conference_abstracts (the draft made from an accepted submission, R5-14)
```

Personal data in this release:
- `submissions`: the corresponding author's name, e-mail address and institution; the co-authors' names and institutions as typed by the corresponding author; the abstract; the days the authors cannot present; the two confirmations; for a member, the link to the account.
- `submission_reviews`: who reviews which abstract, and the reviewer's own words and recommendation about a named person's work.
- `submission_decisions`: the final editor's feedback to the author and the decision.
- Actor ids in `content_log`.

Not stored anywhere: the private link's token (only its sha256), the typed text of a preview, the honeypot, an internet address or browser detail, a request of "Send me my link again", a reason for a declared conflict of interest. Limits live in the cache only, keyed with `App\Support\LimitKey`.

Public: nothing of this release is public. An accepted abstract becomes public only as a `conference_abstracts` row that the conference team publishes (release 4 rules: names and institutions as published, never an e-mail address or a review).

### conferences: new columns (R5-01)

| Field | Type | Notes |
|---|---|---|
| submissions_on_platform | boolean, default false | "Take submissions on this site". Off: `/conferences/{slug}/submit` redirects to `ern.submission_url` (the current website) until `submission_deadline_at`, then shows "The call is closed" (R1-64). Never redirects when that address is on this site. ERNC27 stays off. |
| submission_deadline_at | datetime (UTC), nullable | Typed as day and time in the conference's zone. Required before the switch can be on. After it, nothing can be saved or submitted. With the switch off it says when the call on the old website is over (ERNC27: 31 January 2027, 23:59 anywhere on Earth, which is 1 February, 11:59 UTC; R1-64, R1-68, R1-91). |
| decisions_on | date, nullable | Shown in "What happens next" and on the submission page. |
| revisions_due_on | date, nullable | A revision is accepted until the end of this day in the conference's zone. |
| register_by_on | date, nullable | "At least one author registers by <date>". |
| submission_strands | json, nullable | 1 to 8 names of at most 80 characters. No database default (MySQL and MariaDB take none on json). Required before the switch can be on. |
| submission_word_limit | smallint unsigned, default 500 | 100 to 2,000. Counts the six sections and the references. |
| submissions_next_number | unsigned integer, default 1 (R5-02) | The next reference number of this conference. `SubmissionNumber::assign()` locks the conference row, takes this number and writes the next one in the same transaction. It only goes up: a number is never given twice, also not after a submission is deleted (decided by Tobi on 13 December 2026). Never shown. |

The formats ("Presentation, in person" `talk`, "Presentation, online" `online`, "Poster" `poster`) and the six headings (Introduction, Purpose, Methods, Results, Practical Implications, Conclusion) live in code, not in the database.

### submissions (personal data)

One abstract submitted to a conference, or a draft of one. Seen by its author (through the private link, or as the member it is linked to), by the conference team and the final editor (`see-submissions`), and by its two reviewers (only their assigned submissions, without the e-mail address). The e-mail address is shown only inside the contact box on the page of one submission, to the conference team and admins (R5-13, decided by Tobi on 15 December 2026): never in the list, never searchable, never to a final editor who is not also on the team, never to a reviewer. Never by the person whose own submission it is in a team role (`App\Conference\SubmissionConflicts`).

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| conference_id | foreignId → conferences, restrictOnDelete | Conferences are never deleted by the application. |
| user_id | foreignId → users, nullable, nullOnDelete | Set when a signed-in member submits or saves the draft. Never set by matching an address, with one exception: when a member of the review team confirms a new account address, unlinked submissions with the old one are linked (`SubmissionConflicts::linkByAddress`, R5-42; compared letter by letter, R1-83). `AnonymizeMember::REFERENCES`: `unlink` (the submission keeps its own name and address and its private link until its normal deletion). |
| token_hash | char(64), unique | sha256 of the private link's token. Hidden on the model. |
| reference | string(40), nullable | "ERNC28-001": the conference's short name in capitals, a hyphen and three digits (four after 999). 40 because a short name may have 40 characters (R4-01) and R5-14 copies the number into `conference_abstracts.ref` (40); `SubmissionNumber` refuses a longer result. Given at "Submit now", from `conferences.submissions_next_number`. Unique with `conference_id`. Null for a draft. |
| status | string(10), default `draft` | `draft`, `submitted`, `revising` (a "Revisions requested" decision was sent), `revised`, `accepted`, `rejected`. Changes only at submit, at revision and when a decision is SENT, never when it is saved. The review status the team sees is worked out from `submission_reviews`, not stored. |
| title | string(300), nullable on a draft | |
| format | string(10), nullable on a draft | `talk`, `online`, `poster` (the words of `conference_abstracts.format`). |
| strand | string(80), nullable on a draft | One of the conference's strands at the time of saving (kept as text). |
| author_name | string(150), nullable on a draft | The corresponding author. For a member: the account's name at the time of saving. A draft needs only the address (R5-04). The form takes at most 120 characters (R5-03). |
| email | string(255), index | Lower case. For a member: the account's address. Hidden on the model. Never in a reviewer's page, a log, an export or an abstract. |
| affiliation | string(150), nullable on a draft | "University or organization". |
| coauthors | text, nullable | At most 29 lines and 650 characters; one per line "name, institution"; each name before the first comma at most 120 characters, so that R5-14's `authors` fit `AbstractLists::MAX_AUTHOR` (R5-03). |
| sections | json | Six `{heading, text}` in the fixed order; plain text, paragraphs by a blank line, each text at most 6,000 characters (`Submission::SECTION_TEXT`, the same as `AbstractLists::MAX_SECTION_TEXT`, so that the copy into an abstract in R5-14 always fits). No database default; the model sets `[]`. |
| reference_list | text, nullable | References, one per line, at most 80 lines of at most 1,000 characters and at most 16,000 characters in all, so that 4-byte characters still fit the 65,535 bytes of a `text` column (R5-03; the name avoids the reserved word `references`). |
| keywords | string(400), nullable on a draft | Three to five, comma-separated, each at most 60 characters. |
| unavailable_days | json, nullable | Dates (Y-m-d) among the conference's days. |
| registration_promised | boolean, default false | "If the abstract is accepted, at least one author registers for the conference." Not stored with a draft: ticked again at "Submit now" (R5-04, decided by Tobi). |
| coauthors_agreed | boolean, default false | The box of question 5. Required at submit; not stored with a draft (R5-04). |
| submitted_at | timestamp, explicitly nullable | |
| draft_saved_at | timestamp, explicitly nullable (R5-04) | The last save of a draft: set when the draft is stored and at every "Save the draft", never by "Submit now". It exists because `updated_at` also changes with a renewed link (R5-06). It is shown as "Draft, last saved at ..." and no keeping period counts from it. |
| revised_at | timestamp, explicitly nullable | |
| before_revision | json, nullable | What was first submitted, copied once, from the locked row, when the author's revision is stored (R5-12): `title`, `format`, `strand`, `affiliation`, `coauthors`, `sections` (rows of `heading` and `text`), `reference_list`, `keywords`, `unavailable_days` (every key always there, null when empty). Not the name or the address. Hidden on the model. MySQL sorts the keys of a JSON object, so it is read only through `Submission::firstVersion()`. |
| editor_conflict | boolean, default false | The final editor declared a conflict of interest: only an admin decides (R5-10). Who declared it is in `submission_editor_conflicts` (R5-43): `submission_id` and `user_id`, together the key, deleted with the submission and when the membership ends. That person sees nothing of the submission but its number, until it is accepted and sent: abstract drafts and the download of accepted abstracts hold it. An open review of theirs is handed back. A reviewer who hands back a review because of a conflict stands in the same table, without the mark (R5-45). Written by `FinalDecision::declareConflict()` and `OwnReview::handBack()`, removed by `clearConflict()` for whoever holds the role then, but never for somebody who handed back a review of it. |
| conference_abstract_id | foreignId → conference_abstracts, nullable, unique, nullOnDelete | The draft abstract made from it (R5-14). |
| abstract_made_at | timestamp, explicitly nullable (R5-14) | "An abstract was made from this submission once." Set in the same transaction as `conference_abstract_id`, never emptied by the application: if an admin deletes the abstract, the database empties the link but this time stays, so the button never makes it again (decided by Tobi, 20 December 2026). A time, not personal data; it goes with the submission. No index. |
| created_at, updated_at | timestamps | `updated_at` changes with a renewed link: no keeping period counts from it. |

Indexes: `token_hash` unique, unique `(conference_id, reference)`, `(conference_id, status)`, `email`. `user_id` has the index of its foreign key (MySQL and MariaDB make one; as on `lecture_proposals`).

As built by R5-04 (migration `add_draft_saved_at_to_submissions`): a draft row has `status` `draft`, no `reference`, no `submitted_at`, the token hash, the address in lower case (and `user_id` for a signed-in member), `draft_saved_at`, and the text as typed with an empty value stored as null; `sections` always holds the six rows, an empty text allowed. A draft is stored by `SubmissionForm::fillDraft()` and changed through the link by `SubmissionDraft::save()` (text and `draft_saved_at` only, under a row lock, only while it is still a draft). `SubmissionDraft::submit()` locks the conference row first, then the submission row, writes the full text, `status`, `submitted_at`, both boxes and the reference number, and keeps the token and `draft_saved_at`. The address, `user_id`, `conference_id`, `status` and `reference` are never changed through the link. Drafts that were never submitted are deleted 30 days after `submission_deadline_at` (R5-18). The e-mail `SubmissionDraftSaved` (conference, deadline, link: no typed text) goes to the typed address when a draft is stored on the Submit tab; "Save the draft" through the link sends nothing. The author's own actions write no log line, except the delete of R5-39: "Delete this draft" (`SubmissionDraft::delete()`) locks the row, checks again that it is a `draft`, removes it through `SubmissionDeleter::remove()` and writes one `content_log` line (`submission`, `deleted`, no actor, the submission id), and after the commit one record line `<unix seconds> submission <id> <created_at> deleted` through `WithdrawalRecord::appendSubmissionSafely()`, so that a restore deletes the draft again (R5-19). The reference number counter (`submissions_next_number`) is not changed. No e-mail.

As built by R5-12 (no migration, no column; `revised_at` and `before_revision` exist since R5-02): the author's revision (`SubmissionRevision::submit`) locks the submission row first and nothing else (no number is taken, so there is no lock on the conference row and no deadlock with `SubmissionDraft::submit`), reads the row again, and acts only if `status` is `revising`, `before_revision` is empty and the due day has not passed (the day is the later of the `revisions_due_on` of the sent round-1 decision and the conference's current `revisions_due_on`, compared as days at the end of the day in the conference's zone). It writes the snapshot of the locked row (never of the posted text), then the typed text (`SubmissionForm::writeText`), `revised_at` now and `status` `revised`. It never changes `email`, `author_name`, `user_id`, `token_hash`, `reference`, `conference_id`, `draft_saved_at` or `submitted_at`. A snapshot made before R5-12 (the seeder's, or any row made by R5-02 to R5-11) holds only title, sections, references and keywords; `Submission::firstVersion()['extended']` says whether the other five parts are in it, and the comparison "Changed in the revision" and the page of the reviewer leave those parts out or use the current values. No `content_log` line is written. The personal data is the same as before and is deleted with the submission (R5-13, R5-18).

As built by R5-13 (no migration, no column): `SubmissionContact` (`changeContact`, `renewLink`) and `SubmissionDeleter` (`delete`, `remove`) lock the submission row first (of its conference only) and nothing else, read the person again with the roles, check again (role, not their own, not a draft) and write in the same transaction. The contact form writes `author_name` and `email` (lower case, through the model) and, for a changed address, a new `token_hash` through `SubmissionLink::issue()`; it never writes `user_id`, `status`, `reference`, `draft_saved_at`, `submitted_at` or `revised_at`. The link e-mail (`SubmissionLinkMoved`, to the stored or the new address) is sent inside the transaction, so a failed e-mail changes nothing; the notice (`SubmissionAddressChanged`) goes to the old address after the commit. A change of address is refused when the submission belongs, by `user_id` or by its stored address, to an account that holds the role conference team, final editor, admin or reviewer. The contact form carries `contact_hash`, an HMAC with the app key of name and address. The delete removes the row; `submission_reviews` and `submission_decisions` go by their `cascadeOnDelete` keys (the database does it, so the model's guard "a sent decision is never deleted" is not touched); `conference_abstract_id` lives on the submission, so the abstract is untouched; `submissions_next_number` is not changed. What remains of a deleted submission: the `content_log` line (actor and submission id, 2 years) and one line of the record (id and creation time, 45 days after its month). No e-mail is sent on delete.

As built by R5-06 (no migration, no column): "Send me my link again" (`SubmissionLinkResender`) finds every row whose `email` equals the typed address (drafts and submitted, in every conference and state, a member's rows included), locks them by id, and gives each a new `token_hash` through `SubmissionLink::issue()`; `updated_at` changes with it, `draft_saved_at`, `status` and everything else stay. Nothing is stored about a request: no row, no `content_log` line, no address in the session; the limits live in the cache under keys made by `LimitKey`, and the only log lines are two fixed warnings without data.

As built by R5-14 (migration `add_abstract_made_at_to_submissions`): `AbstractFromSubmission::createAll()` (the button "Create abstract drafts from the accepted submissions") first reads the candidates (`status` `accepted`, no `conference_abstract_id`, no `abstract_made_at`, a decision row `accept` with `sent_at`, not the person's own), then opens one transaction whose first query locks those submission rows in id order, reads the person again with the roles (403 without `manage-conference`), and checks every row again under the lock. Per row, in the natural order of the reference numbers: a `ref` that exists in the conference is skipped and counted (the submission is not touched); a row whose values do not fit the limits of `conference_abstracts` is skipped and counted, never cut; else one `conference_abstracts` row is saved through the model (`status` `draft`, `position` after the conference's highest, `ref` the reference number, `title`, `byline` from `SubmissionForm::byline()`, `authors` (the corresponding author and the part before the first comma of each co-author line), `sections`, `keywords`, `references`, `format` the same word), then `conference_abstract_id` and `abstract_made_at` are set, and two log lines (`abstract` / `created`, `submission` / `copied`) are written. Never copied: the address, `user_id`, the strand, the days, the first version, any review, decision, feedback or date. A submission accepted after a revision is copied with its revised text. No e-mail is sent.

As built by R5-16 (no migration, no column, no table; `submissions.user_id` since R5-02 is the link): a signed-in member reaches their own rows at `/submissions/mine/{id}` (found through `User::submissions()` only, never by address; every other case is the same 404) and sees them in the member overview (`App\Conference\MemberSubmissions::overview()`: the rows in "For you", newest first, and the tile "<conference> submissions" with the count of the non-draft rows of the newest row's conference while that conference takes submissions). Everything the member does there goes through the same classes as the private link (`SubmissionDraft`, `SubmissionRevision`) and writes nothing new; "Submit now" sends `SubmissionReceived` with the address of the member page (no token exists there). "Download my data" gets two parts from `MemberSubmissions`. `submissions` (the member's rows by `user_id`, oldest first, drafts included): `conference`, `reference`, `status` ("Draft" or the author's word), `title`, `format` (label), `strand`, `name`, `email`, `university_or_organization`, `co_authors`, `sections` (heading, text), `references`, `keywords`, `days_you_cannot_present`, `registration_promised`, `co_authors_agreed`, `draft_saved_at`, `submitted_at`, `revised_at` (UTC, ISO 8601 with `Z`), `first_version` (the text before a revision, only once revised) and `decisions` (SENT ones only: `decision`, `feedback`, `sent_at`, `revisions_due_on`). `reviews_written` (the member's rows in `submission_reviews` by `reviewer_id`, oldest first): `conference`, `reference`, `status` ("Open", "Done", "Handed back"), `recommendation` (label), `comments`, `assigned_at`, `completed_at`; never the title, the authors or the text of the abstract, another review or the decision. Never in either part: an id, the token hash, `editor_conflict`, the internal status, a review of the member's own submission, a reviewer, `decided_by`, an unsent decision, a send mark, `conference_abstract_id` or `abstract_made_at`. The final editor's own decisions and a team member's actions are not in a download (work for ERN in a team role). The number of queries does not depend on the number of rows.

Writers: the Submit tab and the private link (R5-03, R5-04, by the author; the revision, R5-12, through `App\Conference\SubmissionRevision::submit()`: the text columns, `before_revision`, `revised_at` and `status` `revised`, in one transaction under the row lock, once, while `status` is `revising` and the due day has not passed), `SubmissionLink` (token only), the decision sending (status, R5-11), the contact form (`author_name`, `email`, R5-13), the copy into abstracts (`conference_abstract_id` and `abstract_made_at`, R5-14), the admin delete and the daily rule (R5-13, R5-18). Nothing is fillable.

### submission_reviews (personal data)

An assignment of one reviewer to one submission, and the review itself. At most two rows that are not `conflict` per submission.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| submission_id | foreignId → submissions, cascadeOnDelete | |
| reviewer_id | foreignId → users, nullable, nullOnDelete | `AnonymizeMember::REFERENCES`: `unlink`. An open row without a reviewer counts as a free place ("The reviewer left: choose another."); a done row stays as "Reviewer 1" or "Reviewer 2". |
| assigned_by | foreignId → users, nullable, nullOnDelete | `keep`. |
| status | string(10), default `open` | `open`, `done`, `conflict`. |
| recommendation | string(10), nullable | `accept`, `revise`, `reject` (shown as Acceptance, Acceptance subject to revisions, Rejection). |
| comments | text, nullable | At most 4,000 characters. For the final editor. Emptied when the row becomes `conflict`. Never shown to the author or to the other reviewer, never in an e-mail. |
| assigned_at | timestamp, explicitly nullable | |
| completed_at | timestamp, explicitly nullable | The last save of a complete review. |
| created_at, updated_at | timestamps | |

Unique `(submission_id, reviewer_id)`. Index `(reviewer_id, status)`. Read by the reviewer (own rows only, through a policy), the conference team and the final editor. Locked once a decision of round 1 is saved.

As built by R5-08 (migration `create_submission_reviews_table`): exactly the columns above. The key and index names are given by hand and are under 64 characters: unique `sub_reviews_submission_reviewer_unique`, index `sub_reviews_reviewer_status_index`, keys `sub_reviews_submission_fk`, `sub_reviews_reviewer_fk`, `sub_reviews_assigned_by_fk`. The unique index allows several rows without a reviewer (SQLite, MySQL 8 and MariaDB 10.11 treat empty values as different). The model refuses a state or a recommendation that is not in its lists. Written by `App\Conference\ReviewerAssignment` (the team: assign and remove) and `App\Conference\OwnReview` (the reviewer: save and hand back, R5-09): all four actions lock the submission row first, read the rows again inside the lock and write their `content_log` lines in the same transaction. **Places:** a place is taken by a `done` row, or by an `open` row whose reviewer can still review (`SubmissionConflicts::canReview()`: approved, membership not ended, no "End my membership" sent, holds the role Reviewer). A `conflict` row and an open row without such a reviewer take none; "Assign the reviewers" deletes those open rows first (one `unassigned` line each), so there are never more than two rows that are not `conflict`. **Pool** (`SubmissionConflicts::reviewerPool()`): members who can review, minus the author (by account, and by the account's address in any case), minus anyone with any row on the submission (open or done: already asked; `conflict`: never again). The table shows "None yet" or "<n> of <m> done" and the review status from the counts `open_reviews_count` (open rows whose reviewer can still review) and `done_reviews_count`. Removing an open assignment deletes the row (an open row holds no text); a finished review cannot be removed. Log lines: `assigned` once per reviewer chosen and `unassigned` once per removed row (kind `submission`, actor, the submission id). The invented reviews of the ERNC99 examples come from `SubmissionSeeder`, only when the invented reviewers of `MemberSeeder` exist.

As built by R5-09 (no migration): **Save** (`OwnReview::save`) sets `recommendation`, `comments` (trimmed, line breaks as `\n`, at most 4,000 characters), `status` `done` and `completed_at` to now, on every save. **Hand back** (`OwnReview::handBack`) sets `status` `conflict` and empties `recommendation`, `comments` and `completed_at`; `reviewer_id` stays, which keeps the person out of `reviewerPool()` for good; no reason is stored. A finished review can be handed back too. Both lock the submission row first, read the row again by id, submission and reviewer (status `open` or `done`, the person still able to review, not their own submission) and ask `ReviewerAssignment::isOpenFor()`: the one rule for "can still be changed" (R5-10, done: "no saved round-1 decision" now locks the review form and the hand-back as well). The `content_log` line (`reviewed` or `conflict`, actor, submission id) is written in the same transaction and never holds a recommendation or a word of the comments. Read by the reviewer through `SubmissionReviewPolicy::review` (own row only, 404 for any other). An open row of a reviewer who left, or a handed-back row, answers 404 to everybody on the reviewer's pages.

### submission_decisions (personal data)

The final editor's decision per round. Round 1 after the reviews, round 2 after a revision.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| submission_id | foreignId → submissions, cascadeOnDelete | |
| round | tinyint unsigned | 1 or 2. Unique with `submission_id`. |
| result | string(10) | `accept`, `revise` (round 1 only), `reject`. |
| feedback | text, nullable | At most 4,000 characters. Shown to the author on the submission page once sent. Never in an e-mail. |
| decided_by | foreignId → users, nullable, nullOnDelete | `keep`. Shown in the admin area only. |
| saved_at | timestamp, nullable in the database, always set by the code | |
| send_requested_at | timestamp, explicitly nullable | Set by "Send all saved decisions"; emptied by a restore for a decision that is waiting to be sent, kept for a sent one (R5-19). |
| send_failures | tinyint unsigned, default 0 | After 3 failed runs the request is emptied and the row is listed. |
| sent_at | timestamp, explicitly nullable | Once set, the row never changes. |
| revisions_due_on | date, nullable | The date of "Revised abstracts due on" at the moment of sending, for `revise` only (R5-11). The author was told this date; a later change of the conference's date does not change it. |
| send_requested_by | foreignId → users, nullable, nullOnDelete | Who pressed "Send all saved decisions" (R5-11). `keep`. The actor of the job's `sent` log line. |
| created_at, updated_at | timestamps | |

An unsent decision can be changed or deleted ("Change the decision"); a sent one is history.

As built by R5-10 (migration `create_submission_decisions_table`): exactly the columns above, with these differences and details. `saved_at` is explicitly nullable in the schema (a second NOT NULL timestamp is refused on servers with `explicit_defaults_for_timestamp` off, the reason of R5-08), but the code always sets it and the model refuses an empty one. Names are given by hand and are under 64 characters: unique `sub_decisions_submission_round_unique` (`submission_id`, `round`), keys `sub_decisions_submission_fk` (cascade) and `sub_decisions_decided_by_fk` (set null). There is no JSON column and no other index (R5-11 added one on `send_requested_at`). The model `SubmissionDecision` refuses an unknown result, a round other than 1 or 2, `revise` in round 2, an empty `saved_at`, any change to a row whose `sent_at` was already set, and the deleting of such a row (the delete of a whole submission cascades in the database and is not affected). `RESULTS` are the words of the final editor's select (Acceptance, Acceptance subject to revisions, Rejection); `AUTHOR_WORDS` are the words the author reads (Accepted, Revisions requested, Not accepted), the same as `AuthorStatus::LABELS`.

**Current round** (`FinalDecision::currentRound`): `submitted` gives 1, `revised` gives 2, any other status gives none (`revising` waits for the author; `accepted` and `rejected` are final). A draft never gets this far (404). **Save** (`FinalDecision::save`) writes one row for the current round (`result`, `feedback` trimmed with `\n` line breaks and at most 4,000 characters, `decided_by`, `saved_at`) and changes no `status`; it sends nothing. It is refused when a row of this round exists already, in round 1 without a finished review (a finished review of a reviewer who left counts), for "Acceptance subject to revisions" without feedback, and for it without a "Revised abstracts due on" date that is today or later in the conference's zone. **Change** (`remove`) deletes the unsent row of the current round; **declare** and **clear** set and unset `submissions.editor_conflict`. All four lock the submission row first, read the decisions, the reviews and the person (with roles) again inside the lock, check again (role, not own submission, the conflict rule, the round), write, and write the `content_log` line in the same transaction: the same order as `ReviewerAssignment` and `OwnReview`, so a review save and a decision save can never overlap.

**`ReviewerAssignment::isOpenFor()`** (the one rule for "the reviews can still be changed", R5-08, R5-09) now means: `submissions.status` is `submitted` and no round-1 decision row exists (a saved row counts, sent or not; "Change the decision" opens the reviews again). If the model carries the attribute `has_round_one_decision` (from `withExists`), that value is used, so "My reviews" asks once for all rows; every writer works on the freshly locked row, which never carries it, and so always asks the database.

### Log lines (no new table)

`content_log` gets the kind `submission` and the action words `assigned`, `unassigned`, `reviewed`, `conflict`, `decided`, `decision_removed`, `editor_conflict`, `editor_cleared` (R5-10: an admin let the final editor decide again), `sent`, `contact_changed`, `link_renewed`, `deleted`, `deleted_by_rule`, `copied`, `exported` (all within 20 characters; ids only: the submission id, or the conference id for `exported` and a count for `deleted_by_rule`). The copy into abstracts also writes `abstract` / `created` per abstract. The author's own actions (save, submit, revise) and "Send me my link again" write no log line, except "Delete this draft" (R5-39: `deleted`, no actor, the submission id).

### Files

None. Submissions are text only; nothing is uploaded.

### The record after a restore (R5-19)

The same folder, class and rules as R3-32 and R4-37, in own month files `storage/app/erasures/submissions-YYYY-MM.txt`. A line: `<unix seconds> submission <id> <created_at of the row, unix seconds> deleted`. Written after the commit of an admin's delete (R5-13) and of an author's "Delete this draft" (R5-39), never by the daily rule. Since R5-13 `App\Teaching\WithdrawalRecord` writes these lines (`appendSubmission()`, `appendSubmissionSafely()`), deletes the old month files with `prune()` and the encrypted copy of `BackupCopy` carries them; R5-19 reads them (`submissionEntries()`) and applies them. R5-39 writes the same line for a draft its author deleted. No name, title, address, reference or member id. The restore deletes the matching rows again (id and creation time must match), empties the marks of every unsent waiting decision (sent rows keep theirs), and prints counts only. Kept 45 days after its month ends, carried by the encrypted weekly copy.

As built by R5-19 (no migration, no route, no view, no e-mail). `WithdrawalRecord::submissionEntries()` reads the lines in record order (month files oldest first, lines in file order); an unreadable or damaged file stops the restore with the record's fixed sentence ("... Nothing was changed. ..."), before the site goes down and again after. After the migration, the abstract take-downs and the counters, `ReapplySubmissionDeletions` takes the lines at or after the backup time minus 5 minutes (the margin of R3-32), groups them by id and creation time, and for each group, in its own transaction with the row locked: a missing row, or one whose `created_at` differs, is left alone; otherwise `SubmissionDeleter::remove()` (reviews and decisions go by the cascade, an abstract made from it stays, `abstract_made_at` and the counter are not touched) and one `content_log` line `submission` / `deleted`, the submission id as `item_id`, no actor. A draft is deleted the same way (no status check). Nothing is written to the record, no e-mail is sent. Directly after, `DecisionSender::unmarkAfterRestore()` sets `send_requested_at`, `send_requested_by` and `send_failures` to empty or 0 for every decision with a request and no `sent_at`, so the every-minute job sends nothing that the backup had marked; sent rows and listed rows (no request) are untouched. Then `ern:delete-old-submissions` (R5-18) runs, after the re-delete. The output holds counts and fixed text only: "Submissions deleted again: N. Decisions waiting to be sent: M (press Send again after checking)." (M is every saved decision that is not sent, of all conferences, counted after the clean-ups), "Reference number counters kept from before the restore: K.", a fixed warning about what is lost, and, when the backup is older than the record, "The backup is older than the record of deleted submissions. ...".

**The reference number counter (decided by Tobi on 20 December 2026).** A submission made after the backup is lost, but its author holds its number. Before the database is replaced, `SubmissionNumberFloor::snapshot()` reads `id`, `created_at` and `submissions_next_number` of every conference; after the restore `apply()` sets the restored counter to the higher of the two, for a conference with the same id and creation time. A number is never given twice; the numbers may have a gap. A conference made after the backup is gone and not touched.

### Retention (release 5, question 4)

| What | Deleted |
|---|---|
| A draft never submitted | 30 days after `submission_deadline_at`, by the daily `ern:delete-old-submissions` |
| A submission not accepted | 90 days after the `sent_at` of its "Rejection" |
| A submission with "Revisions requested" that was never revised | 90 days after the end of `revisions_due_on` |
| Every other submission, accepted ones included | 90 days after the conference's last day (`end_date` in its zone) |
| Reviews and decisions | With their submission (foreign key cascade) |
| On request | At once, by an admin after the fresh password check (R5-13); recorded for a restore (R5-19) |
| The abstract made from an accepted submission | Kept with the conference's archive (release 4 rules); its `conference_abstract_id` link goes with the submission |
| `content_log` lines | 2 years, ids only, as before |
| Restore record files | 45 days after their month ends |
| Nightly backups | 30 days, as before; the restore applies admin deletions again and the daily rule runs after it |

The daily job counts from the stored dates named above, never from `updated_at`, and also runs after a restore.

As built by R5-18 (no migration, no route, no view, no e-mail): the daily command `ern:delete-old-submissions` uses `App\Conference\SubmissionRetention::isDue()` (one place for the rule, used for the list and again under the lock). "Due" means on or before the limit, and the conference values are the current ones on the conference row. Four rules: (1) `draft`: `submission_deadline_at` + 30 days, an instant in UTC. (2) `rejected`: the latest `sent_at` of a decision with result `reject` + 90 days, an instant in UTC (a round-2 rejection counts from its own sending). (3) `revising`: `SubmissionRevision::dueOn()` (the later of the stored and the current due date, never a copy of the rule), counted in days in the conference's zone: the row goes when today in that zone is on or after day D + 91, which is 90 full days after the end of day D. (4) `submitted`, `revised` and `accepted`: the same day count from `end_date`. The days are compared as plain dates (`Y-m-d`), so summer time cannot move a limit. A `revised` row follows its final decision: waiting for round 2 or accepted in round 2 is rule 4, rejected in round 2 is rule 2. **A missing date falls back to rule 4** (decided by Tobi on 20 December 2026): a draft whose conference has no deadline any more, a `revising` row with no due date at all, and a `rejected` row with no sent rejection are deleted 90 days after the conference's last day, like every other submission. `end_date` is never empty, so nothing is kept forever. Never counted: `created_at`, `updated_at`, `draft_saved_at`, `submitted_at`. No exception: an abstract made from the row, `editor_conflict`, waiting sends and open reviews do not keep a row. The list is read without any personal column (`id`, `conference_id`, `status`); each row then goes in its own transaction under a lock on the submission row only (no conference lock, so no deadlock with "Submit now", which locks the conference first); the rule is checked again there with a fresh conference, so a decision sent or a date moved since the list keeps the row. `SubmissionDeleter::remove()` deletes it; the reviews and decisions go by the cascade; the abstract stays and the reference counter is not changed. **No record line** (`submissions-YYYY-MM.txt`) is written, because the rule depends on stored dates and the clock only: after a restore the same rows are due again and the restore's own run (`ern:delete-old-submissions`, after `ern:delete-old-proposals`) deletes them. One `content_log` line `submission` / `deleted_by_rule`, no actor, `item_id` = the number deleted (a count, not an id), only when something was deleted; the admin Logs page reads "Deleted 3 old submission(s) by the keeping rules". No line per row. The output holds counts only. A failure on one row logs the id and the class of the error (never `report()`, never a text) and the job goes on with the next; the exit code is then failure.

### Code that connects it

- `App\Conference\SubmissionWindow` (open, closed, deadline text), `SubmissionLink` (token, like `App\Teaching\ProposalLink`), `SubmissionNumber`, `WordCount`, `SubmissionConflicts` (the one rule for "own submission" and the reviewer pool), `OwnReview` and `SubmissionReviewPolicy` (R5-09: the reviewer's save and hand-back, and who may open a review), `FinalDecision` and `FinalDecisionException` (R5-10: save, change, declare and clear, and the take-over of the reviewer comments), `App\Mail\SubmissionDecided` (R5-10 builds the class and its preview; R5-11 sends it, built through `DecisionSender::mailFor`), `SubmissionLimits` (like `ProposalLimits`), `SubmissionDraft` (R5-04: "Save the draft" and "Submit now" through the link, under locks), `DecisionSender` and `DecisionSendFailed` (R5-11, built: the one place that sends a decision, used by the button, by "Send all saved decisions" and by `ern:send-decisions`; `App\Console\Commands\SendDecisions`), `AbstractFromSubmission` (R5-14). `AuthorStatus` (R5-05: the state of a submitted abstract that its author may see, worked out from `submissions.status` only; reused by R5-16).
- `App\Http\Middleware\StartSessionWithoutPrivateLinks` and `SecurityHeaders`: `/submissions` and everything under it.
- `App\Conference\MemberSubmissions` (R5-16): the member overview rows and tile, and the two parts of "Download my data"; `User::submissions()` and `User::reviewsWritten()`.
- `App\Members\AnonymizeMember::REFERENCES`: `submissions.user_id => unlink`, `submission_reviews.reviewer_id => unlink`, `submission_reviews.assigned_by => keep`, `submission_decisions.decided_by => keep`, `submission_decisions.send_requested_by => keep` (R5-11). "Download my data": `submissions` and `reviews_written`.
- `App\Auth\Permissions`: new gate `see-submissions` (conference team, final editor, admin).
- `App\Members\PrivilegedRoles::watched()` adds `reviewer` and `conference_team` (R5-19, built). `App\Conference\ReapplySubmissionDeletions`, `SubmissionNumberFloor` and `DecisionSender::unmarkAfterRestore()` / `unsentCount()` (R5-19, built): the restore.
- Scheduler: `ern:send-decisions` every minute (`withoutOverlapping`; built by R5-11), `ern:delete-old-submissions` daily.

---

### Changes to earlier sections (made by the release 5 task that builds each part)

1. **"Release 1: ending a membership (R1-31)", table "Other places":** add a row: `submissions` (R5-02): the member's submissions stay, unlinked (`user_id` empty), with their own name and address until their normal deletion; the private link keeps working. Add a row: `submission_reviews` (R5-08): `reviewer_id` emptied, the review stays as "Reviewer 1" or "2"; `assigned_by` and `submission_decisions.decided_by` kept as ids. *Done by R5-02, R5-08 and R5-10.*
2. **"Release 1: logs and the team sign-in record (R1-38)", `content_log` table:** the `kind` row gets `submission`; the `action` row gets the fifteen words of "Release 5: Log lines". The sentence "who saved or deleted what in the Content and Conference tabs" stays true. *By the task that first writes each word. Done for `submission`, `assigned` and `unassigned` by R5-08, for `reviewed` and `conflict` by R5-09, and for `decided`, `decision_removed`, `editor_conflict` and `editor_cleared` by R5-10, for `sent` by R5-11, and for `contact_changed`, `link_renewed` and `deleted` (three words, all within 20 characters) by R5-13, and for `copied` by R5-14, for `deleted_by_rule` by R5-18, and for `exported` by R5-15.*
3. **"Release 1: ended memberships after a restore (R1-32)", table `restore_role_differences`:** "admin, final editor or member-management roles" becomes "admin, final editor, member-management, reviewer or conference team roles". *Done by R5-19.*
4. **"Release 1: keeping periods (R1-39)":** add one sentence after the table: "Submissions, their reviews and decisions (release 5) are deleted by their own daily job `ern:delete-old-submissions`, which also runs after a restore." *Done by R5-18.*
5. **"Release 4: withdrawn agreements and hidden abstracts after a restore (R4-37)":** add one sentence at the end: "Release 5 adds its own month files `submissions-YYYY-MM.txt` (see "Release 5: The record after a restore")." *Done by R5-19.*
6. **"Release 4: Conference pages", "Overview", last paragraph:** "Not stored anywhere: ... any presenter's e-mail address. No e-mail is sent by this release" stays true for release 4; add: "Release 5 stores the corresponding author's address in `submissions` only, until the submission is deleted; it never reaches `conference_abstracts`." *By R5-02.*
7. **"Release 4", `conference_abstracts`, row `ref`:** "The reference number from the current site's export." becomes "The reference number from the current site's export, or of the submission it was made from (R5-14)." And after "Rules (built in R4-03)": "A second writer since R5-14: `AbstractFromSubmission` creates drafts from accepted submissions through the model (never an e-mail address, a review or the days)." *Done by R5-14.*
8. **"Release 4", "Retention (release 4)", row "Abstracts ...":** add "An abstract made from a submission stays when the submission is deleted." *Done by R5-18.*
9. **"Release 4", "Code that connects it", the import bullet:** add "The CSV export of R5-15 writes the same layout." *Done by R5-15.*
10. **"Release 3: Teaching library", "Code that connects it" (and R3-32 section):** `App\Teaching\WithdrawalRecord` now also writes `submissions-YYYY-MM.txt`; name it in the R3-32 section's first sentence. *Done by R5-19.*

## Release 6: Feeds and calendar

Planned on 20 December 2026 by `/plan-release 6`. Three new tables (`press_sources`, `press_items`, `digest_stop_links`), two new columns on `saved_searches`, two new record files for a restore, one new key in `system_values`. No change to `publications`, `events` or `users`. All migrations run on SQLite, MySQL and MariaDB (timestamp columns other than the first are explicitly nullable, as in R5-08). Times in UTC. The parts marked "(question n)" follow the open questions at the top of release 6 in `docs/BACKLOG.md` and are built only after Tobi's answer.

### Overview

```
users ─┬─< saved_searches (new: email_frequency, digest_checked_at)
       ├─< digest_stop_links (user_id: one row per saved-search e-mail sent)
       ├─(created_by)─< press_sources ──< press_items
       └─(decided_by)───────────────────< press_items
publications (unchanged) ── read by the saved-search e-mail and the "New articles" tab
events, conferences, series_lectures (unchanged) ── read by the events page and the one-entry calendar file
```

Personal data in this release:

- `saved_searches.email_frequency` and `digest_checked_at`: that a member wants e-mails about a search, and when the platform last looked for that member. The search itself was already personal data (release 2).
- `digest_stop_links`: which member an e-mail went to, and when (only the hash of the link is stored).
- `press_items.decided_by` and `press_sources.created_by`: which editor checked a headline or added a source (team work, ids only, like `publication_candidates.decided_by`).
- Press headlines may name public people (players, managers). They are public headlines of the press, kept short (headline, link, date, one category) and deleted by the rules below. The author line of a press article is never read or stored.

Not stored anywhere: the stop link's token (only its sha256), a press article's text, summary, author, image or any HTML from outside, the answer body of a feed, an error text from an outside server, which member opened which headline or which "New article" (the pages are read only), the visitor's own time zone (worked out in the browser only).

Public: nothing new is public except the one-entry calendar files of `/events/{entry}.ics` (public data that `/events.ics` already holds). New articles and press are for members only (`docs/DECISIONS.md` section 3).

### saved_searches: new columns (R6-06)

| Field | Type | Notes |
|---|---|---|
| email_frequency | string(5), default `none` | `week` ("Every week"), `month` ("Every month") or `none` ("No e-mail"). Every row that exists before the migration gets `none` (question 2). A search saved with "Save this search" after release 6 starts with `week`, as in the mockup (question 2); a search moved from the browser (R2-11) starts with `none`. Set by the member on `/saved` (`PUT /saved/searches/{search}/emails`), set to `none` for all of a member's rows by the stop link (R6-07) and by a restore (R6-10). Not fillable. |
| digest_checked_at | timestamp, explicitly nullable | Entries whose `publications.added_at` is after this time are "new" for the next e-mail. Set to now when the member switches e-mails on (from `none` to `week` or `month`; a change between `week` and `month` keeps it), and to the run's start minus 5 minutes for every due row of a member when the job has looked at that member (e-mail sent or nothing new). Set to now for every row with e-mails on after a restore (R6-10), so no entry is mailed twice. Empty while `none`. |

Index: `(email_frequency, digest_checked_at)`, so the job finds due rows without reading every search.

Who reads and writes: the member (own rows only, through `$request->user()`, so another member's id answers 404), the job `ern:send-search-digests`, the stop link, a restore. No admin page shows them. "Download my data" adds to each entry of `saved_searches`: `emails` ("Every week", "Every month", "No e-mail") and `emails_checked_at` (ISO 8601, UTC, or empty). Deleted with the row (on "Remove", and when a membership ends: `saved_searches.user_id` is already `delete`).

The search words go into an e-mail only as the label of the member's own search, only in the body of the saved-search e-mail, only to the member's account address, never in the subject, a log line or the `digest_stop_links` row (question 2; this changes one sentence of the release 2 section, see "Changes to earlier sections").

As built by R6-06: migration `2027_01_23_100000_add_email_frequency_to_saved_searches` (index `saved_searches_digest_due_index`, named on purpose). `SavedSearch` has the constants `WEEK`, `MONTH`, `NONE`, `FREQUENCIES` (the order of the select), `emailsOn()`, `frequencyLabel()` and the scope `emailsOn` (`SavedSearch::query()->emailsOn()`, for R6-08); the two columns are not fillable. `App\Database\SavedSearches::setFrequency()` is the one place that changes the choice: it locks the member row first, then the search row (the same order the stop link and the job must use). From `none` to `week` or `month` it sets `digest_checked_at` to now; between `week` and `month` it keeps it (and fills it when it is empty); to `none` it empties it. `SavedSearches::remove()` is "Remove". When e-mails were on and are switched off, or the search is removed while they were on, one line `<unix seconds> search <id> <created_at, unix seconds> emails-off` goes into `searches-YYYY-MM.txt` after the commit (`WithdrawalRecord::appendSearchSafely()`, decided by Tobi on 20 December 2026 for "Remove"); a failed write is reported with the class only and never blocks the change. "Download my data" times are ISO 8601 with `+00:00` (the form every time in the download has), not `Z`.

### digest_stop_links (personal data, R6-07)

One row per saved-search e-mail that was sent. Its token is the key of the one-click stop link in that e-mail (`List-Unsubscribe`). One row per e-mail and not one per member, because a token is stored only as its hash and so cannot be put into a second e-mail; this keeps the link of every older e-mail working until the row is deleted.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | foreignId → users, cascadeOnDelete | `AnonymizeMember::REFERENCES`: `delete`. |
| token_hash | char(64), unique | sha256 of a 48-character token from a secure random generator (`Str::random`). The token exists only inside the e-mail. Never in a log, the session, a page, a flash message, the jobs table or the cache. |
| created_at | timestamp | The time the e-mail was sent. Index for the deleting job. |

Written only by `App\Database\DigestStopLink::issue()`, inside the transaction that sends the e-mail (a failed e-mail rolls the row back). Read only by `DigestStopLink::find()` on `/saved/stop-emails/{token}`. Pressing the button (or the one-click POST of a mail program) sets `email_frequency` to `none` for every saved search of that member (question 3); the row itself stays, so a second press gives the same answer. Deleted 180 days after `created_at` by `ern:delete-old-stop-links` (daily and after a restore); after that, the link of that e-mail shows "This link does not work anymore." with the way to stop the e-mails after signing in. Deleted at once when the membership ends.

As built by R6-07: migration `2027_01_25_100000_create_digest_stop_links_table` (indexes `digest_stop_links_user_id_foreign`, `digest_stop_links_token_hash_unique`, `digest_stop_links_created_at_index`; `created_at` is the only timestamp and has a default, no `updated_at`, no `used_at`, no address, no browser). There is no Eloquent model: `App\Database\DigestStopLink` is a small class on the query builder (`issue()`, `find()`, `url()`), because nothing else reads the table. `find()` refuses a token of the wrong shape before any query, a token older than 180 days (`DigestStopLink::KEEP_DAYS`, the same limit the deleting job of R6-09 uses, so a link stops working on the day it is 180 days old even if the job has not run) and a member whose membership ended; all three give the same answer as an unknown token. The stop is `SavedSearches::stopAll()`: it locks the member row first (the same order as `setFrequency()`), switches only searches whose e-mails are on to `none` with an empty `digest_checked_at`, and after the commit, when at least one was on, writes the line `<unix seconds> member <user id> <users.created_at, unix seconds> emails-off` to `searches-YYYY-MM.txt` (`WithdrawalRecord::appendSearchMemberSafely()`). "Download my data" lists the days (UTC, `Y-m-d`, each once) on which a saved-search e-mail was sent to the member, from `digest_stop_links.created_at` (decided by Tobi on 20 December 2026): under the key `saved_search_emails_sent_on`, never a link, a token or its hash.

As built by R6-09: no migration. `DigestStopLink::deleteOld()` deletes the rows whose `created_at` is on or before now minus `KEEP_DAYS`: the exact complement of `find()`, so no row goes while its link still works and none stays that does not. The command `ern:delete-old-stop-links` (daily, and after a restore) prints the count only and writes no `content_log` line (the e-mails are the member's own, not team work).

As built by R6-08: no migration. The job `ern:send-search-digests` (`App\Database\SearchDigestSender`, reading in `App\Database\SearchDigest`) takes the run's start once (UTC) and looks up to the start minus 5 minutes (`SearchDigest::MARGIN_MINUTES`): new entries are those with `added_at` after the search's `digest_checked_at` and up to and including that cut-off, and the marker is set to the cut-off, not to the start. An entry is published with `added_at` = now inside the queue's transaction, so one committing a few seconds after a run read the table would otherwise stay behind the marker for ever; with the margin it comes in the next e-mail. A search is due when its e-mails are on and `digest_checked_at` is at least 168 hours old ("Every week") or at least one calendar month old counted back from the start without overflow ("Every month": checked on 31 January is due on 1 March, checked on 28 February on 28 March). A search with e-mails on and no marker is due with nothing new: its marker is set and no e-mail goes. While one search of a member is due, the searches that would be due within the next 24 hours go along in the same e-mail (`SearchDigest::dueTogether()`, R1-97), so two searches saved one after the other bring one e-mail. Who gets it: approved members who have not ended or asked to end their membership (the rule of the e-mail to all members) and who hold the member role, checked again under the lock. One member is one transaction with the member row locked first, then their due searches read again; the stop link (`DigestStopLink::issue()`), the times and the e-mail are in it, so a failed e-mail rolls all three back. At most 10 entries are listed per search, the rest is "and k more" with the search's address. The subject counts each entry once, also when it matches several searches (since R1-97), and never holds a search word. The job writes nothing else: `saved_searches.digest_checked_at`, `digest_stop_links` and the three `system_values` keys above. It waits while an e-mail to all members (waiting, sending or paused) or a decision that was marked and not sent is going out.

### press_sources (R6-02)

A press site whose public feed the platform reads. The list is the allowed hosts: the platform fetches only from hosts of active sources, and links a headline only to hosts of a source in the list (active or paused).

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| name | string(80) | "The Esports Radar". Shown to members on the Press tab and its source chips. |
| feed_url | string(2048), not unique | "Web address of the feed", stored normalized (lower-case scheme and host, `:443` and the fragment removed, path and query as typed). `https` only, no user name or password, no port other than 443, a host name with a dot (never an IP address, `localhost` or a name ending in `.local`, `.localhost`, `.internal`, `.lan`, `.home.arpa`, `.test`, `.example`, `.invalid`), never the platform's own host. Checked by `App\Press\FeedAddress` when saved (by its letters only: no name lookup and no request) and again before every fetch. |
| feed_hash | char(64), unique | sha256 of the normalized `feed_url`. This is the unique key, so the same feed cannot be listed twice (also in another case or with `:443`). A unique index on the 2,048-character address itself would pass on SQLite but be refused by MySQL and MariaDB (longer than the 3,072-byte key limit); the same way as `token_hash`. Index `press_sources_feed_hash_unique`. |
| site_url | string(2048) | "Website of the source", the same rules, also stored normalized. Hosts may repeat across sources (two sections of one site are fine); only the feed address is unique. Headline links may point to the host of `site_url` or of `feed_url` (each also with or without a leading `www.`), nothing else. |
| status | string(8), default `active` | `active` or `paused`. A paused source is not fetched and "Collect now" is not offered for it (R6-03); its waiting headlines stay in the check list and its shown ones stay on the Press tab. |
| etag, last_modified | string(255), string(64), nullable | Emptied when an editor changes the feed address (with `last_problem`, and `failures` set to 0), so the old feed's validators are never sent to the new one. From the last answer, sent back as `If-None-Match` and `If-Modified-Since` (a polite feed reader). Only these two header values of an answer are kept. |
| last_fetched_at, last_success_at | timestamps, explicitly nullable | |
| last_problem | string(20), nullable | A fixed word, never a text from outside: `timeout`, `too-large`, `moved`, `answer-<code>`, `not-a-feed`, `address-refused`, `no-items`, `links-refused` (every headline linked to a host outside the source's own hosts) and `failed` (anything else; the log line holds the exception class only). |
| failures | unsigned tinyint, default 0 | Days in a row with a failed fetch; 0 after a success. Three or more: an overview line (R6-11). |
| created_by | foreignId → users, nullable, nullOnDelete | `keep`. |
| created_at, updated_at | timestamps | |

At most 10 sources (`PressSource::MAX`, also checked under a row lock when saving). Read and written by editors and admins (gate `edit-content`) under `/admin/content/press/sources`. Members see only the name. "Remove the source" deletes the row and, by the key, all its headlines. A restore brings back a source removed after the backup; the steps in `docs/DEPLOY.md` say to check the list (as for sponsors, R4-18). Not personal data apart from `created_by`, which stays as an id when a membership ends and goes with the row when an editor removes the source. The source is not part of "Download my data" (team work).

As built by R6-02: migration `2027_01_22_100000_create_press_sources_table`. `PressSource` has nothing fillable; the controller sets every value. `PressSource::problemSentence()` turns `last_problem` into the plain sentences of the list (R6-03 uses the same map). Log: `content_log` kind `press_source`, actions `created`, `edited` (also pause and resume) and `deleted`, ids only.

### press_items (R6-03, R6-04)

One headline read from a source's feed.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| press_source_id | foreignId → press_sources, cascadeOnDelete | |
| guid_hash | char(64) | sha256 of the item's `guid` (RSS) or `id` (Atom), or of its normalized link when it has neither. Unique with `press_source_id`, so an item is stored once. The id text itself is never stored. |
| url_hash | char(64) | sha256 of the normalized link (added by R6-03). Unique with `press_source_id`: a feed that makes a new `guid` on every fetch would otherwise put the same headline into the check list every day. A varchar(2048) cannot be in a unique key on MySQL and MariaDB, so the hash. |
| title | string(300) | Plain text: tags removed, entities decoded once, control characters removed, white space folded, cut at 300 characters. Printed only with `{{ }}`. |
| url | string(2048) | `https` only, host on the source's allowed hosts (see `press_sources`). An item with any other link is not stored. |
| category | string(40), nullable | The first `category` of the item (RSS text, Atom `term`), cleaned like the title. Shown as the tag. |
| published_at | timestamp, explicitly nullable | The item's own date (`pubDate`, `published` or `updated`); the fetch time when it has none, cannot be read or names a time more than one day ahead. Items older than 14 days are not stored. The code always fills it; the column is nullable in the schema only because on MySQL and MariaDB with `explicit_defaults_for_timestamp` off a first NOT NULL timestamp would update itself on every save, and R6-04's status change would then move `published_at`. |
| found_at | timestamp, explicitly nullable | When the platform first read it. |
| status | string(10), default `waiting` | `waiting` (not yet checked), `shown` (members see it), `left_out` (an editor left it out, or took it down after it was shown). Question 1: an item is shown only after an editor pressed "Show to members". |
| decided_by | foreignId → users, nullable, nullOnDelete | `keep`. |
| decided_at | timestamp, explicitly nullable | |

Indexes (explicit names): unique `press_items_source_guid_unique` `(press_source_id, guid_hash)`, unique `press_items_source_url_unique` `(press_source_id, url_hash)`, `press_items_status_published_index` `(status, published_at)`, `press_items_status_found_index` `(status, found_at)`. No `created_at` or `updated_at`: the four times are the record.

Never stored: the description, the content, an image, an enclosure, the author, any attribute of the XML beyond the five values above.

As built by R6-04 (no migration): `App\Press\PressCheck` is the only code that changes `status`, `decided_by` and `decided_at` (always all three, with `forceFill`, also when a taken-down headline is shown again). Each change runs in one transaction with the row locked and its status read again:

| Button | From | To | Log line (`press`) |
|---|---|---|---|
| Show to members | `waiting` or `left_out` | `shown` | `published` |
| Leave out | `waiting` | `left_out` | `left_out` |
| Take down | `shown` | `left_out` | `hidden`, and one record line after the commit |
| Show all on this page | `waiting` (the posted ids only) | `shown` | `published`, one per headline |

Anything else changes nothing and writes nothing. "Show" and "Show all" also refuse a headline whose link fails `PressItem::safeUrl()` (https, passes `FeedAddress::check()`, host in `PressSource::allowedLinkHosts()`; a pure string check, run again on every render); "Leave out" and "Take down" never depend on the link. The record line is `<unix seconds> press <id> <found_at, unix seconds> hidden` in `press-YYYY-MM.txt` (see "Release 6: The records after a restore"); no line is written for "Leave out" or when `found_at` is empty. A headline shown again after a take-down is not recorded: a restore of an older backup can bring back the earlier state (R6-10 writes this into `docs/DEPLOY.md`).

Who reads: editors and admins (the check list), members (`shown` only, `/members/press`). Who writes: the fetch (insert only, never an update of an existing row), the editor's check (status, `decided_by`, `decided_at`), the deleting job, a restore (R6-10).

As built by R6-09 (no migration): `App\Press\PressRetention` holds the three periods (`WAITING_DAYS`, `LEFT_OUT_DAYS` = 30, `SHOWN_MONTHS` = 12) and `dueQuery()`. All times are UTC and "due" means on or before the limit. The date each status counts from, and what is used when it is empty: `waiting` from `found_at`, then `published_at`; `left_out` (left out or taken down) from `decided_at`, then `found_at`, then `published_at`; `shown` from `published_at` (the headline's own date, the one members see), then `found_at`, then `decided_at`. A row with none of its dates is broken and is deleted. Any other status word (a hand edit) follows the `waiting` rule. The limit for `shown` is 12 calendar months back without overflow: a headline dated 31 March 2027 12:00 is deleted from 31 March 2028 12:00, one dated 29 February 2028 12:00 on 1 March 2029. Nothing counts from `updated_at` (the table has none). The job collects the due ids per status in chunks of 500 and deletes each chunk with one statement that repeats the rule, so a headline an editor showed in between stays. A failed chunk logs the status word and the class of the error only and the run goes on (exit code failure). Output: counts only. Removing a source deletes its headlines by `cascadeOnDelete` (R6-02) and writes no `deleted_by_rule` line.

Keeping (question 5): `waiting` rows are deleted 30 days after `found_at`; `left_out` rows 30 days after `decided_at`; `shown` rows 12 months after `published_at`. By `ern:delete-old-press`, daily and after a restore, with one `content_log` line `press` / `deleted_by_rule` with the count (no actor), only when something was deleted.

### Log lines (no new table)

`content_log` gets two kinds: `press_source` (actions `created`, `edited`, `deleted`) and `press` (actions `published` for "Show to members", `left_out` for "Leave out", `hidden` for "Take down", `deleted_by_rule` with a count). Ids only. The member's own actions (the e-mail setting, the stop link) and the job write no log line, as the saved library never did. The fetch writes a technical log line with the source id and the fixed word only, never an address, an answer or an error text from outside.

### Values in `system_values` (no new table)

`digests_paused_at`: the time the saved-search e-mails first failed with a mail server error, or two in a row were not confirmed, and the run stopped (set only when empty, emptied by the next e-mail that goes out or when nobody waits for one). An overview line for admins after 30 minutes (R6-11). Not kept across a restore.

### The records after a restore (R6-10)

The same folder, class (`App\Teaching\WithdrawalRecord`) and rules as R3-32, R4-37 and R5-19 (written only after the commit, added only, one write under a lock, mode 700 and 600, never served, no key, kept 45 days after their month ends, carried by the encrypted weekly copy), in own month files:

- `searches-YYYY-MM.txt`: `<unix seconds> search <id> <created_at of the row, unix seconds> emails-off` (the member set one search to "No e-mail" or removed it while e-mails were on, written by R6-06) and `<unix seconds> member <user id> <users.created_at, unix seconds> emails-off` (the stop link, written by R6-07). No search words, no name, no address, no token.
- `press-YYYY-MM.txt`: `<unix seconds> press <id> <found_at, unix seconds> hidden` (an editor took a shown headline down, written by R6-04).

The restore applies the lines at or after the backup time minus 5 minutes, each only when id and creation time match: `email_frequency` to `none` (one search, or every search of the member) and the headline to `left_out` (`decided_by` empty, `decided_at` the time of the line). It never switches e-mails on and never shows a headline. Then it sets `digest_checked_at` to now for every row with e-mails on, and runs `ern:delete-old-press` and `ern:delete-old-stop-links`. Output: counts only. Lost by a restore and done again by hand (written in `docs/DEPLOY.md`): headlines shown, left out or found after the backup, sources added, changed or removed after the backup, e-mails switched on or between "Every week" and "Every month". The stop links of e-mails sent after the backup no longer work (their rows are gone); their page tells how to stop the e-mails after signing in.

As built by R6-10 (no migration): `WithdrawalRecord::searchEntries()` reads the searches file with one pattern for both shapes (`search` and `member`, `emails-off`) and `pressEntries()` reads the press file; a cut-off last line is skipped as before, any other line (also a `press` line in the searches file) is damaged. The restore reads both files before it changes anything (a damaged file stops it with the fixed sentence) and again after the site is down. The order in `ern:restore-backup`: after the R5-19 steps and before `ern:delete-declined-applications`, so before every clean-up: `ReapplyStoppedDigests` (all `search` groups, then all `member` groups; each in its own transaction, the `users` row locked first for a `member` line; `updated_at` stays), `ReapplyPressTakeDowns` (a `shown` or `waiting` headline becomes `left_out`; one already `left_out` keeps its date; one `press`/`hidden` log line without an actor), then `ReapplyStoppedDigests::restartAfterRestore()`: `digest_checked_at` is now for every row with e-mails on, and `digests_paused_at`, `digests_refused_user` and `digests_refused_runs` are forgotten. A `waiting` headline is included because "Take down" only ever takes a headline away and a headline that was waiting in the backup must not wait for a check again. Output: the counts line and a fixed warning, and one more sentence for a backup older than the record. Nothing is written to the record files.

### Retention (release 6)

| What | Deleted |
|---|---|
| `saved_searches` new columns | With the row: on "Remove", when the membership ends (as before) |
| `digest_stop_links` | 180 days after `created_at`; at once when the membership ends |
| Press headlines waiting for a check | 30 days after `found_at` (question 5) |
| Press headlines left out or taken down | 30 days after `decided_at` |
| Press headlines shown to members | 12 months after `published_at` (question 5) |
| A press source | When an editor removes it; its headlines with it |
| `content_log` lines | 2 years, ids only, as before |
| Restore record files | 45 days after their month ends |
| Nightly backups | 30 days, as before; the restore applies stopped e-mails and taken-down headlines again |

### Code that connects it

- `App\Press\FeedAddress` (the rules for a feed or site address, used when saving and before every fetch), `App\Press\HostResolver` (an interface: the one place that looks a host name up, A and AAAA only, at most 16 answers; `DnsHostResolver` is bound in `AppServiceProvider`, tests bind `Tests\Support\FakeHostResolver`), `App\Press\PublicAddress` (the rule: only an address of the public internet passes, checked by `PressCollector` for every answer, so a fake lookup can never skip it), `App\Press\FeedFetcher` (the framework's HTTP client over curl with fixed limits, the checked addresses pinned with `CURLOPT_RESOLVE`; it needs `ext-curl` and never uses PHP streams), `App\Press\FeedParser` (PHP's own SimpleXML, RSS 2.0 and Atom 1.0 only, no DOCTYPE, five values per item), `App\Press\PressCollector` (one source from lock to stored rows; used by the command and by "Collect now"), `App\Models\PressItem` (nothing fillable), `App\Press\PressCheck` (show, leave out, take down, under a row lock), `App\Press\PressRetention`.
- Commands: `ern:fetch-press` (daily 05:30 UTC, `withoutOverlapping(30)`), `ern:delete-old-press` and `ern:delete-old-stop-links` (daily, and after a restore), `ern:send-search-digests` (every minute, `withoutOverlapping(10)`).
- `App\Database\SearchDigest` (who is due, what is new), `App\Database\DigestStopLink`, `App\Mail\SavedSearchDigest` (HTML and plain text, the two `List-Unsubscribe` headers), `App\Search\PublicationSearch::addedBetween()` (new method on the existing interface, both drivers).
- `App\Members\AnonymizeMember::REFERENCES`: `digest_stop_links.user_id => delete`, `press_sources.created_by => keep`, `press_items.decided_by => keep`.
- `App\Teaching\WithdrawalRecord`: `appendSearch()`, `appendSearchMember()`, `appendPress()` (with `...Safely()`), `searchEntries()`, `pressEntries()`; `prune()` and `BackupCopy` take the new file names. `App\Database\ReapplyStoppedDigests` and `App\Press\ReapplyPressTakeDowns` (R6-10).
- Gates: `edit-content` (Editor, Admin) for everything under `/admin/content/press`; `use-member-area` for `/members/articles`, `/members/press` and every write under `/saved`. The stop link has no gate and no policy: its token is the only key.
- `User::RESERVED_SLUGS` adds `articles` and `press` (R6-01).

---

### Changes to earlier sections (made by the release 6 task that builds each part)

1. **"Release 2", `saved_searches`:** "Release 6 adds the e-mail frequency column." becomes "Release 6 adds `email_frequency` and `digest_checked_at` (see "Release 6")." The sentence "The search terms never go into a log line or an e-mail." becomes "The search terms never go into a log line. The saved-search e-mail of release 6 names a member's own search in its body, sent only to the member's account address, never in the subject (question 2 of release 6)." *By R6-06 (the first) and R6-08 (the second). Done by R6-06 for the first half and by R6-08 for the second.*
2. **"Release 2", "Overview":** add one line under the diagram: "Release 6 adds two columns to `saved_searches`, the table `digest_stop_links` (on `users`) and the press tables, see "Release 6"." *By R6-07. Done by R6-07.*
3. **"Release 1: ending a membership (R1-31)", table "Other places":** add a row: `digest_stop_links` (R6-07): the member's rows are deleted. Add to the row of logs: `press_sources.created_by` and `press_items.decided_by` (R6-02, R6-04) stay as ids. *By R6-07 and R6-04. R6-02 already did the `press_sources.created_by` part in its own section and in `AnonymizeMember::REFERENCES`; R6-03 added `press_items.decided_by => keep` to `REFERENCES` because it creates the column (R6-04 needs no change there); R6-04 adds `press_items.decided_by` here. R6-07 did the `digest_stop_links` row. Done by R6-04 (the `decided_by` part).*
4. **"Release 1: logs and the team sign-in record (R1-38)", `content_log`:** the `kind` row gets `press_source` and `press`; the `action` row gets `left_out` (new) and notes that `press` uses `published`, `hidden` and `deleted_by_rule`. *By R6-02 and R6-04, and R6-09 for `deleted_by_rule`.* *R6-02 added `press_source` to the `kind` row above; R6-04 adds `press` and `left_out`. Done by R6-04.* *The R6-09 part (`deleted_by_rule` on `press`) is done by R6-09.*
5. **"Release 1: keeping periods (R1-39)":** add after the table: "Press headlines (release 6) are deleted by their own daily job `ern:delete-old-press`, and the stop links of saved-search e-mails by `ern:delete-old-stop-links`; both also run after a restore." *By R6-09.* *Done by R6-09.*
6. **"Release 3: withdrawn permissions after a restore (R3-32)", first sentence:** `WithdrawalRecord` also writes `searches-YYYY-MM.txt` and `press-YYYY-MM.txt` (release 6). And in "Release 4 ... (R4-37)" after the release 5 sentence: "Release 6 adds `searches-YYYY-MM.txt` and `press-YYYY-MM.txt` (see "Release 6: The records after a restore")." *Done by R6-10 (the reading side; the final wording is in the R3-32 and R4-37 sections). By R6-04, R6-06 and R6-07 (writing) and R6-10 (reading). R6-06 only named `searches-YYYY-MM.txt` in the release 3 R3-32 section (line 105) and the release 4 section (line 130); the `press-` file and the final wording are left for R6-04 and R6-10. R6-07 added the writing of the `member` line to the sentence in the release 3 section (line 130); the retention row already names `searches-YYYY-MM.txt`, which holds both kinds of line; nothing else of this change is done. R6-04 did the writing side: the `press-` file is named in the R3-32 section, the R4-37 sentence and the retention row; R6-10 still words the reading side.*
7. **"Release 2", "Values in `system_values`":** add `digests_paused_at` (R6-08). *By R6-08. Done by R6-08.*
8. **"Release 2", "Code that connects it":** `PublicationSearch` gets `addedBetween()` (R6-08). *By R6-08. Done by R6-08.*

## Release 0 and 1: base tables (added by R0-13)

Written on 22 December 2026 from the built tables (all migrations run on MariaDB 10.11). Every `id` is a bigint and most tables have `created_at` and `updated_at`; they are not repeated. "Editors" are the holders of the gate `edit-content` (Editor, Admin).

### users (personal data)

The columns of other releases (two-factor, import, kind of membership, invitations by post, photo) are described in their own sections above.

| Field | Type | Notes |
|---|---|---|
| first_name, last_name | string(100) | |
| slug | string(255), unique | The address of the researcher page. |
| email | string(255), unique | Always stored in lower case. Never on a directory page. |
| email_verified_at | timestamp, nullable | |
| password | string(255), nullable | A hash. Empty until the member activates the account. |
| remember_token | string(100), nullable | |
| institution, country, city, career_stage | string, nullable | The city is seen only by the member and the admins. |
| interests | text, nullable | Separated by commas. |
| orcid | string(19), nullable | |
| discord_name | string(100), nullable | |
| listed_in_directory, open_to_collaboration, show_discord_in_directory | boolean, default false | The member's own switches. After a restore, what the member had switched off stays off (see the restore rules above). |
| members_may_write | boolean, default true | "Members may write to me" (R1-47). Off: nobody can write to this member through the directory. A restore never switches it on. |
| approved_at | timestamp, nullable | Empty means no rights at all (`User::isApproved()`). |
| pending_email, pending_email_requested_at | string and timestamp, nullable | A new address that waits for its confirmation. Emptied after 24 hours (`ern:clear-expired-email-changes`). |
| membership_end_requested_at | timestamp, nullable | The day the member left (R1-53). |

Read by the member (all of it), by admins, and by signed-in members for whoever is listed in the directory (`User::DIRECTORY_COLUMNS`, never the address). Written by the member under "My details", by the approval, the import and the admins. Kept while the membership lasts, then anonymized (R1-31).

### user_roles (personal data)

`user_id` (foreign key, cascade on delete) and `role` (string(32), a value of `App\Enums\Role`), unique together. Written by admins only, after a fresh password check, and by `ern:create-admin`. Deleted when the membership ends.

### membership_applications (personal data)

`first_name`, `last_name`, `email`, `institution`, `country`, `city`, `career_stage`, `interests`, `discord_name`, `agreed_at` (when the applicant agreed to the code of conduct and the privacy policy), `status` (`open` or `declined`) and `decided_at`. Written by the public form, read and decided by admins. An approved application becomes a member and is deleted at once; a declined one is deleted after 30 days (`ern:delete-declined-applications`, also after a restore). An open one has no period: it waits for the board's decision.

### membership_decisions

`application_id` (no foreign key: the application is gone), `decision`, `decided_by` and `member_id` (users, nullable), `applied_at` (a date), `agreed_at`, `email_sent_at`. No name and no address. Admins only. Kept as the board's record while the membership lasts plus 3 years, after a refusal 3 years (`ern:delete-old-logs`, R1-72). An application that an admin deletes without an e-mail (somebody else typed the address) leaves no row here, only `application_deleted` with `application:<id>` in the members log.

### member_admin_log

`actor_id` and `member_id` (users, nullable), `action` (string(20)), `role` (string(32), nullable), `detail` (string(40), nullable: counts and ids, never a name), `created_at`. The words are the constants of `App\Models\MemberAdminLog`; not named elsewhere in this file: `role_given`, `role_removed`, `list_exported`, `mailing_sent`. Read by admins under System, Logs. Kept 2 years.

### pages, news, notices, events

| Table | Fields besides the usual | Read by |
|---|---|---|
| pages | `slug` (unique), `title`, `body` (Markdown) | everyone |
| news | `title`, `slug` (unique), `category`, `summary`, `body`, `image_path`, `image_alt`, `status` (`draft`, `published`), `published_at` | everyone once published; drafts by editors |
| notices | `kind`, `title`, `body`, `status`, `published_at` | members once published; drafts by editors |
| events | `title`, `kind`, `all_day`, `date`, `starts_at`, `ends_at` (UTC), `timezone`, `place`, `link` | everyone, also as `/events.ics` |

Written by editors. No personal data is meant to be in them. No keeping period.

### team_members: base columns (personal data, public)

`group` (string(20)), `name` (string(120)), `affiliation` (string(200), nullable), `role_title` (string(120)), `position` (order). The columns `user_id`, `term_from` and `term_until` are described in release 8. Public on About Us, written by editors and by "Update the board list".

### conferences: base columns

`slug` (string(40), unique), `name`, `title`, `theme`, `place`, `mode`, `host`, `start_date`, `end_date`, `intro`, `summary`, `facts`, `key_dates`, `book_pdf_url`, `videos_url`, `old_summary_url`. `facts` and `key_dates` hold lists as JSON. The columns `status`, time zone, registration, submissions and program are described in releases 4 and 5. Read by everyone unless the status is `draft`; written by the conference team and admins. The admin form has no field for `intro`, `summary`, `facts` and `videos_url`: until there is one they come from the first load only (`docs/HUMAN_TODO.md`, decisions of R1-86).

### system_values

`key` (string(64), primary key) and `value` (string(255)), with both time columns. Small facts of the platform: the last scheduled run (`last_scheduled_run`, written every minute), the last restore, the day of the member import, the state of the encrypted copy, of the article search, of the saved-search e-mails and of a pause in sending decisions. One key holds a member id for a short time (`digests_refused_user`). Read by the System page (admins) and the jobs.

### Tables of the framework

| Table | What it holds | How long |
|---|---|---|
| sessions (personal data) | `id`, `user_id`, `payload` (encrypted when `SESSION_ENCRYPT=true`, as the staging example sets it), `last_activity`. `ip_address` and `user_agent` stay empty (R1-37). | 120 minutes without use; the member's other sessions end when the password changes, all of them when the membership ends |
| password_reset_tokens (personal data) | `email`, `token` (a hash), `created_at` | valid 60 minutes, deleted daily (`auth:clear-resets`) |
| cache, cache_locks | limit counters under coded keys, locks of the jobs, and two numbers a day of the form e-mails (sent, held; R1-45) | expired rows are deleted daily |
| jobs, job_batches, failed_jobs | empty: no part of the platform puts anything into the queue, every e-mail is sent at once or by its own job | nothing to delete |

## Release 9: Atlas of esports research

Planned on 24 December 2026 by `/plan-release 9`. Six new tables (`work_topics`, `work_themes`, `work_countries`, `researchers`, `work_researchers`, `work_links`), new columns on `publications`, `conference_abstracts`, `publication_candidates`, `publication_reports` and `users`, one new record file for a restore, generated files outside the database. All migrations run on SQLite, MySQL and MariaDB. New time columns use `dateTime()` (R1-60) and are explicitly nullable.

### Overview

    publications ─────────┐
                          ├─(work_type, work_id)─< work_topics, work_themes, work_countries
    conference_abstracts ─┘                      └< work_researchers >── researchers ──(researcher_id)── users
    publications, conference_abstracts ──(literature_id)── work_links
    all of it ── read by `ern:build-atlas` ──> generated files ──> /atlas

A **work** is a published publication or a public ERN conference abstract. ERN abstracts stay in `conference_abstracts` and never become publications.

Personal data in this release:

- `researchers` and `work_researchers`: names of researchers with their works. Public bibliographic data from the literature database, never from member data. It is still data about living people, collected without asking them, so an objection must be possible and must last.
- `users.researcher_id`: which researcher a member says they are. Member data.
- `publications.reviewed_by`: who reviewed a work (team work, an id only).
- `publication_reports.researcher_id` and its note: who a note is about.

Not stored by the platform: who opened the atlas or a person's page, what was searched, who sent a note or an objection. The search in the drawing runs in the browser. The search on `/atlas/people` and the address of a person's page reach the server, so they can stand in an access log of the hosting if it keeps one.

**As built by R9-03** (migrations `2027_02_05_100000` to `2027_02_05_140000`): `work_topics`, `work_themes`, `work_countries`, `work_links` and the new columns of `publications`, `conference_abstracts` and `publication_candidates`. `App\Atlas\Work` is the one writer of the three work tables: it checks every key letter for letter and the limits (3 topics, 12 themes, 20 countries) before it writes. The types are the words `publication` and `abstract` (enforced morph map). The order of the topics of one work is not stored: they show in the order of the list. Entries from before have `review = reviewed` without a date and without a person. The queue, "Add" and the old import set `reviewed`; no form can set the review, the literature id or the citations.

### The fixed lists (no table)

`resources/atlas/topics.json` holds the 20 topics, the 179 themes (20 of them games and genres without a topic) and the 7 methods. `resources/atlas/map.json` holds the countries with their places, the dots of the world map (the same map as on About Us) and the places of the topics in the drawing. Only `App\Atlas\Topics`, `App\Atlas\Methods` and `App\Atlas\Countries` read them. They are in files, like the six topics before, because they change with a pull request and not in the admin area.

The database stores **keys**, never labels. A key never changes, also when a label is reworded.

| Kind | Key | Example |
|---|---|---|
| Topic | from the mockup's short name | `is-it-a-sport`, `health-and-exercise`, `mental-health`, `disorder-and-gambling`, `cognition-and-performance`, `teams-and-coaching`, `audiences-and-streaming`, `marketing-and-sponsors`, `business-and-economics`, `law-and-regulation`, `integrity`, `governance-and-politics`, `gender-and-inclusion`, `toxicity`, `education`, `careers-and-work`, `analytics-and-ai`, `technology-and-design`, `community-and-culture`, `events-and-places` |
| Theme | from the theme's name in US spelling | `toxic-behavior`, `dual-careers`, `lgbtq` |
| Method | fixed | `survey`, `qualitative`, `conceptual`, `experiment`, `machine-learning`, `review`, `system-design` |
| Country | ISO 3166-1, two capital letters | `DE` |

Eight theme names change from UK to US spelling: Sedentary behavior, Consumer behavior, Toxic behavior, Prize money and labor markets, Teams and organizations as firms, Labor and working conditions, Professionalization, Visualization and dashboards. The list keeps their old keys as `earlier`, so shared addresses of the pre-alpha keep working.

### publications: new columns

| Field | Type | Notes |
|---|---|---|
| literature_id | string(32), nullable, unique | The work's id in the ERN literature database. Never shown. Finds the entry again at a later import. A merge moves it to the kept entry when that one has none. |
| review | string(10), default `open` | `reviewed` (a person decided that it belongs), `open` ("Not reviewed yet"), `unclear` (hidden, a person must look), `out` (hidden, does not belong). The migration sets every existing entry to `reviewed`. The queue, "Add a publication" and the old import (R2-06) set `reviewed`. The default is `open` on purpose: code that forgets it never claims a review. |
| reviewed_by | foreignId → users, nullable, nullOnDelete | `AnonymizeMember::REFERENCES`: `keep`. Seen by the database team only. |
| reviewed_at | dateTime, nullable | |
| review_before | json, nullable | Added by R9-12: `{review, status, at, topics, topics_after, decision}`, what the work was before the last decision in the review list. Only for "Undo". No person in it. Never leaves through JSON. |
| method | string(20), nullable | One key of `App\Atlas\Methods`, or null ("not known"). |
| citations | unsigned int, nullable | From the import. Shown as "Cited N times (as of <month year>)". |
| citations_on | date, nullable | The day the number was read. |

Changed: `type` gets `preprint` ("Preprint"), `abstract` ("Conference abstract") and `other` ("Other"), so ten keys; all three are under the chip "Reports and papers". `source` gets `literature` ("The ERN literature database"). `venue` may be an empty text for an entry of the literature import; citations, feeds and rows leave it out. `topic` (one of the six earlier topics) is no longer written or shown. Only the filter for old addresses reads it.

Rules: `review` `unclear` or `out` always goes with status `hidden`. "Show" on such an entry counts as "belongs" and sets `reviewed`. `added_at` stays null for everything from the literature database, also when an unclear work is accepted later. So no feed, no "New articles" tab and no saved-search e-mail is flooded with old works.

As built by R9-07: `Publication::awaitsReview()` decides whether "Not reviewed yet" stands at an entry. A query that names its columns must include `review`. The page of a publication names the month of the review, never the person; an entry reviewed without a date has no such line. The number of citations is shown when it is above zero. "Last checked" is left out for a work nobody has reviewed.

As built by R9-12: an `open` work can be hidden under Entries. It is then in neither review list, and "Show" brings it back as `open`.

Indexes: `(status, review)`, `(review, id)`, `reviewed_at` (R9-12).

### conference_abstracts: new columns

`literature_id` (string(32), nullable, unique) and `method` (string(20), nullable), set by the import only, through the model. An ERN abstract counts as reviewed. It is in the atlas only while it is public (`ConferenceAbstract::public()`).

### work_topics, work_themes, work_countries

| Table | Fields | Limit per work |
|---|---|---|
| work_topics | `work_type`, `work_id`, `topic` string(40) | 3 |
| work_themes | `work_type`, `work_id`, `theme` string(60) | 12 |
| work_countries | `work_type`, `work_id`, `country` char(2) | 20 |

`work_type` is `publication` or `abstract` (the framework's enforced morph map). Primary key: the three fields. Second index: `(topic or theme or country, work_type, work_id)`. There is no foreign key on `work_id`, because it points to two tables. Publications are never deleted. Deleting a conference abstract removes its rows in the same transaction (`deleting` on the model). The nightly run removes rows without a work.

A theme does not have to belong to one of the work's topics. No row in `work_topics` means "Not sorted yet".

Read by everyone through the pages, the search and the atlas. Written by the import, by the editor, queue, review list and merge of the Database tab (`manage-database`).

### From the six earlier topics to the twenty

Nothing stored by a member or a feed reader is changed. An old address keeps its meaning as a **group**:

| Earlier topic | Finds the new topics |
|---|---|
| Business and management | marketing-and-sponsors, business-and-economics, careers-and-work, events-and-places |
| Health and performance | health-and-exercise, cognition-and-performance, teams-and-coaching |
| Law and governance | law-and-regulation, integrity, governance-and-politics |
| Media and culture | audiences-and-streaming, gender-and-inclusion, toxicity, community-and-culture |
| Methods and foundations | is-it-a-sport, education, analytics-and-ai, technology-and-design |
| Psychology | mental-health, disorder-and-gambling, cognition-and-performance |

- `PublicationQuery` accepts `topic=` with a new key or with one of the six earlier names. An earlier name finds every entry with a topic of its group, and every entry whose old column `topic` holds that name, also when it got other topics since: an old saved search never loses an entry. *As built by R9-04.*
- **Saved searches** (table and browser list): `params` and `params_hash` stay as they are. New parameters (`theme`, `reviewed`) stand at the end of `toParams()` and only when they are set, so the hash of an existing search never changes. A test holds fixed hashes from before the release.
- **Feed addresses**: the same parameters, the same rule. The `<category>` of an item is the new label, one per topic.
- **Label**: "Psychology (earlier topic)". The select offers the 20 topics only. An earlier topic stands in it only while it is active.
- **Article check** (R2-18): the prompt names the 20 topics and answers with one to three keys. They go into `publication_candidates.suggested_topics` (string(130), keys joined by `;`). The column `suggested_topic` is no longer written; the queue still shows it as text for articles that were checked before. *As built by R9-06:* `App\Database\Classifier::system()` builds the prompt from `resources/atlas/topics.json`; `PublicationCandidate::suggestedTopics()` reads the suggestion. The first one is preselected in the queue, all are ticked on the check page. Topics of an entry that was published before always come first.
- **Queue**: "Publish" needs at least one topic. Articles that already wait show their old suggestion as text, not as a choice.
- **Reading lists, saved publications, teaching readings**: they hold entry ids, not topics. Nothing changes.
- **Merge**: topics, themes, countries, people and method of the kept entry stay. An empty kind is filled as a whole from the other entry.
- **The old import** (R2-06): its column `topic` takes one of the 20 keys or stays empty.

As built by R9-05: no migration. The entry form (`DatabaseEntryRequest`) has `topics[]`, `themes[]`, `method` and `countries` (codes as text, `Countries::parse()`); `Publication::setAtlasRows()` writes the rows, and a kind that the form did not send stays. No form and no import writes the old column `topic`; only a merge copies it into a kept entry that has none, so that an old saved search still finds the work. The mark of the form (`SeenStamp`) covers topics, themes and countries through `Publication::atlasStamp()`. The short "Publish" in the queue sets one topic. An entry that was published before and undone keeps all its topics; another topic sent for it is refused and leads to the check page. A merge copies topics, themes and countries each as a whole when the kept entry has none, further the method, the number of citations with its day, the review of a reviewed entry, and the id in the literature database (it moves; when both have one, both keep theirs, so the import must follow `merged_into_id`).

### researchers (personal data, public)

One person who wrote works in the database. Not a member and not an account.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(120), unique | `/atlas/people/{slug}`, made like the pre-alpha's addresses from the name (`alex-example`, then `alex-example-2`). Never changes. |
| literature_key | string(32), nullable, unique | The person's id in the literature database. Matching only, never shown. |
| name | string(150) | As shown: "Alex Example". |
| family_name | string(100) | As the source gives it (`van der Test`). Without it the family name cannot be told from the given name. Matching only. |
| match_name | string(150), index | Family name without particles and first initial, small letters, without accents (`example a`). Worked out at every save. Matching only. |
| institution | string(200), nullable | As the source gives it. Emptied by an objection. |
| orcid | string(19), nullable, unique | Matching only, never shown. |
| state | string(10), default `shown` | `shown`, `held` (perhaps a person who objected, a person must check), `objected` |
| objected_at | dateTime, nullable | |
| released_at | dateTime, nullable | When the Database Lead decided "A different person: show" (R1-84). An import with another name does not hold the person again because of an objection from before, if the name of before was already similar to that one. |
| map_x, map_y | float, nullable | Place in the drawing, with one decimal. Written by the nightly run (`App\Atlas\PeopleLayout`, R9-16) without touching `updated_at`. Places change only when a public person or a work together was added or went away (checksum `atlas.people_drawn` in `system_values`). Empty for somebody new until the night. Emptied by an objection. |
| created_at, updated_at | dateTime, nullable | |

**work_researchers**: `work_type`, `work_id`, `researcher_id` (→ researchers, cascadeOnDelete), `position` (the order among the people of this work: 1, 2, 3. Not the place in the author line, because not every author has a record). Primary key `(work_type, work_id, researcher_id)`, index on `researcher_id`.

The APA line `publications.authors` stays the only source for citations, BibTeX, feeds and "More by". It is never built from `researchers`, and changing a person never changes a citation.

Public: only people with state `shown` and at least four works in the atlas (`App\Atlas\People::MIN_WORKS`). Everybody below that is stored for counting only and is in no page and no file. Never public: ORCID, `match_name`, `literature_key`, `state`.

Written by the import, by the nightly run (the place in the drawing only) and by the Database tab (`manage-database`). A newly published article gets its people by hand in the editor. The platform never guesses from "Example, A.", because two people can share that.

### An objection and how it lasts

The Database Lead presses "Take out of the people view". In one transaction: `state` `objected`, `objected_at` now, institution and place emptied, every `work_researchers` row of the person deleted, `users.researcher_id` of a linked member emptied. After the commit the generated files are deleted at once and made again within a minute.

The row itself stays with name, `match_name`, ORCID and `literature_key`, because it is the only thing that can stop the person from coming back. It is read by the import and by the Database tab, and by nothing public. It has no end date. If the person asks for the row to go too, an admin deletes it, and the next import may then bring them back; the page says so.

At every later import a person counts as the same when the key or the ORCID fits: skipped, no row is written. When only `match_name` fits, or the full name, the new person becomes `held`: not public until the Database Lead decides "A different person: show" or "The same person". In doubt a person stays hidden.

**As built by R9-08.** Migration `2027_02_06_100000_create_researcher_tables.php`, model `App\Models\Researcher`.

- `App\Atlas\People::public()` is the one rule for who is public. Works "Not reviewed yet" count, hidden and merged ones do not. `find()` gives the same answer for an unknown address and for a person who is not public.
- `setPeople()` on a publication or an abstract is the only way to connect people. It refuses somebody who objected. It never touches the author line.
- `App\Atlas\PersonMatch::compare()`: `same` only with the same key or ORCID. `perhaps` when the family names fit (without accents and particles, `Müllfeld` also as `Muellfeld`, and since R1-86 also with one letter written out and another not, `Nørgård` and `Norgaard`) and the first initials are equal, one is missing or a whole given name is in both, when the same words stand in another order, or when one family name is part of a double name and the given names fit. Two different ORCIDs do not make two people `different`. Known limits, where only the key or the ORCID stops a return: names in every script other than Latin and Cyrillic against Latin letters (Greek only sometimes); German and French spellings of Cyrillic names (`Зверев` as `Swerew`), `u` for the Bulgarian `ъ`, translated given names (`Екатерина` as `Catherine`), while the English and passport spellings are brought to one rough form first; a middle name of which the other side has only the initial (`A. J. Example`, `Jonas Example`); an article written together with the name on one side and missing on the other (`Almasrum`, `Masrum`). `state` `objected` and `objected_at` are always set together.
- `ern:delete-old-researchers` runs daily and after a restore: it deletes people without any work 90 days after they lost the last one. Never somebody who objected. Hidden works count as works.
- A merge of two entries copies the people when the kept entry has none, without anybody who objected.

What an objection does not change (question 1): the name in the author line of the works, in citations, and in the database search for an author.

**As built by R9-10.** The abstracts file fills `literature_id`, `method`, topics, themes, countries and people of ERN abstracts, only where they are empty, never the status or a date, and creates nothing. The mark `people_by_hand` counts here too. The links file replaces `work_links` as a whole. The ids are stored as the file gives them, also those of hidden and merged entries: R9-15 follows the merges and leaves out what is not public.

**As built by R9-13.** No migration. `/admin/database/people` (Database Lead and admins) lists the people. `App\Atlas\PeopleDesk` holds the rules, `App\Atlas\EntryPeople` the choice in the editor of an entry. Every decision carries a mark of what the page showed (name, institution, state, works, similar people who objected), and an older page changes nothing. Somebody who objected is found by a search only. ERN abstracts that are not public are counted but not named. Separating works sets `people_by_hand` on each work, and at least one work stays, because the row keeps the id of the literature database. An admin deletes the row of a person who objected after the password check. The link of a member (`users.researcher_id`) came with R9-25: an objection empties it, separated works leave it where it is.

**As built by R9-09.** Migration `2027_02_07_100000_add_people_by_hand.php`: `people_by_hand` (boolean, false) on `publications` and `conference_abstracts`. The Database Lead's changes by hand set it (R9-13). The import never adds people to a marked work, also when it has none, and never sets the mark. In a merge a marked kept entry keeps its list; a kept entry without mark and without people takes the list and the mark of the other one.

The import (`ern:import-literature people|works`, layout in `docs/DEPLOY.md`):
- **People:** by `literature_key`, then by `orcid`; the record found by ORCID takes the key of the file. Known people: name, family name and institution follow the file (an empty institution empties nothing), an empty ORCID is filled, the address never changes. Another name that does not fit, or another ORCID: the row is listed and nothing changes, except that a record found by ORCID still takes the key. State `shown` or `held` stays, with one exception: another name that fits somebody who objected makes a shown person `held` (R1-83, `released_at` above). `objected` in the file applies at once (`App\Atlas\Objection`), and before every other row. New people are compared with everybody who objected, with the stored name and the one in the file: a name that fits is `held`. Of somebody who objected only the key and an empty ORCID follow the file.
- **Works:** by `literature_id`, then `doi`, then title, year and the first author's family name and initial (a line without a given name fits by the family name; with another DOI at the entry, or at the one it was merged into, it is another work; when several rows fit one entry, only the one with the same author line gets it, otherwise all are listed). Merges are followed to the kept entry; if that has a row of its own, or belongs to another row by its author line, the merged entry only gets the id. Of two merged entries of one kept entry the older one counts. The order of the rows never decides. Filled only when empty: topics, themes, countries, people (each as a whole), `method`, `keywords`, `venue`, `literature_id`. `citations` with `citations_on` unless the stored day is newer. Never: title, authors, year, type, DOI, address, language, open access, texts, status, review, any date. New: `source` `literature`, `added_at` null (so no feed, no "New", no e-mail), `checked_at` only for reviewed ones.
- **Log:** one line `literature_imported` without a person, the detail is the part and the numbers, only when something changed.

### work_links

`from_id`, `to_id` (string(32), literature ids), `kind` (string(8): `cites` or `similar`). Primary key all three, index `(to_id, kind)`. At most 8 `similar` per work. Replaced as a whole by each import of the links file. Feeds "Builds on", "Taken up by" and "Reads like". An id without a public work is skipped when the files are made. Works from the daily search have no links.

### publication_candidates: new column

`suggested_topics` (string(130), nullable), see above.

### publication_reports: changed

`publication_id` becomes nullable. New: `about` (string(10), default `entry`): `entry`, `wrong`, `missing`, `mixed`, `objection`. `researcher_id` (foreignId → researchers, nullable, cascadeOnDelete). Still no name, address or network address of the sender. Deleted 30 days after it was closed, as before.

### users: new column

`researcher_id` (foreignId → researchers, nullable, unique, nullOnDelete). Set by the member only (`App\Members\AtlasLink`), and only while the member is in the directory. Emptied when the member removes it, switches the directory off or asks to leave, at an objection, when the person is deleted, when an admin removes a wrong link (R9-35), and after a restore that does not know the member (R1-75). Shown to signed-in members, and to admins on the member's page in the admin area. Never in the generated files. In "Download my data" (`atlas_person`). Emptied when the membership ends (`AnonymizeMember`). After a restore only the link that the member had before it may stay (`App\Members\MemberSwitches`: the word `atlas` means no link, `atlas-<person>-<creation time of the person>` means only this one).

### The review of works

| Decision | review | status | In the atlas |
|---|---|---|---|
| Belongs | `reviewed` | `published` | yes |
| Does not belong | `out` | `hidden` | no |
| Unclear | `unclear` | `hidden` | no |
| (from the import, looks right) | `open` | `published` | yes, "Not reviewed yet" |
| (from the import, unclear) | `unclear` | `hidden` | no |

The 2,718 unclear works are hidden publications with a review list of their own (`/admin/database/review`), not rows in `publication_candidates`. Reasons: they already have topics, people and an id; the daily queue stays short; decided candidates are deleted after 180 days, and a rejected work would then come back with the next import.

As built by R9-12 (migration `2027_02_08_100000`): `App\Database\ReviewList` holds every rule. Only `open` and `published`, or `unclear` and `hidden`, can be decided. A decision reads the row under its lock and compares two marks of the page: `seen` (review, status, reviewed_at) always, `seen_topics` for "Belongs" only. "Unclear" on an unclear work records that a person looked: it moves to the end of the list. `added_at` is never touched. "Undo" works for 7 days, as long as `review_before` stands: hiding, showing, merging and a new publishing from the queue empty it. It compares the mark `seen` too, so an old page cannot undo the later decision of a colleague. "Show again" under Entries carries `seen_review` for the same reason. The undo brings back the earlier `reviewed_at`, but nobody as `reviewed_by`, and the earlier topics only when nobody changed them since. Hiding and showing under Entries read the row under its lock too. An article in the daily queue whose DOI is an `unclear` hidden work says so; "Publish" then marks it as a duplicate and publishes nothing. An undo in the log is `undone` with the undone word as `detail`.

`database_log` gets the actions `reviewed`, `review_out`, `review_unclear`, `person_objected`, `person_shown`, `person_unlinked`, `person_deleted`, `literature_imported` (no name, ids and counts only).

### The generated files

Folder `storage/app/private/atlas/<build>/` (on the server in `shared/`), never in the repository, never in a backup: they can be made again at any time. `<build>` is the number of the form (`1`), a dash and 24 random letters, new for every run. Only the owner of the files can read them.

**`meta.json`**, one object (as built by R9-15):

| Key | Content |
|---|---|
| `format`, `day` | the form of the files; the day in UTC |
| `counts` | `works`, `reviewed`, `with_topic`, `with_method`, `with_country`, `with_year` |
| `years` | `[first, last]`, or null |
| `topics` | `[key, name, short, about, works]`, all 20 in the order of the list |
| `themes` | `[key, name, topic or -1]`, all 179 in the order of the list |
| `earlier` | theme keys of the pre-alpha and the place of the theme of today |
| `methods` | `[key, name, short, phrase]` |
| `types` | `[key, label]` |
| `countries` | `[code, name, x, y, works]`, only those with works, most works first, then by code |
| `people` | `[name, institution, x, y, address]`, only public ones, most works first, then by address. x and y are null for somebody who became public since the last night: the page does not draw them yet |
| `coauthors` | `[person, person, works together]` |
| `relations` | `[topic, topic, strength]`: works with both topics divided by works with either |
| `layouts` | the wide and the narrow drawing: `width`, `height`, `topics` with `[x, y, radius]`. The places are fixed; the circles are as large as they can be without touching |
| `map` | `width`, `height`, `radius` and `dots` of the world map |

**`works.json`**, one work per line: `[title, year, short authors, venue, address on this site, DOI or null, citations, type, reviewed 0/1, open access 0/1, topics, themes, method or -1, countries, people]`. Publications by id, then ERN abstracts by id. Types, topics and so on are places in the lists of `meta.json`. People stand in the order of the authors.

**`links.json`**, one line per work in the same order: `[[cites], [similar]]`, at most 8 similar. Links of a merged entry belong to the entry that was kept, after its own ones.

Each file also as `.gz`, sent when the browser accepts it.

Which works are in: `App\Atlas\PublicWorks`, the one rule for the files, the people and every count.

Never in a file: an abstract, a summary, a hidden or unclear work, an ORCID, an id of the literature database, any member data, any id of a team member. A person who objected or is held or has fewer than four works is never among the people. The short authors of a work come from its author line, as on every page of the database, so a family name can stand there.

Made by `ern:build-atlas`: every night at 04:30 UTC; within a minute after an objection or after an ERN abstract was hidden or deleted; at most every 15 minutes after a work was hidden, shown, merged or judged, after an import, and after a conference or an abstract was published. A corrected title or topic waits for the night. A failed run keeps the last files, except after an objection: then there are none and the page shows its plain version.

A hidden work can stay in the files for up to 30 minutes: 15 until the next run, and 15 more for a page that was opened before. An objection and a hidden ERN abstract close both builds at once.

`system_values`, read and written by `App\Atlas\BuildStatus` only:

| Key | Content |
|---|---|
| `atlas.epoch` | a random word, new with every objection and with every abstract that is taken down |
| `atlas.build`, `atlas.previous` | the folder and the epoch it was made in. A folder is open only while its epoch is the one of now |
| `atlas.built_at`, `atlas.works`, `atlas.reviewed` | the last run that worked |
| `atlas.people_drawn` | a checksum of the people and their works together, as the drawing of the co-authors was made last (R9-16) |
| `atlas.stale_at` | something changed since |
| `atlas.tried_at`, `atlas.failing_since`, `atlas.last_error` | the last attempt, and a fixed word: `stopped`, `time`, `disk`, `check`, `database`, `other` |

The nightly run also removes rows in `work_topics`, `work_themes`, `work_countries`, `work_researchers` and `work_links` whose work does not exist any more.

### The record after a restore

`storage/app/erasures/researchers-YYYY-MM.txt`, the same folder, class and rules as the other records (R3-32, R4-37, R5-19, R6-10): `<unix seconds> researcher <id> <created_at, unix seconds> objected` or `shown`. No name, ORCID, key or user id. Written after the commit by `Objection::store()` and `PeopleDesk::show()`. A person whom the people file brings in as objected gets no line: a backup holds either that row, objected, or none.

The restore (`ReapplyObjections`) finds a person only by id and creation time. One `objected` line from the backup time on (5 minutes of margin) is enough, whatever came later: `objected_at` is the time of the first one. A `shown` line never shows anybody, it is only counted. An objection against a person who is not in the backup is counted too: the row comes back with the next import, so the people file must carry the mark. A person made by separating works does not come back at all: the works are with the old person again, until somebody separates them and takes the new person out. Review decisions, imports and separated works made after the backup are lost and done again. The generated files are deleted and made again.

### Retention (release 9)

| What | Deleted |
|---|---|
| `work_*` rows of a publication | never (they change with the entry) |
| `work_*` rows of a conference abstract | with the abstract |
| `work_researchers` rows | at an objection, or when the Database Lead removes a person from a work |
| `researchers` | rows without a work and without an objection: by the nightly run, 90 days after the last change. Rows with an objection: kept, see above |
| `users.researcher_id` | when the member removes it, switches the directory off or asks to leave, at an objection, when the membership ends, when the person is deleted |
| Generated files | the older build after 15 minutes; all of them at once at an objection |
| Record file | 45 days after its month ends |
