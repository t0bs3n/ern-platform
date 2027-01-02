# Uploading the platform

This page explains how the platform gets from GitHub onto the server, how to go back, and what to set up once. Nothing here asks you to type a password into a chat. Passwords and keys go only into GitHub's settings and into the server's `.env` file.

## What an upload does

You press a button on GitHub. GitHub runs all the tests, on SQLite, MySQL and MariaDB. At the same time it checks that its own PHP fits the platform (if not, the upload stops before anything is sent) and packs the platform, in a separate step that never has the server key. The package stays for one day on the run page as "ern-package". It holds only the public program code, no settings and no passwords. Only when the tests and the package are both green does a second step, the only one with the server key, send that package over an encrypted connection (SSH) into a new folder on the server, `ern-next/releases/<date>-<code>`. On the server it then:

- connects the new folder to the shared settings and files
- saves the database as a backup, behind the "back in a minute" page (R1-62; not on the very first upload, when there is nothing to save)
- updates the database
- loads the site content (on the very first upload only)
- switches the site over to the new folder

The last five uploads stay on the server, so you can go back.

During the switch the site shows a short "back in a minute" page. If anything goes wrong before the switch, the site stays on the version it had before. Database updates that the new version had already made stay, and the message says so and names the backup from before (see "If an upload stops while it changes the database"). After the switch, GitHub checks the site once more (see "Protection test"). If that last check fails, the new version is already live, and the message says so.

For up to two minutes after an upload, the server can still answer some requests with the old version. This sorts itself out.

**Start one action at a time.** Wait until a run has its green tick or red cross before you start the next upload, going back or restore. GitHub keeps only one waiting run per site and silently cancels an older waiting one. Avoid the time around 03:00 UTC, when the nightly backup runs.

**Never press "Re-run jobs" on an upload (R1-92).** It would put the old code of that run over a newer database. Always start a new upload with **Run workflow**. The same holds for "Go back to the previous version", which would go back one more version, and for "Restore a backup" with `latest`, which would undo the restore. A run never builds its package a second time, and the server refuses a package that is older than the version on the site. Only runs that were started before R1-92 do not know this yet: never run one of them again.

## Once: set up GitHub (after R0-09)

On github.com, open the repository, then **Settings**.

### 1. Two environments

In the left column, choose **Environments**. Create one named `staging` and one named `live` (exactly these names, in small letters).

For `live` and for `staging`, tick **Required reviewers** and add yourself. GitHub then asks for your approval before every upload, going back, restore, import, loading of abstracts or of the example data, "Create the first admin" or "Reset two-factor sign-in".

For **both** environments, under **Deployment branches and tags**, choose **Selected branches and tags**, press **Add deployment branch or tag rule**, type `main` and save. Then only the main branch can use the keys of the server. Claude's work branches never can.

At all-inkl, staging and live share one SSH user, so a key for staging also opens live. This is an accepted risk (`docs/DECISIONS.md`, security decisions); live gets its own key at the cutover (R1-35).

### 2. Secrets in each environment

Open the environment, then **Add environment secret**. Each environment gets the same five names. The values are typed in only here. GitHub hides them in every log.

| Name | What it is | Where you find it |
|---|---|---|
| `SSH_HOST` | The server's name for SSH | all-inkl customer area, SSH access (R0-09 step 6) |
| `SSH_USER` | The SSH user name. At all-inkl it starts with `ssh-`, for example `ssh-w0123456`. Uploads with the name without `ssh-` worked until 21 December 2026 and were refused from 22 December. | the same place |
| `SSH_PRIVATE_KEY` | The private half of the upload key | the key file Claude helped you create in R0-09 step 6. Copy the whole content, including the BEGIN and END lines. |
| `SSH_HOST_FINGERPRINT` | The server's fingerprint, so that GitHub talks only to the real server | see below |
| `DEPLOY_PATH` | The full path of the `ern-next` folder on the server, for example `/www/htdocs/w0123456/ern-next` | the file manager shows it, or the SSH welcome |

**The public half of the key** (the file ending in `.pub`) belongs in the customer area of all-inkl (KAS): **Tools**, then **SSH-Zugänge**, edit the SSH user, field **SSH-Schlüssel**, one key per line, the whole line beginning with `ssh-ed25519`. Set **SSH ist** to **aktiv** and save. A key that is only written into `~/.ssh/authorized_keys` on the server (also by `ssh-copy-id`) is not accepted there (seen on 2 January 2027).

**The fingerprint.** On your Mac, open the program Terminal. Type the line below, with your SSH user and host name, and press Enter:

```
ssh -v -i ~/.ssh/ern_staging USER@HOST exit 2>&1 | grep "Server host key"
```

It prints one line like `debug1: Server host key: ssh-ed25519 SHA256:abc…`. Copy the part from `SHA256:` to the end of the line into `SSH_HOST_FINGERPRINT`. If the SSH port is not 22, add `-p PORT` after `ssh`. If it asks whether to continue connecting, answer `no`: the line is already printed. (The shorter `ssh-keyscan` gets no answer from the all-inkl server, so it is not used here.) The fingerprint is not a secret. It is kept there so that it sits next to the other values.

If an upload stops with "The server fingerprint does not match", the message lists the fingerprints the server offered. Compare them with the stored one.

### 3. Variables in each environment

Under **Add environment variable**:

| Name | Value |
|---|---|
| `PHP_BIN` | The command for PHP 8.3 or newer on the server. At all-inkl this can be a name like `php83`. To find it, open the SSH console of the customer area and type `php -v`. If the version shown is older than 8.3, try `php83 -v` or `php84 -v`, and use the name that shows 8.3 or newer. If it is wrong, the upload stops and says so. Nothing breaks. |
| `SITE_URL` (needed: without it an upload or going back stops before it starts) | `https://next.esportsresearch.net` for staging, later the live address for live. Staging must answer "401" without the directory password, live must answer normally. |
| `SSH_PORT` | Only if the SSH port is not 22 |
| `MAIN_DOMAIN_PROBE_URL` | Only if Claude asks for it after R0-09 step 1: the address under which the `ern-next` folder would be reached through the main domain, for example `https://alsob.de/ern-next` (the main domain of the hosting package, not the domain of the platform). The upload then checks that nothing private can be opened there. |

### 4. GitHub settings (tick again at the cutover)

These settings make sure that nothing reaches `main` or the server without a pull request, a green test run and your approval. They have been in place since December 2026. Before the cutover (R1-23), open each one and tick it again.

- [ ] **Settings, Rules, Rulesets:** one active ruleset for the branch `main`. It requires a pull request before merging. It requires the checks "composer check", "tests on MySQL" and "tests on MariaDB" to pass (and "composer check on PHP 8.5" if you made it required, R1-42). It blocks force pushes and deletion. The bypass list is empty, so nobody can skip it, not even you.
- [ ] **Settings, Environments, `staging` and `live`:** under "Deployment branches and tags", only `main` is allowed.
- [ ] **Settings, Environments, `staging` and `live`:** "Required reviewers" is ticked, with you as reviewer, on both.
- [ ] **Settings, Actions, General, Workflow permissions:** "Read repository contents and packages permissions" is chosen.
- [ ] **The same page:** "Allow GitHub Actions to create and approve pull requests" is not ticked.
- [ ] **The same page, approval for workflows from forks:** pull requests from outside contributors need your approval before their tests run. Choose the strictest option offered, "Require approval for all external contributors".

If one of these is different, do not upload. Tell Claude what you saw.

The workflow files themselves are guarded by tests: every outside action is pinned to an exact version (a commit hash), and the jobs that hold the server key use only GitHub's own actions and the PHP of a named runner image (R1-24).

## PHP limits (R4-38)

all-inkl has no PHP setting in the customer area. It reads the file `public/.user.ini`, which every upload ships (it is in the package with the rest of `public/`). It holds the upload limit 41M, the post limit 42M, the input time 300 seconds and the memory limit 256M, which Books of Abstracts, profile photos and signed minutes need. The `.htaccess` next to it refuses every file whose name starts with a dot, so the file cannot be downloaded.

all-inkl reads `.user.ini` with a delay of up to 5 minutes after an upload. After an upload, wait 5 minutes, then open the admin area, tab System, block "PHP limits". Each setting says "enough" or "too low". If one says "too low" after 10 minutes, tell Claude.

## Uploading to staging

1. On github.com, open the repository and choose **Actions** at the top.
2. In the left column, choose **Deploy to staging**.
3. On the right, press **Run workflow**. Leave the branch on `main` and press the green **Run workflow** button.
4. After a few seconds, a new line with a yellow dot appears. All tests run first, so it can take up to an hour.
5. GitHub then asks you to approve: open the run and press **Review deployments**, tick `staging`, press **Approve and deploy**. Until then the run waits.

- **Green tick:** the new version is on staging. The last line of the log says "Checks passed."
- **Red cross:** open the run, click the red step, and copy the lines that start with `STOPPED:` to Claude. They never contain a password.
  - Usually nothing changed on the site, or it went back to the previous version by itself.
  - If the message starts with "The new version is live, but", the new version is already on the site. Look at the site, tell Claude, and go back if needed (see "Going back").

### If an upload stops while it changes the database

Every upload saves the database first and prints the name: "Saved the database first: db-2027-01-31-101500.sql.gz." No upload changes the database without this backup. What the red messages mean:

| Message | What to do |
|---|---|
| "the database could not be saved first. Nothing in the database was changed." | Nothing is broken. Often the disk is full. Every admin gets an e-mail that names the step. Tell Claude. |
| "The settings file shared/.env cannot be read" | A value in `shared/.env` has a space and is not in quotation marks, a quotation mark is missing at the end, or a value holds a backslash. Put it in quotation marks, `KEY="value"`; with a backslash, a `$` or a `"` in it, in single ones: `KEY='value'`. Start again. A `#` in a value without quotation marks gives no message at all: the rest of the value is cut off, and the sign-in to the database or the mailbox fails later. Nothing was changed. Never copy the line into a chat. |
| "the database has no tables, although an earlier upload filled it" | The setting `DB_DATABASE` in `shared/.env` probably names the wrong database. Nothing was changed. Tell Claude. |
| "the upload failed while it changed the database ... Do not upload again yet." | The site is back, but the database may be changed half way. **Restore the backup that this message names, at once:** start **Restore a backup** and type that name, not `latest`. What members enter in between is only in the safety copy that the restore makes. Then tell Claude, who repairs the version before you upload again. If you did upload a second time, still use the name from the **first** red upload: the second one saved the half-changed database. |
| "There is no backup from before the change, because this was the first upload." | Nothing is lost: there was no data yet. Tell Claude. |
| "Database updates that the new version had already made stay. The database from before this upload is saved as ..." | The change of the database was complete, a later step failed. The site works on the previous version. Do not restore anything. Tell Claude. |
| "Another upload or restore is still running on the server." | An earlier run goes on, although GitHub shows that it has ended. It can also be an import of the literature database. Wait ten minutes, look at the site, then start again if you still need to. If the message comes again, tell Claude. |
| The run is red **without** a line that begins with "STOPPED" | The connection was lost, and the upload may still be working. **Do not upload again.** Wait ten minutes, look at the site, and give Claude the name behind "Saved the database first". |
| "This package is not newer than the version on the site." | Somebody pressed "Re-run jobs" on an older upload. Nothing was changed, the site keeps its newer version. For a new upload press **Run workflow**. |
| "Do not run an upload again with Re-run jobs." | Nothing was uploaded. Press **Run workflow** instead. |
| "This server does not keep the lock that protects the database" | Nothing was changed. Do not try again. Tell Claude the number behind "code". |
| "The new version is in place, but the site stays on the maintenance page" | The upload itself worked. Restore the backup that the message names. |
| "The site stays on the maintenance page, because a restore has not finished" | See "If a restore fails" under "Backups". |

**No upload while a vote of the general assembly is open.** A backup leaves out who voted and the ballots. If it had to be restored, the vote would be canceled and held again.

## Uploading to live

The first upload to live is part of the move: follow `docs/CUTOVER.md`. Live has its own folder, `ern-live`. Where this document says `ern-next` for live, read `ern-live`.

The same as for staging, with **Deploy to live**. In the field "Type the word live" type `live`. GitHub then asks you to approve: open the run and press **Review deployments**, tick `live`, press **Approve and deploy**.

Before anything on the site changes, the upload runs the launch check. It stops the upload and lists every point that is not ready, each in one sentence that names the setting. It never shows a setting's value. It refuses while:

