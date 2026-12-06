# Security review of 6 December 2026

An independent, adversarial white-box review of the whole repository before the platform goes live, asked for by Tobi. **This is a review only: nothing in the platform was changed.** The proposed hardening goes into `docs/BACKLOG.md` only after Tobi has approved it (section 7).

Main at the time of the review: commit c890d51.

## 1. Executive summary

**Production readiness: not ready to go live yet, but close, and the gap is mostly settings and procedures, not code.**

What holds up well:
- **No vulnerability lets a visitor or a member reach a page, an action or data that their role should not have.** No way was found to open another member's data by changing an address, to sign in without a password, to inject database commands or scripts, to forge a form from another site, or to be sent to a foreign site. Five reviewers worked separately, after the full review of 26 November and two rounds on 4 December.
- **The full Git history (90 commits, every branch) contains no secret.** No private key, real application key, password, API token, database dump or `.env` file was ever committed.
- **No Composer package has a known security advisory** (`composer audit`), and development packages are never uploaded.
- Earlier rounds already added: a strict Content-Security-Policy, framework session guards, sign-in limits that cannot lock members out, backups that check themselves, uploads and restores only from `main`, and separate counters for every limit.

What has to happen before real member data is on a server ("launch-blocking", the table in section 6):
1. **Protect the `main` branch on GitHub** (a setting, 10 minutes). Today it is unprotected while the repository is public, and once R0-09 stores the upload key in `staging`, that key reaches the hosting account.
2. **Pin the GitHub Actions to fixed versions** (code), so that a compromised third-party action cannot steal the server key.
3. **Keep real member data off staging**, and decide how staging and live are separated on the hosting.
4. **A launch gate that checks the live settings**, not only the privacy policy.
5. **Two-factor sign-in for admins**, and a fresh password check for the most sensitive admin actions.
6. **A way to end a membership in the platform** (today only a manual database change can), and erasures that stay erased after a restore.
7. **An encrypted copy of the backups away from the hosting account.**
8. **Check on staging whether the hosting puts a proxy in front of the site** (otherwise one shared address could block sign-in for everyone).
9. **Member and admin pages must not be stored by the browser** (`no-store`), so that the next person at a shared computer cannot press Back into them.
10. **Settle that the repository is public** (the decisions file says private), because GitHub's free protections depend on it.

None of these is an emergency today, because the platform is not live and holds no real data. The exception is SEC-01: it must be done before the upload key is stored in GitHub, because the hosting account already serves the current website. They are listed so that none is forgotten before the cutover.

## 2. How the review was done

Five reviewers worked independently, each from one perspective, and read the code, the documents and the two reviews of 4 December:
1. Identity, authentication and access control.
2. Infrastructure, deployment and operations.
3. Application security and data protection.
4. Supply chain, secrets and static analysis, including a scan of the complete Git history.
5. The planned Release 3, for security acceptance criteria before it is built.

Claude checked the important claims against the code and GitHub before writing them down here. Where a reviewer and the code disagreed, the code decided.

**Severity** is scaled to the context: an international academic association with about 500 to 700 members, on managed shared hosting.
- **Critical:** exploitable now by anyone, with serious harm.
- **High:** serious harm with a realistic prerequisite.
- **Medium:** real harm, but needs an unusual prerequisite, or is a gap that must be closed before launch.
- **Low:** limited harm or hard to exploit.
- **Informational:** worth knowing; no action, or optional.

**Kind of finding:**
- **Confirmed:** a vulnerability or gap shown in the code or in a setting that was read.
- **Architectural:** a risk in the design or the procedures.
- **Verify:** a setting on GitHub or at all-inkl that Claude cannot see, which Tobi needs to check.

## 3. Findings

### High

**SEC-01 The `main` branch is unprotected while the repository is public, and staging's SSH key reaches the hosting account.** High. Confirmed (branch) and Verify (environments).
- **Where:** GitHub reports `main` as `protected: false` with no rulesets. The R0-03 step that protects it (`docs/briefs/R0-03.md`, `docs/HUMAN_TODO.md`) is still open. `docs/DEPLOY.md:30-38` asks for required reviewers on `live` only, gives both environments the same five secret names and does not say whether live gets its own key (`docs/HUMAN_TODO.md:41` leaves `live` empty until the cutover). `.claude/settings.json` denies commands that begin with `git push origin main`, but allows every other `git push`, for example `git push origin HEAD:main`.
- **Risk:** anyone who can push to the repository can push straight to `main`, skipping the pull request and the tests, then start "Deploy to staging", "Restore", "Go back" or "Create the first admin" on staging. Staging has no approver, and once R0-09 is done its job receives the SSH key. If staging and live share the hosting user (SEC-03), that key also reaches live.
- **Prerequisite:** write access: Tobi's account, a collaborator, a leaked token, or a Claude session's GitHub token misled by injected instructions.
- **Impact:** a shell on the hosting account: the live database with member data, the live settings file and the backups.
- **Remediation (Tobi, about 10 minutes):** a ruleset for `main`: pull request required, the checks "composer check" **and** "tests on MySQL" required, no force push, no deletion, no bypass. Also tick "Required reviewers" on the `staging` environment, or give staging its own key (SEC-03). Confirm that both environments allow only `main`, that workflow permissions are "read", that "Allow GitHub Actions to create and approve pull requests" is off, and that pull requests from outside contributors need approval.
- **Regression:** a short "GitHub settings" checklist in `docs/DEPLOY.md`, ticked once and again at the cutover.

