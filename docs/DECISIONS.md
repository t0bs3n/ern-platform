# Decisions

These decisions are binding for every task. Change one only with Tobi's agreement, and record the change here with the date and the reason.

## 1. Technical decisions

| Topic | Decision |
|---|---|
| Framework | The current stable Laravel release that the PHP version on the hosting supports. Task R0-01 records both versions here. |
| Database | MySQL on staging and live. SQLite on the developer's Mac and in the tests, so that nothing has to be installed. Migrations must run on both. |
| Front end | Blade templates. One stylesheet, `public/css/ern.css`, made from `docs/mockup/theme.css` and `docs/mockup/app.css`. Small scripts in `public/js/` without a framework. No npm, no Vite, no Tailwind. Remove the framework's Node scaffolding. |
| Works without scripts | Every page and every form works with JavaScript switched off. Scripts only add comfort (menus, filters without reload, copy buttons). |
| Login | Laravel Fortify with our own Blade views: sign-in, sign-out, password reset, e-mail verification. Public registration is switched off, because membership goes through the application in release 1. If Fortify has been superseded, use the framework's current equivalent and record it here. Two-factor sign-in with an authenticator app (Fortify's own, with confirmation and eight one-time recovery codes): required for admins, offered to every other member (R1-29). The password change under My details uses Fortify's own password update (R1-30). Passwords: at least 12 characters and the leaked-password check (R1-36). |
| Roles | One user can hold several roles: member, reviewer, final_editor, conference_team, database_lead, lecture_team, editor, admin. Checks go through policies and gates. Admin holds every right. |
| Tests | PHPUnit, as shipped with the framework. Feature tests for every page and every action, including one test per permission check that a wrong role is refused. |
| Code style | Laravel Pint with its default rules. |
| Repository | A public GitHub repository (security decision of 7 December 2026, section 4); it never holds a secret. The main branch is protected: changes arrive only through pull requests, and a pull request can only be merged when the automatic test run is green. |
| Quality gate | `composer check` runs Pint in test mode and all tests. It runs in the session before every commit, and again on GitHub for every pull request (GitHub Actions). |
| Content | Pages and news are stored as Markdown and rendered with the framework's own Markdown converter, with raw HTML switched off. |
| Search | Behind one interface, `App\Search\PublicationSearch`. On MySQL it uses FULLTEXT indexes. On SQLite it uses a simple LIKE fallback, which is enough for tests. |
| Scheduled jobs | The framework's scheduler, triggered by one cron entry at the hosting. No queue workers. E-mails are sent directly or through the database queue that the scheduler processes. |
| E-mail | The hosting's SMTP mailbox on staging and live. The `log` mailer locally. Every e-mail is a class with a plain-text version and a test. |
| Files | Uploads go to private storage and are served through a controller that checks permissions. |
| Times | Stored in UTC. Shown in the time zone of the event, with the zone named. |
| Third parties | No trackers, no external fonts, no external scripts. Videos are links or load only after a click. Only the session cookie is set, so that no cookie banner is needed. Tobi has this confirmed with the privacy policy. |
| Accessibility | Keyboard use, visible focus, labels on every field, 200% zoom without loss, respect for reduced motion. |
| Language | The interface is in English. Texts live in the templates. No translation layer for now. |
| Uploading | Through GitHub Actions, started by hand with a button: one workflow for staging, one for live, one to go back to the previous version. The server's access details are GitHub secrets. Claude sessions have no access to the server. |
| Feeds | RSS for news, new database entries and saved searches. An .ics feed for events and deadlines. Public content only. |
| Ernie | Last release. Do not build, prepare or stub it earlier. |

Versions recorded by R0-01:

