# Architecture review (R0-13)

22 December 2026, on the state of main at `f58f37a`. Releases 1 to 6 and 8 are built, so this review looks mainly at the finished code. The findings, with file and line, are in the appendix. No code was changed.

**Later the same day:** R1-44, R1-49, R1-59, R2-29, R5-42 and R8-40 were finished and merged (`fbddcb9`). They repair none of findings 1 to 20; the test gaps in finding 21 were not checked again. That new code was not reviewed here. Line numbers are those of `f58f37a`. Tobi took over findings 1 to 4 as R1-62, R1-63 and R1-64. Finding 4 is repaired (R1-64). Findings 1 to 3 were built and undone after three review rounds; the tasks say what is left.

## Summary

The platform is in good shape. The review found no way for a wrong role to see or change something, no link between a member and a secret ballot, and no page that runs foreign code. It made 21 findings: none severe, nine medium (two of these are gaps in tests), the rest low. Three patterns explain most of them: a restore or an upload that goes wrong, an old page that overwrites newer work, and the move of the domain.

Before real members are on the platform, repair findings 1 to 4. Finding 4 breaks a public page on the day of the move.

## 1. Decisions I would change

| Decision today | Change | Why, and the cost of not changing it |
|---|---|---|
| An upload changes the database without saving it first; "Going back" does not undo database changes (section 1, "Uploading") | Every upload makes a backup after the maintenance page is up and before the database changes | The newest backup can be almost a day old. If a database change goes wrong, up to a day of applications, submissions and profile changes is lost (finding 3) |
| A restore repeats what took something away: permissions, take-downs, stopped e-mails (R3-32, R4-37, R6-10) | Add the member's own switches: photo on About Us, directory, Discord name | Otherwise a restore makes public again what a member had switched off (finding 1) |
| No rule for two people editing the same thing. Some forms refuse an old page, others overwrite silently | One rule: every form that edits shared content refuses an old page | Without a rule, each new form decides anew. Findings 5, 6, 10, 13 and 14 are the same fault five times. R1-59 and R5-42 repaired two more, each in its own way |
| The scheduled job is watched only by the System page | A free outside service expects a sign of life and writes an e-mail when it stops | If the job stops, so do the backups, the deletions and the e-mails to members. Nobody is told, because the warning e-mail is sent by the same job |

## 2. The five largest risks

1. **Everything depends on one person.** Tobi holds the hosting, GitHub, the domain and the approval of every upload. *Precaution:* name a second person before the move. That person does one upload to staging and one restore alone, with only `docs/DEPLOY.md`.
2. **Too much goes live at once.** Six releases meet real data for the first time in a few weeks. *Precaution:* rehearse the whole day of the move on staging with invented data, and leave at least two weeks between going live with one release and the next.
3. **A failed upload or restore in a stressful moment.** The written warnings are right, but the buttons do not enforce them (finding 2). *Precaution:* the scripts refuse to open a half-filled site.
4. **More code than two or three volunteers can know.** About 50,000 lines of application code, written and reviewed by models. *Precaution:* build nothing new for one release, and work only on findings, release checks and what real users report.
5. **The shared hosting account.** An attack on the WordPress of `alsob.de` reaches the files of the platform. This risk was accepted (R1-35). *Precaution:* put a fixed monthly date for its updates in the calendar of a named person, and look at a separate package again before the member import.

## 3. The backlog

**Missing**
- The ERNC27 Submit tab, the links and the two Word templates after the move (finding 4).
- One test with real parallel requests on MariaDB: two ballots of one member, and a ballot during closing. No test does this today, and SQLite ignores the locks.
- One task for the findings of this review: first 1 to 4, then 5 to 7 with one shared rule for old pages, then the tests (8, 9, 15, 21), then the rest.

**Too large**
- R1-23 (cutover) holds the checklist, the redirects, setting up live, the member import, the way back and the archive. Split it: write `docs/CUTOVER.md`, rehearse on staging, the day itself.

**In the wrong order**
- R1-46, R1-50 and R1-51 wait for the cutover without a reason. They protect real people from the first day: owner-only log files, no place data in news photos, no e-mail address in the hosting's access log. Build them before.
- R4-28 and R4-29, and with them the release check R4-30, wait for R4-17, an optional import that waits for an example from Tobi. Remove R4-17 from their needs.

## 4. What the hosting must be able to do that R0-11 did not test