### Medium

**SEC-02 GitHub Actions are pinned by movable tags in the jobs that hold the server key.** Medium. Confirmed.
- **Where:** `actions/checkout@v4` (7 uses), `shivammathur/setup-php@v2` (4 uses, among them `.github/workflows/deploy-staging.yml:43` and `deploy-live.yml:51`), `actions/cache@v4` (2 uses, `check.yml`).
- **Risk:** a tag can be moved by the action's owner or by someone who takes over that account. The action then runs in the deploy job before the upload step and can plant a fake `ssh` or `composer` that captures the key. This is the pattern of the 2025 tj-actions incident.
- **Impact:** as SEC-01.
- **Remediation:** pin every `uses:` to its full 40-character commit hash with the version as a comment; `persist-credentials: false` on checkouts; drop setup-php from the deploy jobs (the `ubuntu-24.04` image has PHP 8.3) and pin `runs-on: ubuntu-24.04`; let Dependabot propose updates monthly (section 5, SEC-21).
- **Regression test:** `tests/Feature/Deploy/WorkflowFilesTest.php` asserts that every `uses:` ends in a 40-character hash.

**SEC-03 Staging, live and the old WordPress site probably run as one hosting user with one SSH key.** Medium. Verify.
- **Where:** `docs/DEPLOY.md:34` leaves it open; the design separates only the folders (`DEPLOY_PATH`).
- **Risk:** at all-inkl, SSH and PHP usually run as the account's main user. Then the staging key opens live, the `live` approval on GitHub protects less than it seems, and a weakness in the staging app or in the old WordPress can read the live settings and backups.
- **Remediation:** before the cutover, Tobi checks in the customer area whether a second SSH user with its own folder is possible. If yes, use it for live. If not, record the accepted risk in `docs/DECISIONS.md`, use a separate key for live anyway (so one can be revoked alone), keep WordPress updated and switch it off soon after the cutover.

**SEC-04 Real member data would land on staging.** Medium. Architectural.
- **Where:** `docs/BACKLOG.md` R1-23 (cutover) needs R1-19 (member import), and `docs/HUMAN_TODO.md` leaves `live` empty until the cutover, so the import can only run on staging. `docs/DEPLOY.md` asks for a monthly test restore on staging. `docs/PRODUCTION_PLAN.md` says "Staging and tests use invented people".
- **Risk:** about 680 members' data on an environment that gets every build from `main`, is protected by one directory password shared with testers, keeps its own 30-day backups, and sends real e-mail (the R1-19 invitations would go out with links to `next.`).
- **Remediation (Tobi decides):** real data is imported only into the live database: set up live first and run the import as a cutover step, or let today's staging become live at the cutover with a new database and new keys for a fresh staging. Add a check that refuses the import and invitation commands unless the environment is production.
- **Regression test:** the import command refuses outside production.