- PHP in the development environment: 8.3.6 (Claude Code in the browser, 26 November 2026). Composer 2.8.12, git 2.43.0. PHP, Composer and git come pre-installed there, with the extensions Laravel needs (including pdo_sqlite and pdo_mysql).
- PHP on the hosting: 8.5 for the subdomain `next.esportsresearch.net`, and the command-line binary `php85` (`/usr/bin/php85`) for uploads and cron. Recorded by R0-09 on 7 December 2026. Laravel 13 needs 8.3 or newer, so this fits.
- Database on the hosting: MariaDB 10.11.19, not MySQL. Recorded by R0-09. Laravel 13 supports it. The automatic tests on GitHub run on MySQL 8, so R1-42 adds a test run on MariaDB 10.11 and PHP 8.5.
- Hosting folders (R0-09): the staging site lives in `/www/htdocs/alsob/ern-next` (the upload path). The domain `esportsresearch.net` points to the folder `/esportsresearch.net/`. The account's main domain `alsob.de` points to the account root `/`, so `ern-next` is also reachable as `alsob.de/ern-next`; the directory password protects it, and the upload checks it through `MAIN_DOMAIN_PROBE_URL=https://alsob.de/ern-next`.
- Laravel: 13.44.1 (installed 26 November 2026 by R0-02). It needs PHP 8.3 or newer.

Decided by Tobi on 26 November 2026, after the full review:

- **City:** members keep the city from their application. The member can change it under "My details". Only the member and the admins see it, never the directory. It is in "Download my data". The privacy policy has to mention it.
- **Spelling:** the whole site uses US spelling ("organization", "program", "behavior"), also where the mockup uses UK spelling. This covers the board's texts and the site's own labels. Proper names keep their own spelling (for example "Media, Management & Transformation Centre"). US readers object to UK spelling, UK readers do not mind.

Uploading, decided by R0-10 (details in `docs/DEPLOY.md`):