| Question | Why |
|---|---|
| Does the server finish a database change when the connection to GitHub drops? (already asked in R1-46: answer it before live) | A change that stops half way blocks every later upload (finding 3) |
| How many requests run at the same time? | During an assembly every open page asks every 15 seconds. With 100 members that is about 7 requests a second, plus the ballots |
| Can one call of the scheduled web address really run for 600 seconds, while the next minute's calls run beside it? | Backup, article search and e-mails share this way |
| How long does a restore take with a database of the real size, and does it fit into the limits? | A restore that is cut off leaves the site down |
| How much disk space is there for 30 days of backups, their encrypted copies, five releases, photos, slides and books? | A full disk stops the backup and can cut off a restore |

---

# Appendix: the findings

**How to read it.** "Reproduced" means the fault was made to happen in a test copy. "Read" means it follows from the code and was not run. Every finding was checked a second time at the code before it was written here. Known points (R1-59, R2-29, R5-42, R8-40 and the other open tasks) are left out.

## Medium

**1. A restore turns a member's own privacy switches back on.**
`app/Console/Commands/RestoreBackup.php:138-210`; public effect in `app/Models/TeamMember.php:132` and `app/Http/Controllers/AboutPhotoController.php:21`.
A member switches off "Show my photo on About Us", leaves the directory or hides the Discord name. A backup from before is restored. The switches are on again, and the photo is public again. A changed e-mail address is also back to the old one, and password links go there. Neither the output of the restore nor `docs/DEPLOY.md` says so for members.
*Certain, reproduced (on SQLite).* *Repair:* read the switches before the database is emptied, and afterwards switch off what was off. Name the addresses in the warning.

**2. "Going back" and an upload open the site over a half-filled database.**
`scripts/server.sh:216-230` (going back), `:197-210` (upload), `:156-165` (a failed upload).
After a failed restore the site stays on the maintenance page on purpose. R1-58 made this safe for a second restore. The two other buttons still end the maintenance page without asking why it was there. `docs/DEPLOY.md` warns in one sentence, but nothing stops the click.
*Certain, reproduced with the real script and a stand-in for PHP.* *Repair:* the restore leaves a mark when it fails and removes it when it succeeds. Both other ways stop while the mark is there.

**3. No backup before a database change, and a change that stops half way blocks every later upload.**
`scripts/server.sh:200-201`; for example `database/migrations/2026_12_17_100000_create_lecture_proposals_tables.php:16-71` (four steps).
MariaDB cannot undo table changes. If the run stops between two steps, the next upload stops with "Table already exists", each time. Nobody may repair a database by hand (rule 7), and the newest backup can be almost a day old.
*Certain: the blocked repeat was reproduced on MariaDB 10.11, the missing backup was seen in the script.* Unlikely, but expensive. *Repair:* `ern:backup-database --no-prune` between the maintenance page and the change, and one paragraph in `docs/DEPLOY.md` on the way out.

**4. After the move, the ERNC27 Submit tab leads to a page that does not exist.**
`config/ern.php:38`, `app/Http/Controllers/SubmitController.php:278-281`, `config/redirects.php:9-10`, `database/seeders/content/cfa.md:70-72`.
The tab leads to `esportsresearch.net/submission/` on the current website. After the move this address belongs to the platform, which has no such page: "not found". ERNC27 stays an upcoming conference until November 2027, so the tab stays. The call text also links there and to two Word templates on the old site. `docs/HUMAN_TODO.md` (R5-28, step 4) assumes that the tab keeps working. If ERNC27 authors still send revisions on the old form at that time, they lose it.
*Certain: the platform's own address list has no match for the form or the template that was tried.* *Repair:* for a conference whose call is over, show "The call is closed" and no link away. Move the two templates. Settle before the move where ERNC27 revisions are sent.

**5. An old conference page overwrites a colleague's work, public at once.**
`app/Http/Controllers/Admin/ConferenceAbstractController.php:87-103`, `ConferenceProgramSessionController.php:68-93`, `ConferenceAdminController.php:116-137`.
A and B open the same abstract. B corrects the authors and saves. A changes only the page number and saves. The old authors are public again, and A sees "Saved." The same happens to a session (its talks move back to the old day too) and to the conference details (status, deadline, strands). The recording form of the same abstract refuses this already.
*Certain: abstract and session reproduced, conference details read.* *Repair:* the fingerprint of the recording form (`AbstractRecording::fingerprint`) in these three forms.