**SEC-05 Backups stay on the same server and are not encrypted.** Medium. Confirmed.
- **Where:** `app/Console/Commands/BackupDatabase.php` (files are readable only by the owner, which is good), `docs/DEPLOY.md` "Backups".
- **Risk:** losing the hosting account (fault, compromise through SEC-01 to SEC-03, deletion, an unpaid invoice) loses the database and every backup together.
- **Remediation (proportionate, no new package):** the nightly backup also writes an encrypted copy, sealed with libsodium (part of PHP) to a public key in the server settings. The private key exists only offline, with Tobi and one board member. Once a week, the newest encrypted copy goes to a second place ERN controls, which Tobi chooses (for example the association's cloud storage), by hand or pushed by the server. Never into GitHub artifacts or caches (the repository is public). The same 30-day rule applies there, and the privacy policy names the place.
- **Regression tests:** an encrypted copy decrypts with the private key to a dump that `SqlDumper::verify` accepts; without a public key no copy is written and the plain backup still works.

**SEC-06 A restore brings back erased personal data, removed roles and old passwords.** Medium. Confirmed.
- **Where:** `app/Console/Commands/RestoreBackup.php` reruns only the automatic clean-ups; `docs/DEPLOY.md` "Backups" says manual deletions come back.
- **Risk:** an erasure request comes back (a data-protection problem); a removed admin role comes back; a password changed after a compromise goes back to the old one.
- **Remediation:** an append-only erasure list in the shared storage folder, outside the database: one line per erased member with a keyed hash of the member id and the date. After a restore, every restored member on that list is deleted again before the site comes back up. The restore also prints the member ids whose privileged roles differ between the safety copy and the restored database. `docs/DEPLOY.md` tells admins to ask members to change passwords set after the backup date. all-inkl's own backups also keep erased data; their period goes into the privacy policy.
- **Regression tests:** erase a member, restore an older backup, and the member is gone again; the erasure list survives the database wipe of a restore and holds no plain id; a role difference is printed.

**SEC-07 The launch check only checks the privacy policy.** Medium. Confirmed.
- **Where:** `app/Console/Commands/CheckLaunch.php:19-37`, run by `scripts/server.sh` before every live upload.
- **Risk:** a live settings file copied from staging or filled in wrongly goes live silently: debug output on, the staging address, e-mails written into the log (with private links in them), a short scheduler token, test users.
- **Remediation:** the launch check also refuses, each with a plain sentence: `APP_ENV` not `production`; `APP_DEBUG` on; `APP_URL` not https or still the staging host; secure session cookie off; mail not `smtp` or no sender; no application key; a scheduler token shorter than 64 characters (empty is fine); log level `debug`; a seed password set or any user on an example domain; the backup folder missing or not writable; the settings file readable by others; `shared/.htaccess` without `Require all denied`; once two-factor exists, an admin without it. Warnings only on the very first upload: no admin yet, no recent scheduler run.
- **Regression tests:** one failing case per condition, one ready case that passes.

**SEC-08 No two-factor sign-in for privileged accounts, and no fresh password check for sensitive actions.** Medium for admins, Low for other team roles. Architectural.
- **Where:** `config/fortify.php:39` enables only password reset; two-factor sign-in was switched off on purpose in R0-05 (`docs/briefs/R0-05.md:6`); `routes/web.php` role changes, member export, approvals have no password confirmation; `config/auth.php:115` `password_timeout` 3 hours.
- **Risk:** one phished or reused admin password lets the attacker give admin rights to any account, approve invented applicants into the directory, read applications and export the member list. The member log is written but shown nowhere (SEC-14), so this is noticed late.
- **Remediation (framework-first):** Fortify's own two-factor sign-in with an authenticator app (TOTP) and eight one-time recovery codes. It works without JavaScript and needs no new direct package (its two libraries come with Fortify; recorded in DECISIONS anyway). **Required for admins**, optional for the other team roles, not offered to plain members. An admin can remove another member's two-factor (logged, with password confirmation); a console command through the main-only workflow covers a locked-out last admin. A fresh password check (15 minutes) for role changes, the member export, two-factor changes, ending a membership, and later destructive teaching actions. Not needed for the test e-mail, approvals or the e-mail change (it already asks for the password).
- **Session lifetime:** admin sessions use the default 120 minutes, renewed with every click. Accepted: two-factor adds more than a shorter limit would.
- **Regression tests:** an admin without two-factor is sent to the setup page; a wrong code is refused and limited; a recovery code works once; role change and export ask for the password when the check has expired.

**SEC-09 A membership cannot be ended in the platform; accounts cannot be deactivated; sessions cannot be revoked.** Medium. Confirmed.
- **Where:** `app/Http/Controllers/ProfileController.php:150-181` only notifies the admins and sets `membership_end_requested_at`; `app/Members/ChangeRoles.php` always gives the member role back; no code deletes or deactivates a user; `app/Admin/Attention.php` cannot clear the request.
- **Risk:** a member who asked to leave keeps full access and stays listed and reachable. The only remedy is a manual database change on the server, which breaks the working rules and leaves no record. Signed-in sessions survive everything except a password change.
- **Remediation (Tobi decides between deleting and anonymizing, and the period):** an admin action "End membership" (admin plus password confirmation) that, in one transaction, refuses while the member holds admin or final editor, deletes the account (roles and saved items cascade; log rows stay, but their actor and member ids are set to empty, so the `membership_ended` line carries a keyed hash of the member id instead) or blanks it, deletes the member's sessions and reset links, records the erasure (SEC-06) and logs `membership_ended` with ids only. "Mark as handled" for the request. A "Change password" form and "Sign out my other sessions" (framework: `logoutOtherDevices`) for signed-in members. The retention goes into `docs/DATA_MODEL.md` and the privacy policy.
- **Regression tests:** the ended member cannot sign in, an open session becomes a guest at the next click, the member is gone from the directory, the last admin and the final editor cannot be ended, a non-admin is refused, the log holds no personal data and keeps a keyed hash of the ended member's id.

**SEC-10 Whether the hosting puts a proxy in front of the site is unknown.** Medium if there is one. Verify.
- **Where:** `bootstrap/app.php` configures no trusted proxies; every limit counts by `$request->ip()`.
- **Risk:** behind a proxy, every visitor has the same address. Then 30 wrong passwords from anyone block sign-in for everyone for 10 minutes, the join limit becomes site-wide, and Fortify's lock (5 wrong tries per address and network) becomes a lock per member address, so anyone can keep one member out. That would break the decision that nobody can lock a member out (DECISIONS section 4).
- **Remediation:** on staging, compare the address the platform sees with the visitor's real one (a one-off check by Tobi with Claude). If a proxy is there, trust only the hosting's proxy range, never every address.

**SEC-11 `docs/DECISIONS.md` says "private repository", but it is public.** Medium. Confirmed.
- **Where:** `docs/DECISIONS.md:17`.
- **Risk:** the same line also says the main branch is protected; it is not (SEC-01). On GitHub's free plan, a private repository loses the `main` ruleset, the environments with their secrets, the live approval and the main-only rule; required reviewers in a private repository need GitHub Enterprise (as GitHub documents it; Tobi confirms on GitHub's plan page). Making it private to match the document would silently remove these. A public repository also makes every Actions log public.
- **Remediation (Tobi decides):** record "public repository" in DECISIONS with the reason, or move to a plan that keeps the protections before making it private. Either way, check the Environments page after any change.