- The server folder `ern-next` holds `releases/<date>-<code>`, `shared/.env`, `shared/storage` and the link `current`. The subdomain points to `current/public`.
- GitHub packs a fixed list of folders (never `.env`, tests or docs) and sends it with `tar` over SSH. No rsync and no deploy tool is needed on the server. `scripts/deploy.sh` runs on GitHub, `scripts/server.sh` on the server.
- GitHub trusts the server only by the fingerprint stored as a secret.
- Every outside action in a workflow is pinned to its full commit hash, with the version in a comment. The jobs that hold the SSH key use only GitHub's own `actions/*` and the PHP of the runner image; every job names its image (`ubuntu-24.04`). Checkouts keep no token (R1-24, SEC-02).
- Known weaknesses are looked for automatically (R1-41, SEC-21): `composer audit --locked` is a job of `check.yml` (so every pull request and every upload runs it) and runs alone every Monday. Dependabot proposes updates: GitHub Actions monthly, Composer quarterly in one group, matching the four update dates. A test fails if a tracked file holds a private key, a real-looking application key or a mail password, or if an `.env`, `.sql`, `.sql.gz` or `.sqlite` file is tracked. No new package; static analysis (Larastan) is left out until it has a reason written here.
- The package is built in a job without secrets and handed to the upload job as a one-day artifact; the job with the SSH key runs no Composer and no PHP on the runner (R1-40, SEC-18). The first-admin command refuses when any admin exists (SEC-16).
- Each release root has an `.htaccess` that refuses everything outside `public/`. `shared/` refuses everything. The application answers only for the host in `APP_URL` (the framework's trusted hosts).
- Everything except the live site sends `X-Robots-Tag: noindex`.
- The site content (ContentSeeder) is loaded on the first upload only, marked by `shared/.content-seeded`.
- Going back switches `current` to the previous release. It does not undo database changes.

Composer packages and why (recorded by the full review, 26 November 2026):

- `laravel/framework`, `laravel/fortify`: the framework and its login parts (see Login above).
- `pragmarx/google2fa` and `bacon/bacon-qr-code`, with their helpers `paragonie/constant_time_encoding` and `dasprid/enum` (recorded by R1-29): not required by us directly; they come with `laravel/fortify` and are its two-factor sign-in. The first checks the six-digit codes of an authenticator app (TOTP, RFC 6238), the second draws the setup QR code as SVG on the server, so no outside service, no image request and no script is needed. They are updated with Fortify.
- `laravel/tinker`: the framework's console, shipped with it. Kept for looking into a problem on the server by hand.
- Development only, never uploaded: `phpunit/phpunit`, `mockery/mockery`, `fakerphp/faker` (tests and invented test data), `laravel/pint` (code style), `nunomaduro/collision` and `laravel/pao` (readable test output), `laravel/pail` (reading the log while developing). All came with the framework's starter.
- PHP extension `intl`, required by R2-01 (`composer.json`): the citation keys of the database remove accents exactly as the mockup does. The upload stops with a plain message if the server lacks it.
- PHP extension `zip`, required by R3-09 (`composer.json`): the teaching package is built on the server with PHP's own `ZipArchive`. No Composer package is added. The upload stops with a plain message if the server lacks it.
- PHP extension `fileinfo`, required by R3-05 (`composer.json`): the speaker's slides are accepted by what the file really is, read from its content, not by its name. The upload stops with a plain message if the server lacks it (`scripts/server.sh`). No Composer package is added.
- Development only, added by R0-10: `symfony/yaml`, so that a test can read the GitHub workflow files and check them without a network. Never uploaded.
- Tests run on SQLite and, on GitHub, also on MySQL 8 (PHP 8.3) and on MariaDB 10.11 (PHP 8.5, the server's own versions), both with `explicit_defaults_for_timestamp` switched off, as on older servers. `composer check` runs on PHP 8.3 and on PHP 8.5. The jobs are "composer check", "tests on MySQL", "composer check on PHP 8.5" and "tests on MariaDB" (R1-42).

## 2. Address plan

The mockup uses `#` addresses. The platform uses these:

| Mockup | Platform |
|---|---|
| `#home` | `/` |
| `#news` | `/news`, one item `/news/{slug}` |
| `#conferences` | `/conferences` |
| `#ernc27`, `#ernc26`, older | `/conferences/{slug}` with the tabs as `/conferences/{slug}/{tab}` |
| abstract view | `/conferences/{slug}/abstracts/{id}` |
| `#submission` | `/submissions/{token}`; until release 5, `/conferences/{slug}/submit` leads to the form on the current website |
| `#database` | `/database`, publication `/database/{slug}`, lists `/database/lists`, one list `/database/lists/{slug}` |
| `#saved` | `/saved`; a member's saved searches `/saved/searches` (save) and `/saved/searches/{id}` (remove, `whereNumber`), added by R2-12 |
| `#live` | `/live` |
| `#lectures` | `/teaching`; unit `/teaching/{slug}` with its teacher guide `/teaching/{slug}/teacher-guide`, the package `/teaching/{slug}/package.zip` and one file `/teaching/{slug}/files/{file}`; lecture of the autumn series `/teaching/series/{year}/{n}` with its calendar file `/teaching/series/{year}/{n}.ics`. Unit slugs never take the words guide, propose, my-lectures or series. The old address `/lectures` redirects to `/teaching`. |
| `#course` | `/teaching/guide` |
| `#propose`, `#mylectures` | `/teaching/propose` (the form as GET and the send as POST, added by R3-14 on 8 December 2026); `/teaching/my-lectures` (a member's own proposals, with their actions under `/teaching/my-lectures/proposals/{id}/...`); the speaker's private link `/teaching/my-lectures/{token}` (the page as GET; its actions "Withdraw" and "Send the revised proposal" are POST on the same address with a field `do`, so the token is never inside the page; added by R3-15 on 8 December 2026); "Send me my link again" `/teaching/my-lectures/link` (POST only, added by R3-16 on 8 December 2026) |
| `#podcast` | `/podcast` |
| `#events` | `/events`, feed `/events.ics` |
| `#about`, `#involved`, `#join` | `/about`, `/get-involved`, `/join` |
| `#conduct`, `#concern`, `#imprint` | `/code-of-conduct`, `/report-a-concern`, `/imprint`, privacy policy `/privacy` |
| `#members` | `/members`, directory `/members/directory`, researcher `/members/{slug}`, profile `/members/profile` |
| sign-in | `/members/sign-in`, also `/members/forgot-password`, `/members/reset-password/{token}`, `/members/activate/{user}`, `/members/confirm-password` (added by R1-28 on 7 December 2026: the fresh password check), `/members/two-factor-challenge` and `/members/two-factor` (with `/confirm` and `/recovery-codes`) (added by R1-29: two-factor sign-in) |
| `#admin` | `/admin`, with the tabs as `/admin/{tab}`; a member's two-factor sign-in is removed at `/admin/members/{member}/two-factor` (added by R1-29); a membership is ended at `/admin/members/{member}/end` (the confirmation page and the action, added by R1-31 on 7 December 2026) and a request to end it is marked as handled at `/admin/members/{member}/end-request` (added by R1-31 on 7 December 2026); the logs on the System tab at `/admin/system/logs/{log}` with `{log}` one of `members`, `database`, `content`, `sign-ins` (added by R1-39 on 8 December 2026); the Database tab as `/admin/database/queue` (one found article `/admin/database/queue/{id}`, with `/publish`, `/reject` and `/undo` as POST addresses; added by R2-17 on 8 December 2026), `/admin/database/entries`, `/admin/database/lists`, `/admin/database/reports`; the merge of duplicates as `/admin/database/duplicates` (the list), `/admin/database/duplicates/{first}/{second}` (the comparison) and `/admin/database/duplicates/{duplicate}/into/{kept}` (the confirmation page and, as POST, the merge; both ask for the password again; added by R2-20 on 8 December 2026); `/admin/database` forwards to the queue; the Teaching tab as `/admin/teaching/proposals` (one proposal `/admin/teaching/proposals/{id}`, a new one `/admin/teaching/proposals/new`; and, added by R3-17 on 8 December 2026, the actions `POST /admin/teaching/proposals/{id}/next`, `/back`, `/outcome` and `/reopen`, and `PUT /admin/teaching/proposals/{id}/owner` and `/notes`; every action answers with a redirect to the proposal; and, added by R3-18 on 8 December 2026, `POST /admin/teaching/proposals/{id}/link` (a new private link), `PUT /admin/teaching/proposals/{id}/contact` (name or e-mail address), and `GET /admin/teaching/proposals/{id}/delete` (the confirmation page) with `DELETE /admin/teaching/proposals/{id}`, both of which ask for the password again and where a role without the Teaching tab gets 403 before any password page is shown; `/admin/teaching` now forwards to the proposals), `/admin/teaching/program` (added by R3-11 on 8 December 2026: `?year=` chooses the series; `POST /admin/teaching/program` makes a new series; `PUT /admin/teaching/program/series/{id}` saves its settings; `POST /admin/teaching/program/series/{id}/publish`, `/draft` and `/lectures`; and a lecture at `/admin/teaching/program/lectures/{id}` as GET (the edit page), PUT (save) and DELETE (remove); a series is never deleted), `/admin/teaching/library` (one unit `/admin/teaching/units/{id}` with `/preview`, `/slides` and `/delete`; and, added by R3-03 on 8 December 2026, with `/readings`, `/readings/move`, `/readings/{publication}`, `/publish` and `/offline`; and, added by R3-05 on 8 December 2026, `PUT /permissions`, `/slides` as GET (download to check), POST (add or replace) and DELETE (remove), and `DELETE /admin/teaching/units/{id}` with its page `/delete`, which only admins reach and which asks for the password again). Every `{id}` address uses `whereNumber`. |
| `#guide` | not built. It explains the mockup. |
| (none) | `/system/run-schedule/{token}`: the scheduler's address for a hosting that can only call web addresses (docs/DEPLOY.md) |
| feeds | `/feed/news.xml`, `/feed/database.xml` |

## 3. Decided during the mockup phase

These came from Tobi and the board's reviewers. They are not open for reinterpretation.

- Membership is free. Applicants are not promised a time for approval.
- Abstracts are submitted without an account. The author gets a private link to their submission.
- Reviewers give feedback in a text field. One final editor, a single person, gives the final result back to the author.
- The lecture series is a concept that any institution can use. No university is named as its owner on the pages.
- Lecture recordings are used in full. Chapters are time marks only. Nothing is cut.
- Two ERNC26 talks must never show a recording, a transcript or a teaching unit, because the presenters asked not to be uploaded: "Being an Esports Fan Across Borders" and "Equality Work in Esports". Their abstracts stay, as in the published Book of Abstracts. This is final.
- The member area is personal and about ERN. New articles and press are for members only.
- The start page has no "for members" block.
- Discord: the platform stores a member's Discord name. There is no Discord channel view. A bot of our own is left for later.
- The concern form goes to the Ombudsperson only.
- Candidates of board elections are never shown on the platform.
- The mockup's "Guide" page, the mock bar at the top and all "nothing is sent" notices belong to the mockup only.

## 4. Decided during the build

- **Form errors (R1-52, Tobi's test on staging, 8 December 2026).** In Safari Tobi missed the messages of "Change password" and "Sign out my other sessions": after the redirect the page starts at the top while the card is far down, Safari does not always move to the first wrong field, and the small message under the field was dark grey, because a mockup rule for labels (`.x-field > span`) overrode the red. On purpose and different from the mockup: every page shows a notice at the top of the main content when a form there was refused, with a link to the first marked field, announced to screen readers (`role="alert"`). The notice reads "Please check the marked field." ("fields" when more than one is marked), after a first word that fits the form: "Not saved." for forms that save, "Not signed in." for sign-in and two-factor codes, "Not sent." for the application, member messages, problem reports and the forgotten-password form, "Not confirmed." for the password check and two-factor setup. Each page names its kind with `formerr` in its `@extends`; the default is "Not saved.". If a refusal has no field on the page, the notice shows the message itself. Messages under fields are red (6.9:1 on white), a little larger and bold; a wrong field has a red line on the left and a red edge. The join form's own line "Please check the marked fields." gave way to the notice. The stylesheet and script links carry `?v=` and the file's change time, so a browser loads a new file after an upload. The site has no dark theme, so the light colors also apply in dark mode; a test checks the contrast and fails if a dark theme is added without checking it.
- **Join confirmation (Tobi asked for the fixed text on 4 December 2026).** The e-mail after "Become a Member" is a fixed text and repeats nothing typed into the form, so the form cannot send an ERN e-mail with someone else's words to a stranger. The thank-you page says "We sent a confirmation to your e-mail address." (the mockup says "a copy").
- **Sign-in limits (second review of 4 December 2026).** Besides the framework's lock (5 wrong tries per member address and network), one network may send 30 wrong passwords in 10 minutes; an IPv6 network counts by its /64 block. Only wrong passwords count, so members on a shared university network are blocked only after 30 wrong passwords from that network in 10 minutes (an IPv4 address written as IPv6 counts as that IPv4 address), and there is no limit per member address, so nobody can lock a member out from elsewhere. A blocked network sees a plain message on the sign-in form with the minutes to wait. (The first version of 4 December also counted successful sign-ins and limited each member address; both could block real members.)
- **Limit keys (R1-37).** Every limit key that would hold an internet address or an e-mail address is built by `App\Support\LimitKey` (HMAC with the app key); only the purpose word stays readable. New limits use it. The session table keeps `ip_address` and `user_agent` empty. Expired cache rows are deleted daily (`ern:clear-expired-cache`).
- **News page for members (review of 4 December 2026, waits for Tobi's confirmation).** The mockup's box "More in your member area" (new articles and press) is left out until those features exist (R2-16 and the press release), following "Do not show empty shells" (R1-14). Put it back with them.
- **Recordings in the teaching library (release 3 plan, agreed by Tobi on 7 December 2026).** A recording is stored as a YouTube or Twitch video id, never as a free web address. Nothing from YouTube or Twitch loads before the visitor presses "Play here". The player then comes from `www.youtube-nocookie.com` or `player.twitch.tv`, the only two outside frames the security policy allows. Without scripts, chapters and transcript passages are links that open the recording at that moment.
- **The two withheld ERNC26 talks in code (release 3 plan, agreed 7 December 2026).** `App\Teaching\WithheldTalks` holds the two titles of section 3. A teaching unit with either title cannot be saved, and the public pages leave such a unit out even if one gets into the database. Release 4 uses the same class for recordings and transcripts on abstract pages.
- **The speaker's private link (release 3 plan, agreed 7 December 2026, changed by security decision 9).** The token is stored only as a sha256 hash to find the proposal. "Send me my link again" issues a new link and the old one stops working, as a password reset does, so neither a key change nor a backup can be used to act as a speaker. It is never shown in the admin area and never written to a log.
- **The private link in the session and in the headers (R3-15, 8 December 2026, waits for Tobi's confirmation).** The framework keeps the address of every page a visitor opens as the session's "previous address". For the private link that would put the token into the session table and its backups. `App\Http\Middleware\StartSessionWithoutPrivateLinks` (a small subclass of the framework's session start, set in `bootstrap/app.php`) skips that one step for the route `teaching.my-lectures.private` and changes nothing else. The controllers of "My lectures" never use `back()` and always redirect to a fixed address. The three headers of the private link (`Cache-Control: no-store, private`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`) are set by path in `SecurityHeaders` for `/teaching/my-lectures` and everything under it, so that the 404, 419, 429 and redirect answers carry them too; `X-Robots-Tag` is set there on the live site as well. The tokens are marked `#[\SensitiveParameter]`, so an error trace shows no token. The hosting's own web server log (all-inkl.com) still records every address that is opened, as it does for password reset links; the application cannot change that.
- **"Send me my link again" (R3-16, 8 December 2026, waits for Tobi's confirmation).** The answer is the same for a known address, an unknown address and a robot: "If we have a proposal from this address, we sent you the link." Nothing is looked up before the answer. The lookup, the new links and the e-mail run after it (`defer`), and the e-mail is sent right there, never queued, so no link is written into the jobs table. Every proposal with that address gets a new link; the renewal and the sending are one transaction, so the old links stop only if the e-mail went out. The limits (5 an hour per network, 2 an hour per typed address) are counted on every post before anything is read or looked up; the site cap (50 e-mails a day) counts e-mails really sent. Nothing is stored or logged about a request: no teaching log line, and only two fixed warnings without any address, number or token ("could not be sent", "daily limit reached"). The form is shown to guests and signed-in people without the member role, and on the page of a wrong link.
- **Teaching packages (release 3 plan, agreed 7 December 2026).** A package holds text files built from the unit, plus the speaker's own slides when the speaker allowed sharing them. Packages as PDF, Word and PowerPoint stay left for later (production plan section 2). When a speaker withdraws both slide permissions, the slides file is deleted (security decision 9).
- **Who checks speaker materials (7 December 2026).** The lecture team and admins, not editors. Editors keep news and pages.

Release 2 questions, answered by Tobi on 7 December 2026:

- The platform replaces papers.esportsresearch.net: its entries are imported once, and after the import on live the address forwards to `/database`.
- Visitors without an account may save in their own browser after pressing "Save". Nothing goes to the server. This is not a cookie and needs no banner (next to "Only the session cookie" in section 1). Visitors are told: the notice "Kept in this browser only" stays visible, and the privacy policy says it in one sentence.
- Saved searches are stored with a feed address in release 2. Their e-mails come in release 6; until then the line reads "E-mails for new matches come later."
- The daily search looks for "esports", "e-sports", "electronic sports" and "competitive gaming" in title or abstract, all types and languages. The board names a Database Lead and one stand-in. No e-mail per article; the admin overview shows the count.
- The Haiku check of new articles is not switched on yet. It stays off without a key and the queue works by hand.

- Saving in the browser for visitors (R2-11, decided by Tobi on 8 December 2026): the browser keeps the public details of each saved publication itself, and nothing is sent to ERN until the visitor presses "Move into my account" after signing in. The note appears once per page, as "Saving keeps publications in this browser only." (the wording Tobi approved), and the notice "Kept in this browser only" stands on the saved list.
  - Technical details: the browser key is `ern.saved.v1`, a JSON object with `publications` (newest first, at most 200: slug, title, authors, type and year, APA line). Only public citation data is stored, nothing about the visitor. The list is written only after "Save" is pressed and the key is removed when the list is empty. It is sent only by the move button (`POST /saved/move`, CSRF, throttled, not logged), and the browser forgets only the slugs the server took care of. The page note "Saving keeps publications in this browser only." shows once per page and only when browser saving is active. The script reads storage with `textContent` and checks every slug, so changed storage cannot inject markup. The content security policy is unchanged.
  - Saved searches (R2-12): the same object holds `searches` (newest first, at most 50): `key` (the server's sha256 of the cleaned parameters, written into the page), `label`, and `params` (only q, type, topic, years, oa, author, lang, as short text). The server never stores a visitor's search. A member's searches live in `saved_searches` (50 at most, the same search once). "Save this search" sends the words in the body of a POST, never in an address. The move button sends them as `searches[key]` with the same press as the publications; the browser forgets the keys the server named (`browser_forget_searches`), and keeps those a full library refused. Nothing is logged.

- **Teaching archive (decided by Tobi on 8 December 2026).** Teaching units, their recordings, texts and readings stay online as an archive for as long as the speaker's permission stands; nothing deletes them by age. The current permission (source, time, version of the permission text) stays on the unit for as long as the unit exists, as proof. Only the lines of `teaching_log` (who changed what, when) are deleted after 2 years, like the other record tables; the "Versions" list in R3-03 then says "Older versions are not listed." (new wording).
- **Answers from the build run of 8 December 2026 (decided by Tobi on 8 December 2026).**
  - R2-18: the article check sends only the title and the abstract of a found article, never the journal name or anything about members.
  - R2-20: a merge of two database entries cannot be undone; the site asks for the password first.
  - R3-05: the notice e-mail for a permission given on paper is built with R3-22. Slides can only be uploaded once "The slides may be shared" is recorded. After an online withdrawal, a paper permission counts only if it is dated on a later day than the withdrawal.
  - R3-07: the "Get teaching materials" button comes with R3-09. When a speaker withdraws the recording permission, Tobi takes the video down on YouTube or Twitch.
  - R3-04: recordings are linked on YouTube or as Twitch uploads or highlights, not as past broadcasts, because Twitch deletes past broadcasts after some weeks.
  - R3-04: video links are accepted only from www.youtube.com, youtu.be and www.twitch.tv; a link from a playlist keeps only the video.
  - R3-11: year and time zone of a series change only while it is a draft without lectures; a lecture's number is fixed once the series is published; only one series takes proposals at a time; a whole series cannot be deleted.
  - Hosting: all-inkl generates no access logs for the site (checked by Tobi on 8 December 2026), so private links and password reset links are not recorded there. If logging is ever switched on, private links must be considered again.
- **Answers on release 3 questions (decided by Tobi on 8 December 2026).**
  - When a membership ends, the member's lecture proposals stay but are unlinked from the account; the speaker keeps the private link (built in R3-26).
  - "Download my data" leaves out the lecture team's internal notes; the profile sentence says so and points to the board (changed in R3-26).
  - A lecture lasts its length plus 30 minutes in calendar files and the events list. The speaker's name is not shown in the events list and never goes into a calendar file.
  - Withdrawing a proposal needs no "Are you sure?" step; the lecture team can reopen it. A revision changes the lecture itself, not part 2 (expertise, availability, time zone).
  - A call whose closing date has passed still accepts proposals until the lecture team switches "Takes proposals" off.
  - At "Recording available", the transcript and the reading list can already be opened and downloaded.
  - Without a shown autumn series, the whole "Two ways to use it" section on /teaching is hidden. Each lecture in the series list carries a tag by its state.
  - There are no hand-made "Lecture" events, so nothing shows twice.
  - The new wording of the build run that ended on 8 December 2026 (R2-24, R3-08, R3-09 and R3-12 to R3-16, listed in their docs/briefs notes) is approved as written; anything odd is reported during the release check on staging.

Release 3 questions, answered by Tobi on 7 December 2026:

- Lectures of the autumn series have addresses with the year, `/teaching/series/{year}/{n}` (section 2).
- Speakers give three permissions: "The recording and its transcript may be shown and linked" (needed before anything is public), "The slides may be shared in the teaching package" and "Teachers may adapt the slides" (optional). They tick them in "My lectures"; the time is stored. Older talks: the lecture team records "Given on paper" with the date. A withdrawal takes the unit offline at once. The board approves the exact wording before going live (R3-27).
- E-mails to speakers are fixed texts that name what happened and carry the private link. They never repeat what someone typed.
- Proposals: withdrawn, declined and canceled ones are deleted 90 days after the outcome; deferred ones 18 months after it unless reopened; ones unchanged for 12 months at "Proposed", "Under review", "Selected" (not scheduled) or "Needs changes" (never revised) are deleted; those of lectures that took place 12 months after the lecture. The unit keeps the public speaker line and the record of the permissions.
- The 2027 call runs as it does now. The lecture team enters the selected 2027 speakers by hand; the proposal form is first used for the autumn 2028 call.

Security decisions, taken by Tobi on 7 December 2026 (review in `docs/briefs/SECURITY-REVIEW-2026-12-06.md`):

- **The hardening plan is approved in full.** Its items become ordinary tasks before the cutover (R1-23), built with the usual loop.
- **Staging and live (SEC-03, SEC-04).** The hosting has one SSH user, shared by staging, live, `alsob.de` and its WordPress. This is accepted as a known risk, offset by a separate upload key for live, the directory password on staging, keeping WordPress updated, and encrypted off-site backups. Real member data goes only to live, never to staging, and the import commands refuse to run anywhere else. Before going live, moving `alsob.de` into its own folder or ERN into its own hosting package is looked at again.
- **Two-factor sign-in (SEC-08)** with Fortify's authenticator codes is required for admin roles only, and offered as an option to every other member.
- **Speaker links and slides (review section 8, decision 9).** "Send me my link again" issues a new link and the old one stops working; no encrypted copy of a link is stored. When both slide permissions are withdrawn, the slides files are deleted.
- **Ending a membership (SEC-09).** A member asks; the board decides; an admin then presses "End membership". The account is anonymized: name and contact details are removed, and the anonymization is applied again after any restore of an older backup. The admin overview shows waiting requests and warns when one is older than 21 days, so the one-month limit of data protection law is kept.
- **Encrypted backup copy (SEC-05).** Once a week the newest backup, encrypted to a public key, goes to ERN's cloud storage (Tobi names the exact place). The private key is kept offline; who holds it is decided with the task (recommended: Tobi and one board member).
- **Passwords (SEC-12).** At least 12 characters, and the framework's check against known leaked passwords (Have I Been Pwned, where only the first five characters of a hash leave the server). Built in R1-36: `Password::min(12)->uncompromised()`. This is the one outside request when a password is set (activation, reset, change); it never runs while a page loads or at sign-in. Timeout 5 seconds; if the service cannot be reached or answers with an error, the password is accepted. A connection failure or timeout is written to the technical log; an error answer from the service is accepted without a log line. Existing passwords are not checked.
- **The repository stays public (SEC-11)**, with its protections kept: the ruleset on `main`, required checks, secret scanning and push protection. Going private would switch off environments and protections on the free plan. No secret is ever committed.
- **Sessions (SEC-13).** The session table stores no internet address and no browser details.
- **Logs (SEC-14).** The technical log files (errors and warnings) are kept for 14 days. The record tables (role changes, exports, content changes, Database tab and teaching actions) are kept for 2 years, the sign-in record of team accounts for 90 days (Tobi corrected the question the same day).
- **As built by R1-38 (7/8 December 2026), open for Tobi's answer:** the admin-role alert names the account and the time only; failed sign-ins of team accounts are not recorded; an ended member's sign-in records are kept until their 90 days run out.
- **Ended memberships after a restore (R1-32, 7 December 2026).** A list outside the database (`shared/storage/app/erasures`), one line per ending: an HMAC with its own key `ERN_ERASURE_KEY` of the member id and the account's creation time (the creation time is pending Tobi's answer, brief R1-32, Question 1), and the date. It starts with a check value, so a wrong key stops the restore instead of skipping endings. The restore applies the endings again before the site comes up and records role differences for the System page; its output shows numbers only.
- **Member messages (SEC-25).** A profile switch "Members may write to me" lets a listed member refuse messages, and every message e-mail has one line on how to report misuse (the board address now, the concern form once it exists).
- **Named people (SEC-22).** Tobi confirmed that the people named in `config/ern.php` and the seeded team list agreed to be named publicly.
- **This review** stays in the public repository (decision 13).
