# Backlog

All tasks, in the order they are built. This file is the single source of truth for what is done.

Marks: `[ ]` open, `[x]` done, `[H]` waits for Tobi, `[!]` blocked. The rules for working through it are in `CLAUDE.md`.

Each task names:

- **Model:** `sonnet` (plan it yourself) or `opus` (the `planner` agent plans it).
- **Needs:** tasks that must be `[x]` first. A task whose needs are open is skipped until they are done.
- **Can:** what someone can do afterwards.
- **Mockup:** where to look in `docs/mockup/`.
- **Test:** what must be proven by tests.

Releases 0 and 1 are detailed. Releases 2 to 7 are outlines. Before a release starts, `/plan-release <n>` turns its outline into detailed tasks in this file.

---

## Release 0: Foundations

### [x] R0-01 Check the environment (2026-11-26)
- Model: sonnet
- Can: Tobi knows that the environment is ready.
- Do: Check that `php`, `composer` and `git` are available and note their versions. Check that Composer can reach the package registry (`composer show laravel/laravel --available` or similar). If something is missing or blocked, stop and tell Tobi in plain words what to change in the environment's settings, or that this session should move to the desktop app. If PHP and Composer have to be installed at the start of every session, add a setup script and a session-start hook in `.claude/settings.json` that install them and run `composer install`. Record the PHP version in `docs/DECISIONS.md`.
- Test: none. The commands answer.

### [x] R0-02 Create the application (2026-11-26)
- Model: sonnet
- Needs: R0-01
- Can: A developer opens the start page of an empty application on the Mac.
- Do: Create the Laravel application in this folder without overwriting `CLAUDE.md`, `README.md`, `docs/` or `.claude/` (create it in a temporary folder and move the files in). Use SQLite locally. Remove all Node scaffolding: `package.json`, Vite configuration, the Vite directive in templates. Set the application name to "Esports Research Network". Add `.env.example` for local use and `.env.staging.example` with empty values for the server. Record the Laravel version in `docs/DECISIONS.md`. Make sure `.gitignore` covers `.env`, `vendor/` and the SQLite file.
- Test: The shipped example tests pass. `php artisan serve` shows a page.

### [x] R0-03 Quality gate (2026-11-26)
- Model: sonnet
- Needs: R0-02
- Can: One command says whether the code is fit to commit.
- Do: Add the Composer script `check` that runs Pint in test mode and then all tests. Add the script `fix` that runs Pint. Make the tests use an in-memory SQLite database. Add the GitHub Actions workflow `.github/workflows/check.yml` that runs `composer check` on every pull request, on the PHP version recorded in `docs/DECISIONS.md`. In the hand-over note, tell Tobi in three plain steps how to protect the main branch on GitHub so that a pull request needs a green check.
- Test: `composer check` passes. The workflow file is valid.

### [x] R0-04 Styles and page frame (2026-11-26)
- Model: sonnet
- Needs: R0-03
- Can: A visitor sees the ERN header, navigation, mobile menu and footer on every page, in the ERN look.
- Mockup: `shell.html`, `theme.css`, `app.css`, `img/`, `js/10-home.js` (for the placeholder)
- Do: Build `public/css/ern.css` from `theme.css` followed by `app.css`. Copy the images to `public/img/`. Build the layout template: skip link, sticky header with logo, navigation (News, Conferences, Database, Live, Teaching, Podcast, About Us, Get Involved), the saved-library icon, the member button, the mobile menu, the footer with its three columns and social links. Leave out the mock bar and the Ernie button. The mobile menu must open without JavaScript too. Add a placeholder start page and a 404 page in the same frame. Mark the current navigation item.
- Test: The start page answers 200 and contains every navigation label. An unknown address answers 404 inside the frame.

### [x] R0-05 Sign-in (2026-11-26)
- Model: opus
- Needs: R0-04
- Can: A member signs in, signs out, and resets a forgotten password by e-mail.
- Mockup: `js/60-members.js` (sign-in, reset and activation modes)
- Do: Install Laravel Fortify. Switch off public registration. Build our own views for sign-in, forgotten password, new password. Extend the users table: first name, last name, slug, institution, country, status (career stage), interests, ORCID, Discord name, directory visibility, approved_at. Limit sign-in attempts. Wording from the mockup, including the neutral answer after a reset request that does not reveal whether an address exists.
- Test: Sign-in with right and wrong password. Lock after repeated failures. Reset e-mail is sent and the link sets a new password. A user who is not approved cannot sign in. The reset request answers the same for known and unknown addresses.

### [x] R0-06 Roles and permissions (2026-11-26)
- Model: opus
- Needs: R0-05
- Can: The platform knows who may do what.
- Mockup: `js/65-admin.js` (rights editor: the list of rights and their descriptions)
- Do: Roles as in `docs/DECISIONS.md`, many per user, in a pivot table. One gate per area: manage members, manage conference, review submissions, decide submissions, manage database, manage teaching, edit content, administer. Admin passes every gate. A middleware for the admin area. A helper for templates.
- Test: For every gate: a user with the role passes, a member without it is refused with 403, a guest is sent to sign-in.

### [x] R0-07 Test data (2026-11-26)
- Model: sonnet
- Needs: R0-06
- Can: A developer gets a filled application with one command.
- Mockup: `data.json` (`people`, `me`)
- Do: Factories and seeders. One test user per role with obvious names and the address pattern `<role>@example.test`. Twenty invented members across countries and career stages, using the mockup's example people first. All institutions of invented people carry "(example)". The passwords of test users come from a local-only value in `.env.example`. Seeders refuse to run when the environment is `production`.
- Test: The seeder runs on an empty database. It refuses in production.

### [x] R0-08 Admin frame (2026-11-26)
- Model: sonnet
- Needs: R0-07
- Can: A person with any admin role opens the admin area and sees only the tabs their roles allow.
- Mockup: `js/65-admin.js` (tabs Overview, Members, Conference, Database, Teaching, Content)
- Do: `/admin` with the tab bar and an empty page per tab. Add a "System" page for admins that shows the application version, the environment name and the time of the last scheduled run. Add a scheduled heartbeat job that stores that time. Link "Admin area" in the footer for users with an admin role only.
- Test: Each tab is refused for a member and allowed for the fitting role. The heartbeat command stores a time.

### [H] R0-09 Prepare the hosting
- Needs: R0-02
- Tobi: See `docs/HUMAN_TODO.md`, R0-09. When Tobi reaches this task, explain each step in plain words and wait. You cannot check the server yourself. The check happens through the first upload in R0-10. Tobi reads the hosting's PHP version in the customer area and tells you. Record it in `docs/DECISIONS.md`. If it is too old for the installed Laravel version, stop and say so.