**SEC-14 Several sensitive actions are not logged, nobody can see the logs, and nobody is alerted.** Medium. Confirmed.
- **Logged today:** role given or removed and member export (`member_admin_log`, `app/Members/ChangeRoles.php`, `MembersAdminController.php`), approvals with who decided (`membership_decisions`), Database tab actions (`database_log`).
- **Not logged:** `ern:create-admin` gives the admin role without a log line (`app/Console/Commands/CreateAdmin.php:46-51`); edits of pages, news, people, notices, events and conferences, including the privacy policy and the imprint, which are legally relevant; sign-ins of privileged accounts and failed sign-ins (they exist only as counters in the cache); declines after their 30 days.
- **Reading:** no page shows any log. **Alerting:** none: a compromised admin account can give the admin role to another account silently. **Retention:** forever (DATA_MODEL: "until the board sets a period"). Deleting an admin's account erases who did what (`actor_id` is set to null), a trade-off with erasure that is not written down. **Contents:** checked, ids and action words only, no personal data or secrets.
- **Remediation (proportionate):** `ern:create-admin` writes a log line; a fixed e-mail to all admins and to the person when the admin role is given or removed; a small `content_log` (who, what, which item, when) for content edits; a sign-in record for accounts with a team role (member id, time, keyed hash of the network, kept 90 days); a read-only "Logs" list for admins on the System tab; an e-mail to the admins when the nightly backup fails; the board decides how long logs are kept, recorded in DECISIONS.
- **Regression tests:** `ern:create-admin` writes one row; giving or removing admin sends the alert; saving the privacy page writes a `content_log` row; an admin sign-in is recorded and a plain member's is not.

### Low