**6. "Send to all members" can send a text that the sender never saw.**
`app/Http/Controllers/Admin/MemberMailingSendController.php:46-83`, `resources/views/admin/members/mailing-send.blade.php:17`.
Admin A opens the confirmation page. Admin B saves an unfinished change to the same draft. A presses "Send to all members", and B's text goes out. It cannot be called back.
*Certain, reproduced.* It needs two admins on one draft. *Repair:* send a fingerprint of subject and text along, and refuse when it differs.

**7. A box that was unticked comes back ticked after a form error.**
`resources/views/admin/assembly/edit.blade.php:85`, `resources/views/admin/database/_fields.blade.php:14`.
An admin unticks "a change of the statutes", forgets another field and saves. The page comes back with an error, and the box is ticked again. The admin repairs the other field and saves: the invitation now names a topic that is not on the agenda, and a vote on it is allowed. In the database the same happens to "Open access" (low).
*Certain, both reproduced.* *Repair:* a hidden field with the value 0 before each box, as `resources/views/admin/teaching/edit.blade.php:90` has it.

**8. The test "the choice is not in the session" cannot fail.**
`tests/Feature/Assembly/BallotSecrecyTest.php:134-136`.
The code is right today: the choice is not stored. But the test looks for a plain word in a table whose content is encoded, so it would never find it. When the choice was put into the session on purpose, all 835 assembly tests stayed green.
*Certain, reproduced.* *Repair:* decode the content first, as `tests/Feature/ConcernFormTest.php:346` does.

**9. No test notices a ballot number that is worked out from the member.**
`app/Assembly/CastBallot.php:93`; tests `BallotSecrecyTest.php:156-213`.
The number is random today, which is right. When it was calculated from member and vote on purpose, all 835 assembly tests stayed green. Such a change would let anyone with the database link ballots to members.
*Certain, reproduced.* *Repair:* cast twice with the same member and vote, with both rows deleted in between, and expect two different numbers.

(Findings 8 and 9 are gaps in tests. They count as medium because they guard the secret ballot, but they are not faults in the platform.)

## Low

**10. An old entry page deletes an abstract that was loaded meanwhile.** `app/Http/Controllers/Admin/DatabaseAdminController.php:121-141`. The page was opened while the abstract was empty, "Load abstracts by DOI" fills it, the editor saves a typo elsewhere. The empty field counts as the team's own decision, and neither the loader nor the import (R2-27) fills it again. *Certain, the save reproduced.* *Repair:* refuse an old page. Until then: do not edit entries while the loader runs.

**11. "Move into your account" deletes items that were never sent.** `public/js/ern.js:560-577`, `app/Http/Controllers/SavedController.php:138-143`. A guest saves a second publication in another tab after the page with the button was loaded. The move takes only the first, and the browser forgets both. *Certain, reproduced for publications, read for searches.* *Repair:* the server names what to forget, as the guest agenda does.

**12. After the Back button, "Save" removes and "remove" adds (guests).** `public/js/ern.js:393-441` and `:1032-1062`. The browser shows the old page from its memory while the list has changed. The button does the opposite of what it says. *Certain, reproduced in Chromium.* *Repair:* read the list again when a page comes back from memory (`pageshow`).

**13. An old member page writes back the kind of membership.** `app/Members/SetMembershipKind.php:21-34`. An assembly makes a member ordinary. An admin with the old page open ticks only "Honorary member". The member is extraordinary again and may not vote. *Certain, read.* *Repair:* refuse an old page, as R1-59 does it for the rights form.

**14. The unit editor misses "saved and published in between".** `app/Teaching/DraftSaver.php:33`, `app/Teaching/UnitPublisher.php:200-208`. After publishing, the stamp is empty again, so an old page with an empty stamp is accepted. The old text goes public with the next "Publish". *Certain, reproduced.* *Repair:* put the version number into the stamp.

**15. No test covers the last check per candidate before the ballots are deleted.** `app/Assembly/Confirm.php:109-113`. The check itself is right. Without it all assembly tests stay green. *Certain, reproduced.* *Repair:* one test that changes one candidate's count after closing.

**16. After "Undo", the check page offers the uncorrected details again.** `app/Http/Controllers/Admin/DatabaseQueueController.php:34-49`, `app/Database/CandidateQueue.php:120-125`. Publishing from that page overwrites the corrections that were made before. *Certain: the page reproduced, the overwriting read.* *Repair:* fill the form from the entry when there is one.