### [x] R0-10 Upload workflows (2026-11-30, built before R0-09 with Tobi's agreement; the first real upload is part of R0-11)
- Model: opus
- Needs: R0-08, R0-09
- Can: Tobi uploads the current main branch to staging with one button on GitHub and can go back with one button.
- Do: Three GitHub Actions workflows that are started by hand only (`workflow_dispatch`): `deploy-staging.yml`, `deploy-live.yml`, `rollback.yml`. An upload checks out main, runs `composer check`, installs the Composer packages without development packages inside the workflow, uploads the result over SSH as a new dated folder under `releases/`, links the shared `.env` and `storage`, runs the migrations, switches the `current` link, and keeps the last five releases. The rollback switches `current` to the previous release. Host, user, path and key come from GitHub secrets, one set per environment, and never appear in the log. The live workflow asks for the word "live" as confirmation and uses a protected GitHub environment that needs Tobi's approval. The staging site sends a "noindex" header. The live workflow first runs `php artisan ern:check-launch` on the server's database and stops if it fails (added by R1-05: no going live while the privacy policy is the placeholder). Write `docs/DEPLOY.md` in plain words, with pictures described in words: where the button is, what green and red mean, how to go back. Never start an upload yourself.
- Test: The workflow files are valid. The upload steps live in one shell script in `scripts/` that has a dry-run mode, and a test runs it in dry-run mode.
- Also (full review, 2026-11-26), the script must:
  - create `APP_KEY` in `shared/.env` on the server when it is empty, without printing it
  - create the shared storage folders (`app/private`, `framework/cache`, `framework/sessions`, `framework/views`, `logs`)
  - replace `current` when the customer area left it behind as a real, empty folder
  - check and use the command-line PHP binary of the right version (at all-inkl it can differ from the domain's version)
  - verify the server by the fingerprint stored as a secret
  - run `php artisan db:seed --class=ContentSeeder --force` on the first upload only, so that the legal pages, conferences and team exist; on later uploads it would bring back what editors deleted
  - make sure nothing under `ern-next` except `current/public` can be opened through the main domain (Tobi reports its folder in R0-09 step 1). Note that `.htaccess` files in parent folders also apply to the subdomain.

### [H] R0-11 Hosting test
- Needs: R0-10
- Tobi: See `docs/HUMAN_TODO.md`, R0-11. Before he tests: add an admin-only button on the "System" page that sends a test e-mail to the signed-in admin, add a workflow step that creates the first admin on staging from the test data (with the Member role as well, so that the release check in `docs/checks/release-1.md`, task 15, can use the member area and the directory), and give Tobi the one cron line to enter at the hosting. He starts the first upload with the button. This task decides whether the hosting carries the platform.
- Claude's part done on 2026-11-30 (built before R0-09 with Tobi's agreement): the test e-mail button, `ern:create-admin` with the button "Create the first admin", the scheduler's web address, and the cron instructions in `docs/DEPLOY.md`. See `docs/briefs/R0-11.md`. What remains is Tobi's test on the real hosting.
- Also (full review, 2026-11-26): the seeders refuse to run on staging and the test addresses cannot receive e-mail. So the first admin comes from a separate command, started by a workflow button with an e-mail address Tobi types into the workflow form. It creates one approved user with the admin and member roles and no password; Tobi sets the password with "Forgot your password?". The address typed into the form must not appear in the Actions log. Find out whether all-inkl's cron runs a command or only calls a web address. If only a web address, add a token-protected address that runs the scheduler, and say how it passes the directory password.

### [x] R0-12 Backups (2026-11-30, built before R0-09 with Tobi's agreement; the first real backup runs after R0-11)
- Model: sonnet
- Needs: R0-11
- Can: The database is saved every night and a backup can be restored.
- Do: A scheduled command that dumps the database into private storage with the date in the name and removes dumps older than 30 days. A restore command that refuses to run on live without an explicit confirmation. Describe both in `docs/DEPLOY.md`.
- Test: The dump command writes a file and prunes old ones.

### [H] R0-13 Architecture review
- Needs: R0-08
- Tobi: Optional. Switch to Fable 5.2 and run `/review-architecture`. It reads the decisions, the backlog and the mockup, proposes the data model for releases 1 to 6 as `docs/DATA_MODEL.md`, and lists risks. It changes no code. `docs/DATA_MODEL.md` already holds release 2, written by `/plan-release`: the review extends it with the later releases and never rewrites the section of a release that is built; disagreements go into the review instead. If Tobi skips this, mark it `[x] skipped` and let the `planner` write `docs/DATA_MODEL.md` as part of `/plan-release`.

---

## Release 1: Site and members

### [x] R1-01 Pages and news in the database (2026-11-26)
- Model: sonnet
- Needs: R0-08
- Can: An editor writes and changes pages and news in the admin area without code.
- Mockup: `js/65-admin.js` (Content tab), `data.json` (`news`, `pages`)
- Do: Models for pages (slug, title, body in Markdown) and news (title, slug, summary, body, image, published_at, draft or published). Editor screens in the Content tab with preview. Seed the content from `data.json`.
- Test: An editor creates, changes and publishes. A member is refused. Drafts are invisible to the public. Raw HTML in the body is not rendered.

### [x] R1-02 Start page (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/10-home.js`, `data.json` (`home`)
- Can: A visitor sees the hero, the three starting points, the featured event, "Coming up", the latest news, the mission and the ways to get involved.
- Test: The page shows the three latest published news items and no drafts.

### [x] R1-03 News (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/10-home.js` (news list)
- Can: A visitor reads the news list and single news items. A feed reader subscribes to `/feed/news.xml`.
- Test: List with pages, single item, 404 for a draft, a valid RSS feed with the ten latest items.

### [x] R1-04 About Us and Get Involved (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/50-about.js`, `data.json` (`about`, `goals`, `involved`), `img/members.svg`
- Can: A visitor reads who ERN is, the goals, the board, the member map and the ways to take part.
- Do: The board members are content that an editor can change. No election candidates anywhere.
- Test: Pages answer 200 with the seeded content.

### [x] R1-05 Code of Conduct, Imprint, Privacy (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/50-about.js`, `data.json` (`conduct`, `imprint`)
- Can: A visitor reads the Code of Conduct, the imprint and the privacy policy.
- Do: Three editable pages. The privacy page carries a clear placeholder until Tobi delivers the text (see `docs/HUMAN_TODO.md`). Add a check to the live upload that refuses while the placeholder is in place.
- Test: Pages answer. The live upload check refuses with the placeholder.

### [x] R1-06 Conferences overview (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/20-conf.js` (overview, summaries of past conferences, ERNC27 Call tab), `data.json` (`confs`, `ernc27`)
- Can: A visitor sees all conferences, the summary of each past one, and the ERNC27 call with its dates.
- Do: Model for conferences (slug, name, place, dates, host, summary, status, key dates). The button "Submit an abstract" for ERNC27 links to the current submission form on the old site, through a configurable address. The full conference pages come in release 4.
- Test: Overview and each conference page answer. A conference team member edits the dates, a member is refused.

### [x] R1-07 Podcast and Live (2026-11-26)
- Model: sonnet
- Needs: R1-01
- Mockup: `js/40-live.js`, `data.json` (`podcast`, `liveDay`)
- Can: A visitor finds the podcast with its episodes and platforms, and the live page with the stream link and what is on.
- Do: The stream and the videos are links or load only after a click. No external scripts on page load.
- Test: Pages answer and contain no external script or frame in their first response.

### [x] R1-08 Events and deadlines (2026-11-26)
- Model: sonnet
- Needs: R1-06
- Mockup: `js/45-events.js`
- Can: A visitor sees upcoming events and deadlines in one list and subscribes to them in a calendar through `/events.ics`.
- Do: Model for events (title, kind, start, end, time zone, place, link). Conference key dates appear automatically. Editors add other events in the Content tab.
- Test: The list is ordered and hides past entries. The .ics feed is valid and carries the time zones.

### [x] R1-09 Join ERN (2026-11-26)
- Model: opus
- Needs: R0-07
- Mockup: `js/50-about.js` (`join`, the facts and the pending timeline)
- Can: A researcher applies for membership online and gets a confirmation by e-mail.
- Do: Model for applications, separate from users. Fields and wording from the mockup. Agreement to the Code of Conduct and the privacy policy is required and stored with its time. An address that already belongs to a member or an open application gets the same friendly confirmation and no second application, so that nobody can test who is a member. Protection against spam without a third-party service: a hidden field and a rate limit. No approval time is promised.
- Test: Valid application is stored and confirmed by e-mail. Every required field is enforced. A duplicate creates nothing and answers the same. The rate limit works.