- the automatic check stops it: all tests, and the package audit, which fails while a package in `composer.lock` has a known security advisory (or is abandoned) until the packages are updated (going back is not affected);
- the privacy policy is missing, is still the placeholder, or still has notes in square brackets, like "[confirm]";
- `APP_ENV` is not `production`, `APP_DEBUG` is on, or `APP_KEY` is empty;
- `APP_URL` does not start with `https://` or is still the staging address;
- `ERN_TEMPORARY_HOST` is set but is not an address below the one in `APP_URL` (empty is fine);
- `SESSION_SECURE_COOKIE` is not `true`;
- `MAIL_MAILER` is not `smtp`, `MAIL_HOST`, `MAIL_USERNAME` or `MAIL_PASSWORD` is empty, or `MAIL_FROM_ADDRESS` is empty or not an e-mail address;
- `ERN_CONCERN_ADDRESS` is empty or not an e-mail address;
- `ERN_SCHEDULE_TOKEN` is set but shorter than 64 characters (empty is fine);
- `LOG_LEVEL` is `debug`;
- `SEED_PASSWORD` is set, or an account uses an address at `example.test`, `example.com`, `example.org` or `example.net`;
- the backup folder `shared/storage/app/backups` is missing or cannot be written to;
- `shared/.env` can be read or changed by anyone but its owner (set its permissions to 600 in the file manager);
- `shared/.htaccess` lacks the line `Require all denied`;
- an approved admin has not confirmed two-factor sign-in (not on the very first upload, when no admin can have signed in yet). Each admin signs in once and sets it up, or the admin role is removed first.

On the very first upload to live it also notes, without stopping, that there is no admin yet and that the scheduled jobs have not run yet. Create the first admin and set up the cron job right after it. On the first upload the check reads the privacy policy from the text the upload is about to load, so the board's text must be in the repository by then.  The first upload also reminds you that the next upload to live is refused until every admin has set up two-factor sign-in.

## Going back

If a new version does not behave, go back to the one before:

1. **Actions**, then **Go back to the previous version**, then **Run workflow**.
2. Choose the site (`staging` or `live`). For live, type `live` in the second field.
3. For both sites, GitHub asks for your approval as with an upload: open the run, press **Review deployments**, tick the site, press **Approve and deploy**.

Going back is refused while a restore has not finished: it would open the site over a half-filled database. The message names the backup to restore first (see "If a restore fails" under "Backups"). One exception: a version from before R1-62 does not know this protection. If you ever went back to such a version and a restore fails there, do not upload: restore the safety copy first.

It is also refused while an upload, a restore or an import of the literature database is still running on the server: wait ten minutes and look at the site. If it says "The previous version is in place, but the last step failed", do not press the button again, because that goes back one more version. Look at the site and tell Claude. With "Nothing was switched. Tell Claude." or "The site is still on the version you wanted to leave", the site runs on as it was: tell Claude.

Going back only switches to a version that really was live. Uploads that stopped half-way or were refused are skipped, and the next upload removes them. The version you went back from is not offered again: if the next upload also misbehaves, going back lands on the last good version.

What going back does **not** undo:

- changes to the database by the newer version (new tables or columns stay; data entered since stays). One case matters: R2-27 gives the database search index a sixth column (the keywords). Going back to a version from before R2-27 leaves that index in place, and the old search code then fails on words until the next upload brings R2-27 again. A second case: an entry published by a version from before R9-03 (after going back, or in the two minutes of an upload) counts as not reviewed afterwards. From R9-12 on, the Database Lead can mark it as reviewed.
  A third case: going back to a version from before R1-47. Members who switched off "Members may write to me" can get messages again until the next upload. Their choice is kept.
  A fourth case: going back to a version from before R9-24. Admin, Database, Reports then shows an error as soon as a report about a person in the atlas exists. The report is kept and shows again after the next upload.
  The change of the time columns (R1-60) needs nothing: the version before reads and writes them correctly.
- a first-time content load
- changes you made to `.env`

If the newer version removed data, only a backup brings it back (see "Backups").

After a switch, the server can serve the old version for up to two minutes. This sorts itself out.

## Protection test

Staging must never be open to the public, and nothing private may be reachable through the main domain. Every upload checks this by itself:

- After an upload to staging, open the site once with the directory password. The check sees only that the password is asked for, not whether the pages behind it work.
- Without the directory password, the staging site must answer "401 Unauthorized". If it answers anything else, the upload stops with a message about the directory protection.
- If `MAIN_DOMAIN_PROBE_URL` is set, the settings file, the logs, the backups folder and the program files must not open through the main domain. The check follows redirects and accepts only "Unauthorized" (401), "Forbidden" (403) or "Not Found" (404). If one opens, the upload stops with "Tell Claude at once". Any other answer, or no answer, also stops it and names the part of the address.

While the directory password protects all of `ern-next`, the main-domain check meets the password first and cannot prove more than that. So it was tested once by hand, behind the password, on 7 December 2026: through `https://alsob.de/ern-next/`, the folder itself, `shared/.env`, `shared/storage/logs/`, `shared/storage/app/backups/`, `current/.env`, `current/composer.json`, `current/storage/logs/`, `current/vendor/autoload.php` and `releases/` all answer "Forbidden" (403), and `current/public/` answers "400 Bad Request" because the platform accepts only its own address. Repeat this test after any change to the folders or the `.htaccess` files, and for live at the cutover (R1-23), with the live folder.

You can test the password by hand as well: open the staging address in a private browser window. It must ask for the user name and password of the directory protection.

**Never change** the file `ern-next/.htaccess`. The customer area writes it for the directory password, and a wrong line there can switch the password off.

## Updates on the four fixed dates

Four dates a year (and at once for a security release), Claude does these steps. Uploading is still your button, through staging.