**17. A teaching unit that is deleted and made again cannot take the speaker's materials.** `app/Http/Controllers/Admin/TeachingUnitDeleteController.php:26-45`, `app/Teaching/MaterialsAcceptance.php:59-69`. The proposal still says "accepted", so the button is missing. Nothing is lost. *Certain, reproduced.* *Repair:* empty that date when the unit is deleted.

**18. Two people adding the same DOI at the same moment: an error page.** `app/Http/Controllers/Admin/DatabaseAdminController.php:98`, `app/Models/Publication.php:212-223`. Nothing is lost. *Certain, reproduced by imitating the clash.* *Repair:* catch it and say "Another entry has this DOI already."

**19. The membership form can stay in the browser with what was typed.** `app/Http/Middleware/SecurityHeaders.php:85-89`. After an error page, the Back button on a shared computer shows the typed data. The concern, proposal and submission forms prevent this. After a successful application it did not happen. *Certain, reproduced.* *Repair:* add `join` to the list.

**20. Switching submissions off while an author types makes the buttons silent.** `app/Http/Controllers/SubmitController.php:64-66`, `SecurityHeaders.php:21`. The text stays in the form, but the author sees no reaction. *Certain, reproduced in Chromium.* *Repair:* answer with the typed text and a notice, as after the deadline.

**21. Smaller test gaps.** The code is right in each case; the check can be removed and the tests stay green. *Certain, reproduced.*
- `tests/Feature/Members/DirectoryTest.php:203-211`: "nobody writes to themselves" is refused for another reason than the one tested (`app/Providers/AppServiceProvider.php:83`).
- The second check inside the lock: `app/Conference/OwnReview.php:65-72`, `SubmissionDeleter.php:36`, `SubmissionContact.php:120` (both only "own submission") and `DecisionSender.php:132`.
- Three clean-ups of the restore: `RestoreBackup.php`, the calls `ern:clear-expired-email-changes`, `ern:delete-closed-reports` and `auth:clear-resets`.
- `bootstrap/app.php:63-66` (part of the list for the concern form) and `app/Backup/SealedCopy.php:228` (extra bytes after the end).

**Only cosmetic, not counted.** On the page of a vote every status message appears twice (`resources/views/admin/assembly/vote.blade.php:31-33` and `resources/views/admin/layout.blade.php:23-24`). The list of e-mails uses page links without a style after 50 e-mails (`resources/views/admin/members/mailings.blade.php:34`). The notice "Move the date" (`resources/views/admin/assembly/edit.blade.php:133`) names a step that is locked after the invitation.

## The corrections of 21 and 22 December

| Task | Result |
|---|---|
| R1-56 two-factor ends other sessions | Right, and its test really guards it |
| R1-57 first admin on live | Right, read |
| R1-58 second restore | Right for the restore itself. The same protection is missing for an upload and for going back (finding 2) |
| R1-59 | Was an open task at the time of the review. Built afterwards, not reviewed here |
| R1-60 database in UTC | Right. Tested on MariaDB 10.11 with a German clock: times unchanged, a second run changes nothing. A restore on MariaDB was not run here |
| R1-61 MySQL tests in parts | Right, read. The run on GitHub was not looked at |
| R2-27 keywords and abstracts | Right in itself. One gap where it meets the editor (finding 10) |
| R2-28 cut abstracts | Right, read |
| R4-39 program times | Right, read. The same form has finding 5 |
| R5-41 Logs page | Right, and its test really guards it |
| R8-39 invitations | Right, read |

## Looked at and found in order

- Every admin address in the areas read has a check on the server. A row of another conference answers "not found".
- The secret ballot: no name, no time and no order in a ballot; voters and ballots are not in a backup; the counts are compared at closing and again before the ballots are deleted.
- One limit that cannot be built away: if only one or two members vote, the result shows how they voted. An admin can close a vote at any time and see it. Suggestion for the board: do not close a vote with fewer than three ballots.
- Ending a membership: all 46 places that point to a member are covered.
- "Download my data" leaves out candidacies. That is on purpose and stands in the draft of the privacy policy.

## What was not checked

- Nothing was tried on staging, on live or on the real hosting. There is no access, on purpose.
- The whole test suite was not run in one go. About 175 checks were broken one at a time and the matching tests run.
- Requests at the very same moment, Firefox, Safari and real phones.
- A restore on MariaDB, the real import files, real calls to Crossref, OpenAlex and Koofr, and the pdf.js library itself.
- Read only in part or not at all: the teaching package, the press feed reader, the book and sponsor files, the calendar files, and the templates of the public pages.
- Texts and look against the mockup: that is the job of the release checks.