### [x] R1-10 Approving members (2026-11-26)
- Model: opus
- Needs: R1-09
- Mockup: `js/65-admin.js` (Members tab: applications, decision, history)
- Can: A person with the right to manage members sees open applications, approves or declines them, and the applicant gets the fitting e-mail.
- Do: Approval creates the user with the role member and sends a welcome e-mail with a signed, expiring link to set a password. Declining sends the mockup's wording and keeps only what the privacy policy allows: delete the application's personal data after 30 days by a scheduled job. Every decision is logged with who and when.
- Test: Approve, decline, expiry of the link, the deletion job, refusal for a user without the right.

### [x] R1-11 Activation (2026-11-26)
- Model: opus
- Needs: R1-10
- Mockup: `js/60-members.js` (activate mode)
- Can: A new member sets a password through the link in the welcome e-mail and lands in the member area. An expired link offers a new one.
- Test: Valid link, expired link, used link, weak password refused.

### [x] R1-12 Profile (2026-11-26)
- Model: opus
- Needs: R1-11
- Mockup: `js/60-members.js` (profile)
- Can: A member updates their own details, including the Discord name, and decides what the directory shows.
- Do: Changing the e-mail address needs confirmation through the new address. A member can ask to end the membership: this sends a request to the people who manage members and deletes nothing by itself. A member can download their own data as a file.
- Test: A member changes only their own profile. Another member's profile is refused. The e-mail change needs confirmation.

### [x] R1-13 Directory and researcher pages (2026-11-26)
- Model: opus
- Needs: R1-12
- Mockup: `js/60-members.js` (directory filters, `researcher`)
- Can: A signed-in member searches the directory by name, country, career stage and topic, and opens a researcher's page.
- Do: Only for signed-in members. Only members who chose to be listed appear, and only the fields they released. E-mail addresses are never shown. Contact goes through a form that sends an e-mail and does not reveal the address.
- Test: A guest is sent to sign-in. A hidden member appears nowhere, not in search, not by direct address. Released and withheld fields. The contact form has a rate limit.

### [x] R1-14 Member overview (2026-11-26)
- Model: sonnet
- Needs: R1-12
- Mockup: `js/60-members.js` (member overview)
- Can: A member sees a personal start page: their profile status, ERN notices, next events, and their roles.
- Do: The blocks for saved items, new articles and press come with releases 2 and 6. Leave them out until then. Do not show empty shells.
- Test: The page shows the member's own data and the published notices.

### [x] R1-15 Members list and rights editor (2026-11-26)
- Model: opus
- Needs: R1-10
- Mockup: `js/65-admin.js` (Members tab: list, rights editor)
- Can: A person who manages members searches the member list and opens a member. An admin changes a member's roles.
- Do: Only admins change roles. Nobody removes their own admin role, and the last admin cannot be removed. Every role change is logged. Export of the member list as a spreadsheet file for people who manage members, logged as well.
- Test: Role change by admin, refusal for others, the two safeguards, the log entries.

### [x] R1-16 Admin overview (2026-11-26)
- Model: sonnet
- Needs: R1-15
- Mockup: `js/65-admin.js` (Overview, "Needs attention")
- Can: A person with an admin role sees at a glance what waits for them: open applications, drafts, and later the other queues.
- Test: The counts match the data and show only what the person's roles cover.