1. **Composer packages.** Update them, run `composer check` and `composer audit`. Dependabot proposes the updates.
2. **pdf.js (the Book of Abstracts viewer), which no tool watches.** Not Dependabot, not `composer audit`: it is a copy in `public/vendor/pdfjs/`.
   1. Take the newest `pdfjs-dist` release that is at least two weeks old. Read its release notes.
   2. Fetch and check it as described in `public/vendor/pdfjs/README.md`. Replace the version folder and delete the old one.
   3. Update `App\Conference\PdfJs::VERSION`, the README, the version line in `docs/DECISIONS.md` section 1, and the copy of the `.textLayer` rules in `public/css/ern.css`.
   4. Run `composer check` and the browser check of the viewer (pages turn, search finds a word, the fallback shows when the worker is blocked).
   5. After the upload to staging, click through the "Book as PDF" tab there: the viewer must draw a page, not show the line "The viewer could not open this file."
   6. Do the same at once for a pdf.js security release (Mozilla's advisories, or the GitHub advisories for `pdfjs-dist`).
3. **d3 (the drawings of the atlas), which no tool watches either.** It is a copy in `public/vendor/d3/`.
   1. Take the newest `d3` release that is at least two weeks old. Read its release notes.
   2. Fetch and check it as described in `public/vendor/d3/README.md`. Replace the version folder and delete the old one.
   3. Update `App\Atlas\D3::VERSION`, the README and the version line in `docs/DECISIONS.md` section 1.
   4. Run `composer check`, and look at all four questions of the atlas in a browser, also at phone width.
   5. Do the same at once for a d3 security release (the GitHub advisories for `d3` and its parts, such as `d3-color`).

## Scheduled jobs (cron)

The platform has jobs that must run by themselves:

- every minute, a sign of life that the System page shows
- every night, the clean-up jobs (and from R0-12 the backup)

At the hosting you enter **one** scheduled job (cron) that starts them all. It must run **every minute**. If the hosting cannot do that, choose an interval that divides 60 (5, 10, 15, 30 minutes or every hour) and starts at minute 0: the scheduler only starts the jobs that are due in the minute it runs, so a job at minute 17 would never meet the backup at 03:00. Not every hosting can run a command this way. Some can only call a web address. **At all-inkl (staging, set up on 7 December 2026) the cron job calls a web address**, so the second way below applies: in the customer area under Cronjobs, "Every minute" with "every 1 minutes", the secret address with `https://`, and the directory password in "HTTP user" and "HTTP password". Leave "Email address" empty. In the customer area, choose the cron jobs and create one as described above. The System page then shows a run within that interval.

**If the cron job can run a command**, enter this, with your values for the path and the PHP command (see `PHP_BIN` above):

```
cd /www/htdocs/w0123456/ern-next/current && php83 artisan schedule:run > /dev/null 2>&1
```

**If the cron job can only call a web address**, the platform has an address for that. It works only with a long secret in it:

1. On your Mac, open Terminal, type `openssl rand -hex 32` and press Enter. It prints a long line of letters and numbers. That is the secret.
2. Put it into `ern-next/shared/.env` on the server, in the line `ERN_SCHEDULE_TOKEN=`. In the line `ERN_PHP_CLI=`, enter the full path of the PHP command (Claude helps you find it). Then start **Deploy to staging** once more: changes to `.env` take effect only with the next upload.
3. The cron job then calls `https://next.esportsresearch.net/system/run-schedule/` followed by the secret.
4. The directory password protects this address too. Enter the user name and password of the directory protection in the cron job's fields for a protected address, if the customer area offers them. If it does not, tell Claude: an exception for this one address is then needed.

The secret ends up in the hosting's access log, like every address. That is acceptable. To replace it, make a new one, put it into `.env` and the cron job, and upload once more.

**E-mails to all members (R8-06)** go out through this same scheduled job: every minute it sends a small batch (40 e-mails, one second apart) of the e-mail that was started on the Members tab. Without the every-minute job nothing is sent and the page says "Waiting to start". Sending also needs `MAIL_MAILER=smtp` and a from address in the server's `.env`; otherwise the page says "Sending is switched off: the mail settings are not complete." The hosting's mailbox allows about 1,000 e-mails per 10 minutes, then a 10-minute pause; a run sends at most 40, so at most 400 per 10 minutes. Do not run `ern:invite-members` while an e-mail to all members is going out. The smtp mailer waits at most 20 seconds for the mail server (`timeout` in `config/mail.php`), so a hung send cannot hold the row lock of the mailing longer than the database waits for a lock. The size of a batch and the pause can be changed with `ERN_MAILING_BATCH` (at most 60) and `ERN_MAILING_PAUSE_MS` (at least 200).

**Decisions to the authors (R5-11)** also go out through this same scheduled job. "Send to the author" sends one decision at once. "Send all saved decisions" only marks the saved decisions; every minute the job `ern:send-decisions` then sends at most 20 of them (one second apart, at most 30 seconds a run), each with a new private link, so 100 decisions take about five minutes. The page of the submissions shows "Sending: <n> of <m>" while it goes on. Without the every-minute job nothing is sent and the page keeps saying "Sending". The job needs the same settings as the e-mails to all members (`MAIL_MAILER=smtp` and a from address); otherwise the page says "Sending is switched off: the mail settings are not complete." and nothing is marked. The two jobs together send at most 20 + 60 e-mails a minute, so at most 800 in 10 minutes, under the hosting mailbox's limit of about 1,000; do not press "Send all saved decisions" while an e-mail to all members is going out if you can wait. The size of a batch and the pause can be changed with `ERN_DECISIONS_BATCH` (at most 20) and `ERN_DECISIONS_PAUSE_MS` (at least 200). If the mail server refuses an e-mail, the run stops and tries the same decision again a minute later; after three failed runs the decision is taken out of the sending and listed on the card as "Could not be sent: <number>". Send it from its own page ("Send to the author") or press "Send all saved decisions" again once the mail server works. If the mail server takes an e-mail but does not confirm it, the decision is listed at once under "Being sent, or not confirmed by the mail server", because the author may have it already: ask the author, then send it from its own page. "Send all saved decisions" leaves it out. The same happens when the database closes the connection while the mail server takes its time, and when a person pressed "Send to the author" and the mail server did not confirm it (R1-90). After two of these in a row in the job, sending waits an hour and then tries one more; the card says "Paused", and a confirmed e-mail ends the pause. A decision whose e-mail failed has changed nothing: the author's old link still works. The author gets one e-mail with the decision and a new private link; the old link stops working. If the server is stopped between the e-mail and the saving, the decision is listed too: ask the author before you send it again (R1-90; before that the job sent it a second time).

**Saved-search e-mails (R6-08)** go out through this same scheduled job too; the size of a batch and the pause can be changed with `ERN_DIGESTS_BATCH` (at most 20) and `ERN_DIGESTS_PAUSE_MS` (at least 200).

**Press headlines (R6-03)** are collected by the job `ern:fetch-press`, every day at 05:30 UTC (07:30 German time in summer), through this same scheduled job. It reads the public feed of each active press source (Content tab, "Press sources"), one request each, and keeps only the headline, the link, the date and the first category. An editor's "Collect now" runs the same code for one source. The server's PHP needs the extensions `simplexml` and `curl` (both are normally on); if one is missing, the upload stops with `STOPPED: PHP_BIN ... has no simplexml extension` (or curl) and says to switch it on in the customer area (PHP settings). A feed that cannot be reached, or a host name that points into a private network, does not stop anything: the source's line on the list says so in plain words.

The live site needs its own secret and its own cron job later, at the cutover (R1-23).

This way needs the hosting to allow PHP to start programs from a web page. If the System page still says "The scheduler has not run" a few minutes later, tell Claude.

After setting up the cron job, wait a few minutes. The page **System** in the admin area then shows "Last scheduled run" with a recent time.

## Creating the first admin

The invented test users never exist on the server. The first admin is created once per site: after the first upload to staging, and again after the first upload to live. After a restore on live that leaves no admin, the same button helps.

1. **Actions**, then **Create the first admin**, then **Run workflow**.
2. Choose the site. Type the e-mail address of the first admin. It must be an address you can read. For the live site type `live` in the last field. Press **Run workflow**. For both sites, approve as with an upload.
3. Green means the admin exists. The address does not appear in the log. The button works only once: when an admin exists already, it stops with "An admin exists already. Give further admin roles in the rights editor." Further admins get the role in the admin area under Members, "Edit rights". An address with a line break is refused.
4. Open the site, choose **Member area**, then **Forgot your password?**, and enter the same address. Set the password with the link from the e-mail.

5. Sign in. The platform asks you to set up two-factor sign-in at once: install an authenticator app on your phone, press "Set up two-factor sign-in", scan the code, type the six-digit code and press "Confirm". Until this is done, the setup page is the only page the admin can open.
6. Keep the eight recovery codes somewhere safe, not on the same phone (on paper, or in a password manager). Each one works once.

The next upload to live is refused until every admin has done steps 5 and 6. Set up at least two admins with two-factor sign-in, so that one can help the other. If the only admin is lost, there is no button to make a new one. Keep two.

The admin is called "ERN Admin". Change the name under "My details". The admin also holds the member role, so the member area and the directory work for the release check.

## When an admin cannot sign in with two-factor

An admin who lost the phone and the recovery codes cannot sign in. Two ways, in this order:

1. Another admin opens the member under Admin, Members and presses **Remove two-factor sign-in** (the password is asked again). The locked-out admin then signs in with the password and sets it up again at once.
2. Only when no admin can sign in: **Actions**, then **Reset two-factor sign-in**, then **Run workflow**. Leave the branch on `main`, choose the site and type the admin's e-mail address (it is masked in the log). For the live site type `live` in the last field. For both sites, approve as with an upload. Then sign in with the password and set it up again.

Because of this, keep at least two admins with two-factor sign-in.

Never change `APP_KEY` without keeping the old key in `APP_PREVIOUS_KEYS`: the two-factor keys and recovery codes are encrypted with it, and every member with two-factor would be locked out.

## Importing the members (live only)

The members of the old list come into the platform once, on the day of the cutover (R1-19, `docs/CUTOVER.md`). Real member data goes to the live site only, never to staging and never into GitHub or the chat. **Never copy a live backup to staging**: each site is restored from its own backups only.

### The file

A spreadsheet export saved as **CSV UTF-8** (in Excel: "CSV UTF-8 (comma delimited)"), named `members.csv`. Comma or semicolon both work. The first row names the columns. The order is free, the names are compared without capital letters, and spaces or hyphens count as an underscore ("First name" is `first_name`, "E-mail" is `email`). Delete every column the import does not know: a column with another name stops the whole file.

**"Row 18: fewer cells than the first row" (every import, R1-92).** The end of this row is missing in the file. The import cannot know what stood there, so the whole file is refused. An empty cell is fine, a missing one is not. Two causes:

- **Excel leaves out the end of a row** when the last column is empty in many rows. The spreadsheet itself looks right. Move a column that is filled in every row to the end, for example the e-mail address, the title or the ID. The order of the columns is free in every file. Save as CSV UTF-8 again, place the file again and start with a trial run. Do not add commas by hand: a value then easily ends up in the wrong column.
- **Only the last row is named:** the upload with the file manager was probably cut off. Place the file again.

A file that was cut off exactly at the end of a row looks complete. So always compare `Rows read` in the trial run with your spreadsheet. In the people file of the literature database, compare the number of objections too: the very last cell can be lost without a trace. Best put a column that is filled in every row last.

**The import takes only the file of the last green trial run (every import, R1-92).** If you place another file, upload a new version of the platform, go back to the previous version or restore a backup in between, start the trial run again. The message is "There is no green trial run for exactly this file."

**The rows must still mean the same (R1-93).** An e-mail address, a title or a talk can belong to somebody or something else by the time of the import. If a row would now lead to another member, entry or talk, or if a row that was skipped would now be new, the import stops with "Since the trial run, something changed on the platform for the rows of this file." Start the trial run again and compare its numbers and the skipped rows with the first one. In the member list a skipped row that is ready now mostly belongs to somebody who has a new address or has left: **take that row out of the file.** Otherwise the person gets a second account. Best start the import right after its trial run. The same holds for a change in the very moment the import starts (R1-94). While an import runs, saving a talk or an entry can take a few seconds longer.

| Column | Needed | Rule | Stored as |
|---|---|---|---|
| `first_name` | yes | text, up to 100 characters | first name |
| `last_name` | yes | text, up to 100 characters | last name |
| `email` | yes | a valid address, up to 255 characters | e-mail address (small letters) |
| `institution` | no | up to 255 characters | institution |
| `country` | no | up to 100 characters | country |
| `city` | no | up to 100 characters | city |
| `career_stage` | no | exactly one of: PhD student, Researcher with a PhD, Professor, Student, Practitioner in industry, Other | career stage |
| `interests` | no | up to 1000 characters, separated by commas | research interests |
| `orcid` | no | the form `0000-0002-1825-0097` | ORCID iD |
| `discord_name` | no | up to 100 characters | Discord name |
| `member_since` | no | a date as `YYYY-MM-DD`, not in the future, not before 2000-01-01. Empty means the day of the import. | member since |
| `kind` | no | `ordinary` or `extraordinary` (any capitals). Empty means "Not set". | kind of membership (R8-02) |
| `honorary` | no | `yes`, `no` or empty (empty means no) | honorary mark (R8-02) |

**Before you export:** remove every person whose membership was ended on the platform before the import but who is still in the old list. The import cannot see them (the address of an ended member is gone from the platform) and would create them again.

Short names that also work: `e_mail` for `email`, `research_interests` for `interests`, `discord` for `discord_name`.

Every imported member is approved, has the role Member only, has no password, and is **not shown in the member directory** until the member switches it on under "My details". No other role and no other setting comes from the file. The file holds at most 2 MB and 5000 rows.

### Steps

1. Put `members.csv` into `ern-live/shared/storage/app/private/imports/` with the hosting's file manager (create the folder `imports` if it is not there). That is the only place the import reads. It has no path to type.
2. **Actions**, then **Import members**, then **Run workflow**. Leave the branch on `main`, leave the step on **trial run**, type `live` and approve as with an upload.
3. Read the numbers in the log. The log shows row numbers and short reasons, never a name or an address. The row number is the one your spreadsheet shows (the column-name row is row 1). A cell with a line break in it moves the spreadsheet's count: the number in the log counts records. A file with an odd number of quotation marks is refused as a whole, because rows would silently disappear: look for a cell with a single `"`. The words:
   - `Ready to import: N` rows that will become members.
   - `Already on the platform (skipped): rows ...` rows whose address is on the platform already (for example your own admin account). They are skipped, not a problem.
   - `Empty rows skipped: N`.
   - `Problems: N`, then `Row 7: e-mail address not valid` and so on. The same address in two rows is reported for both rows.
   A trial run with problems turns the run red. Fix the rows in the spreadsheet, place the file again and repeat the trial run until it is green. A list without a new member is refused as well, so an empty file cannot use up the one import. If you place a new file while an import runs, the new one is not read and stays: the message says so. The file stays on the server after a trial run and after a refused import. If you stop here, delete it with the file manager.
4. Step **import**, with the same file as in the green trial run. All rows or none: with any problem nothing is imported. After a successful import the file is deleted from the server. Delete your own copy as well. The import runs once: a second try says so and deletes the file. If somebody in the file gets an account between the two steps, the import stops, and you start the trial run again.
5. Step **send invitations**, with a batch of 25, 50 or 100. Each invitation is an e-mail with a personal link to choose a password (7 days, once). A pause of 2 seconds follows each e-mail, so a run of 50 takes under two minutes. If the mail server refuses one, the run stops, says how many are still waiting and you start it again later. Run it again until it says **Every imported member has an invitation now.** A member who set a password through "Forgot your password?" meanwhile gets no invitation. An expired link renews itself from the page it opens (with the invitation text).

The hosting may limit the number of e-mails per hour (`docs/HUMAN_TODO.md`, R1-45). With a limit of L per hour, run one batch of at most L/2 per hour, so that password e-mails and applications still go out. Example: 300 members and batch 50 make 6 runs, one per hour.

### The daily limit for form e-mails

The confirmation of an application, the password link and the new activation link together send at most 200 e-mails a day (R1-45). The day starts at 00:00 UTC. The invitations of step 5 do not count. When the limit was reached, the admin overview says so. To change the number, write this line into `shared/.env` on the server and upload again:

`ERN_FORM_MAILS_PER_DAY=400`

An empty line or a number below 1 means 200.

If the connection drops during a run, start it again: an import that did not finish wrote nothing, and an invitation that was sent is marked as sent.

If a run stops at the same point every time, the mail server most likely refuses one recipient for good. The run says so and the technical log names the member's number only. Tell Claude: that member is then invited by hand or skipped, so the others can go on.

What is stored: two dates on the member (`imported_at`, `invited_at`), one line in the members log per step ("Imported members from the old member list", "Sent invitations to imported members", with the count) and the date of the import in `system_values`. The two dates go into "Download my data" and are cleared when a membership ends. A green trial run also leaves two checksums in `system_values`, of the file and of what its rows lead to, until the import, the next trial run or a restore.

## Setting the kinds of membership (live only)

The board decides for every member whether they are an ordinary or an extraordinary member, and whether they are honorary (R8-02, statutes § 4). The kinds come from a file, once the members are on the live site. Real member data goes to the live site only, never to staging and never into GitHub or the chat. If the board's list is ready before the members are imported, it can instead go into the member file as the columns `kind` and `honorary` (see "Importing the members").

### The file

A spreadsheet export saved as **CSV UTF-8**, named `membership-kinds.csv`. The same rules as the member file: comma or semicolon, first row names the columns, at most 2 MB and 5000 rows, one wrong row stops the whole file.

| Column | Needed | Rule |
|---|---|---|
| `email` | yes | the address the member has on the platform |
| `kind` | yes | `ordinary` or `extraordinary` (any capitals) |
| `honorary` | no | `yes` marks an honorary member. `no` or an empty cell removes the mark. Best write `yes` or `no` in every row: then Excel cannot leave the cell out (see "fewer cells than the first row" above). Without the column, the marks stay as they are. |

No other column is allowed. A member counts only when they are approved and their membership has not ended. Every other address (unknown, applicant, ended) is reported as "no member with this e-mail address". Members who are not in the file stay as they are. The file cannot set a kind back to "Not set".

### Steps

1. Put `membership-kinds.csv` into `ern-live/shared/storage/app/private/imports/` with the hosting's file manager. That is the only place it reads.
2. **Actions**, then **Set kinds of membership**, then **Run workflow**. Branch `main`, step **trial run**, type `live`, approve.
3. Read the numbers: `Rows read`, `Ready: N (O ordinary, E extraordinary)`, `Would change: N`, `Empty rows skipped`, `Problems: N` and rows like `Row 7: no member with this e-mail address`. They name rows, never people. A trial run with problems turns the run red. Fix the rows, place the file again and repeat. The file stays on the server after a trial run and after a refused run. If you stop, delete it with the file manager. If it was placed on staging by mistake, the command refuses there: delete it from staging.
4. Step **import**, with the same file as in the green trial run. All rows or none. The file is deleted from the server. Delete your own copy as well. A later run with a new file works too. If it says "Since the trial run, something changed for members in this file", an address belongs to somebody else now, or a kind or honorary mark was set by hand. **The numbers of a new trial run can look the same as before.** First check in the members list that every address in the file still belongs to the person the board decided about, then start the trial run again.

### What is stored

The kind and the honorary mark on the member, one line per changed kind or mark in the members log ("Set the kind of membership of ...", "Marked ... as an honorary member", "Removed the honorary mark of ...", no actor) and one line "Set kinds of membership from the board's list" with the number of rows. Nothing from the file is kept, printed or logged.

## Importing the abstracts (live only)

The accepted abstracts of a conference come from the export of the current submission site, one file per conference (release 4, question 1). Real abstracts go to the live site only, never to staging and never into GitHub or the chat. Staging is checked with invented abstracts. The layout below was agreed with Tobi in R4-07 (21 December 2026); the command `ern:import-abstracts` and the workflow **Import abstracts** are built in R4-08, the program places in R4-17. The download "Download the accepted abstracts (CSV)" (R5-15) writes the same layout.

### The file

The export of the current site, saved as **CSV UTF-8**, named `abstracts.csv`. Comma or semicolon both work. The first row names the columns. The import reads the export's **own column names**, so nothing has to be renamed: the order is free, capitals do not count, and brackets, spaces and hyphens are ignored ("Authors (byline)" is `authors_byline`). Before uploading:

1. **Keep only the accepted rows, and keep the column "Status".** Every row must say `Accepted` in it; one other row, or a file without the column, stops the whole file.
2. **Delete these columns:** Open to other format, Strand, Topics, Cannot present, Affiliations, Presenting, Corresponding, Corresponding e-mail, All e-mails, Countries, Words, Submitted, Notes, Type. They hold e-mail addresses and other details that are not printed in a Book of Abstracts. A column the import does not know (also one of these, left in by mistake) stops the whole file before a row is read: "The file has a column the import does not know (column N). Remove it and try again."

| Column | Needed | What it holds | Stored as |
|---|---|---|---|
| ID | yes | The reference number, like `ERNC27-012`: the conference's short name, a hyphen, digits. The short name must be the conference you import into. | `ref`. A number that is already on the platform is skipped, so a second file adds only new abstracts and never overwrites the conference team's corrections. |
| Conference | no | The conference's short name (`ERNC27`), the same on every row | checked only |
| Status | yes | `Accepted` on every row (required: decided by Tobi on 21 December 2026, so a rejected abstract can never come in unchecked) | checked only |
| Title | yes | Up to 400 characters | title |
| Format | yes | `Talk`, `Online Talk`, `Poster`, `Panel` or `Workshop` (capitals do not count) | `talk`, `online`, `poster`, `panel`, `workshop` |
| Authors (byline) | yes | Each author as "Name, Institution, Country". **Best:** authors separated by a semicolon, for example `Alex Example, Sample Institute, Germany; Sam Sample, Example University, Norway; Kim Instance, Test College, Spain`. Without semicolons, the book style also works: `A, Inst, Country, B, Inst, Country and C, Inst, Country` (`and` only before the last author). Up to 1,000 characters. | **With semicolons:** each author is cut at the `;`, the name is the part before that author's first comma (commas or "and" inside an institution do not matter), and the printed line (`byline`) is written in the book style: authors joined by ", " with "and" before the last. **Without semicolons:** the printed line is kept exactly as it is; for the list of names behind "More by" it is cut at every comma and every ` and `, and when that gives a multiple of three pieces, every third piece from the first is a name. When it does not (an institution with a comma or an "and" in its name), the list of names stays empty and the log says `Row N: author names not found, add them in the editor`. That is a note, not a refusal. |
| Abstract | yes | The text. A paragraph that starts with a short heading and a colon, like `Introduction: ...`, starts a new section with that heading (bold marks such as `**` or `<b>` are removed). Text before the first heading is a section without a heading. At most 10 sections, each up to 6,000 characters. | sections (heading and text) |
| Keywords | no | Separated by commas, at most 10 of up to 60 characters | keywords |
| References | no | One reference per line inside the cell, at most 80 | references |
| Page | no | A whole number, if you add the page of the printed book | "page N" in the citation |
| Session details | no | `Session; day; start-end; room`, for example `Session 3: Esports and Health; 2027-09-16; 13:30-13:50; Room A` (agreed on 22 December 2026; the day must be one of the conference days). Day as year-month-day, times in the time zone of the conference. All four parts or an empty cell. See "Places in the program" below. | the talk's place in the program |

The order of the rows is the order in the book (previous and next on the abstract pages). Every imported abstract starts as a **draft**: the conference team checks it and publishes it. The file holds at most 2 MB and 500 rows. The log names rows and short reasons, never a title, a name or a cell.

Answers of Tobi on 21 December 2026: with three or more authors, `and` stands only before the last one; the export can separate the authors with semicolons, which is the safer way; "Type" holds Abstract, Panel Proposal or Workshop and adds nothing to "Format", so it is deleted.

**A semicolon inside a cell** is safe when the file is saved with Excel's "CSV UTF-8": Excel puts quotation marks around such a cell. The import recognizes the separator of the file from the first row only.

### Steps

1. Put `abstracts.csv` into `ern-live/shared/storage/app/private/imports/` with the hosting's file manager. That is the only place the import reads. One conference per file.
2. **Actions**, then **Import abstracts**, then **Run workflow**. Branch `main`, step **trial run**, type the conference's short name in small letters (`ernc27`), type `live`, approve.
3. Read the numbers. The log names rows and short reasons, never a title, a name or a cell. The row number is the one your spreadsheet shows (the column-name row is row 1). "Already imported (skipped)" is not a problem. "author names not found" is a note: the team adds the names in the editor. A trial run with problems turns red: fix the rows, place the file again, repeat. The file stays after a trial run and after a refused import. If you stop here, delete it with the file manager. If it was placed on staging by mistake, the command refuses there: delete it from staging.
4. Step **import**, with the same file as in the green trial run. All rows or none. The file is deleted from the server; delete your own copy as well. Every abstract starts as a draft.
5. The conference team opens **Conference**, then the conference, then **Abstracts**, checks each draft (sections, author names for "More by", format, order) and publishes it ("Publish all drafts" publishes the rest at once).
6. A later file adds only new IDs. Export the whole accepted list again. A new abstract gets the number of its row as its place in the book order; those already on the platform keep theirs. So look at the order afterwards and change the field "Position" where needed. The texts of abstracts already on the platform are never changed. Only a missing place in the program is filled in (see below).

A restore to a backup made before the import removes the imported abstracts, so import the file again afterwards, with a new trial run.

### Places in the program

When a row has "Session details", its talk is put into the program.

- **Rooms and sessions** are found by name; capitals and accents do not count. Those that are missing are made. Within one day every session needs its own name: "Posters" in the morning and "Posters" in the afternoon would become one long session.
- **A new session** lasts from its first to its last talk. It is a poster, panel or workshop session when all its talks in the file have that format, and a parallel session otherwise.
- **An existing session is never changed.** A talk outside its times is refused by row number. Make the session longer in the program editor first, then import again.
- **An abstract that is here already but has no place** gets one. Its text stays as it is. The trial run names these rows ("Here already, placed now"). A talk that you took out of the program would come back this way: empty its cell first. A hidden abstract gets no place.
- **A talk that has a place keeps it,** also when the file says something else. Move it in the program editor.
- **Read the counts in the trial run.** If "new rooms" or "new sessions" is higher than you expect, a name is written differently in the file and in the program. Correct it and run the trial again.
- **The program is not published by the import.** If it is public already, a placed talk shows at once if its abstract is published, otherwise as soon as it is.
- **Afterwards look through the program editor.** The import does not say when two talks overlap in one room, the editor does.

### The download from the submissions (R5-15)

The list of submissions has the button "Download the accepted abstracts (CSV)" for whoever lays out the Book of Abstracts.

- To open it, use **Data, From Text/CSV** in Excel (comma, UTF-8). A double click can show everything in one column.
- It holds the text as the authors sent it, not later corrections under Abstracts.
- Your own submission is never in your own file. The file name then ends with `-not-complete`: ask another member of the team to download it.
- Where a spreadsheet could read text as a formula, an apostrophe stands in front: at the start of a cell, of a line, and after a semicolon. So a line that starts with a dash shows as `'- a point`. Remove these apostrophes in the layout.
- The import can read the file. These things differ from the drafts made on the platform: every line of a text becomes its own paragraph, bold marks are removed, a semicolon inside an institution is a comma, the authors are printed with " and " before the last one instead of semicolons, the apostrophes above stay, and a line that looks like a heading ("Limitations: ...") starts with a no-break space that nobody sees.
- It holds names and institutions. Delete your copy when the book is done.

## Importing the old database (staging first, then live)

The entries of papers.esportsresearch.net come into the platform from **one clean table** that you prepare outside the platform, not from the Omeka export itself. The command `ern:import-publications` and the workflow **Import the old database** are built in R2-06. Staging first (R2-25), then live (R2-26). The file never passes through GitHub or the chat.

### The file

Saved as **CSV UTF-8**, named `publications.csv`. Comma or semicolon both work. The first row names the columns **in small letters**, in any order. A column the import does not know stops the whole file before a row is read: "The file has a column the import does not know (column N). Remove it and try again." The file holds at most 10 MB and 5,000 rows. One wrong row stops the whole file; nothing is repaired. Before a check, the import only trims each cell and folds runs of spaces.

| Column | Needed | Form | Example (invented) |
|---|---|---|---|
| title | yes | Up to 1,000 characters, one line, with letters or digits | `An invented study of players` |
| authors | yes | APA form: `Surname, A., Surname, B. C., & Surname, D.` (initials only, a comma and `&` before the last author, at most 200 authors). Also accepted: `Example, A., et al.`, a suffix as in `Sample, J., Jr., & Test, C.`, a surname with a prefix or hyphen (`van der Example, J.`, `Example-Sample, A.-M.`), accented letters, and **one organization name** instead of persons (no comma, no semicolon, no `&`, up to 200 characters): `Example Esports Federation (example)`. Refused: `Example, A. and Sample, B.`, `Example, A.; Sample, B.`, `Example, A., Sample, B.` (no `&`), `Example, A. & Sample, B.`, `Example A., Sample, B., & Test, C.`, `Example, Alex` (a first name), a trailing comma, a digit. | `Example, A., Sample, S. B., & Test, C.` |
| year | yes | Four digits, from 1950 to next year | `2023` |
| type | yes | One of ten keys (capitals do not count): `article`, `book`, `chapter`, `proceedings`, `report`, `thesis`, `working_paper`, `preprint`, `abstract` (a conference abstract), `other`. Help for the Omeka kinds: Journal Paper is `article`, Conference Paper is `proceedings`, Book Chapter is `chapter`, Book is `book`, Dissertation, Doctoral Dissertation, Master Thesis and Bachelor Thesis are `thesis`, Working Paper is `working_paper`. **Paper** has no clear kind: decide per row. | `article` |
| venue | yes | Up to 500 characters: journal with volume and issue, publisher, or book. For a **thesis** it must read `Doctoral dissertation, Institution`, `Master's thesis, Institution` or `Bachelor's thesis, Institution`. | `Journal of Invented Studies (example), 3(1)` and `Doctoral dissertation, University of Example (example)` |
| doi | no | **Bare**: starts with `10.`, no `https://doi.org/` in front. Stored in lower case. | `10.1234/invented.one` |
| url | no | `https://` only, and **only when there is no DOI** (both given stops the file). Up to 2,048 characters. | `https://example.org/papers/one` |
| language | no | One of the 53 codes: `en`, `de`, `fr`, `es`, `it`, `pt`, `nl`, `sv`, `no`, `da`, `fi`, `pl`, `tr`, `ru`, `zh`, `ja`, `ko`, `id`, `hr`, `el`, `ar`, `az`, `bg`, `bn`, `bs`, `ca`, `cs`, `et`, `eu`, `fa`, `gl`, `he`, `hi`, `hu`, `is`, `ka`, `kk`, `lt`, `lv`, `mk`, `mn`, `ms`, `ro`, `sk`, `sl`, `sq`, `sr`, `ta`, `th`, `uk`, `ur`, `uz`, `vi`. Empty means `en`. More codes are added when Tobi names them. | `de` |
| topic | no | **Leave it empty.** The database team sorts the topics later under Database, Entries ("Not sorted yet"). If filled, it must be exactly one of the 20 keys in `resources/atlas/topics.json`, for example `mental-health`. | |
| open_access | no | `yes`, `no` or empty (capitals do not count) | `yes` |
| abstract | no | The abstract of the publication as plain text. Separate paragraphs with an empty line. At most 10,000 characters. Shown to signed-in members only, under "Abstract from the publication". The Omeka export has none: leave the column out, and see "Loading abstracts by DOI" below. | `First paragraph.` then an empty line, then `Second paragraph.` |
| keywords | no | The authors' own keywords, **separated by semicolons, never by commas** (a comma stops the file). At most 12, each at most 60 characters, with letters or digits. Take them from the Omeka tags and change the commas between them to semicolons. A tag that is on nearly every entry, like `esports`, adds nothing: leave it out. Spaces are folded, empty parts and repeats (capitals do not count) are dropped. Shown to everyone on the entry's page, and found by the search. | `motivation; team play; sleep` |

No cell may hold a control character, and no cell except `abstract` may hold a line break. A complete HTML tag (such as `<b>` or `</i>`), an HTML comment `<!--` or an escaped tag (`&lt;b`) in any cell stops the file; comparisons such as `p < .05` are fine. A cell without commas counts as one organization name, so two persons written without commas and without initials (`Alex Example and Sam Sample`) are not caught: check such rows by eye.

**Leave out:** Omeka's Description (the team writes its own summary later), collection, ISBNs, and any HTML. They are not columns of this file. The Omeka tags are not a column of their own: they become `keywords` (see above).

### Steps

1. Put `publications.csv` into `shared/storage/app/private/imports/` in the folder of the site (`ern-next` for staging, `ern-live` for live) with the hosting's file manager. That is the only place the import reads.
2. **Actions**, then **Import the old database**, then **Run workflow**. Branch `main`, site **staging**, step **trial run**.
3. Read the numbers: rows read, ready to import, "Already there, to complete" (entries that are in the database already and get an empty abstract or empty keywords filled from the file, with how many of each), rows skipped, the count of new entries by type, with an abstract and with keywords (all 0 when the file only completes entries), and the problems. The log names rows and short reasons, never a title, a name, a DOI or a cell. The row number is the one your spreadsheet shows (the column-name row is row 1). "Already in the database" (the same DOI, or the same title and year as an entry of any status) and "Twice in the file" are not problems: the first row wins, and a row that matches an entry is skipped, except that it may complete that entry (see below). "Matches more than one entry" (the same title and year as two entries) is skipped and listed by row. A trial run with problems turns red: fix the rows in the spreadsheet, place the file again, and repeat. The file stays after a trial run and after a refused import.
4. Step **import**, with the same file as in the green trial run. All rows or none. It prints "Imported N entries. Completed C. Skipped S." The file is deleted from the server. The entries are public at once, with no date ("With the first import"), so they are in no feed, no "New" filter and no saved-search e-mail.
5. Check staging (R2-25): the search, a thesis, a working paper, an entry with an abstract (signed in as a member and as a guest).
6. After the live upload, do the same on live: **Run workflow**, branch `main`, site **live**, step **trial run**, type the word `live`; then **import** (R2-26).
7. Delete your own copy of the file.

**Completing.** An entry that is in the database already is matched by its DOI (of any status) or else by its title and year, when exactly one entry fits. If the DOI and the title point to different entries, the DOI wins. If title and year fit but both have a DOI and the DOIs differ, they are two works: the row is skipped, completes nothing and is listed under "Same title and year as an entry or an earlier row, but another DOI". Check these by hand; a work that is really missing can be added in the editor. The import fills only an **empty abstract** (source `table`) and **empty keywords** of that entry, and changes nothing else: a filled field is never overwritten, and an entry that was merged is not touched. So the file can be placed again on staging, where the entries are in already, and brings the keywords in. Running it a second time changes nothing more. A restore to a backup made before the import removes the imported entries, so import the file again afterwards.

## Loading abstracts by DOI (staging, then live)

The Omeka export has no abstracts. For published entries with a DOI and no abstract, the platform asks **Crossref** and, when Crossref has none, **OpenAlex**, once, and stores the abstract with its source. Members see it under "Abstract from the publication", with the line "via Crossref" or "via OpenAlex". Only the DOI and the platform's contact address go to those sources. The command `ern:load-abstracts` and the workflow **Load abstracts by DOI** are built in R2-27.

**It needs** the contact address of R2-21 (`ERN_API_CONTACT_EMAIL` in `shared/.env`). Without it nothing is asked and the run fails with a message that says so. Set the free OpenAlex key (`OPENALEX_API_KEY`) as well: since February 2026 OpenAlex seems to require one. The trial run says whether it is set. Without it, entries Crossref has no abstract for may end as errors and the run stops; nothing is lost, they are asked again.

**What it does.** It never overwrites an abstract and never touches an entry that has one. It asks each entry once: the time it was asked is stored, also when nothing was found, so a DOI without an abstract is not asked again. An error of a source marks nothing, so the entry is tried on the next run; after five errors in a row the run stops and turns red. An abstract is stored only when the title of the source fits the entry's title (a DOI from the old database can be wrong); the check is strict, because many titles share words like "esports", so a right DOI with a very short title can be listed too; entries where it did not fit are listed by number (`Title did not match, entries: ...`) and get no abstract. A text under 50 characters counts as none. A run stops after 15 minutes ("Stopped after 15 minutes. Start the workflow again to go on."); start it again until it says `Still to ask: 0`, or until `Still to ask` has not gone down over three runs in a row (the order is random, so one run can stop early by chance). The output holds counts and entry numbers only. The times "checked" and "changed" of an entry do not change.

**Steps.**

1. **Actions**, then **Load abstracts by DOI**, then **Run workflow**. Branch `main`, site, step **trial run**. For live, type the word `live`. The trial run asks nothing and writes nothing: it counts the entries to ask, the ones with an abstract, the ones asked before, the ones without a DOI, and says about how long it takes.
2. Step **load 20**: asks 20 entries. The line `Found, entries: ...` names the ones that got an abstract. Open five of them at `/admin/database/entries/<number>` and read the abstract. "Open its public page" shows it with the "via" line, as members see it.
3. Step **load all**. Repeat it until the output says `Still to ask: 0`, or until `Still to ask` has not gone down over three runs in a row (then tell Claude).

**Order on live (R2-26):** upload, import the table (with the `keywords` column), trial run of the loader, **load 20**, look at five entries as a member, **load all** (repeat). **On staging**, where the entries are in already: place the file with the `keywords` column again, run **Import the old database** (it completes the entries), then load abstracts.

**Entries where the title did not match** are at `/admin/database/entries/<number>` in the admin area: check the DOI there. A corrected DOI on an entry without an abstract lets the next run ask again. An abstract the team writes or changes counts as theirs and is never loaded over.

Going back to a version from before R2-27 is described under "Going back": word searches fail until the next upload.

## Example data (staging only)

Invented content, so that testers do not see empty pages (R1-96): the past conference EXAMPLE26 with 20 abstracts, a program and three sponsors, two teaching units without a recording, two events and twelve members in the member directory. Nobody can sign in as one of these members, and no e-mail can be sent to them. Live has no such button, and the command refuses there.

1. **Actions**, then **Example data on staging**, then **Run workflow**. Branch `main`, step **trial run**. It writes nothing and says what would be loaded.
2. Step **load**. A second "load" changes nothing. If one group is there already under the same name, it is left alone and named, and the others are loaded.
3. Step **remove** takes it away again. It deletes only what the button made. What testers used or changed since stays and is counted ("left 1"): the conference with everything in it when somebody submitted to it, changed or added anything in it or claimed an abstract; a changed unit or event; a unit with a linked lecture or publication; a member whose record was changed, who got a role, or who stands on an attendance list, in a vote, on About Us or in a declared conflict. Delete such a record by hand where the admin area offers it.

**Do not press "remove" while somebody is in the middle of the check of release 8.** It needs the same members in both sittings.

In the atlas the 20 invented abstracts count as works. After "remove" and the next night they are gone from it.

The events lie about three and five weeks after the day of loading. To move them, press "remove", then "load". If the trial run or "remove" says that members are left, end the membership of each of these example members first (Members, the member, "End membership"). While one is left, "load" does not bring the others back.

## Article check (switched off)

What it does: every full hour, up to 20 found articles without a suggestion are sent to Claude Haiku (Anthropic) for a suggestion: esports or not, and up to three of the 20 topics. Only the title and the abstract of the article are sent, never anything about members. The Database Lead still decides; nothing is published or discarded by it. Without `ANTHROPIC_API_KEY` it does nothing and sends nothing. Question 5 was answered "not yet", so it stays off.

To switch it on later:

1. The board first adds the line about the article check to the privacy policy (R2-22).
2. In the Anthropic console create a key named "ERN staging" and set a monthly spending limit (for example 10 US dollars).
3. Paste the key straight into `ern-next/shared/.env` as `ANTHROPIC_API_KEY=...`. Never into a chat or GitHub.
4. Start "Deploy to staging" (the settings are read during an upload).
5. The Database tab, Queue, now says "Article check: on". After the next full hour, "Checks today" rises. Look at the first suggestions: the request was built from the documentation and never sent for real. "The article check answered with error 400" or "402" there means the request or the bill: tell Claude, no article is lost.

To switch it off: delete the line and upload again. Live gets its own key, "ERN live". Optional lines: `ERN_CLASSIFIER_DAILY_LIMIT` (default 200 checks a day) and `ERN_CLASSIFIER_MODEL`.

## Test e-mail

In the admin area, page **System**, the button **Send me a test e-mail** sends an e-mail to your own address. If it does not arrive within a few minutes (look in the spam folder too), check the mail lines in `shared/.env` (R0-09 step 8), then start **Deploy to staging** once more, because changes to `.env` take effect only with the next upload. The page says when the mail server refused.

## Backups

Every night at 03:00 UTC (04:00 German time in winter, 05:00 in summer) the platform saves its whole database into a private folder on the server, `ern-next/shared/storage/app/backups`, as a file named like `db-2027-01-31-030000.sql.gz` (the time in the name is UTC too). Every upload makes one more, right before it changes the database. Backups older than 30 days are deleted by themselves. They hold personal data, and the privacy policy says how long they are kept. The folder can never be opened through the web.

The backup needs the scheduled job (see "Scheduled jobs"). Whether it ran shows on the server as a new file every morning, and on the System page as "Newest backup".

Beside each nightly backup the platform makes an encrypted copy that only the key holders can open. It goes to ERN's cloud storage once a week. See "Encrypted copy off-site" below.

If a backup fails, every admin gets an e-mail that names the step that failed (never an error text). If no backup was made for more than 26 hours, for example because the scheduled job stopped, the System page shows "The newest backup is older than a day. Check the scheduled job." After a restore or an upload, the copy they made counts as the newest backup, so the warning stays away for a day even if the nightly backup is broken.

The technical log files are kept 14 days. At the cutover, the live `.env` gets `LOG_DAILY_DAYS=14` next to `LOG_STACK=daily` (the staging example has both).

**Restoring a backup:**

1. **Actions**, then **Restore a backup**, then **Run workflow**.
2. Choose the site. In "Which backup", leave `latest` for the newest backup, or type the name of another one. The newest one is last night's, or the one made by an upload since then.
3. For live, type `live` in the last field. For both sites, approve as with an upload.

What a restore does:

- It shows the "back in a minute" page while it works.
- It saves the current state first, as the newest backup (not when the database has no tables: then there is nothing to save). A wrong restore can therefore be undone by restoring that file. Right after a restore, `latest` means this safety copy, not last night's backup. One exception: when there is not a single member, for example on a new server after a total loss, the copy gets a name that begins with `unsure-`. It is not a way back, see "Copies that are not a backup" below.
- It leaves a mark on the server that keeps the site closed until the restore is complete (R1-62).
- It replaces the whole database with the backup.
- It updates the database to the current version.
- It runs the automatic clean-ups again, such as deleting declined applications older than 30 days.
- **General Assembly (R8-41):** results, attendance and changes made after the backup date are lost, and a confirmed vote can come back as a draft. If an assembly took place after the backup, do not hold a vote again and do not start the assembly. Compare with the signed minutes and tell Claude first. The safety copy from before the restore still has the results.
- It deletes an application again if the member it became has left since (R1-65). Every other application that was decided after the backup is open again: the board decides it again.
- Slides of lecture proposals that it deletes because they are too old stay on the server for 60 more days, where nobody can open them. Slides of proposals and teaching units that are newer than the backup stay too, until they are 60 days old, also if you delete the proposal or the unit by hand in the meantime (R1-92). So a wrong restore can be undone.
- It applies every ended membership on the platform's list again, before the site comes back (see below). It prints how many.
- It marks every e-mail to all members that was going out (waiting, sending or paused) as stopped, because the place it had reached is as old as the backup and going on would send to many members a second time. It prints how many. If one is missing, write to the members again with a short follow-up.
- It switches off again what members had switched off before the restore: the photo on About Us, the entry in the directory, the Discord name in it (R1-63) and "Members may write to me" (R1-47). A link to the atlas stays only if it is the one the member had before the restore (R9-25). It never switches anything on. It prints how many members. It switches off these five things for every member it does not know, after a total loss for all members and says so (R1-75).
- It says that e-mail addresses are old again: a member who changed the address after the backup date has the old one back, and a new password link would go there. **On the same day**, the admins ask the members to check their address under "My details".
- It applies the permissions that speakers or the lecture team withdrew after the backup again (see "Teaching after a restore"). It prints how many units and proposals.
- It applies the take-downs on abstracts made after the backup again: presenters' agreements that were unticked, abstracts that were hidden, abstracts that an admin deleted (see "Abstracts after a restore"). It prints how many of each.
- It deletes again the submissions that an admin deleted on request, and the drafts that authors deleted, after the backup, and prints how many.
- It takes everybody out of the atlas again who objected after the backup (see "The atlas after a restore"). It prints how many.
- It switches the saved-search e-mails off again that members stopped after the backup, and takes the press headlines down again that editors took down after it (see "Press and saved searches after a restore"). It prints how many.
- It sets every saved search that has e-mails on to count "new" from the restore. Nobody gets an e-mail on the markers of the backup, and no entry is mailed twice.
- It takes every decision out of the sending ("Send all saved decisions"), so that nothing goes out by itself, and prints how many decisions are saved and not sent.
- It keeps the reference numbers moving forward: a conference's counter never goes back, so a number that reached an author is not given to someone else (the numbers may have a gap). One limit: if you restore a backup that does not have a conference yet, and then a newer one that has it, the counter of that conference is as old as the newer backup. Tell Claude before new submissions come in.
- It compares every role except Member before and after, and prints how many members differ. If that number is not 0, an admin opens **System** and checks each change in the card "Last restore". The output of the workflow is public, so it shows numbers only, never a name or a member number.

Sponsors removed since the backup are back, and a sponsor whose "Show on the site" was unticked after the backup shows again (decided by Tobi on 13 December 2026: this stays a manual check): the conference team checks the sponsor lists. Logo files are not in the backup: a sponsor whose file is missing shows its name, and the team uploads the logo again.

After a restore, the conference team opens **Conference**, then **Author claims**, and checks the claims. A claim a member withdrew or removed after the backup date is back, and a link that was removed shows again. A member who ended the membership is handled by the platform itself (the claims are deleted again). Refused claims older than 90 days are deleted again by the restore.

**Abstracts after a restore (R4-37).** The platform keeps a small record of take-downs on abstracts outside the database, in the same folder as the other lists (`ern-next/shared/storage/app/erasures/`, one file `abstracts-YYYY-MM.txt` per month). A line holds only a time, the word "abstract", the abstract's number and creation time, and one word: withdrawn, agreed, hidden, shown or deleted. No name, title or text. After the restore, before the site comes back, the platform applies again every presenters' agreement that was unticked, every abstract that was hidden and every abstract that an admin deleted after the backup. It prints: "Presenters' agreements withdrawn again: N. Abstracts hidden again: M. Abstracts deleted again: K." If the last change of an abstract was to tick the agreement again or to publish it again, nothing is applied for it. The restore never ticks an agreement and never publishes: an agreement ticked or an abstract published after the backup date is lost, and the conference team does it again. A nightly backup deletes month files whose month ended more than 45 days ago. If the backup is older than that, the restore says: "The backup is older than the record of withdrawn agreements and hidden abstracts. Ask the conference team which presenters withdrew their agreement and which abstracts were hidden or deleted, and check those abstracts." Then ask the conference team at once. If a line could not be written (the disk was full), the change stands in the database, but a restore will not repeat it: after any restore, ask the conference team anyway when a log line or an error mentions it. Never delete or edit these files. The encrypted copy of R1-34 carries them too (see "Encrypted copy off-site").

**Submissions after a restore (R5-19).** The platform keeps `submissions-YYYY-MM.txt` in the same folder as the other lists: one line (a time, the word "submission", the submission's number and creation time, and the word "deleted") for every submission an admin deleted on request and every draft an author deleted. No name, title, address or reference number. Never delete or edit these files; the encrypted copy of R1-34 carries them too. A nightly backup deletes month files whose month ended more than 45 days ago.

- **What is repeated.** After the restore, before the site comes back, every line from the backup time on (with 5 minutes of margin) deletes its submission again. A line whose number or creation time does not match a row is ignored. The restore prints "Submissions deleted again: N." The daily rule of R5-18 runs again by itself, so submissions that ran out of their keeping period are not brought back either.
- **What is lost, and the platform keeps no other copy of:** submissions, drafts and revisions sent after the backup date (the authors got a "received" e-mail for them). Also back as they were: reviews and hand-backs, declared conflicts, decisions saved after the backup date, renewed links (an old, possibly leaked, link works again) and changed addresses. A decision that was sent after the backup date is unsent again, and the link in its e-mail does not work anymore.
- **Nothing is sent by the restore.** Every waiting decision is taken out of the sending, so the every-minute job sends nothing. The restore prints "Decisions waiting to be sent: M (press Send again after checking)." M is every saved decision that is not sent, also the ones that were sent after the backup date.

**The atlas after a restore (R9-14).** The platform keeps `researchers-YYYY-MM.txt` in the same folder as the other lists: one line for every person who was taken out of the atlas (`objected`) and for every held person who was released (`shown`). A line holds a time, the number of the row, its creation time and the word, never a name. Before the site comes back, the restore takes everybody out again who objected after the backup. It never shows anybody. It prints "Objections to the atlas applied again: N. Objections that found nobody: M. People to check again: K."

Then do this, in this order:

1. **If M is not 0,** some people who objected are not in the database now. The platform cannot say who they are: look into the board's mailbox and the reports. There are two cases:
   - They had been **separated from somebody else** after the backup ("These works are by somebody else"). Then their works are back with that other person, and this is public at once. Open that person under Database, People, separate the works again, and **take the new person out again at once**. The people file does not help here.
   - They **came in with an import** after the backup. Then step 2 protects them.
2. **Always, before anybody imports the people file again:** everybody who objected must have `yes` in the column `objected` of it, also if M is 0. People who came into the platform already marked are not counted in M. If you are not sure, do not import, and tell Claude.
3. **Do the imports made since the backup again,** people first, each with a new trial run. Then look under Database, People, "To check": decide again about people who had been released (K), and separate the other works again that were moved after the backup. If one of these separated people had objected, take the new person out again at once.
4. **An admin deletes a row again** if it had been deleted after the backup. The person is still taken out in the meantime.
5. **If the restore says that the backup is older than the record,** do this first, before step 1: compare the people with the board's mailbox and take everybody out again who objected.
6. **Open Database, Reports.** A note that was closed after the backup is open again: close it again. A note or an objection that was sent after the backup is lost, and nobody can tell from whom it came.

An objection also holds when its line could not be written. Then the technical log says "An objection to the atlas could not be recorded.": tell Claude before the next restore. After going back to an older version of the platform, upload the current version before you restore a backup: the older version does not know this list.

**Press and saved searches after a restore (R6-10).** The platform keeps two more small records outside the database, in the same folder as the other lists: `searches-YYYY-MM.txt` and `press-YYYY-MM.txt`, one file per month. A line holds only a time, one word (`search`, `member` or `press`), a number, a creation time and one word (`emails-off` or `hidden`). No search word, title, link, source, name, address, token or member number. Never delete or edit these files. The encrypted copy of R1-34 carries them too. A nightly backup deletes month files whose month ended more than 45 days ago.

- **What is repeated.** After the restore, before the site comes back, every line from the backup time on (with 5 minutes of margin) is applied again, but only when the number and the creation time match a row. A line that does not match is ignored. A `search` line switches that saved search to "No e-mail". A `member` line (the stop link) switches every saved search of that member to "No e-mail". A `press` line takes that headline down (`left_out`, no editor named, dated by the line, so its 30 days count from there); this also holds for a headline that was still waiting in the backup. The restore never switches e-mails on and never shows a headline. It prints: "Saved-search e-mails stopped again: N searches, M members. Press headlines taken down again: K." Nothing is sent and nothing is logged with a name.
- **No e-mail goes out by itself.** The restore sets the "new since" time of every saved search with e-mails on to the time of the restore, and forgets the paused state and the refusal counter of the digest job. While the site is on the maintenance page the digest job and the press collection do not run.

**Limits to know:**

- (a) A headline that was taken down and then shown again after the backup ends up taken down, because showing it again is not recorded. The editor shows it again.
- (b) The record keeps its lines for about 45 days. If the backup is older than that, older take-downs and stops are not repeated, and the restore says: "The backup is older than the record of stopped saved-search e-mails and taken-down press headlines. Ask the editors which headlines they took down and take them down again. A member who gets an unwanted saved-search e-mail can stop it with the link in that e-mail."
- (c) Headlines collected after the backup are gone. The next collection at 05:30 UTC finds the ones of the last 14 days again as "waiting", also one an editor had left out or taken down: leave it out again.
- (d) Press sources added, changed, paused or removed after the backup are back as they were.
- (e) Searches saved or switched on after the backup are gone or off again. A member whose stop link or "No e-mail" fell into the 5-minute margin may find a search saved in those minutes switched off.
- (f) The stop links of e-mails sent after the backup show "This link does not work anymore." with the way to stop the e-mails after signing in.
- (g) Entries added to the database before the restore and not yet e-mailed are not e-mailed (members find them under "New articles" and in their search). Entries added again after the restore may come in a later e-mail once more.

**Steps for the editors after a restore, before the next collection at 05:30 UTC:** open **Press headlines** and check the lists "Waiting" and "Shown"; open **Press sources** and check the sources; with an old backup ask which headlines were taken down and take them down again.

**Steps for the team after a restore, in this order:**

1. The conference team recalls (from its e-mails and notes) which addresses it changed and which links it renewed since <date>, and does them again. Links that authors renewed themselves cannot be found: the old link works again, and the author can ask for a new one.
2. The conference team adds to the Call text: "If you submitted, saved a draft or sent a revision after <date>, please do it again." If the deadline or the "Revised abstracts due on" date has passed since then, the team moves it, which opens it for everyone.
3. Reviewers who saved or handed back a review after the date do it again. A final editor who pressed "I cannot decide this" after the date presses it again.
4. The final editor checks every saved decision and every submission whose page says "Revised on ..." (the list has no column for it, so open the submissions that got "Revisions requested") before deciding round 2, then presses "Send all saved decisions" again. Authors whose decision was sent after the backup date hold a link that no longer works. They get a new e-mail with a working link when it is sent again, and until then they can use "Send me my link again".
5. A draft that an author deleted cannot be deleted by an admin when the backup is older than the record. It goes by the 30-day rule.

If the backup is older than the record, the restore says: "The backup is older than the record of deleted submissions. Ask the admins which submissions they deleted on request, and delete them again." Then ask the admins at once. If a line could not be written (the disk was full), the deletion stands in the database, but a restore will not repeat it: after any restore, ask the admins anyway when a log line or an error mentions it.

After a restore, a recording link that the conference team removed after the backup date is back on its abstract, and a program that the team took offline after the backup date is public again. The team checks the recordings and the program of each conference and removes or takes offline again what it had changed (the restore does not repeat these).

After a restore, a talk a member removed from the personal agenda after the backup date is back in that agenda, and one a member added after it is gone. Rows of conferences that ended more than 90 days ago are deleted again by the restore itself. A member who ended the membership is handled by the platform (the rows are deleted again).

Books of Abstracts are not in the backup either: a book whose file is missing is uploaded again from the ERN folder.

A restore also brings back the two-factor settings of that night: an admin who set up a new phone or new codes since then uses the old ones or asks another admin to remove it.

Everything entered after the backup was made is gone from the site. It is still in the safety copy.

**A membership ended in the platform stays ended.** The platform keeps a list of ended memberships outside the database, in `ern-live/shared/storage/app/erasures`. A restore applies every ending on that list again before the site comes back. The list holds no names and no member numbers. Never delete or edit this folder. Anything else deleted **by hand** since the backup is back after a restore and must be deleted again.

**Restores go only through the workflow "Restore a backup".** A restore with the hosting's own tools (all-inkl) applies nothing again: ended memberships and withdrawn permissions would be back, and a unit could be public again. If that ever happened, start the workflow afterwards with the newest backup of the platform, or tell Claude.

After a restore, ask members who changed their password after the backup date to change it again. A copy restored from the off-site place (R1-34) goes to live only, never to staging (security decision SEC-04). How to open such a copy and restore it: see "Encrypted copy off-site".

**Submissions after a restore (R5-18).** The restore runs `ern:delete-old-submissions`, so submissions (with their reviews and decisions) that ran out of their keeping period since the backup are deleted again by themselves. It writes no record file for this: the rule needs only stored dates and the clock.

**Teaching after a restore (R3-26).** The restore runs `ern:delete-old-proposals`, so proposals that ran out of their keeping period since the backup are deleted again by themselves. A proposal of a member whose membership ended is unlinked from the account again by the list of ended memberships. The restore prints a warning, and these things must be checked by hand, because the backup has the older state:
- **A withdrawn permission stays withdrawn.** The platform keeps a small record of withdrawn permissions outside the database, in the same folder as the list of ended memberships (`ern-next/shared/storage/app/erasures/`, one file `withdrawals-YYYY-MM.txt` per month). A line holds only a time, "unit" or "proposal", the row's number and creation time, the word rec, share or adapt, and "speaker" or "team": no name, address, title or text. After the restore, every withdrawal made after the backup is applied again before the site comes back: recording off takes the unit offline, sharing off clears the slides and deletes the slides files. The restore prints "Permissions withdrawn again: N units, M proposals." Nothing is given back and nothing else is deleted. One case is not covered: a speaker who withdrew a permission and gave it back after the backup date has it withdrawn after the restore, and gives it again. A nightly backup deletes month files whose month ended more than 45 days ago. If the backup is older than that, the restore says: "The backup is older than the record of withdrawn permissions. Ask the lecture team which speakers withdrew a permission and check those units." Then ask the lecture team at once, and take those units offline by hand. If a withdrawal could not be written to the record (the disk was full), it stands in the database, but a restore will not repeat it: after any restore, ask the lecture team anyway when a log line or an error mentions it. Never delete or edit these files. The encrypted copy of R1-34 carries this folder too (see "Encrypted copy off-site").
- **A renewed private link is undone.** The old link works again, and the new one does not. The old link may be the one that was lost or leaked. The lecture team renews again the links it renewed since the backup date, and speakers use "Send me my link again".
- **A changed speaker address is back to the old one.** Change it again.
- **A proposal deleted by hand (spam) is back.** Delete it again, but only when you are sure that the restore was right: the slides that this proposal names are gone for good then. The same holds for a teaching unit.
- **A lecture that was withdrawn or canceled is in the public program again, and a unit that was taken offline or deleted is public again.** Do both again (R3-36). A recording that may not be shown stays offline by itself.
- **A slides path may point to a file that was deleted since.** The download then answers "not found", and the speaker uploads the file again.

**The erasure key.** The list is protected by its own key, `ERN_ERASURE_KEY` in `ern-live/shared/.env`. It is not the application key. The first upload makes it (when the line is empty and no list exists yet) and never prints it. After the first live upload, copy it once from `shared/.env` in the file manager to the offline place of the key holders (R1-33), next to the backup private key. Copy the line `APP_KEY` as well: the two-factor keys of the members are encrypted with it. Never put it into GitHub, a chat or an e-mail. If a restore stops with "The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.", put the key from the key holders' copy back into `shared/.env`, upload once more (so the site reads the setting), then restore. Never make a new key while the list exists: the upload refuses that. On staging the list holds only invented members; if staging's key is lost, ask Claude.

Before it changes anything, a restore reads the whole backup once. A backup that was cut off, for example because the disk was full, is refused with "incomplete or damaged", and nothing changes. Every backup made since December 2026 ends with a fixed last line, and the nightly backup checks its own file before it keeps it.

If a restore fails, the site stays on the "back in a minute" page, so that nobody sees a half-filled site. The red step names the safety copy, for example `db-2027-01-31-101500.sql.gz`. Start **Restore a backup** again with that name to return to the state before, and tell Claude. If that second restore stops early too, the site stays on the same page. Always type the name of the safety copy from the **first** red step: `latest` is refused while the site is on that page, because the newest copy can hold the half-filled database. While the site is on that page, the nightly backup does not run either.

**Nothing else opens the site in between (R1-62).** From the moment a restore empties the database until it is complete, the file `ern-next/shared/storage/app/restore-unfinished.txt` lies on the server. It names the first safety copy and holds no personal data. While it is there, "Going back" is refused, and an upload puts the new version in place but leaves the site closed and the database alone. Its run is red on purpose and names the backup to restore. This way a repair of the restore itself can be uploaded. Only a restore that works removes the file. Never delete it by hand. If the site stays closed although you think the database is good, change nothing and tell Claude.

- **The red step names no copy** (the connection was lost, or the time ran out): the restore may still be working, or may even have finished. Wait ten minutes, then look at the site. **If it is open, start nothing and tell Claude.** Only if it still shows the "back in a minute" page, start **Restore a backup** with `latest`: it is refused and names the copy to type. If it names none, tell Claude.
- **"Another restore or an upload is still running on the server"**: the server is still working although the run on GitHub has ended. It can also be an import of the literature database. Wait ten minutes and look at the site. If the message comes again, tell Claude.
- **You started the restore because an upload stopped while it changed the database:** use the name from that red upload, not the safety copy of the restore. The safety copy holds the half-changed database.

**Copies that are not a backup (R1-65, R1-92).** A restore on a site that is down saves its safety copy as `unsure-2027-01-31-101600.sql.gz`, because the database may be half filled. A restore on a site without a single member does the same: there is no state to go back to, but somebody may have sent an application, a lecture or an abstract already. The log names the file. Nothing takes such a file for a backup: not `latest`, not the System page, not the off-site copy, and the restore refuses the name. It is deleted after 30 days like the others. If it turns out that the copy is the good one, and only after Claude has checked that, rename it in the file manager from `unsure-` to `db-` with the same date and time, and restore that name. Never do this with the copy of a site without members: restoring it would remove the members again. Tell Claude, who writes down how to read the applications out of it. If the copy cannot be saved, for example because the disk is full, the restore stops and changes nothing: free some space or tell Claude.

**The number counters and roles in between (R1-65).** `restore-before.txt` lies beside the mark while a restore runs. It holds the next submission number of each conference and who had which role (member numbers and role words, no names), so that a second try still knows them. It is deleted when the restore works. If a red step says that this list could not be read, delete only this file in the file manager and restore again. The restore then says that the numbers and roles may not be known: check every role on the System page, and tell Claude before new submissions come in.

**The members' switches in between (R1-63).** Beside the mark lies `restore-switches.txt` while a restore runs: one line for every member of before, with number, creation time and the words photo, directory, discord or messages for what is off, or "on" for nothing off. No name and no address. Since R9-25 also the word atlas, with the number of the person in the atlas if the member is linked to one. Since R1-83 also the words left and post, each with its time, for a member who asked to end the membership or wants invitations by post: what is newer than the backup is put back. A version of the platform before R1-75, R1-83 or R1-47 cannot read such a list: after going back to it, upload the current version before you restore a backup. A second restore reads from it what members had switched off, and the last step deletes it. A second file, `restore-switches-kept.txt`, holds the same for members who are missing in the restored backup, in case a newer one is restored next. It goes after 31 days. If a restore says that this list could not be read, tell Claude. If it cannot be repaired, delete only the file that the message means in the file manager and restore again: the site comes back, and the restore says that what some members had switched off is lost. If it says so, it has hidden the photo, the directory entry, the Discord name and the link to the atlas of every member it does not know, and switched off messages from other members for them (R1-75, R1-47). After a total loss of the database these are all members: About Us then shows no member photos and the directory is empty. Tell the members the same day to switch on again under "My details" what they want to show. If you deleted `restore-switches-kept.txt`, members who come back with a newer backup are unknown and hidden too. If the restore says "Not all switches that were off before may be known" (the site was down before, for example after a stopped upload), nothing more is hidden: ask the members at once to check "My details". Limits: when you undo a wrong restore, a switch that a member turned **on** after the backup may stay off, because off always wins. A member whom the wrong restore marked as leaving is hidden after the undo too, and must switch on again what should be seen. If the whole database is lost, or on a new server, nobody knows what was switched off after the backup, so everything is hidden.

A backup from before R1-60 (the time columns, December 2026) can be restored as usual: **Restore a backup** turns its times around by itself. Never load a backup with another tool.

**Once a month**, restore the latest backup on staging, to prove that backups work (CLAUDE.md, "Upkeep"). Staging has its own backups. The live site's backups stay on the live site.

## Encrypted copy off-site

*Built in R1-34. Decisions: SEC-05 in `docs/DECISIONS.md`.*

### What it is

- Every night, right after the backup, the platform makes a **sealed copy** of it. It holds the database backup and the lists that live outside the database (the list of ended memberships and the records of withdrawn permissions, take-downs on abstracts, deleted submissions, stopped saved-search e-mails, taken-down press headlines and people taken out of the atlas). It lies beside the backups, as `ern-backup-<date>.sealed`.
- **Once a week** the newest sealed copy goes to ERN's folder in Koofr. The server sends it by itself, over a secure connection (WebDAV). Nobody downloads anything. The job runs every night at 03:30 UTC and sends only when the last successful send is 6 days 12 hours old or more. If a week fails, it tries again the next night. One upload may take 150 seconds plus one second per megabyte of the copy, at most 480 seconds, before it counts as failed. After a failure the server tries once more after 30 seconds, but only if the whole send can still end within 540 seconds of its start (the scheduler stops a run at 600); otherwise the first failure is recorded at once and the next night tries again.
- After each successful send, the server deletes the copies in that folder that are older than 30 days. It only ever touches files that are named like its own copies, directly in that one folder.
- **Only the private key opens a copy.** The server has only the public half and can never open a sealed copy again. The private key is never on the server, never in GitHub, never in a chat and never in an e-mail.
- Without the key setting nothing is sealed and nothing is sent, and the plain backup works as before. A problem with the encrypted copy never stops the plain backup and sends no e-mail. It shows on the **System** page, and the overview warns admins when no copy has reached the storage for more than 8 days.

### 1. Make the key pair, once, on your own computer

Tobi does this, or the other key holder. Never on the server, and never through Claude, because what the tool prints would land in the chat.

1. You need PHP on your computer. On a Mac, install Homebrew (brew.sh), then type `brew install php` in Terminal. On Windows, install PHP from php.net and switch on `extension=sodium` in its `php.ini`.
2. On GitHub, open the repository, press **Code**, then **Download ZIP**. Unzip it. The folder is named like the repository.
3. Open Terminal in that folder and type: `php tools/backup-key.php make`
4. The tool writes the file `ern-backup-private-key.txt` into that folder (only you can read it, and it refuses to overwrite an existing one). It prints **only the public line** and a fingerprint, such as `a1b2 c3d4 e5f6 0718`. It never prints the private key.

The folder `tools` is not part of the upload. It exists only in the repository, so the key can never be made on the server.

### 2. Put the public line into the live settings

Copy the public line (it starts with `ern-backup-public-v1:`). In the file manager of the hosting, open `shared/.env` of the live site and put the line after `ERN_BACKUP_PUBLIC_KEY=`. Then upload once more, so that the site reads the setting (as for every change in `.env`). Right after the upload, the **System** page shows "Backup public key" with the same fingerprint as the tool printed. If it differs, the wrong line is in `.env`.

If you paste the private key by mistake, the System page says so in red and nothing is sealed. Remove the line at once and make a new key pair.

### 3. Keep the private key

- Tobi and one board member each keep a copy of `ern-backup-private-key.txt` on a USB stick, the two sticks kept apart. A paper print is the last resort. Keep them next to the copy of the erasure key (see "The erasure key" above).
- Then delete the file from the computer, and empty the trash.
- To check that a stick still holds the right key, type `php tools/backup-key.php check <the file>`. It prints the fingerprint. It must match the System page.
- If the private key is lost, no sealed copy can be opened any more. Make a new pair at once, put the new public line into `.env`, and keep the new private key as above.

### 4. Koofr (storage)

1. Make the Koofr account with an ERN e-mail address, not a personal one.
2. Make a folder just for the copies, for example `ern-backups`, and an **app password** in Koofr's settings (not the account password).
3. In the live `shared/.env` fill the three lines: `ERN_BACKUP_DAV_URL=` (the WebDAV address of that folder, starting with `https://`, without a name or password in it), `ERN_BACKUP_DAV_USER=` (the account's e-mail address) and `ERN_BACKUP_DAV_PASSWORD=` (the app password). The platform refuses an address that is not `https` or that holds a name or password.
4. Never paste these three values anywhere else: not into GitHub, a chat, an e-mail or a note. The platform never writes them into a log, a page or a message.
5. The first send happens in the night after all four settings are filled. The System page then shows "Sent off-site" with the time. Look into the Koofr folder once to see that the file is there.

If something is wrong, the System page says what in one sentence: the sign-in was refused (check the user and the app password), the folder was not found (check the address), the storage is full, the storage could not be reached, or the copy did not arrive complete. The details are in the technical log (only a word and a number, never the address).

**A test on staging.** Staging keeps all four settings empty. Before the cutover Tobi may fill them on staging with a **throwaway** key pair and a **separate** Koofr test folder (the staging site has invented members only). Throw both away before the cutover: delete the four lines, the test folder and the throwaway private key.

### 5. If live stops sending for good

If the live site moves or closes, the old copies in Koofr are no longer cleaned up by the server. Delete them by hand. Koofr keeps deleted files in its trash for 7 days, then they are gone.

### 6. Restore from the off-site copy (live only, SEC-04)

Never on staging. You need one key holder with the private key file and a computer with PHP (see 1).

1. Download the newest `ern-backup-<date>.sealed` from the Koofr folder to your computer.
2. In Terminal, in the folder with the tool: `php tools/backup-key.php open <the .sealed file> <the private key file>`. It writes a `.zip` next to the copy. If it says "This copy does not open with this key", the wrong private key is used. If it says "damaged or cut off", download the copy again, or use the next older one.
3. Unzip it. It holds `db-<date>.sql.gz` and a folder `erasures` with the lists.
4. **On a new hosting:** do not create the first admin, the restore brings the admins back. Before the first upload, put `ERN_ERASURE_KEY` and `APP_KEY` from the key holders into the new `shared/.env`, and the files from the zip's `erasures` folder into `shared/storage/app/erasures/`. Without the erasure key, or without the lists, a restore stops (see "The erasure key"). **If both are missing, it cannot notice that and finishes, and members who left are back.** So look that both are there before you start. Without the old `APP_KEY`, nobody with two-factor sign-in can sign in after the restore. If it is lost: set two-factor back for one admin ("When an admin cannot sign in with two-factor", way 2). That admin then removes two-factor sign-in for every other member who uses it.
5. **On the existing hosting:** never replace the folder `erasures`. It is newer than the copy.
6. Put `db-<date>.sql.gz` into `shared/storage/app/backups/` with the file manager.
7. Start **Restore a backup** with that file name, as in "Restoring a backup", for live.
8. Afterwards delete the unzipped files and the `.zip` from your computer. They hold personal data: never send them by e-mail and never put them into GitHub.

## Importing the literature database (staging first, then live)

Four kinds of files, all **CSV UTF-8**, comma or semicolon between the columns, the first row names the columns in small letters. Every column listed must be there, also when it is empty, and in every row (see "fewer cells than the first row" under "Importing the members"). The order of the columns is free: when you save with Excel, put `person`, `literature_id` or `kind` last. Any other column stops the file. Several values in one cell are separated by a **semicolon** and the cell stands in quotation marks. One wrong row stops the whole file. No cell holds a line break, HTML or a control character. **No abstracts in any file.**

Order: people, works (all parts), abstracts, links. At most 5,000 rows and 10 MB per file (links: 150,000 rows, 5 MB). The ids (`literature_id`, `person`) must be the same in every later export.

### 1. `literature-people.csv`

One row per person with at least three works in the works and abstracts files together. Somebody who objected gets a row in every people file, also in later ones and also with fewer works: without it only the name that is stored protects them, not the way the file writes it.

| Column | Needed | Form |
|---|---|---|
| person | yes | 1 to 32 letters a to z, digits, hyphen. Unique. Never used again for somebody else. |
| name | yes | As shown, given name first, at most 150 characters, no comma, no title ("Dr.") |
| family_name | yes | For matching, at most 100 characters |
| institution | no | The latest one known, at most 200 characters |
| orcid | no | `0000-0000-0000-0000`, no web address. Unique in the file. |
| objected | no | `yes` for a person who does not want to be named, otherwise empty |

    person,name,family_name,institution,orcid,objected
    p1001,Alex Example,Example,University of Example (example),,
    p1002,Sam B. Sample,Sample,Sample Institute (example),,
    p1003,Kim van der Test,van der Test,,,yes

When it is not certain that two names are one person, make **two** people. Two people under one name do more harm than one person under two.

### 2. `literature-works.csv` (part 1, 2, 3, each placed under this name)

Without the 364 ERN conference abstracts, without the 88 that probably do not belong, with the 2,718 unclear ones: about 12,240 rows.

| Column | Needed | Form |
|---|---|---|
| literature_id | yes | 1 to 32 letters a to z, digits, hyphen. Unique over all parts. |
| title | yes | At most 1,000 characters |
| authors | yes | The full APA line as in "Importing the old database": `Example, A., & Sample, S. B.`, up to 200 authors and 2,000 characters, or one organization. A longer line uses the APA form with the first 19 authors, an ellipsis and the last one. "et al." only when the source has no more names. |
| year | yes | Four digits, 1950 to next year. A work without a year stays out. |
| type | yes | `article`, `book`, `chapter`, `proceedings` (conference paper), `abstract` (conference abstract of another conference), `preprint`, `report`, `thesis`, `other`. `working_paper` exists too. |
| venue | no | At most 500 characters. Empty when unknown, never "unknown" or "n/a". Thesis: `Doctoral dissertation, Institution`, `Master's thesis, Institution`, `Bachelor's thesis, Institution`, or `Thesis, Institution` when the degree is not known. |
| doi | no | Starts with `10.`, small letters, no web address in front, at most 255 characters. Unique over all parts. |
| url | no | `https://` only, only when there is no DOI, at most 2,048 characters. An `http` address: try `https`; if that does not open, leave it empty. |
| language | yes | One of the 53 two-letter codes listed in "Importing the old database", for example `en`, `de`, `id`. Unknown: `en`, and list the row for Tobi. |
| open_access | no | `yes`, `no` or empty |
| keywords | no | The authors' own words, at most 12, each at most 60 characters, no comma inside one |
| topics | no | 0 to 3 topic keys (the `key` of each topic in `resources/atlas/topics.json`). The order does not count |
| themes | no | 0 to 12 theme keys |
| method | no | One of `survey`, `qualitative`, `conceptual`, `experiment`, `machine-learning`, `review`, `system-design`, or empty |
| countries | no | 0 to 20 two-letter codes in capitals (ISO 3166-1, plus `XK` for Kosovo; the list is `resources/atlas/map.json`), where the authors work |
| people | no | The ids of the people file, in the order of the author line. Authors without an id are left out. |
| citations | no | A whole number, or empty when unknown (not 0) |
| citations_on | with citations | `YYYY-MM-DD`, the day the number was read |
| review | yes | `reviewed` (the curated ERN collection), `open` (found by machine, looks right), `unclear` |

**Theme keys** are the names of `topics.json` in small letters, without accents, everything else than letters and digits as one hyphen: `Match-fixing and corruption` is `match-fixing-and-corruption`. Eight names change to US spelling first: `sedentary-behavior`, `prize-money-and-labor-markets`, `consumer-behavior`, `toxic-behavior`, `teams-and-organizations-as-firms`, `labor-and-working-conditions`, `professionalization`, `visualization-and-dashboards`.

    literature_id,title,authors,year,type,venue,doi,url,language,open_access,keywords,topics,themes,method,countries,people,citations,citations_on,review
    w00001,An invented study of tired players,"Example, A., & Sample, S. B.",2025,article,"Journal of Invented Studies (example), 3(1)",10.1234/invented.one,,en,yes,"sleep; fatigue","health-and-exercise; mental-health","sleep; burnout",survey,"DE; SE","p1001; p1002",12,2026-12-24,open
    w00002,Rules for an invented league,"Test, K.",2021,thesis,"Doctoral dissertation, University of Example (example)",,https://example.org/theses/2,de,no,,law-and-regulation,"regulation; tax",conceptual,DE,,,,reviewed
    w00003,A report nobody can place,Example Esports Federation (example),2019,report,,,,en,,,,,,,,,,unclear

### 3. `literature-abstracts.csv`

The ERN conference abstracts, which the platform has already.

| Column | Needed | Form |
|---|---|---|
| literature_id | yes | As above, unique over works and abstracts |
| conference | yes | The short name in small letters, for example `ernc26` |
| title | yes | Exactly as printed in the Book of Abstracts |
| topics, themes, method, countries, people | no | As above |

    literature_id,conference,title,topics,themes,method,countries,people
    a00001,ernc26,An invented talk about coaches,teams-and-coaching,coaching,qualitative,DE,p1001

### 4. `literature-links.csv`

| Column | Needed | Form |
|---|---|---|
| from | yes | A `literature_id` of a work or an abstract |
| to | yes | Another one, never the same |
| kind | yes | `cites` (from cites to) or `similar` (at most 8 per work). The same link twice counts once |

    from,to,kind
    w00001,w00002,cites
    w00001,a00001,similar

### What the import does (R9-09, R9-10)

The command is `ern:import-literature` with `people`, `works`, `abstracts` or `links`, each with `--dry-run` for the trial run. Tobi starts them on GitHub (see "How to start it"). The files lie in `shared/storage/app/private/imports/`.

- **Trial run first, for every file.** It says what the import would do and changes nothing. It only notes two checksums, of the file and of what its rows lead to. The import takes no other file, and it stops when the rows lead somewhere else. The trial run of the works only makes sense after the people are imported: a works row that names an unknown person refuses the file.
- **All rows or none.** A wrong row is named by its number and a fixed word, never by its content. Correct the table, place the file again, start with a trial run.
- **The same file can come again,** with a new trial run. The second time nothing changes. One exception: rows listed as "skipped, check by hand" can be found or come in as new works in the next run, when another row has taken the entry they were unsure about. Look at the trial run before a second import.
- **People:** found by id, then by ORCID. A new person whose name could be somebody who objected is held: nobody sees them until the Database Lead has looked. "Same id or ORCID, but not the same name and ORCID" is listed for a check by hand. Clear these rows up before the works import: their works go to the person who is there.
- **Works:** found by id, then by DOI, then by title, year and the first author's family name and initial. An entry that is there keeps everything it has, also its review. Only what is empty is filled. The number of citations follows the newer day.
- **Nobody reviews while an import runs.** A decision in the review list would have to wait for it.
- **Abstracts:** found by id at the same conference, then by conference and title. When the id fits and the title is another one, the row is imported and listed for a check by hand. Capitals, accents and punctuation in the title do not count. Nothing is created, and nothing that is printed changes: only empty topics, themes, countries, people, method and id are filled. A row without an abstract, with several, whose abstract has another id, or whose id and title belong to two different abstracts is listed and skipped. The platform has only the abstracts somebody entered or imported, so many rows of older conferences find nothing at first.
- **Links:** the file replaces all links that are there. A link with an id the database does not know is left out and counted. If no link is left, the file is refused and the old links stay.
- **Works or abstracts added later:** place the abstracts file and then the links file again, because both only find what is there.
- **What becomes public:** `reviewed` works, and `open` works with the mark "Not reviewed yet" as long as `literature_first_import` in `config/ern.php` is true. `unclear` works stay hidden.
- **The file is deleted after a successful import.** After a trial run or a refusal it stays. It holds real names: delete it with the file manager if you do not go on.

### How to start it

1. Upload the newest version to the site first.
2. Place **one** file in `shared/storage/app/private/imports/` with the file manager (`ern-next` for staging, `ern-live` for live). Every part of the works is placed under the name `literature-works.csv`, one after the other.
3. On GitHub: Actions, "Import the literature database", Run workflow, branch `main`, the site, the part, `trial run`.
4. Read the numbers. If they are right, start it again with `import`. Wait for the green tick before the next start.
5. Then the next file: people, all parts of the works, abstracts, links.

- **Abstracts on staging: only an invented file.** The abstracts there are invented, and no real person may end up under one. Its ids begin with `test`, its column `people` stays empty. The word `invented` confirms it, for the trial run too. The real file goes to live only.
- **Live only as a step of R9-32** in `docs/HUMAN_TODO.md`. Type the word `live`, for the trial run too. On live, the real abstracts file is used.
- **After a restore,** first follow "The atlas after a restore (R9-14)".
- **One run at a time for each site,** together with uploads, going back and restoring. GitHub keeps only one more run waiting: a third one cancels it. A run on live that waits for your approval holds up uploads and restores: approve it or reject it.
- **There is no undo button.** After a restore, the imports made since that backup are done again, people first.

**When it stops:**

| What you read | What it means and what to do |
|---|---|
| "There is no file at ..." | The part or the name of the file is wrong, or it was imported already and deleted. |
| "Row 12: ..." and "Fix the rows above ..." | Repair the table, place it again, start with a trial run. Tell Claude only the row number and the reason. |
| "There is no green trial run for exactly this file." | You have not started the trial run, it was red, the file was replaced since, or there was an upload, a going back or a restore in between. Nothing was changed. Start the trial run, read its numbers, then `import`. If you only started `import` a second time, the first one may have worked: the trial run then finds nothing to do. |
| "Since the trial run, something changed ..." | A row leads to another member, entry or talk than in the trial run, or a skipped row is new now. Nothing was changed. Start the trial run again and compare it with the first one, see "The rows must still mean the same" above. For the kinds of membership, check the addresses first: see step 4 there. |
| "Row 18: fewer cells than the first row" | The end of the row is missing in the file. See "The file" under "Importing the members". |
| "person not in the database (import the people first)" | Import the people file first. |
| "No link connects two works that are in the database ..." | Import the works and the abstracts first. The old links are still there. |
| "A restore, an upload or another import is still running ..." | Wait ten minutes, then start again. The file stays. |
| "A restore has not finished ..." | Finish the restore first (see "Backups"). The file stays. |
| "The database refused rows ..." | Nothing was imported. Start a trial run again. If the same comes twice, tell Claude. |
| "... (WithheldTalkException) ..." | One of the two withheld talks has a recording, which must never be. Nothing was imported. Tell Claude: another trial run will not show it. |
| "Imported. The file could not be deleted ..." or "Imported. A new file was placed ..." | The import is done. Do what the line says about the file. |
| "STOPPED: The run broke off ...", or the run was canceled or took over 15 minutes | The server may have gone on. Wait ten minutes, then start the trial run of the same part. "There is no file" means that it was imported. When it finds nothing to do (nothing new, nothing completed, no known people with changes, or "nothing to change"), it was imported too: delete the file. Otherwise start `import` again. If it breaks off twice, tell Claude. |
| Any other line that begins with "STOPPED:" | Nothing was started. Tell Claude the line. |

### Before the files are handed over

The other chat checks and reports: every id unique; every id in `people`, `from` and `to` exists; every topic, theme, method and country key is in the lists; no DOI twice; no row with both a DOI and an address; the number of rows by type and by review, next to the numbers of the pre-alpha (9,886 shown, 2,154 of them reviewed including the 364 ERN abstracts).

## The files of the atlas

The atlas page reads files that the platform makes itself, in `storage/app/private/atlas/` (on the server in `shared/`). Nothing has to be done by hand. "System" in the admin area says when they were made and how many works they hold.

- They are made every night at 04:30 UTC, and within minutes after an import, an objection or a hidden work. This needs the scheduled job (see "Scheduled jobs (cron)").
- They are not in the backup. The folder can be deleted at any time: the next minute makes new files.
- A restore deletes them before the site opens again.
- If the overview says "The files of the atlas could not be made since ...", look into the log for the word in that line: `disk` (the web space is full), `time` (longer than 3 minutes), `stopped` (the server ended the run, usually for memory), `database`, `check` or `other`.