**SEC-12 Weak password floor and no screening of known leaked passwords.** Low (Medium for privileged accounts until SEC-08). Confirmed.
- **Where:** `app/Actions/Fortify/PasswordValidationRules.php:17`: at least 8 characters.
- **Risk:** "password1" passes. The sign-in limits deliberately allow spread-out guessing so that nobody can lock a member out, so password quality is the main protection against credential stuffing.
- **Remediation (Tobi decides):** at least 12 characters (changes the mockup's "At least eight characters"). Screening, either the framework's `uncompromised()` check (the server sends the first 5 characters of a hash to Have I Been Pwned; nothing about the person leaves; it fails open on an outage; it needs a line in the privacy policy and an exception to the "outside calls" rule in BACKLOG), or a shipped list of the 100,000 most common passwords (no network). A fixed e-mail "A new password was set for your account" after a reset. Keep the limits as they are.
- **Regression tests:** a common password is refused at reset and activation.

**SEC-13 Personal data kept longer than needed: sign-in addresses in the cache table, and the session table.** Low. Confirmed.
- **Where:** the framework's sign-in lock stores `email|ip` in plain text; the sign-in network counter and the activation resend counter store the plain internet address; the limits set on routes (join, reset, activation, messages, problem reports) store an unsalted MD5 of their key, which for an IPv4 address can be reversed by trying every address; the database cache deletes an expired row only when the same key is read again, and there is no clean-up job in `routes/console.php`; the `sessions` table keeps the internet address and browser details of every visitor until the session expires, which contradicts `docs/DATA_MODEL.md` (Release 3, line 179) that no internet address is stored.
- **Remediation:** a daily clean-up of expired cache rows; keyed hashes (HMAC with the application key) in every limiter key, as the problem-report limit already does; either a session handler that leaves the address and browser columns empty, or a corrected sentence in DATA_MODEL and the privacy policy (Tobi decides).
- **Regression tests:** no expired cache row after the clean-up; no limiter key contains "@" or a plain address.

**SEC-15 The scheduler address carries its secret in the URL.** Low. Verify. (Acceptable with the conditions below.)
- **Where:** `routes/web.php:146-149`, `app/Http/Controllers/Admin/SystemController.php:35-53`, `docs/DEPLOY.md` "Scheduled jobs".
- **What is good:** a constant-time comparison, 404 below 32 characters, 10 calls a minute, no session or cookie, an empty answer (no Referer leak).
- **Where it can leak:** the hosting's access logs, the cron screen, all-inkl's cron result e-mails, public web statistics if switched on, and the browser history if tested by hand.
- **What an attacker gains:** running the scheduler on demand: clean-ups that are safe to repeat, and an extra backup at most. No data and no access.
- **Remediation:** prefer a command-line cron if all-inkl allows it (verify); otherwise a separate 64-character token for live, web statistics not public, cron e-mails off or only to Tobi, the length enforced by the launch check (SEC-07), and a warning on the System page when the newest backup is older than 26 hours (so a silently failing scheduler is noticed). The token length is tested through the launch check (SEC-07).

**SEC-16 "Create the first admin" can create any number of admins.** Low. Confirmed.
- **Where:** `app/Console/Commands/CreateAdmin.php:39` only checks the given address.
- **Remediation:** refuse when any admin exists; later admins come through the rights editor. Refuse inputs with a line break before masking them in `create-admin.yml`.
- **Regression test:** a second run with another address fails and creates no user.

**SEC-17 The main-domain check counts a redirect as safe.** Low. Confirmed.
- **Where:** `scripts/deploy.sh:131-133`: `curl` without following redirects, stopping only on 200; the backups folder is not on the list.
- **Remediation:** follow redirects and accept only 401, 403 or 404; add the backups folder.
- **Regression test:** a fake `curl` answering 301 and then 200 makes the script stop.

**SEC-18 Composer runs while the SSH key is already on the runner.** Low. Confirmed.
- **Where:** `scripts/deploy.sh:35` writes the key; line 73 runs `composer install`, which starts every package's code.
- **Remediation:** build the package in a step without secrets; give the key only to the transfer step.

**SEC-19 Role-change race: an admin being demoted can keep admin in the same moment.** Low. Confirmed by reading, not reproduced.
- **Where:** `app/Members/ChangeRoles.php`: after the row lock, the actor's own admin role is not checked again.
- **Remediation:** recheck the actor's admin role inside the transaction.
- **Regression test:** an actor whose admin row was removed beforehand gets a refusal and nothing changes.

**SEC-20 Smaller operational points.** Low or Informational. Confirmed.
- Verify: whether a lost SSH connection during `artisan migrate` can stop it halfway (`scripts/server.sh:145-148`) depends on whether the hosting's SSH server sends a hang-up signal to the running command; if so, run the server step detached.
- A site-wide daily cap on e-mails from join, reset and activation, below the mailbox's sending limit, so spread-out senders cannot use it up and block password resets.
- Public search and feeds have no request limit, and search pages can be about 1 MB; on shared hosting a scraper can tie up the PHP workers. A generous per-network limit, or a cache for feeds.
- `composer.json` trusts two Composer plugins that are not installed (`pestphp/pest-plugin`, `php-http/discovery`): remove both entries.
- Log files use default permissions and may hold personal data in error messages: owner-only permissions, and a line in the privacy policy.
- `POST /members/reset-password` has no limit. The token cannot be guessed; optional.
- Check that the hosting forces HTTPS on staging and live (the secure session cookie already keeps the session off plain HTTP).
- The applicant's identity is not verified before approval: anyone can apply under a well-known researcher's name with their own address. A board procedure, written into the admin help.

### Informational

**SEC-21 No automatic dependency, secret or static checks yet.** Informational. Confirmed.
- **Current state:** `composer audit` finds no advisories; GitHub secret scanning and push protection are on; Dependabot security updates are off; "non-provider patterns" is off; no static analysis.
- **Proposed, cheapest first:** `composer audit --locked` in `check.yml`, failing on advisories, plus a weekly scheduled run; `.github/dependabot.yml` for GitHub Actions (monthly, keeps the hashes of SEC-02 current) and Composer (quarterly, grouped, matching the four update dates in CLAUDE.md), plus "Dependabot security updates" (setting); "non-provider patterns" in secret scanning (setting); a small test that fails if a tracked file contains a private key, a real-looking application key or a mail password, or if a `.env`, `.sql`, `.sql.gz` or `.sqlite` file is tracked; the pinning test of SEC-02. Optional: Larastan (development only, level 5 with a baseline), which needs a reason in DECISIONS. Psalm's taint analysis is not recommended for Laravel.

**SEC-22 Real names and a work e-mail address in the public repository.** Informational. Verify.
- **Where:** `config/ern.php:44-47` (podcast contact and named people), the seeded team in `database/seeders/content/team.json`, `docs/mockup/data.json`.
- **Remediation:** Tobi confirms these people agreed to be named on the public site; otherwise move the details into content the admins edit.

**SEC-23 No secrets in the history; no dependency advisories.** Informational. Confirmed (see section 1).

### More findings from the application-security review (severity as marked on each)

**SEC-24 Member and admin pages can be stored by the browser.** Medium. Confirmed (probe).
- **Where:** no middleware sets the caching of signed-in pages; they answer the framework's default `Cache-Control: no-cache, private` (`bootstrap/app.php`, `app/Http/Middleware/SecurityHeaders.php`). Only the saved library, "Download my data", the member export and images of unpublished news send `no-store`.
- **Risk:** `no-cache` still lets the browser keep the page on disk and in its back/forward cache. On a shared or library computer, the next person can press Back after sign-out and see the profile (e-mail, pending e-mail, city), the directory, or admin pages with applicants' data. Shared proxies are not a risk, because the pages are `private`.
- **Prerequisite:** the same browser profile on a shared computer.
- **Remediation:** one rule in `SecurityHeaders`: every response to a signed-in visitor, and every page under `/members`, `/admin` and `/saved`, sends `Cache-Control: no-store, private`, unless the response already set its own. Optionally `Clear-Site-Data: "cache"` on sign-out. Release 3's private-link pages follow the same rule.
- **Regression test:** for a member and an admin, every page above (and a signed-in 404) sends `no-store`; the public database feed stays `public, max-age=900`.

**SEC-25 Members cannot stop messages while staying listed, and cannot report a sender.** Low. Architectural.
- **Where:** `app/Providers/AppServiceProvider.php:55-58` (anyone listed can be written to), the member-message e-mails (the only way out is leaving the directory), `resources/views/members/profile.blade.php` (does not say that being listed means members can write).
- **Already fine:** the sender is told that their address is shown; Reply-To is the sender; no header injection; 5 messages an hour, 20 a day, 3 a day to one person.
- **Remediation (Tobi decides):** a profile switch "Members may write to me", checked by the gate; one line in the message e-mail on how to report misuse (the board address now, the concern form once R1-17 exists); a block list later if needed.
- **Regression test:** with the switch off, the form is gone and a send is refused.

**SEC-26 Any member can read the whole directory quickly.** Low or Informational. Architectural.
- **Where:** `app/Http/Controllers/DirectoryController.php`; no read limit. No e-mail addresses are shown; listing is opt-in and off at approval; members are vetted.
- **Remediation:** an optional limit of 120 directory pages a minute; the privacy policy says what listed members show.

**SEC-27 "Download my data" leaves some data out.** Low. Confirmed.
- **Where:** `app/Http/Controllers/ProfileController.php:183-224`: no role history (`member_admin_log`), no note of the session data kept briefly.
- **Remediation:** add the member's own role history (role, action, date, no actor), or say in the privacy policy which short-lived technical data is not included.
- **Regression test:** after a role change, the download contains it and nothing about other members.

**SEC-28 News images keep their photo metadata (GPS position, camera, author).** Low. Confirmed.
- **Where:** `app/Http/Controllers/Admin/NewsController.php:80` stores the file as uploaded; it is served publicly. (Types are checked by content, at most 2 MB, no SVG, private storage, `nosniff`.)
- **Remediation:** re-save the image with PHP's built-in GD, which drops the metadata.
- **Regression test:** a JPEG with a GPS block is stored without it.

**SEC-29 Smaller application points.** Informational.
- The reset link carries the e-mail address in its query string, so it lands in the hosting's access log. Optional: ask for the address on the form instead.
- Uncaught database errors can log SQL with its values (14 days, warning level and up). Say so in the privacy policy, or strip the values from such log entries.
- The news feed does not remove control characters the way the database feed does (`resources/views/news/feed.blade.php`); one pasted control character breaks the feed. Editors only.
- `/feed/news.xml` and `/events.ics` could be publicly cacheable like the database feed. A choice.
- The Crossref lookup follows redirects (fixed host, JSON only). Optional: refuse redirects.


## 4. Security acceptance criteria for Release 3 (before it is built)

The Release 3 plan (`docs/BACKLOG.md`, R3-01 to R3-31) was reviewed for security before any code exists. None of its issues is high. The plan should be amended before building, as proposed below; the full wording goes into the tasks once Tobi approves.

### Issues in the plan itself
- **P1 (Medium):** limits "per internet address" do nothing against IPv6, and plain addresses end up in the cache table. Every Release 3 limit counts by network (IPv4 address or IPv6 /64, as sign-in already does) and keys it with a keyed hash.
- **P2 (Medium):** no site-wide cap on e-mails sent by forms without an account. At most 30 proposals and 50 link e-mails a day across the site, so the mailbox's sending limit is never reached (it would also block password resets).
- **P3 (Medium):** a lecture-team member can override a speaker's online withdrawal by typing a later "given on paper" date. Re-granting after an online withdrawal needs an admin, a date that is not in the future and is after the withdrawal, and a fixed notice to the speaker.
- **P4 (Medium):** a restore on live brings back withdrawn permissions, renewed private links and deleted spam. The restore runs the proposal clean-up too and prints a warning that withdrawals and renewed links after the backup date are lost (linked to SEC-06).
- **P5 (Medium):** no task changes a proposal's name or e-mail address, and none guards it. Changing it renews the private link, sends the new link to the new address and a fixed notice to the old one, and is logged.
- **P6 (Medium, also today):** the session table keeps the internet address and browser details (SEC-13); the Release 3 test "no internet address is stored" must name the tables it checks.
- **P7 (Low to Medium):** one teaching unit could be linked to several proposals; the link column must be unique.
- **P8 (Low):** the encrypted second copy of the private-link token is not needed. "Send me my link again" can issue a new link (as a password reset does); a key change then cannot break it, and backups plus the key cannot act as any speaker. Changes a planned decision, so Tobi decides.
- **P9 to P17 (Low):** the token in the address is acceptable (as for `/submissions/{token}`), with the line "Anyone with this link can see and change this proposal. Do not forward it."; a version number for the consent text in every permission log line; a column for the time of the speaker's online withdrawal; temporary package files cleaned up daily, random names, a site-wide cap; the lookup of "send my link again" also deferred; a plain 503 page when the zip extension is missing; e-mail links always on the configured host; the launch check refuses a log mailer (SEC-07); spam deletion one by one is accepted for now.
- **P18 (question for Tobi):** whether a speaker's slides file is deleted when both slides permissions are withdrawn. Recommended: yes.

### Criteria that apply to every Release 3 task
- Text from people is printed only with `{{ }}`; no `{!!` in the teaching views or mails.
- Every form keeps CSRF protection, and a forged list instead of a value gives a validation error, not an error page.
- Every limit counts by network with a keyed hash (P1).
- Every admin address checks `manage-teaching`, with the release's wrong-role tests (member, editor, Database Lead, reviewer refused; guest sent to sign-in).
- Every page with a private link or personal data sends `no-store` (SEC-24); private-link pages also `no-referrer` and `noindex`.

### Criteria per area (to be written into the named tasks)
- **Lecture proposals and private links (R3-14 to R3-18, R3-20):**
  - limits per network, per address and per member, plus the site-wide caps;
  - the honeypot gives an identical answer;
  - fixed-text e-mails without any typed field, sent after the answer, never with a display name;
  - the token is made with a secure random generator, found through a hash, never logged, flashed or shown in the admin area;
  - a GET of the private link changes nothing (e-mail scanners open links);
  - actions through the link identify the proposal by the token only;
  - a member never sees a guest proposal just because the address matches;
  - a new link makes the old one fail at once;
  - deleting needs a confirmation page, CSRF and the right role.
- **Uploaded files (R3-05, R3-23):**
  - type checked by content and extension (pdf, pptx, odp), at most 25 MB;
  - the stored name is random and its extension comes from the detected type, never from the upload; the original name is never stored or shown;
  - files live outside the public folder and are served only through a controller that checks the rights;
  - served as attachment with `nosniff`, `no-store` and a sandboxing CSP;
  - an upload over the server's limit shows a plain message;
  - files are deleted after the database change commits;
  - files are not virus-scanned (shared hosting has no scanner): the lecture team opens them with up-to-date software, and they are only ever downloads.
- **Teaching materials and packages (R3-09):**
  - the file name in the address must be one of a fixed list;
  - the rights are checked on every request, so a draft, an offline unit, a withheld unit, a unit without recording permission and a unit right after a withdrawal all answer 404;
  - downloads have no session and no cookie;
  - names inside the zip follow a fixed pattern and never come from a speaker's file name;
  - uploaded files are never opened as archives, so zip-slip and zip bombs cannot happen;
  - no CSV file; Markdown files have tags removed.
- **Speaker permissions (R3-05, R3-22):**
  - changes run under a row lock and compare against the stored row, not the loaded form;
  - the rules between the three permissions hold;
  - every change is logged with the values, the source, the date and the consent-text version, never free text;
  - a withdrawal takes effect on the next request;
  - the permission text tells speakers that packages already downloaded cannot be called back.
- **External integrations (R3-04, R3-07, R3-13):**
  - recordings are stored as provider and video id only, never as a web address;
  - the parser accepts exactly the YouTube and Twitch hosts over https and refuses lookalikes, user parts, backslashes, encoded ids and line breaks;
  - nothing from YouTube or Twitch loads before "Play here", and the page's script builds a frame only for the two allowed player addresses;
  - the security policy adds only `www.youtube-nocookie.com`;
  - calendar output escapes and strips control characters;
  - time zones are checked against the official list.

## 5. Proposed automatic checks

See SEC-21. In short: `composer audit` in the test run and weekly; Dependabot for Actions and Composer; the pinning test; a small secret-pattern test; GitHub's secret scanning with non-provider patterns and Dependabot security updates switched on. Static analysis (Larastan) optional.

## 6. Prioritized security backlog

### Launch-blocking (before real member data is on any server, at the latest before R1-19 and R1-23; item 1 before R0-09 stores the upload key)

| # | What | Who | Size |
|---|---|---|---|
| 1 | SEC-01: ruleset on `main`, reviewer or own key for staging, workflow and fork settings | Tobi | 10 minutes |
| 2 | SEC-02: Actions pinned by hash, deploy jobs without third-party actions, pinning test | Claude | small |
| 3 | SEC-03 and SEC-04: decide how staging and live are separated, and that real data goes only to live; import commands refuse outside production | Tobi decides, Claude builds the guard | small |
| 4 | SEC-07: the launch check becomes a production security gate | Claude | small |
| 5 | SEC-24: `no-store` on every signed-in page | Claude | small |
| 6 | SEC-08: two-factor sign-in required for admins, fresh password check for sensitive actions | Claude | medium |
| 7 | SEC-09 and SEC-06: "End membership", session revocation, an erasure list re-applied after a restore | Tobi decides deleting or anonymizing, Claude builds | medium |
| 8 | SEC-05: encrypted off-site copy of the backups | Tobi chooses the place, Claude builds | medium |
| 9 | SEC-10: proxy check on staging | Tobi with Claude | 15 minutes |
| 10 | SEC-11: record "public repository" in DECISIONS, or keep the protections before going private | Tobi decides | 5 minutes |

### Before launch, not blocking
- **SEC-14:** logs, alerts and a log list.
- **SEC-12:** password floor and screening.
- **SEC-13:** cache clean-up, keyed limiter keys, the session table.
- **SEC-16:** a single first admin.
- **SEC-17:** probe follows redirects.
- **SEC-18:** Composer without the key.
- **SEC-15:** scheduler conditions and the backup-age warning.
- **SEC-21:** automatic checks.

### After launch, as normal tasks
- **SEC-19:** role race.
- **SEC-20:** operational points.
- **SEC-25:** messaging opt-out and reporting.
- **SEC-26:** directory read limit.
- **SEC-27:** data download completeness.
- **SEC-28:** image metadata.
- **SEC-29:** smaller points.
- **SEC-22:** names in the repository (Tobi confirms).

## 7. Proposed hardening plan (to be integrated after Tobi approves)

No parallel process. Once Tobi approves, the items above become ordinary tasks in `docs/BACKLOG.md`, built with the usual loop (planner where marked opus, tests, review, hand-over note):
- **Release 1 (before the cutover R1-23):** new tasks R1-24 to R1-3x for items 2, 4, 5, 6, 7, 8, the "before launch" list, and the automatic checks. Items 1, 9 and 10, and the decision in item 3, become `[H]` steps in `docs/HUMAN_TODO.md` and in the R1-22 release check; the import guard of item 3 becomes a task. R1-19 (member import) gets "Needs: decision on SEC-04". R1-23 gets "Needs" on every launch-blocking task.
- **Release 2:** nothing new; R2-22 (privacy policy) takes the lines from SEC-13, SEC-27 and SEC-29.
- **Release 3:** the criteria of section 4 are written into R3-01 to R3-31, and P3, P5 and P7 change task texts.
- **docs/DECISIONS.md:** after Tobi agrees: public repository (SEC-11); two-factor for admins with Fortify (SEC-08); the password rule and screening choice (SEC-12); the erasure list and off-site backups (SEC-05, SEC-06); how long logs are kept (SEC-14).

## 8. Decisions for Tobi

1. Approve the plan in section 7 (all, or name the items to leave out).
2. Staging and live on the hosting: separate SSH users possible? Real member data only on live? (SEC-03, SEC-04)
3. Two-factor sign-in required for admins only (recommended), or for all team roles? (SEC-08)
4. Ending a membership: delete the account (recommended), or keep an anonymized record? Within how many days of the request? (SEC-09)
5. Where the encrypted backup copy goes, and who keeps the private key. (SEC-05)
6. Passwords: at least 12 characters, and the leaked-password check online (Have I Been Pwned) or with a shipped list? (SEC-12)
7. The repository stays public (recommended, with the protections kept)? (SEC-11)
8. The session table: stop storing addresses, or say so in the privacy policy? (SEC-13)
9. Release 3: new links instead of an encrypted token copy (P8); delete slides when both permissions are withdrawn (P18).
10. How long logs are kept (the board; SEC-14).
11. A switch "Members may write to me" and the misuse line in the message e-mail (SEC-25).
12. Confirm that the people named in `config/ern.php` and the team list agreed to be named (SEC-22).
13. Whether this review may stay in the public repository before the launch-blocking items are done (section 10).

## 9. What could not be verified

- **GitHub settings:** the environments, required reviewers, deployment-branch rules, workflow permissions, the setting for outside contributors and the plan type (the API refused these paths). Only the branch protection, the rulesets, the visibility and the security settings (secret scanning, push protection, Dependabot) could be read.
- **all-inkl:** whether SSH and PHP run as one user, extra SSH users, command-line versus web cron, cron headers or authentication, all-inkl's own backups and their retention, isolation between customers, public web statistics, HTTPS enforcement, any reverse proxy, the PHP settings of the web server (upload limits, the zip extension, `fastcgi_finish_request`).
- **The real settings files on staging and live** (never read, by rule): debug mode, secure cookies, session encryption, mail, the application keys.
- **MySQL 8** behavior under real concurrency (the role race was found by reading only); real e-mail delivery; the real answers of Crossref, OpenAlex and PubMed.
- **Browser behavior** of `no-cache` pages in the back/forward cache: inferred from known browser behavior, not tested in each browser.
- **Release 3:** no code exists yet; only the plan was reviewed.
- The reviewers ran targeted probes and read the code; the full test suite was not re-run for this review because nothing was changed.

## 10. About publishing this document

The repository is public, so this document is readable by anyone, including the open items before they are fixed. None of them can be used without write access to the repository or another prerequisite, and most follow from the public code anyway. Still, Tobi decides whether to merge it now or after the launch-blocking items (decision 13). The draft is already on the branch `security/2026-12-06-review` on GitHub.