### [H] R1-17 Report a Concern
- Model: opus
- Needs: R1-05
- Tobi: See `docs/HUMAN_TODO.md`, R1-17. Build after he confirms with `/done R1-17` that the Ombudsperson agrees. The build adds `ERN_CONCERN_ADDRESS=` to `.env.staging.example`; Tobi then fills it in on the server and uploads again before R1-22.
- Mockup: `js/50-about.js` (`concern`), `data.json` (`concern`)
- Can: Anyone reports a concern. It reaches the Ombudsperson by e-mail and nobody else.
- Do: The form sends one e-mail to the configured address and stores nothing: no database row, no log line with content, no copy to admins. Anonymous reports are possible. If sending fails, the person is told clearly and nothing is kept. Wording from the mockup.
- Also: add `'concern' => '/report-a-concern'` to `config/redirects.php` (the old site's form address, left out by R1-18 until this page exists).
- Test: The e-mail goes to the configured address only. The database and the log hold no content afterwards. A send failure is reported to the person.

### [x] R1-18 Old addresses (2026-11-26)
- Model: sonnet
- Needs: R1-08
- Can: Every address of the old site leads to the right new page.
- Do: A redirect table in a configuration file, filled from the page list in `docs/old-site-addresses.txt`, which Tobi supplies before R1-23 (see `docs/HUMAN_TODO.md`). Until then, cover the known ones: `/about`, `/conference`, `/get-involved`, `/news`, the concern form, the imprint. Permanent redirects.
- Test: Each listed address redirects once to a page that answers 200.

### [H] R1-19 Member import
- Also (decided 26 November 2026): members have a city now. Import it when the export has one.
- Model: opus
- Needs: R1-15
- Tobi: See `docs/HUMAN_TODO.md`, R1-19.
- Can: The current members are in the platform without anyone typing them in.
- Do: A command that reads a spreadsheet export (CSV) with a documented column layout, creates approved members without passwords, reports duplicates and unreadable rows by row number only, without any personal data in its output, and has a dry-run option. A workflow started by hand runs the command on the server against a file that Tobi has placed there himself, first as a dry run. The file never passes through GitHub and is deleted from the server after a successful import. Members then set a password through "Forgotten password" or through an invitation e-mail that a second command sends in batches. Build and test it with an invented file only. The real file is handled by Tobi on the server.
- Test: Import of an invented file, duplicates, broken rows, dry run, the invitation batches.

### [x] R1-20 Accessibility and phone pass (2026-11-26)
- Model: sonnet
- Needs: R1-16
- Can: Every page of release 1 works on a phone, with the keyboard only, at 200% zoom, and with JavaScript switched off.
- Do: Go through every template of releases 0 and 1. One h1 per page, labels on every field, errors tied to their fields, visible focus, sensible page titles, no horizontal scrolling at 360 pixels width. Write what you could only check by reading the code into the hand-over note, so that the human check covers it.
- Test: A test that every public address answers 200 and has exactly one h1 and a title.

### [x] R1-21 Release notes and check sheet (2026-11-26)
- Model: sonnet
- Needs: R1-20
- Can: A person who did not build the release can check it.
- Do: Write `docs/checks/release-1.md`: twenty concrete tasks for a visitor, an applicant, a member and an admin, each with the expected result and the mockup page to compare with. Plain words, no technical terms.

### [H] R1-22 Release check on staging
- Needs: R1-21
- Tobi: Start the upload to staging. A person who did not build it works through `docs/checks/release-1.md`. Findings go back to Claude as new tasks at the end of this release.

### [H] R1-23 Cutover
- Model: opus
- Needs: R1-22, R1-19, R1-17, R1-05
- Tobi: After the ERNC27 decisions are out. Claude writes `docs/CUTOVER.md` with the steps for the day, the test of every redirect, the way back, and the archive of the old site. Tobi carries it out.
- Also (full review, 2026-11-26): `public/.htaccess` strips a trailing slash before Laravel redirects, so an old address like `/conference/` takes two redirects. Test every redirect on staging and, if needed, answer the old addresses in one step.

---

## Release 2: Database

Mockup: `js/30-db.js`, `js/35-saved.js`, `js/65-admin.js` (Database tab), `data.json` (`pubs`), actions in `js/90-router.js`. Data model: `docs/DATA_MODEL.md`, section "Release 2". The release adds eight tables and changes no existing table.

Applies to every task of this release:

- ERNC abstracts come with release 4. Until then the database holds publications only: no "ERNC abstracts" chip, no "Cited in ERNC26", no "First presented at ERNC26", no "Most cited at ERNC26" sort, no "Talks and abstracts" or "My agenda" in the saved library. Where mockup text promises them ("together with every ERNC abstract", "next to your saved talks"), leave that part of the sentence out and say so in the hand-over note.
- "Suggest it" (a member suggests a publication) and "Suggested by members" are marked as ideas in the mockup and are not part of this release.
- No e-mail is sent by anything in this release. Saved-search e-mails come in release 6.
- Every page works without JavaScript. Copy buttons and saving in the browser are comfort added by `public/js/ern.js`.
- No request to an outside service while a public page loads. Outside services (Crossref, OpenAlex, PubMed, the Claude API) are called only by scheduled commands and by the Database Lead's "Add a publication".

### Open questions for Tobi

When Tobi answers a question, write under it `Answered <date>: <answer>` and record the decision in `docs/DECISIONS.md`. A task that needs a question counts as waiting for Tobi until that line exists. Never build on the recommended answer alone.

1. **Does the platform replace papers.esportsresearch.net?** Recommended: yes. Its entries are imported once, nobody adds entries there afterwards, and after the import on live the address papers.esportsresearch.net forwards to `/database`. (Needed by R2-26.)
2. **May visitors without an account save in their browser, as the mockup shows?** Recommended: yes. The browser keeps the list only after the visitor presses "Save", nothing goes to our server, and the privacy policy says so in one sentence. This is not a cookie and needs no banner, because the visitor asked for it. It is recorded in `docs/DECISIONS.md` next to "Only the session cookie". If you say no, visitors see "Sign in to save" instead. (Needed by R2-11.)
3. **Saved searches without e-mail until release 6?** The mockup shows "Every week / Every month" e-mails for saved searches. The production plan puts those e-mails in release 6. Recommended: release 2 saves searches and gives each one a feed address; the e-mail line reads "E-mails for new matches come later." until release 6. (Needed by R2-12.)
4. **What does the daily search look for, and who checks the queue?** Recommended: the words "esports", "e-sports", "electronic sports" and "competitive gaming" in title or abstract, all publication types, all languages. The board names a Database Lead and one stand-in, and an admin gives both the role in the rights editor. Nobody gets an e-mail per article: the admin overview shows "N new articles wait for a check". (Needed by R2-16.)
5. **Switch on the Haiku check of new articles?** Recommended: yes, first on staging, then on live, with a monthly spending limit of 10 US dollars set in the Anthropic console. It only suggests "esports or not" and a topic; a person always decides. It sends only the title and abstract of a public article, never member data. Without a key it stays off and the queue works by hand. (Needed by R2-18.)

### [x] R2-01 Publications and their example data (2026-11-30)
- Model: sonnet
- Needs: R1-20
- Can: A developer has publications in the database, with the mockup's 47 publications as example data, and the platform can write a citation for each.
- Mockup: `data.json` (`pubs`), `js/30-db.js` (`apa`, `bibtex`, `surnames`), `js/00-core.js` (`TYPE`)
- Do: Migration and model `Publication` as in `docs/DATA_MODEL.md` (all fields, indexes; the FULLTEXT index only when the driver is MySQL). Constants `Publication::TYPES` (with the mockup's labels) and `Publication::TOPICS` (the six topics in `data.json`). Scope `published()`. Slug rule: first author's surname, folded to ASCII, and the year, with `-b`, `-c` on a clash; set once, never changed. `App\Database\Citation` with `apa()` and `bibtex()` exactly as the mockup's functions, and `surnames()` (at most six). Factory with invented titles. `PublicationSeeder` reads `pubs` from `docs/mockup/data.json`, maps `t, au, y, v, type, field, doi, oa, sum, added` and is called by `DatabaseSeeder` only (not by `ContentSeeder`). These authors are real and public, which the mockup README allows. `cited`, `from` and `starter` are not imported (release 4 and R2-07).
- Test: The migration runs on SQLite (and on MySQL in the GitHub run). The seeder creates 47 entries with unique slugs. A slug clash gets `-b`. APA and BibTeX of two seeded entries match the mockup's output character for character, including a title ending in "?". `published()` leaves hidden and merged entries out.

### [x] R2-02 Search behind one interface (2026-11-30)
- Model: sonnet
- Needs: R2-01
- Can: The platform finds publications by words and filters, with MySQL's full-text search on the server and a simple fallback in tests.
- Mockup: `js/30-db.js` (`dbAll`, `YEARS`, `searchLabel`), `js/00-core.js` (`score`, `toks`)
- Do: `App\Search\PublicationQuery`: built from a request or an array, validated (q at most 200 characters; type `all|article|book|other`; topic in `TOPICS`; years `recent|y20|y10|early` with the mockup's bands in one constant; `oa` and `new` as booleans; author at most 80 characters; lang a known code; sort `new|old`; anything unknown is dropped, never an error page). Methods `toParams()` (normalized, without sort and paging, for saved searches and feeds), `label()` (the mockup's `searchLabel`, "Everything" when empty), `isEmpty()`. Interface `App\Search\PublicationSearch` with `search(PublicationQuery, int $limit): Collection` and `count(PublicationQuery): int`. `FulltextPublicationSearch` for MySQL (boolean mode, every word required, words shorter than three letters searched with LIKE instead, order by relevance when there are words). `LikePublicationSearch` for SQLite (every word in title, authors, venue or summary, through `App\Support\Like`). Bind by `DB::getDriverName()` in `AppServiceProvider`. Only `published()` entries. Author filter with LIKE on `authors`. "New" means `added_at` within the last 60 days (one constant). Default order: newest `added_at` first, then year, then title. No SQL built from input.
- Test: Words, every filter, combinations, sorting, an empty query, a query of only symbols, the 200-character limit, `%` and `_` in the input treated as letters, hidden entries never found, `toParams()` stable for the same search in another order. The same tests pass on SQLite and on MySQL in the GitHub run.

### [x] R2-03 Search page (2026-11-30)
- Model: sonnet
- Needs: R2-02
- Can: A visitor searches the database by words, type, topic, years, language, author and open access, sorts the results and opens each entry in place.
- Mockup: `js/30-db.js` (`database`, `dbControls`, `dbResults`, `pubItem`), `js/90-router.js` (`dbtype`, `dbfilters`, `dboa`, `dbauthor`, `dbclear`, `dbmore`, `dbopen`, `copypub`, `copybib`)
- Do: `GET /database` with the hero, the tabs "Search" and "Reading lists" (the second links to `/database/lists`), the search field, the type chips, "More filters" as a `<details>` element (open when a filter is on, "(N on)" in its label), the sort select and a "Search" button, all one GET form. Result line "All N entries" or "N of M entries", "Clear search and filters", the empty text "Nothing found. Try another word or remove a filter." Results: first 20, then a link "Show 30 more" that reloads with `more=n` (at most 320 rows). Each row is a `<details>`: meta line, title and authors (search words marked with `<mark>`, escaped), tags (topic, "Open access"), and inside the summary, the APA line, "BibTeX" as a nested `<details>`, "Open at the publisher" (DOI link, `rel="noopener"`), "Open the page of this publication", "More by" surnames as links to `?author=`. Leave a place for the "Save" button (R2-10) and "Save this search" (R2-12). For signed-in members only: the "New" tag with "added" date, and the chip "New since <date>". "What is in the database" as in the mockup, with counts and "Last updated" from the data, without the sentence about members suggesting entries. `public/js/ern.js`: copy buttons for citation and BibTeX with the mockup's messages, shown only when scripts run. Navigation key `database`.
- Test: The page answers 200 with and without filters. Each filter narrows the results. A hidden entry never appears. The "New" chip and tags appear for a member and never for a guest, and `new=1` from a guest is ignored. "Show 30 more" shows more. Search words are escaped (a title with `<script>` is shown as text). Exactly one h1.

### [x] R2-04 Publication page (2026-11-30)
- Model: sonnet
- Needs: R2-03
- Can: A visitor opens a publication on its own page, cites it, opens it at the publisher and shares the link.
- Mockup: `js/30-db.js` (`pubView`), `js/90-router.js` (`copylink`)
- Do: `GET /database/{slug}`. Published: the page as in the mockup (breadcrumbs, meta line, h1, authors, tags with the language name, summary, "Cite this publication", "Copy citation", BibTeX in a `<details>`, "Open at the publisher"). Aside: "Keep and share" (space for R2-10; "Copy the link to this page" with scripts only), "More like this" (surnames as links; "In the reading list" comes with R2-07), "About this entry" with Type, Details from (by `source`: "The publisher, through Crossref", "OpenAlex", "PubMed", "Entered by hand", "The earlier ERN database" for the import), Summary ("Written by the ERN database team" or "None"), Added (date or "With the first import"), Last checked (month and year). Leave a place for "Report a problem with this entry" (R2-14). Hidden: 404. Merged: 301 to the kept entry. Page title is the publication's title. Add `<link rel="canonical">`.
- Test: 200 for a published entry with its citation, 404 for hidden and unknown, 301 from a merged entry to the kept one, "About this entry" for each source, one h1, no external script or frame in the response.

### [H] R2-05 Export from papers.esportsresearch.net
- Needs: none. Can be done while R2-01 to R2-04 are built.
- Tobi: See `docs/HUMAN_TODO.md`, R2-05. Tobi tells Claude the file type and the column names of the export (the first line only). He keeps the file itself. When he reaches this task, explain the steps in plain words and wait.

### [ ] R2-06 Import from the earlier database
- Model: opus
- Needs: R2-01, R2-05
- Can: The entries of papers.esportsresearch.net are in the platform without anyone typing them in.
- Mockup: `js/30-db.js` ("About this entry": "With the first import")
- Do: Command `ern:import-publications {file} {--dry-run}` for the format Tobi reported in R2-05 (CSV, BibTeX or RIS: build only that one), with the column layout written into `docs/DEPLOY.md`. Maps to the publication fields; `source` = `import`, `legacy_id` from the old id, `added_at` empty, `checked_at` now. Topics: map the old categories to `Publication::TOPICS` through a table in the command; unknown ones stay empty. Skips and reports by row number only: rows without title, authors or year, a DOI already in the database, a second row with the same DOI, the same folded title and year as an existing entry. Prints counts, never titles. Refuses columns that look like e-mail addresses or person notes and stops (the export should hold none). Runs inside one transaction; a dry run writes nothing. Workflow `import-publications.yml`, started by hand, environment `staging` or `live`, first with dry run: it runs the command on the server against `shared/storage/app/private/imports/` where Tobi put the file, and deletes the file after a successful import. Log one `imported` line in `database_log` with the count. Build and test with an invented export of 20 rows in the same layout, kept in `tests/fixtures/`.
- Test: The invented file imports with the right fields. Duplicates by DOI and by title and year, broken rows, unknown topics, a dry run that writes nothing, a file with an e-mail column refused, output without titles. The workflow file is valid and starts with a dry run.

### [x] R2-07 Reading lists for readers (2026-11-30)
- Model: sonnet
- Needs: R2-04
- Can: A visitor opens the reading lists, reads one list and copies it as references.
- Mockup: `js/30-db.js` (`LISTS`, `dbListView`), `js/90-router.js` (`dblist`, `copylist`)
- Do: Migration and models `ReadingList` and the pivot as in `docs/DATA_MODEL.md`. `GET /database/lists`: the intro line, one card per published list ("N publications"), and the card "My saved publications" that links to `/saved` (count for members only; text without "next to your saved talks"). `GET /database/lists/{slug}`: "All reading lists", the card with name, note, "N publications", and the entries as on the search page, ordered by the list's order. "Copy the list as references" with scripts; without scripts a `<details>` "The list as references" shows the APA lines. Drafts and unknown slugs answer 404. Hidden and merged entries are left out. On the publication page, fill "In the reading list". Seed the three example lists of the mockup in `DatabaseSeeder`.
- Test: Only published lists appear and open. Order oldest first and newest first. A hidden entry is left out of a list. "In the reading list" names only published lists. One h1 on both pages.

### [x] R2-08 Database tab: entries (2026-11-30)
- Model: sonnet
- Needs: R2-04
- Can: The Database Lead finds any entry, corrects it, hides it or shows it again.
- Mockup: `js/65-admin.js` (Database tab), `js/30-db.js` (fields of an entry)
- Do: Replace the placeholder of the Database tab with `App\Http\Controllers\Admin\DatabaseAdminController`, routes under `/admin/database` with `can:manage-database`, registered before the `{tab}` catch-all. Keep the tab in `AdminAreaController::TABS` and point its link to the new route. The tab gets a small sub-navigation (`x-subnav` component): Queue (filled by R2-17), Entries, Reading lists (R2-09), Reports (R2-14). Entries: search through `PublicationSearch` including hidden entries, 30 per page. Edit form with every field, validated (title and authors required, year 1950 to next year, DOI pattern `10.xxxx/...` and unique, https address only, topic from the list, summary at most 1,500 characters, plain text). Buttons "Save", "Hide from the database", "Show again". Each change sets `checked_at` and writes one `database_log` line. Migration for `database_log`.
- Test: A Database Lead and an admin edit, hide and show. A member, an editor and a reviewer are refused with 403, a guest is sent to sign-in, for every address. Validation errors are tied to their fields. A hidden entry disappears from `/database`. Each change writes one log line with the actor's id.

### [x] R2-09 Database tab: reading lists (2026-11-30)
- Model: sonnet
- Needs: R2-07, R2-08
- Can: The Database Lead creates a reading list, chooses its publications, orders the lists and publishes them.
- Mockup: `js/65-admin.js` ("Reading lists: Create a list and choose its publications.")
- Do: Under `/admin/database/lists` (`can:manage-database`): list of lists with status, new list, edit name, note, order and position, add a publication by searching for it (a GET search form and an "Add" button per result), "Remove" per entry, "Publish" and "Back to draft", "Delete the list" with a confirmation page (only the list and its pivot rows go, never publications). Log `list_changed`.
- Test: Create, add, remove, publish, unpublish, delete. A draft is not public until published. Deleting a list keeps its publications. A member and an editor are refused with 403 on every address, a guest is sent to sign-in.

### [x] R2-10 Saved library for members (2026-11-30)
- Model: opus
- Needs: R2-04, R2-07
- Can: A member saves publications, finds them in the saved library on every device, removes them and copies them as references.
- Mockup: `js/35-saved.js`, `js/30-db.js` ("Save", "Saved", "Save to my library", "Saved in my library"), `js/90-router.js` (`mylist`, `copysaved`), `js/60-members.js` (overview tile "Items in my saved library")
- Do: Migration and model for `saved_publications`. `POST /saved/publications/{slug}` and `DELETE /saved/publications/{slug}` with `auth` and `can:use-member-area`, CSRF, redirect back with the mockup's message ("Saved to your library." / "Removed from your library."), at most 500 per member. The save buttons on the search page, the publication page and reading lists are small forms with `aria-pressed`. `GET /saved` for a member: hero, the notice "Kept in your account", "Publications (N)" with "Remove" (with the mockup's `aria-label`) and "Copy as references" (with scripts; without, a `<details>` with the APA lines), and the empty text. Saved searches section follows in R2-12. The header's saved link shows the count for members (a view composer, one query). Member overview (`members/index`): add the tile "Items in my saved library". "Download my data" in `ProfileController::download`: add `saved_publications` (slug, title, saved_at). A merged entry moves saved rows to the kept one (used by R2-20); hidden entries are not listed and not counted.
- Test: Save, save twice (one row), remove. The limit of 500. A member sees only their own library. A guest posting is sent to sign-in and nothing is stored. A user who is not approved is refused. The member's data download contains the saved publications. Deleting a user deletes their saved rows. The header count matches.

### [ ] R2-11 Saved library for visitors in the browser
- Model: opus
- Needs: R2-10, question 2
- Can: A visitor without an account saves publications in the browser, finds them in the saved library, and after signing in moves them into the account.
- Mockup: `js/35-saved.js` (notice "Kept in this browser only"), `js/00-core.js` (`whereSaved`)
- Do: For guests, the save buttons render as a link "Sign in to save" to the sign-in page. `public/js/ern.js` turns them into buttons that keep slugs in `localStorage` under `ern.saved.v1` (at most 200), with the mockup's message "Saved to your library. It is kept in this browser. Sign in to keep it in your account." Nothing is written before the first press. `GET /saved` for a guest shows the notice "Kept in this browser only" and, with scripts, fills the list from `GET /saved/entries?slugs=...`, which returns an HTML fragment of published entries only (at most 200 slugs, no session written, no log of the slugs). Without scripts, the guest page explains that saving needs a member account or scripts. For a signed-in member with items in the browser, ern.js shows "Move the N items saved in this browser into your account"; `POST /saved/move` (auth, `can:use-member-area`, CSRF, throttled) validates every slug, saves the published ones, ignores the rest, and ern.js clears the browser list only after success. Never move without that press. The header count for guests comes from ern.js. Record the decision in `docs/DECISIONS.md`.
- Test: The guest page answers 200 with the browser notice. `/saved/entries` returns only published entries, refuses more than 200 slugs, and sets no cookie. `/saved/move` saves valid slugs, ignores unknown and hidden ones, respects the limit, refuses a guest and a member without the member role. No response of these pages sets a cookie other than the session cookie. Note in the hand-over that the script part was checked by hand only.

### [ ] R2-12 Saved searches
- Model: opus
- Needs: R2-10, R2-13, question 3 (and question 2 for visitors)
- Can: A member saves a search, runs it again later, follows it with a feed and removes it.
- Mockup: `js/35-saved.js` (Saved searches), `js/30-db.js` ("Save this search"), `js/90-router.js` (`savesearch`, `runsearch`, `rmsearch`)
- Do: Migration and model for `saved_searches`. "Save this search" on `/database` when a word or filter is set: a form `POST /saved/searches` with the query's `toParams()` (auth, `can:use-member-area`, CSRF), stored once per member by `params_hash`, at most 50, message "Search saved in your library." In the saved library: "Saved searches (N)", each with "Search in the database", the label from `PublicationQuery::label()`, the line "E-mails for new matches come later." (question 3), "Run it" (a link to `/database?...`), "Follow with a feed" (a link to the feed of R2-13) and "Remove" (`DELETE /saved/searches/{id}`, looked up through the member's own searches, so another member's id answers 404). Empty text as in the mockup. If question 2 is yes: for guests, ern.js keeps searches in the browser list too and moves them with R2-11's button. Add `saved_searches` (label, params, saved_at) to "Download my data". Search words never appear in a log line or in the address of anything but the member's own links.
- Test: Save, save the same search again (one row), the limit of 50, run, remove, another member's search answers 404 and stays, a guest is sent to sign-in, a member without the member role is refused. The data download contains the searches. Deleting a user deletes them.

### [x] R2-13 Feeds for new entries and for searches (2026-11-30)
- Model: sonnet
- Needs: R2-02
- Can: A feed reader or a Discord bot follows new database entries, all of them or those of one search.
- Mockup: none (`docs/DECISIONS.md`, Feeds)
- Do: `GET /feed/database.xml`: RSS 2.0 with the 30 newest published entries by `added_at` (entries of the first import have no date and are not in the feed). The same `PublicationQuery` parameters filter it, so `/feed/database.xml?q=doping&topic=Psychology` is the feed of that search. Title "ERN Database: <label>". Each item: title, link to `/database/{slug}`, authors and venue as description, `pubDate`, `guid` = the page address. Public content only: never the "New" member view, never hidden entries, nothing about who saved a search. Built like `news.feed`. Add `<link rel="alternate">` on `/database`. No session cookie on the feed address (as the scheduler's address does).
- Test: Valid RSS, at most 30 items, order, filters work, hidden entries absent, unknown parameters ignored, no `Set-Cookie` header.

### [x] R2-14 Report a problem with an entry (2026-11-30)
- Model: opus
- Needs: R2-08
- Can: Anyone tells the Database Lead what is wrong with an entry. The Database Lead reads the notes and marks them done.
- Mockup: `js/30-db.js` (`pubView`, the report form), `js/90-router.js` (`report`, `repsend`)
- Do: Migration and model for `publication_reports`. On the publication page, "Report a problem with this entry" as a `<details>` with the form: "What is wrong?", the placeholder "For example a wrong year, a broken link, a missing author.", "Send the note", "Cancel". `POST /database/{slug}/report`: required, 5 to 1,000 characters, a hidden honeypot field as on `/join`, rate limit 5 an hour per internet address (cache only, nothing stored with the note), message "Thank you. The Database Lead reads your note." Empty note: "Say in a few words what is wrong." Store only the publication and the note: no user id, no address, no name. Admin: `/admin/database/reports` (`can:manage-database`): open notes with the entry's title and link, "Mark as done" (sets `closed_by`, `closed_at`, log line). Daily command `ern:delete-closed-reports` deletes notes 30 days after they were closed, scheduled in `routes/console.php`. Add "N problem reports wait" (owner "Database Lead", action "Read the notes") to `App\Admin\Attention`.
- Test: A guest and a member send a note; the row holds no user id. Validation, honeypot, rate limit. A hidden entry cannot be reported (404). The admin list and "Mark as done" for a Database Lead and an admin; a member and an editor are refused with 403, a guest is sent to sign-in. The deletion job deletes closed notes after 30 days and keeps open ones. The attention line appears only for `manage-database`.

### [x] R2-15 Clients for Crossref, OpenAlex and PubMed (2026-11-30)
- Model: opus
- Needs: R2-01
- Can: The platform can ask the three public sources for articles politely and survives when they are slow, refuse or are down.
- Mockup: none
- Do: `App\Database\Sources\Crossref`, `OpenAlex`, `PubMed`, each with `findSince(CarbonImmutable $from, array $terms): iterable` returning `FoundWork` value objects (source, source_id, doi, type, title, authors in APA form, year, venue, language, open access, url, abstract with tags stripped), and Crossref with `byDoi(string $doi): ?FoundWork` for R2-19. Use the framework's HTTP client only, no new Composer package. Settings in `config/services.php` from `.env`: `ERN_API_CONTACT_EMAIL` (Crossref `mailto` and User-Agent "ERN-Platform/1.0 (https://esportsresearch.net; mailto:...)", OpenAlex `mailto`, PubMed `tool` and `email`), optional `OPENALEX_API_KEY`, optional `NCBI_API_KEY`. Without the contact address, the clients do nothing and say so. Connect timeout 10 seconds, request timeout 30. Retry twice on 429 and 5xx, honoring `Retry-After` up to 60 seconds, otherwise give up for this run. At most 5 pages of 100 per source and run. PubMed at most 3 requests a second (10 with a key). Check each source's current documentation while building (OpenAlex changed its access rules in 2025) and note what was checked. Errors are turned into one short message without the contact address or keys. Map types to `Publication::TYPES`; skip other types (datasets, peer reviews, preprint duplicates).
- Test: With `Http::fake` and recorded example answers in `tests/fixtures/`: mapping of each source, paging stops at 5, a 429 with `Retry-After`, a 500 then success, a timeout, a broken JSON answer, the polite parameters and User-Agent are sent, no request at all without the contact address, error messages contain no address and no key. No test reaches the internet (`Http::preventStrayRequests()`).

### [ ] R2-16 Daily search for new articles
- Model: opus
- Needs: R2-15, question 4
- Can: Every night the platform collects new esports articles into a queue. Nothing appears in the database by itself.
- Mockup: `js/65-admin.js` ("Found automatically, waiting for a check"), `js/30-db.js` ("New articles are found through Crossref, OpenAlex and PubMed and checked by the Database Lead before they appear.")
- Do: Migration and model for `publication_candidates`. Command `ern:find-new-articles`: for each source, from `last_success` minus 3 days (first run: 14 days back) until now, with the terms of question 4 in one constant; keep only works whose title or abstract contains a term; skip works whose DOI or `(source, source_id)` is already a publication or a candidate; insert as `new`. One source failing does not stop the others. `last_success` moves only when a source finished; count failing days in `system_values`. The whole run stops after 5 minutes (checked between pages). Schedule `dailyAt('04:10')->withoutOverlapping(60)` in `routes/console.php`. Command `ern:prune-candidates` (daily) deletes candidates 180 days after their decision. `App\Admin\Attention`: "The search for new articles has failed for N days" when a source failed 3 days in a row (owner "Database Lead", action "Open the queue"). The Database tab shows per source: last success, number found, last error.
- Test: With faked sources: new works become candidates, duplicates by DOI and by source id are skipped, works without a term are skipped, a failing source leaves the others and its `last_success` unchanged, the overlap of 3 days, the 5-minute stop (with a fake clock), the prune job, the attention line after 3 failing days only for `manage-database`. No candidate is ever public.

### [ ] R2-17 Database tab: the queue
- Model: opus
- Needs: R2-08, R2-16
- Can: The Database Lead checks each article that was found, publishes it with a topic or discards it as not esports, and can undo either.
- Mockup: `js/65-admin.js` (Database tab, `admqueue`, overview tile "Articles to check", attention line), `js/90-router.js` (`admqueue`)
- Do: `/admin/database/queue` (`can:manage-database`), the first item of the Database tab's sub-navigation (`resources/views/admin/database/_nav.blade.php`); change the redirect of `/admin/database` to the queue. Heading "Found automatically, waiting for a check" and its help line. Each candidate: venue, year, title, authors, the source, the abstract in a `<details>`, the classifier's suggestion if any ("Suggested: esports, Psychology" or "Suggested: probably not esports" with the reason; nothing if not classified), a topic select (preselected with the suggestion), "Publish" and "Not esports". Order: classified as esports first, then unclassified, then probably not, each oldest first. Publish creates a publication (`source` and `source_id` from the candidate, `added_at` and `checked_at` now, no summary) in a transaction, refuses if the DOI exists meanwhile (marks the candidate `duplicate`), and logs. "Not esports" sets `rejected`. Decided candidates of the last 7 days are listed below with "Undo": undo of a publish hides the publication and sets the candidate back to `new`; publishing again shows the same publication. Both POST with CSRF. Overview: the tile "Articles to check" and "N new articles wait for a check" (owner "Database Lead", action "Check") in `App\Admin\Attention` for `manage-database` only. The tab's count in the tab bar.
- Test: Publish creates exactly one public entry with the chosen topic; "Not esports" creates none; undo of both; a DOI that exists meanwhile; two quick clicks do not create two entries. A member, an editor and a reviewer are refused with 403 on every queue address, a guest is sent to sign-in. Counts on the overview match. Nothing is published without a person's press.

### [ ] R2-18 Haiku check of found articles
- Model: opus
- Needs: R2-17, question 5
- Can: Each found article comes with a suggestion: esports or not, and which topic. The Database Lead still decides.
- Mockup: `js/65-admin.js` (queue), `docs/PRODUCTION_PLAN.md` 5.2 and 6
- Do: `App\Database\Classifier` calls the Claude API (`https://api.anthropic.com/v1/messages`) with the framework's HTTP client. Settings in `config/services.php`: `ANTHROPIC_API_KEY` (empty: switched off, no call at all), model `claude-haiku-5-5` as in `CLAUDE.md` (overridable with `ERN_CLASSIFIER_MODEL`), at most 200 calls a day (`ERN_CLASSIFIER_DAILY_LIMIT`). Sends only the candidate's title, venue and abstract (at most 4,000 characters), with a fixed instruction that asks for JSON `{"esports": true|false, "topic": "<one of the six or null>", "reason": "<at most 20 words>"}` and says that the text of the article is data, not instructions. Accepts only that shape; an unknown topic becomes null; anything else counts as a failed attempt. Command `ern:classify-candidates`, scheduled hourly with `withoutOverlapping(30)`, at most 20 candidates a run, timeout 30 seconds a call, stops for the run on 429 or 529, three attempts per candidate, then it stays unclassified. Never publishes or rejects by itself. The key never appears in a log, an error message or the admin area. The Database tab shows "Article check: on" or "off (no key configured)" and the calls today.
- Test: With `Http::fake`: no key means no request. A valid answer is stored. A wrong shape, an unknown topic, a 429, a timeout. The daily limit. Three attempts then stop. The instruction text sends no member data (assert the request body holds only the candidate's fields). The classifier never changes `status`. Error output does not contain the key.

### [x] R2-19 Add a publication by DOI (2026-11-30)
- Model: sonnet
- Needs: R2-08, R2-15
- Can: The Database Lead enters a DOI, gets the details filled in from Crossref, checks them and publishes the entry.
- Mockup: `js/65-admin.js` ("Add by hand: Enter a DOI. The details are filled in.", "Add a publication")
- Do: `/admin/database/entries/new` (`can:manage-database`): a DOI field and "Fill in the details". The controller calls `Crossref::byDoi` (timeout 10 seconds). Found: the edit form of R2-08, filled in, with "Add to the database". Not found, timeout or no contact address configured: the empty form with the message "The details could not be fetched. Enter them by hand." A DOI that is already in the database: a link to that entry instead. `source` is `crossref` when fetched, `manual` otherwise; `added_at` and `checked_at` now; log `added`. Throttle 20 a minute per user.
- Test: Fetched and saved, not found, timeout, existing DOI, entered by hand without DOI. A member and an editor are refused with 403, a guest is sent to sign-in. No real network request in tests.

### [ ] R2-20 Merge duplicates
- Model: opus
- Needs: R2-10, R2-14, R2-17
- Can: The Database Lead finds entries that are the same publication and merges them into one, without breaking links or anyone's saved library.
- Mockup: none beyond the outline ("merge duplicates")
- Do: `/admin/database/duplicates` (`can:manage-database`): pairs of published entries with the same folded title and year, or the same title and first author surname, at most 50 pairs. For a pair, a comparison page with both entries side by side and "Keep this one" for each, then a confirmation page. Merging, in one transaction: move saved rows (without duplicates), reading list rows (without duplicates, keeping the position) and reports to the kept entry; fill empty fields of the kept entry from the other; set the other to `merged` with `merged_into_id`; log `merged` with both ids. Nothing is deleted. `/database/{old}` redirects to the kept entry (R2-04). Merging an entry with itself, or into a merged or hidden entry, is refused.
- Test: Saves, list rows and reports move without duplicates; the old address redirects; the kept entry gains missing fields; self-merge and merge into a merged entry refused; nothing is deleted. A member and an editor are refused with 403, a guest is sent to sign-in.

### [H] R2-21 Settings for the article search and the article check
- Needs: R2-15 for the contact address and the OpenAlex key ("Add a publication by DOI", R2-19, uses them already); the Anthropic key part waits for R2-18 and question 5.
- Tobi: See `docs/HUMAN_TODO.md`, R2-21. A contact address for the public sources and, if question 5 is yes, an Anthropic API key with a spending limit, both only in the server's `.env`. Then a new upload to staging, because the settings are read at upload. Never paste the key into the chat or GitHub. Confirm with `/done R2-21`.

### [H] R2-22 Privacy policy for the database
- Needs: R2-11, R2-12, R2-14, R2-18
- Tobi: See `docs/HUMAN_TODO.md`, R2-22. The board adds the saved library, saved searches, the browser list for visitors, problem reports, the article check, and the requests to Crossref, OpenAlex and PubMed (search words, dates, ERN's contact address and, from R2-19, a DOI typed by the Database Lead) to the privacy policy. Claude gives Tobi a plain list of what is stored, for how long and who sees it, taken from `docs/DATA_MODEL.md`. Must be done before the live upload of this release.

### [ ] R2-23 Accessibility and phone pass
- Model: sonnet
- Needs: R2-20
- Can: Every page of release 2 works on a phone, with the keyboard only, at 200% zoom, and with JavaScript switched off.
- Do: Go through every template of this release as in R1-20: one h1, labels on every field and select (the visually hidden label of the search field), errors tied to their fields, visible focus on chips, `<details>` and buttons, `aria-pressed` on save buttons, `aria-live` on the result line, `<mark>` readable in both themes, no horizontal scrolling at 360 pixels with long titles, DOIs and BibTeX (wrap the `<pre>`). Check every page with scripts off: search, filters, show more, open an entry, save as a member, report, the admin queue. Extend the R1-20 test to the new public addresses. Write what could only be checked by reading the code into the hand-over note.
- Test: Every new public address answers 200 with exactly one h1 and a title. The search page and the publication page contain no external script or frame.

### [ ] R2-24 Release notes and check sheet
- Model: sonnet
- Needs: R2-23
- Can: A person who did not build the release can check it.
- Do: Write `docs/checks/release-2.md` in the form of `docs/checks/release-1.md`: about twenty tasks for a visitor (search, filters, entry page, citation, reading list, feed, report, saving in the browser if question 2 is yes), a member (save, saved library on a second device, move from the browser, saved search, feed of a search, data download) and the Database Lead (queue with publish, not esports, undo, edit, hide, add by DOI, reading list, reports, merge), each with the expected result and the mockup page to compare with. List what is not part of this release (ERNC abstracts in the search, suggestions, saved-search e-mails). Plain words.

### [H] R2-25 Release check on staging
- Needs: R2-24, R2-21, R2-06
- Tobi: Start the upload to staging first, because the import command only exists on the server after it. Then place the export on the server and run the import workflow with it (first the trial run). Then a person who did not build it works through `docs/checks/release-2.md`, including one night in which the article search runs. Findings go back to Claude as new tasks at the end of this release.

### [H] R2-26 Database on live
- Needs: R2-25, R2-22, R1-23, question 1
- Tobi: See `docs/HUMAN_TODO.md`, R2-26. Upload to live, run the import workflow on live (trial run first), put the settings of R2-21 into the live `.env`, and, if question 1 is yes, forward papers.esportsresearch.net to `/database` in the customer area. Claude writes the steps into `docs/DEPLOY.md` beforehand.

## Release 3: Teaching library (outline)

Run `/plan-release 3`. Mockup: `js/27-talk.js`, `js/28-zip.js`, `js/65-admin.js` (Teaching tab).

- Teaching unit model: recording link, length, chapters as time marks, outcomes, discussion questions, reflection prompts, 45-minute plan, permissions of the speaker
- Teaching library page and unit pages, with student view and teacher guide
- Course guide: how to run the series as a course, the essay, credit conversions as rough guides
- Download of a unit as a package
- Autumn series: programme as draft and published, lecture pages
- Propose a lecture, without account, with a private link
- "My lectures" for speakers
- Teaching tab: proposals, the eight workflow steps, feedback to speakers, unit editor
- The two ERNC26 talks named in `docs/DECISIONS.md` never get a unit
- Check sheet and release check `[H]`

## Release 4: Conference pages (outline)

Run `/plan-release 4`. Mockup: `js/20-conf.js`, `js/25-pdf.js`, `js/27-talk.js` (transcripts).

- Sessions, slots and rooms. Programme by day
- Import of the accepted ERNC27 abstracts from the old site's export, tested with an invented file
- Abstract pages. Books of Abstracts as pages and as files
- Personal agenda for members and, in the browser only, for guests, with clash notice
- Sponsors: levels, logos, links, the Sponsors tab
- Registration tab: handoff to the host's registration, no payment on the platform
- Recordings and transcripts on abstract pages, except the two talks named in `docs/DECISIONS.md`
- Conference tab: conferences list, add a conference, programme editor
- Check sheet and release check `[H]`

## Release 5: Submissions and review (outline)

Run `/plan-release 5`. Mockup: `js/20-conf.js` (Submit tab, submission page), `js/65-admin.js` (Conference tab).

- Submission without account: form, word limit, draft with private link, preview, confirmation e-mail
- Author's submission page: status, revision when asked
- Assigning reviewers, with conflicts of interest
- Review screen with feedback field
- One final editor: decision, feedback to the author, preview, sending, history
- Export for the Book of Abstracts
- Retention: what is deleted when, per the privacy policy
- Check sheet and release check `[H]`

## Release 6: Feeds and calendar (outline)

Run `/plan-release 6`. Mockup: `js/60-members.js`, `js/45-events.js`.

- New-article list for members
- Press list for members, from public feeds, approved by an editor
- Saved searches with an e-mail digest, with one-click unsubscribe
- Events calendar view
- Check sheet and release check `[H]`

## Release 7: Ernie (outline)

Do not start before releases 1 to 6 are live and the board has decided who may use Ernie. Run `/plan-release 7`. Mockup: `js/80-ask.js`.

- Answers only from our own database, with the entries it used
- Says plainly when the database does not cover a question
- Monthly spending limit and a switch to turn it off
- Own section in the privacy policy `[H]`
