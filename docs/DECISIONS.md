# Decisions

These decisions are binding for every task. Change one only with Tobi's agreement, and record the change here with the date and the reason.

## 1. Technical decisions

| Topic | Decision |
|---|---|
| Framework | The current stable Laravel release that the PHP version on the hosting supports. Task R0-01 records both versions here. |
| Database | MySQL on staging and live. SQLite on the developer's Mac and in the tests, so that nothing has to be installed. Migrations must run on both. |
| Front end | Blade templates. One stylesheet, `public/css/ern.css`, made from `docs/mockup/theme.css` and `docs/mockup/app.css`. Small scripts in `public/js/` without a framework. No npm, no Vite, no Tailwind. Remove the framework's Node scaffolding. |
| Works without scripts | Every page and every form works with JavaScript switched off. Scripts only add comfort (menus, filters without reload, copy buttons). |
| Login | Laravel Fortify with our own Blade views: sign-in, sign-out, password reset, e-mail verification. Public registration is switched off, because membership goes through the application in release 1. If Fortify has been superseded, use the framework's current equivalent and record it here. |
| Roles | One user can hold several roles: member, reviewer, final_editor, conference_team, database_lead, lecture_team, editor, admin. Checks go through policies and gates. Admin holds every right. |
| Tests | PHPUnit, as shipped with the framework. Feature tests for every page and every action, including one test per permission check that a wrong role is refused. |
| Code style | Laravel Pint with its default rules. |
| Repository | A private GitHub repository. The main branch is protected: changes arrive only through pull requests, and a pull request can only be merged when the automatic test run is green. |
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
- Database on the hosting: MariaDB 10.11.19, not MySQL. Recorded by R0-09. Laravel 13 supports it. The automatic tests on GitHub run on MySQL 8, so a test run on MariaDB 10.11 (and PHP 8.5) is proposed in the security hardening plan.
- Hosting folders (R0-09): the staging site lives in `/www/htdocs/alsob/ern-next` (the upload path). The domain `esportsresearch.net` points to the folder `/esportsresearch.net/`. The account's main domain `alsob.de` points to the account root `/`, so `ern-next` is also reachable as `alsob.de/ern-next`; the directory password protects it, and the upload checks it through `MAIN_DOMAIN_PROBE_URL=https://alsob.de/ern-next`.
- Laravel: 13.44.1 (installed 26 November 2026 by R0-02). It needs PHP 8.3 or newer.

Decided by Tobi on 26 November 2026, after the full review:

- **City:** members keep the city from their application. The member can change it under "My details". Only the member and the admins see it, never the directory. It is in "Download my data". The privacy policy has to mention it.
- **Spelling:** the whole site uses US spelling ("organization", "program", "behavior"), also where the mockup uses UK spelling. This covers the board's texts and the site's own labels. Proper names keep their own spelling (for example "Media, Management & Transformation Centre"). US readers object to UK spelling, UK readers do not mind.

Uploading, decided by R0-10 (details in `docs/DEPLOY.md`):

- The server folder `ern-next` holds `releases/<date>-<code>`, `shared/.env`, `shared/storage` and the link `current`. The subdomain points to `current/public`.
- GitHub packs a fixed list of folders (never `.env`, tests or docs) and sends it with `tar` over SSH. No rsync and no deploy tool is needed on the server. `scripts/deploy.sh` runs on GitHub, `scripts/server.sh` on the server.
- GitHub trusts the server only by the fingerprint stored as a secret.
- Each release root has an `.htaccess` that refuses everything outside `public/`. `shared/` refuses everything. The application answers only for the host in `APP_URL` (the framework's trusted hosts).
- Everything except the live site sends `X-Robots-Tag: noindex`.
- The site content (ContentSeeder) is loaded on the first upload only, marked by `shared/.content-seeded`.
- Going back switches `current` to the previous release. It does not undo database changes.

Composer packages and why (recorded by the full review, 26 November 2026):

- `laravel/framework`, `laravel/fortify`: the framework and its login parts (see Login above).
- `laravel/tinker`: the framework's console, shipped with it. Kept for looking into a problem on the server by hand.
- Development only, never uploaded: `phpunit/phpunit`, `mockery/mockery`, `fakerphp/faker` (tests and invented test data), `laravel/pint` (code style), `nunomaduro/collision` and `laravel/pao` (readable test output), `laravel/pail` (reading the log while developing). All came with the framework's starter.
- PHP extension `intl`, required by R2-01 (`composer.json`): the citation keys of the database remove accents exactly as the mockup does. The upload stops with a plain message if the server lacks it.
- Development only, added by R0-10: `symfony/yaml`, so that a test can read the GitHub workflow files and check them without a network. Never uploaded.
- Tests run on SQLite and, on GitHub, also on MySQL 8 with `explicit_defaults_for_timestamp` switched off, as on older servers.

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
| `#saved` | `/saved` |
| `#live` | `/live` |
| `#lectures` | `/teaching`, unit `/teaching/{slug}`, lecture of the series `/teaching/series/{n}` |
| `#course` | `/teaching/guide` |
| `#propose`, `#mylectures` | `/teaching/propose`, `/teaching/my-lectures` |
| `#podcast` | `/podcast` |
| `#events` | `/events`, feed `/events.ics` |
| `#about`, `#involved`, `#join` | `/about`, `/get-involved`, `/join` |
| `#conduct`, `#concern`, `#imprint` | `/code-of-conduct`, `/report-a-concern`, `/imprint`, privacy policy `/privacy` |
| `#members` | `/members`, directory `/members/directory`, researcher `/members/{slug}`, profile `/members/profile` |
| sign-in | `/members/sign-in`, also `/members/forgot-password`, `/members/reset-password/{token}`, `/members/activate/{user}` |
| `#admin` | `/admin`, with the tabs as `/admin/{tab}`; the Database tab as `/admin/database/entries`, `/admin/database/lists`, `/admin/database/reports` |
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

- **Join confirmation (Tobi asked for the fixed text on 4 December 2026).** The e-mail after "Become a Member" is a fixed text and repeats nothing typed into the form, so the form cannot send an ERN e-mail with someone else's words to a stranger. The thank-you page says "We sent a confirmation to your e-mail address." (the mockup says "a copy").
- **Sign-in limits (second review of 4 December 2026).** Besides the framework's lock (5 wrong tries per member address and network), one network may send 30 wrong passwords in 10 minutes; an IPv6 network counts by its /64 block. Only wrong passwords count, so members on a shared university network are blocked only after 30 wrong passwords from that network in 10 minutes (an IPv4 address written as IPv6 counts as that IPv4 address), and there is no limit per member address, so nobody can lock a member out from elsewhere. A blocked network sees a plain message on the sign-in form with the minutes to wait. (The first version of 4 December also counted successful sign-ins and limited each member address; both could block real members.)
- **News page for members (review of 4 December 2026, waits for Tobi's confirmation).** The mockup's box "More in your member area" (new articles and press) is left out until those features exist (R2-16 and the press release), following "Do not show empty shells" (R1-14). Put it back with them.
