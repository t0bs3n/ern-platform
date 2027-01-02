# What waits for Tobi

Everything in the build that only you can do. Each point belongs to a task in `docs/BACKLOG.md`. When you have done one, tell Claude Code: `/done <task>`.

Never type a password, a key or anything from the real member list into Claude Code. Passwords and keys go only into the server's `.env` file, GitHub's secrets, and the hosting's own customer area (mailbox, directory protection, cron job). Never into Claude Code, a chat or an e-mail. Claude reads none of them.

## Overview: what still waits for you (as of 22 December 2026)

The details of each point are further down under its task number. Merge the open pull request first.

**Can be done now, no other step needed**
- **Atlas (release 9), three things that can start now:** find the two or three people who review the works, let the other chat make the export (R9-02), and read `docs/privacy-release-9.md` with the board (R9-28). Everything else waits for staging.
- **Answers for all-inkl support, one ticket** (see "Questions for all-inkl support"): sent-mail copies, database logs (R8-25), SSH and dropped connections (R1-46), the Return-Path of the concern address (R1-17), the mailbox limit (R1-45; R6-17 is done).
- **R6-16:** ask The Esports Advocate by e-mail for written permission to keep its headlines in the platform; name the editors who check the headlines. The Esports Radar and Esports Pulse only if they give written permission.
- ~~R1-60 on staging.~~ **Done on 2 January 2027:** after the upload the log lines kept their times.
- **R1-35:** a separate SSH key for live, stored only in the `live` environment on GitHub; keep the WordPress of `alsob.de` updated.
- **Board: confirm one date.** The encrypted copy of the old website with personal data is kept by Tobi until 9 February 2028 (90 days after ERNC27 ends) and then deleted (decided by Tobi on 26 December 2026).
- **Second keeper of the backup key** (R1-33): ask the second chair of the board whether they keep the private key with you, become the second admin and help on the day of the cutover (planned so on 24 December 2026).
- **R4-25, later:** there are no ERNC27 sponsors yet (Tobi, 26 December 2026). Once there are, collect each logo (PNG or JPEG) and agreement (an e-mail is enough).
- **R4-26:** the registration details of the ERNC27 host.
- **R8-26:** the board's list of ordinary and extraordinary members.
- **Before the first assembly:** on About Us, link every board entry to the member's account (R8-36 leaves the board out of the discharge vote only for linked entries).
- **ERNC27 program:** once it exists, fill the column "Session details" as `Session 3: Esports and Health; 2027-09-16; 13:30-13:50; Room A` (the day must be one of the conference days) and import the list again (`docs/DEPLOY.md`, "Places in the program").
- **R2-06:** prepare the old database as one clean table in the layout of `docs/DEPLOY.md`, "Importing the old database" (once R2-06 is merged).
- **ERNC27 call on the current website, before 4 January 2027:** say in the call text that the deadline is extended to 31 January 2027, the end of the day anywhere on Earth, and that revised abstracts go by e-mail to ernc@esportsresearch.net. Check that the form there stays open until 1 February, 12:59 German time. Extended by Tobi on 26 December 2026; the decisions stay on 15 March. If you publish a news post about it, tell Claude the address, so that the platform gets it too.

**Waiting for answers from others**
- **R5-25:** the ERNC28 dates, strands and the approved call text (until then the ERNC27 call text stands in).
- **R5-26:** the reviewers of ERNC28 (the final editor is you for now).
- **R2-21:** the contact address and the OpenAlex key in the `.env` of staging and live (yourself, never through Claude).

**Privacy policies (the board, with the lists Claude wrote)**
- R2-22 (database), R3-27 step 3 (teaching library), R4-24 (conference pages), R5-21 (submissions and review), R6-15 (release 6), R8-23 (General Assembly and photos). Most placeholders are filled; still open: 7 and 30 (all-inkl), 20 (Discord), 22 (date). Sixteen open points were answered on 26 December 2026 (`docs/DECISIONS.md`). Before going live, the board confirms the text once as a whole, and someone with data protection experience reads the whole policy once and checks on purpose that Koofr's free account without a processing agreement is acceptable (placeholder 8).

**Release checks on staging (a person who did not build it)**
- R1-22, R2-25, R3-30, R4-30, R5-27, R6-20 (two sittings a week apart), R8-29 (with a trial vote of the board).

**The cutover and going live, in this order**
- **R1-23 Cutover** (after the ERNC27 decisions are out), with the member import (R1-19). The steps are in `docs/CUTOVER.md`. Its ten questions are answered; the second chair of the board still has to agree to question 5. The day is Tuesday, 13 April 2027. Live gets its own folder `ern-live`; `ern-next` is staging. Afterwards delete the column with dates of birth from the old member list.
- Then going live per release: R2-26, R3-31, R4-31 (the abstracts import on live), R5-28, R6-21, R8-30.

## Every run: merge the pull request

When a run ends, Claude gives you a link to a pull request on GitHub. Wait for the green tick of the automatic test run, read the summary, press "Merge". If the tick is red, tell Claude: it repairs it.

## Once, after R0-03: protect the main branch

The three clicks are in `docs/briefs/R0-03.md`, section "For Tobi: protect the main branch". Afterwards nothing can reach main without a green test run.

Done: the ruleset on `main` and the GitHub settings of the security review (SEC-01) are in place. At the cutover you tick the "GitHub settings" list in `docs/DEPLOY.md` once more (R1-23, written by R1-24).

## R0-09 Prepare the hosting (about 45 minutes)

Before you start, type `/next` in Claude Code. Claude then walks you through these steps one at a time and waits for you after each one. You never type a password into the chat.

In the all-inkl.com customer area (KAS):

1. **Look before you build.** Note which folder the main domain `esportsresearch.net` points to, for example `/` or `/wordpress/`. Tell Claude the folder name (it is not a secret). Claude needs it to make sure that the new site's private files can never be opened through the main domain.
2. **Create the subdomain** `next.esportsresearch.net`. Set its folder to `ern-next/current/public`. If the customer area creates these folders by itself, leave them: the first upload replaces them. (At all-inkl the customer area also puts a placeholder page `index.htm` into `current/public`. The first upload then stops and asks; delete only that file and upload again.)
3. **Switch on SSL** for the subdomain (Let's Encrypt), and tick "force HTTPS" (SSL erzwingen), so that every visit is encrypted. Set the PHP version of the subdomain to 8.3 or newer. Tell Claude which version you set.
4. **Create a new MySQL database.** Note its name, user and password for step 8. Tell Claude the MySQL version that the customer area shows (not a secret).
5. **Create a mailbox for outgoing mail**, for example `platform@esportsresearch.net`. Note its password, the mail server name the customer area shows for it (something like `w0123456.kasserver.com`), and the login name it shows for the mailbox (something like `m0123456`, or the address itself), for step 8.
6. **Check SSH access** in the customer area: your Premium package includes it. Note the SSH host name and user name. Claude explains how to make the key pair for uploads when you reach this step, and how to store its public half at the hosting. You carry it out yourself. The private half goes nowhere except into GitHub's secrets in R0-10.
7. **Protect the whole `ern-next` folder** (create it first, if step 2 did not) with a directory password (Verzeichnisschutz), not only the subdomain's folder. Then the staging site is not public, and the protection survives every upload. Give the user name and password to the people who test, never to Claude.
8. **Create the settings file**, only after step 7, so that it is protected from the first moment. On the server, create the folder `ern-next/shared` and in it the file `.env`, as a copy of `.env.staging.example` from the repository (on GitHub, open the file `.env.staging.example`, press "Raw", and save the page as `env.txt`). Fill in only these lines, with the hosting's file manager or a file transfer program:
   - `APP_URL=https://next.esportsresearch.net`
   - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from step 4
   - `MAIL_HOST` (the mail server name), `MAIL_USERNAME` (the login name of the mailbox), `MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS` (the mailbox address) from step 5

   Leave `APP_KEY` empty: the first upload creates it on the server by itself.

   A Mac does not let you save a file whose name starts with a dot. Create the file directly in the hosting's file manager (WebFTP), or upload it as `env.txt` and rename it there to `.env`.

When you are done, type `/done R0-09`. The secrets for GitHub follow in R0-10, once Claude has written `docs/DEPLOY.md` with their names.

## After R0-09: set up GitHub and make the first upload (part of R0-11, no `/done` needed here)

1. On GitHub, set up the two environments `staging` and `live`, with yourself as the required reviewer for `live` and for `staging` (added by R1-24: if `staging` has no reviewer yet, add yourself there now), and both limited to the branch main, exactly as `docs/DEPLOY.md` ("Once: set up GitHub") describes. Store the five secrets and the variables in `staging` only. Leave `live` empty until the cutover (R1-23). This is the only place they are typed in. Never into a chat.
2. On GitHub, open "Actions", choose "Deploy to staging", press "Run workflow". Green means it worked. If it is red, copy the lines that start with `STOPPED:` to Claude. The log contains no passwords. In `shared/.env`, put every password in quotation marks.

## R0-11 Hosting test

Everything is described in `docs/DEPLOY.md`:
1. Enter the scheduled job (cron) at the hosting ("Scheduled jobs").
2. Create the first admin with its button on GitHub, set its password with "Forgot your password?", and sign in ("Creating the first admin").
3. On the page "System" in the admin area, send yourself the test e-mail ("Test e-mail").

Check that it arrived and that the page "System" in the admin area shows a scheduled job that ran in the last hour. If one of these fails, tell Claude what you saw. If it cannot be fixed, the production plan names the alternative.

## R0-13 Architecture review (optional, 20 minutes)

Switch the model to Fable 5.2 with `/model`, then type `/review-architecture`. Read the answer. Switch back to Sonnet.

## Release 1

- **R1-05 Privacy policy.** The text has to come from the board. It must also say that members keep the city from their application, seen only by the member and the admins, that nightly backups of the database are kept for 30 days (so deleted data stays in them for up to 30 more days), that membership applications are deleted 30 days after a decline, that the technical error logs are kept 14 days, the records of role changes, exports and content changes 2 years, and sign-ins of team accounts (time and a coded value of the network, no address) 90 days. Also from the security review: the session table and the cache keep no internet address and no browser details, only coded values for limits that expire within hours (SEC-13); that the hosting keeps no access logs (checked by Tobi on 8 December 2026), and that error log files, kept 14 days, can hold the values of a failed database request (SEC-29). From the security decisions of 7 December 2026, it must also say:
  - a member who leaves tells the board (leaving is a right under § 6 of the statutes; the board confirms, it does not have to agree); the account is then anonymized (name and contact details removed) within one month of the request, and this is applied again if an older backup is ever restored;
  - once a week an encrypted copy of the database backup goes to ERN's cloud storage (the place named in R1-33), kept 30 days, readable only with a key that is kept offline;
  - when someone sets a password, the first five characters of a code made from it are sent to the Have I Been Pwned service to check for leaked passwords; nothing about the person leaves the server;
  - how long the hosting's own backups keep data (ask all-inkl for their period).
- **R1-17 Concern form.** The Ombudsperson agreed (Tobi, 9 December 2026). After Claude has built the form, put the address in the line `ERN_CONCERN_ADDRESS=` of `ern-next/shared/.env` and start the upload to staging once more. **Tell the Ombudsperson first** that test reports can come from staging. Since R1-95 their subject begins with "[Test, staging]".
  - After the upload, ask all-inkl whether their SMTP accepts the concern address as the Return-Path (envelope sender) of the mails sent through the platform's account. If it does not, tell Claude: then bounces, which hold the full report, would reach the platform's sender mailbox, which others read.
  - Once a year, when the next ERN conference is announced: ask Claude to add "ERN Conference <year>" at the top of the concern form's event list (`config/ern.php`, `concern.events`). Old years stay in the list, and "Other" stays last.
- **Old addresses:** done on 22 December 2026 from the public page list of the old website (`docs/old-site-addresses.txt`, R1-70). The old news posts are on the platform (R1-71). Still open: which of their pictures ERN may use (`docs/briefs/R1-71.md`).
- **R1-19 Member import.** Real member data goes to the live site only, never to staging (security decision of 7 December 2026). On the day of the cutover, once live is set up: export the current member list, place the file on the live server yourself with the hosting's file manager, and start the import with its button on GitHub (environment `live`), first as a trial run. The import refuses to run anywhere else. The file never touches the repository or the chat. `docs/CUTOVER.md` lists it as a step.
  Steps on the day (details in `docs/DEPLOY.md`, "Importing the members"):
  1. Export the member list, open it in the spreadsheet, rename the columns to the names in `docs/DEPLOY.md`, delete every other column, save as "CSV UTF-8" named `members.csv`.
     After the cutover, also delete the column with the dates of birth from the old member list itself: the association does not keep dates of birth (decided 21 December 2026, privacy policy section 4).
  2. With the file manager on the live hosting, put it into `ern-live/shared/storage/app/private/imports/` (create `imports` if needed).
  3. GitHub, Actions, "Import members", branch main, step "trial run", type `live`, approve. Read the numbers. Fix the rows it names, place the file again and repeat until it is green.
  4. Step "import". The import deletes the file from the server. Delete your own copy too.
  5. Step "send invitations" with batch 50, once per hour (or as the mailbox limit allows, R1-45), until it says every imported member has an invitation.
- **R1-22 Release check.**
  1. Proxy check (SEC-10, about 15 minutes, with Claude). After R1-26 is on staging, sign in as admin and open the System page. It says which internet address the platform sees for you. Compare it with your own address (Claude tells you where to look it up). If they differ, the hosting puts a proxy in front of the site: tell Claude, who adds a task before the cutover.
  2. You, or better someone who did not build it, click through staging next to the mockup, on a computer and on a phone.
- **R1-32 Copy the erasure key (about 5 minutes, after the first live upload with R1-32).** The first upload makes `ERN_ERASURE_KEY` in `ern-live/shared/.env` on live. Open that file in the file manager and copy the value once to the offline place the key holders use (R1-33), next to the backup private key. Do it in the file manager only: never paste it into GitHub, a chat or an e-mail. Without it, a restore of the live site cannot apply ended memberships and stops. This is not a `/done` task. Copy the line `APP_KEY` to the same place: without it, nobody with two-factor sign-in could sign in after a move to a new server.
- **Questions for all-inkl support (collected 21 December 2026).** Still open; ask in one ticket and tell Claude the answers (not secrets):
  1. Whether and for how long copies of sent e-mail are kept at the hosting (privacy policy placeholder 7).
  2. Whether the database server keeps a binary log or a general query log or a slow query log, and for how long (placeholder 30, R8-25).
  3. Whether an SSH command keeps running when the connection drops, for example during `artisan migrate` (R1-46).
  4. The Return-Path of e-mails sent to the concern address (R1-17).
  5. The sending limit of the mailbox: per 10 minutes, per hour and per day (R1-45; R6-17 is done).
  6. ~~Why SSH refuses the key for uploads since 22 December 2026.~~ **Solved on 2 January 2027:** the user name now starts with `ssh-`, and the key belongs in the field "SSH-Schlüssel" of the customer area (`docs/DEPLOY.md`). Two uploads to staging went through the same day.
- **R1-33 Place for the encrypted backup copy.** Decided on 9 December 2026: Koofr (Slovenia, free plan), on an account registered to an ERN e-mail address, not a personal one. The private key is kept offline by Tobi and one board member (Tobi names who; still open on 21 December 2026). When R1-34 is built: create the Koofr account, make a folder for the copies and an app password in Koofr's settings, and put the WebDAV address, the user and the app password into `ERN_BACKUP_DAV_URL=`, `ERN_BACKUP_DAV_USER=` and `ERN_BACKUP_DAV_PASSWORD=` in `ern-live/shared/.env` on live. Never paste them here. Koofr says on its own site that the first 10 GB are free (Tobi, 9 December 2026); the copies need far less.
  - **How to do it (R1-34 is built):** `docs/DEPLOY.md`, section "Encrypted copy off-site", has every step in plain words: make the key pair on your own computer (type it yourself, never through Claude), put the public line and the three Koofr values into the live `.env`, and hand the private key to its keepers.
  - **Test on staging first (decided 9 December 2026).** You may fill the four lines on staging with a throwaway key pair and a separate Koofr test folder (staging has invented members only). Throw both away before the cutover: delete the four lines in staging's `.env`, the test folder and the throwaway private key file.
  - **Koofr's trash (answered 21 December 2026).** Deleted files stay in Koofr's trash for 7 days, then Koofr deletes them for good. No monthly step is needed.
- **R1-35 Live on the hosting (before live is set up).**
  1. Look again at moving `alsob.de` into its own folder, or ERN into its own hosting package, so that the old WordPress shares less with the live site (SEC-03; the shared SSH user is accepted for now as a known risk). Tell Claude what you decide. **Answered 21 December 2026:** `alsob.de` stays in the same package; the risk stays accepted.
  2. Make a separate SSH key pair for live, as for staging in R0-09, and store it only in the `live` environment on GitHub. Then it can be revoked alone.
  3. Keep the WordPress of `alsob.de` updated.
  4. Type `/done R1-35`.
- **R1-41 Two GitHub settings (5 minutes, after R1-41 is built).** **Answered 21 December 2026:** Dependabot, secret scanning, push protection and the notifications for failed workflows are on; "non-provider patterns" is not offered on Tobi's GitHub and stays off. Still to do: look at Actions, "Check", after the first Monday. In the repository's settings under "Code security", switch on "Dependabot security updates", and in secret scanning switch on "non-provider patterns". Also check that GitHub notifications for failed workflows are on (your profile, Settings, Notifications, Actions), and look at Actions, "Check", after the first Monday to see that the weekly audit ran.
- **R1-42 Required check (2 minutes, after R1-42 is built).** Add the check "tests on MariaDB" to the required checks of the ruleset on `main`. Claude also suggests "composer check on PHP 8.5", because the server runs PHP 8.5; add it too if you agree.
- **R1-23 Cutover.** After the ERNC27 decisions are out. The checklist is `docs/CUTOVER.md`. From the security review, it also has you:
  1. tick the "GitHub settings" list in `docs/DEPLOY.md` again;
  2. store live's own SSH key (R1-35) in the `live` environment;
  3. give live its own scheduler token of 64 characters, different from staging's;
  4. make the backup key pair on your own computer as `docs/DEPLOY.md` explains ("Encrypted copy off-site", R1-34), put the public half and the three Koofr values into the live `.env`, give the private half to its keepers, offline only, and check on the System page that the fingerprint matches and that the first copy reached Koofr;
  5. at all-inkl: web statistics not public, cron result e-mails off or only to you;
  6. run the member import on live (R1-19).

### Release 1 after the launch

- **R1-45 Mailbox limit.** Tobi reported on 9 December 2026, from an all-inkl support answer quoted in a forum: up to 1,000 e-mails per 10 minutes, then a 10-minute pause. When convenient, confirm the limit for ERN's own package in the customer area or with all-inkl support; the platform stays well below it. Ask also whether there is a limit per hour or per day. Built on 25 December 2026: the forms send at most 200 e-mails a day together; the number can be changed (`docs/DEPLOY.md`, "The daily limit for form e-mails").
- **R1-46 Two hosting checks.** Ask all-inkl, or check in the customer area: whether an SSH command keeps running when the connection drops (Claude needs the answer for the database step of an upload), and that HTTPS is forced for the live domain.

## Release 2

The five open questions at the top of release 2 in `docs/BACKLOG.md` were answered on 7 December 2026 (1 to 4 yes, 5 not yet).

- **R2-05 Export from papers.esportsresearch.net (about 20 minutes).**
  1. Sign in to the old database site and look for an export (often called "Export", "Download" or "Backup"). Choose a spreadsheet file (CSV) if offered, otherwise BibTeX or RIS.
  2. Save the file on your computer. Open it and check that it holds only publication details: titles, authors, years, journals, DOIs, topics. If it also holds e-mail addresses, names of people who entered the records, or private notes, tell Claude which columns those are (only the column names) so the import can leave them out, or remove those columns before you go on.
  3. Tell Claude the file type and the first line of the file, the one with the column names. Nothing else from the file. Keep the file safe; you place it on the server in R2-25.
  4. Type `/done R2-05`.
- **R2-21 Settings for the article search and the article check (about 30 minutes).**
  1. **Contact address.** Crossref and PubMed ask automated programs for a contact address, so they can write if something goes wrong. Use a shared address of ERN, for example `database@esportsresearch.net`, not a personal one. It is sent with every request. If it does not exist yet, create it as a forwarding address in the customer area.
  2. **Anthropic key: deferred, skip this step for now.** Question 5 was answered "not yet", so the article check stays off. When you decide to switch it on, do this step then, as written in `docs/DEPLOY.md` ("Article check"): in the Anthropic console, under ERN's organization, create one key named "ERN staging" and later one named "ERN live". Set a monthly spending limit, for example 10 US dollars. Copy the key straight into the file in the next step. Never paste it into Claude Code, a chat, an e-mail or GitHub.
  3. **OpenAlex key (recommended).** Register at OpenAlex for the free key with the contact address from step 1. Optional: a free NCBI key for PubMed (more requests per second).
  4. In the hosting's file manager, open `ern-next/shared/.env` and add these lines with your values: `ERN_API_CONTACT_EMAIL=...`, `OPENALEX_API_KEY=...`, and if you have it `NCBI_API_KEY=...`. Leave `ANTHROPIC_API_KEY` out for now (step 2). Save.
  5. Start the upload to staging once more with its button on GitHub, because the platform reads these settings during an upload.
  6. Next morning, open the Database tab in the admin area. It shows when each source was last searched, and that the article check is off. Type `/done R2-21`.
- **R2-22 Privacy policy.** Claude gives you a plain list of what the database part stores, for how long and who sees it. The board adds it to the privacy policy: members' saved publications and searches (seen only by the member, deleted when removed or with the account, included in "Download my data"); if question 2 is yes, the list a visitor keeps in their own browser after pressing "Save" (never sent to ERN unless they move it into their account). Suggested sentence from R2-11, extended by R2-12: "If you save publications or searches without an account, your browser keeps the list on your own device (its local storage). It is not a cookie, and it is not sent to ERN unless you sign in and choose to move it into your account. You can remove entries with \"Remove\" or delete the list by clearing this site's data in your browser." Second sentence from R2-12: "The feed address of a saved search contains its words. Anyone who has the address can read the feed, which lists only public entries."; problem reports (stored without name or address, deleted 30 days after they are dealt with); only once the article check is switched on (question 5 was answered "not yet"), that titles and abstracts of public articles, never member data, are sent to Anthropic for it; and that the server asks Crossref, OpenAlex and PubMed for new articles with fixed search words and, when the Database Lead adds an entry, its DOI. Nothing about visitors or members is sent. From the security review: which short-lived technical data is not in "Download my data" (SEC-27). The lines on the session table and the logs (SEC-13, SEC-29) are already in the R1-05 list. Done before the live upload of release 2. Type `/done R2-22`.
- **R2-25 Release check.**
  1. Start the upload to staging.
  2. With the hosting's file manager, create the folder `imports` in `ern-next/shared/storage/app/private/` if it is not there, and place the export from R2-05 in it.
  3. On GitHub, open "Actions", choose "Import the old database", environment `staging`, step "trial run", press "Run workflow". Read the counts. If they look right, run it again with the step "import". The workflow deletes the file afterwards.
  4. Keywords and abstracts (R2-27): the file may have a column `keywords` (from the Omeka tags, semicolons between them, see `docs/DEPLOY.md`). Place the file again and run "Import the old database" (trial run first): entries that are in already get their keywords filled. Then run "Load abstracts by DOI" on staging: trial run, "load 20", look at five of the entries it lists under `Found, entries:` (`/admin/database/entries/<number>`), "load all" (repeat until it says `Still to ask: 0`; if the number has not gone down over three runs, tell Claude). It needs the contact address of R2-21.
  5. Prepare the check: two accounts with invented names and two e-mail addresses that can be read, through "Become a Member" and "Approve" under "Members". For one of them, press "Edit rights" and tick "Database Lead". The test admin of the release 1 check is used again. Choose one DOI of an esports article that is not in the database yet, and give it to the tester with the two accounts and the staging password.
  6. Someone who did not build it works through `docs/checks/release-2.md`.
- **R2-26 Database on live.** After the cutover (R1-23) and the release check. Follow the steps Claude writes into `docs/DEPLOY.md`: put the settings of R2-21 into the live `.env` (with the live key), then upload to live, then run "Import the old database" on live (trial run first, the file with the `keywords` column), then "Load abstracts by DOI" on live (trial run, "load 20", look at five entries as a member, "load all" until `Still to ask: 0`, and if the number has not gone down over three runs, tell Claude; type the word `live` each time). If your answer to question 1 is yes, set up a forwarding in the customer area from `papers.esportsresearch.net` to `https://esportsresearch.net/database`.

## Release 3

The five open questions at the top of release 3 in `docs/BACKLOG.md` were answered on 7 December 2026 (all yes), and you agreed to the changes in `docs/briefs/PLAN-R3.md` the same day. The security criteria of the review (section 4) are written into the tasks.

The board still owes two decisions for this release (section 7 of `docs/PRODUCTION_PLAN.md`): who forms the lecture team, and the real dates of the call for the autumn series. Nothing is built on guesses: the lecture team types the dates into the admin area itself.

- **R3-27 Privacy policy and the permission text (about 30 minutes for you, plus the board).**
  1. Claude gives you two short texts. The first is the three permissions a speaker gives (showing the recording, sharing the slides, letting teachers adapt the slides), with the sentence that packages teachers have already downloaded cannot be called back. The second is a plain list of what the teaching library stores.
  2. The board reads the permission text, changes it if needed and approves it. Give Claude the approved text. Claude puts it into the platform with a version number, which is stored with every permission a speaker gives. **Done 21 December 2026:** approved, the adapt permission reads "Teachers may adapt the slides for their teaching, with credit to me", version `b-2026-12-21`. Step 3 is still open.
  3. The board adds to the privacy policy:
     - proposals for lectures: name, e-mail address and what the speaker writes, seen by the speaker and the lecture team only, and deleted as decided in question 4;
     - that a speaker's name becomes public when their lecture is listed;
     - the speaker's permissions, kept as long as the teaching unit exists;
     - uploaded slides, and that the slides file is deleted when a speaker withdraws both slide permissions;
     - that once a proposal is deleted, a speaker changes or withdraws a permission by writing to the lecture team;
     - that when a membership ends, the member's lecture proposals are unlinked from the account and stay reachable by their private link until they are deleted by the rules above;
     - that recordings come from YouTube or Twitch and load only when a visitor presses "Play here", after which YouTube or Twitch sets its own cookies.
  4. Type `/done R3-27`. This must be done before release 3 goes live.
- **R3-30 Release check (about two hours for the tester).**
  1. Start the upload to staging with its button on GitHub. If it stops with a message about a "zip extension", switch on the PHP extension "zip" in the all-inkl customer area (PHP settings), then upload again.
     The extension must also be on for the PHP that runs the website, not only for the one the upload uses (the two can differ at all-inkl). To check: open a teaching unit that is ready on staging and press "Download the whole package". If the page says "The package cannot be made right now. Please try again later.", switch on "zip" for the web PHP in the PHP settings and press the button again (R3-09).
  2. Sign in to staging as admin. In the admin area, open Members, open the tester's account and tick "Lecture team". If the tester has no account on staging yet, they apply through "Become a Member" first and you confirm the application.
  3. The tester needs two e-mail addresses of their own: one to propose a lecture as a guest, one for their member account.
  4. Give the tester a short YouTube video that may be shown (a link) and its length in minutes. The tester uses it as the recording of every teaching unit.
  5. Staging sends real e-mail. Tell the tester so, and check that the lecture team address (the line `ERN_LECTURE_TEAM_EMAIL`) is set in the staging `.env` (you never paste it into the chat). Without it, "Questions?" and the e-mails name board@esportsresearch.net.
  6. The tester works through `docs/checks/release-3.md` next to the mockup, on a computer and then on a phone, and sends you the filled-in sheet. Pass it to Claude.
  7. Type `/done R3-30`.
- **R3-31 Teaching on live.** After the cutover (R1-23), the release check and the privacy policy.
  1. Upload to live with its button on GitHub.
  2. In the admin area on live, give the lecture team members the role "Lecture team" in the rights editor. **For now: Tobi (21 December 2026).**
  3. The lecture team opens Admin area, Teaching, "Autumn program", creates the 2027 series with the real dates and topics, and publishes it.
     Tell the lecture team: link recordings on YouTube, or as a Twitch upload or highlight, not as a past broadcast. Twitch deletes past broadcasts after some weeks, and the link then stops working.
  4. If your answer to question 5 is yes, the lecture team adds each selected 2027 speaker with "Add a proposal by hand". Each speaker gets a link to give permissions and send materials.
  5. Type `/done R3-31`.

### Release 3 after the launch

- **When a speaker withdraws the recording permission:** the unit page on the site disappears at once by itself. The video itself stays on YouTube or Twitch. On the same day, set it to "unlisted" or delete it there (decided 8 December 2026: this is your step).

## Small decisions from the hand-over notes

All answered on 9 December 2026; the answers are in `docs/DECISIONS.md`, section 4. New questions from later hand-over notes are added here.

Already decided: the confirmation e-mail after "Become a Member" is a fixed text and repeats nothing that was typed in (4 December 2026).

## Release 5: Submissions and review

The ERNC27 call stays on the current website until its decisions are out (production plan, assumption 5). The platform's own form is first used for the ERNC28 call. The open questions at the top of release 5 in `docs/BACKLOG.md` are answered, and the release is built.

Real submissions never go to Claude, staging or GitHub. Staging and the tests use invented abstracts only. No submission of the current site is imported.

- **Questions 1 to 5** are answered (`docs/BACKLOG.md`, release 5).
- **R5-21 Privacy policy for submissions and review (about 30 minutes for you, plus the board).**
  1. When R5-20 is built, Claude gives you `docs/privacy-release-5.md`: a plain list of what the submission form and the review store, who sees it and when it is deleted.
  2. The board adds to the privacy policy: what the form stores and why; that the corresponding author types the co-authors' names and confirms that they agree; that reviewers see names and institutions (if question 1 is answered that way) and that authors never see who reviewed; that the e-mails repeat nothing typed; how long drafts, submissions, reviews and decisions are kept (question 4); that accepted abstracts are published with names and institutions; how to ask for deletion (write to ernc@esportsresearch.net).
  3. The new sentences in `docs/privacy-policy-draft.md` carry the marker "[applies once release 5 is live]".
  4. Type `/done R5-21`. Must be done before release 5 goes live.
- **R5-22 The review rules and the conflict-of-interest sentence (about 30 minutes for the conference committee).**
  1. The committee confirms the review rules of questions 1 and 2: two reviewers per abstract, what reviewers see, who sees the reviews.
  2. The committee writes one or two plain sentences of its conflict-of-interest rule, for example what counts as a conflict (the same institution, a co-author in the last years, a supervisor). They appear on the reviewer's page and the decision form. Send them to Claude (they are not secret).
  3. The committee approves the wording of the co-authors' box (question 5), or changes it.
  **Answered 21 December 2026:** the co-authors' box is approved; the conflict-of-interest rule is in the platform (`docs/DECISIONS.md`), on the reviewer's page. If the review rules of step 1 are confirmed too, type `/done R5-22`.
  4. Type `/done R5-22`.
- **R5-25 The first call on the platform (about 20 minutes, when the ERNC28 dates are known).**
  1. Tell Claude: the day and time the ERNC28 call closes (and in which time zone), the decision day, the date for revised abstracts, the date by which one author registers, and the strands (up to eight). Claude puts them into the release notes; the conference team types them on live.
  2. The board approves the ERNC28 Call for Abstracts text. The conference team (or an editor) enters it on live as the page `ernc28-call-for-abstracts`, as for ERNC27. **21 December 2026:** until the ERNC28 call is ready, the ERNC27 call text stands in as a placeholder.
  3. Tell Claude the day the call should open on the platform. The form is switched on by hand on that day (R5-28).
  4. Type `/done R5-25`.
- **R5-26 Reviewers and the final editor (spread over the weeks before the call closes).**
  1. The board names the final editor: one person. If that person submits an abstract too, an admin decides on it. **For now: Tobi (21 December 2026).** The reviewers are still to be named.
  2. The board names the reviewers of the Scientific Committee. Each needs a member account on the platform (an application through "Become a Member" if they have none).
  3. You give the roles on live when going live (R5-28): "Final editor" to one person (giving it to someone new takes it from the old holder by itself), "Reviewer" to each reviewer.
  4. Type `/done R5-26`.
- **R5-27 Release check (about three hours for the testers).**
  1. Start the upload to staging with its button on GitHub.
  2. In the admin area on staging, prepare six accounts: one "Conference team" that also has the role "Reviewer", two "Reviewer", one "Final editor" (without the admin role), one admin (you) and one plain member with an invented name. One person can use several of them, but each needs its own e-mail address. The testers also need three addresses without an account.
  3. The testers make an invented conference, TEST28, as the first step of the sheet. It stays on staging.
  4. The testers work through `docs/checks/release-5.md` next to the mockup, on a computer and in three tasks also on a phone, using only invented abstracts and their own e-mail addresses, and send you the filled-in sheet. Pass it to Claude.
  5. Read the e-mail texts and the new wording that the hand-over notes list (in `docs/briefs/R5-*.md`) and tell Claude what to change, or that it is approved.
  6. Type `/done R5-27`.
- **R5-28 Going live, and the ERNC28 Submit tab (about 30 minutes, then on the day the call opens).** After the cutover (R1-23), the release check, the privacy policy and R5-25 and R5-26.
  1. Upload to live with its button on GitHub (it ships the checked releases before it too).
  2. In the admin area on live, give the roles of R5-26.
  3. The conference team opens Admin area, Conference, ERNC28, fieldset "Submissions", and types the deadline, the dates and the strands of R5-25. They publish the Call for Abstracts text.
  - Before the first decisions on ERNC28: a second admin who is not the final editor. If the final editor declares a conflict of interest, only such an admin can decide (R5-43). Not needed for ERNC27: its decisions are made on the current website or by hand (Tobi, 22 December 2026).
  4. On the day the call opens, the conference team ticks "Take submissions on this site" for ERNC28. Leave it off for ERNC27: its Submit tab says that the call is closed (R1-64).
  5. Send one test submission with your own e-mail address and an invented title, check the e-mail, then delete it as an admin (Admin area, Conference, ERNC28, Submissions, the submission, "Delete").
  6. Type `/done R5-28`.

### Release 5 after the launch

- **On the decision day:** the final editor checks that every submission has a saved decision, presses "Send all saved decisions" and waits: the platform sends about 20 a minute. The card shows "Sending: N of M". A line "Could not be sent" or "Being sent, or not confirmed by the mail server" names reference numbers only. Authors in the second line may have the e-mail already: ask them before you send it again. If it still does not work, the conference team writes to these authors from the ERN mailbox.
- **When an author asks for deletion:** an admin deletes the submission (Admin area, Conference, the conference, Submissions, the submission, "Delete", with the password). If an abstract was already made from it and published, the conference team hides or deletes that abstract as in release 4.
- **When an author lost the link:** they use "Send me my link again" on the Submit tab or on the submission page. If their address was mistyped, the conference team corrects it and sends a new link.
- **After a restore during an open call:** follow `docs/DEPLOY.md` (R5-19): the conference team adds a line to the call asking those who submitted after the backup date to submit again, and the final editor checks the waiting decisions before sending.

## Release 4: Conference pages

The open questions at the top of release 4 in `docs/BACKLOG.md` are answered, and the release is built.

Three things in this release are about real people, so they follow the same rule as the member list: the abstracts of ERNC26 and ERNC27 go to the live site only, never to staging, never into Claude Code, a chat, an e-mail or GitHub. Staging is checked with invented abstracts.

- **R4-07 The layout of the abstracts file (about 15 minutes).**
  1. On your own computer, open the export of submissions from the current site (the ERNC26 or ERNC27 export).
  2. Copy only the first row, the column names, into a message to Claude. Not a single row below it: those hold names, e-mail addresses and texts.
  3. Claude then writes the layout of the import (which columns it reads and what they are called) so that you need as few steps as possible to make the file. The layout lands in `docs/DEPLOY.md`, section "Importing the abstracts".
  4. Type `/done R4-07`.
- **R4-24 Privacy policy for the conference pages (about 30 minutes for you, plus the board).**
  1. When R4-23 is built, Claude gives you `docs/privacy-release-4.md`: a plain list of what the conference pages store, who sees it and when it is deleted.
  2. The board adds to the privacy policy: that the abstracts show the names and institutions of their authors as published in the Book of Abstracts, and how an author asks for a correction or removal (write to ernc@esportsresearch.net); that a recording and its transcript are shown only with the presenters' agreement, and YouTube or Twitch set their cookies only after "Play here"; that a member's personal agenda is kept in the account, seen only by the member, and deleted 90 days after the conference (or when the membership ends); that a visitor's agenda stays in their own browser and is never sent to ERN unless they press a button; that the calendar file holds no names.
  3. The new sentences in `docs/privacy-policy-draft.md` carry the marker "[applies once release 4 is live]".
  4. Type `/done R4-24`. Must be done before release 4 goes live.
- **R4-25 Sponsors: logos, levels and their agreement (spread over the weeks before the conference).**
  1. Confirm the five sponsor levels, or tell Claude other names: Host, Partner, Main sponsor, Sponsors, Supporters. **Confirmed 21 December 2026.**
  2. For each sponsor, get a logo as PNG or JPEG (not SVG, not a PDF), at least 400 pixels wide, ideally with a transparent background.
  3. Get each sponsor's agreement to be shown on the site with a link to their website. An e-mail that says so is enough. Keep it in the ERN folder; the platform stores only its date.
  4. On live, the conference team adds each sponsor and ticks "Show on the site" with that date. Without the date the platform does not let them tick it.
  5. Type `/done R4-25`.
- **R4-26 The registration details of the host (about 15 minutes, an e-mail to NC State University).**
  1. Ask NC State University for: the address of their registration page, the day it opens (3 April 2027 in the call), the line about fees, and the deadline for presenters (1 September 2027 in the call).
  2. On live, the conference team opens Admin area, Conference, ERNC27, and fills in the fieldset "Registration". Until the opening day the button stays grey; from that day it leads to NC State.
  3. Timing: ERNC27 registration opens before release 4 is due. If the new site goes live (R1-23) before release 4, tell Claude: the Registration tab is built first (R4-02) so it can go out with an earlier upload, and visitors of the new site are not left without the registration link.
  4. Type `/done R4-26`.
- **R4-27 Books of Abstracts as files, and the upload limit (about 20 minutes).**
  1. Download the published PDFs of the past Books of Abstracts from the current site (they are public). Do this for every past conference, not only ERNC26: the older ones will be shown in the viewer, since they exist only as PDFs. Keep them in the ERN folder: the platform's nightly backup holds the database, not these files, so after a restore they are uploaded again.
  2. Check the size of each file. Each must be under 40 MB. If one is larger, tell Claude. **21 December 2026:** ERNC21, ERNC22, ERNC24, ERNC25 and ERNC26, all under 3 MB. ERNC23 did not take place: no conference page, no book.
  3. **Changed 21 December 2026:** all-inkl has no PHP setting in the customer area; it reads a `.user.ini` file in the site's folder. Task R4-38 ships that file with every upload and shows the values on the System page. After R4-38 is uploaded, wait 5 minutes and check there. (Earlier text: in the all-inkl customer area, set the PHP settings of staging and live so that a 40 MB file fits: upload limit (`upload_max_filesize`) at least 41 MB, post limit (`post_max_size`) at least 42 MB, and the input time (`max_input_time`) at least 300 seconds. Tell Claude the values you set (they are not secrets).)
  4. Check whether the books print e-mail addresses of authors and tell Claude; the privacy list (R4-23) then says the books are shown exactly as printed. **21 December 2026:** ERNC21 and ERNC22 print them, the others do not; the privacy texts say so.
  5. Type `/done R4-27`.
- **Conference team (when going live, R4-31).** Give the role "Conference team" to each member of the ERN conference committee on live, and only to them.
- **R4-30 Release check (about two hours for the tester).**
  1. Start the upload to staging with its button on GitHub.
  2. In the admin area on staging, give the tester the role "Conference team". If the tester has no account on staging yet, they apply through "Become a Member" first and you confirm the application. The tester also needs a second account as a plain member (their own second e-mail address, an invented name).
  3. Give the tester a short YouTube video that may be shown (a link) and its length in minutes, for the recording of an invented abstract.
  4. Give the tester a PNG logo of ERN (not a sponsor's) and one public Book of Abstracts PDF from R4-27 with its number of pages, for the sponsor and the book tasks.
     The tester makes an invented conference "TEST27" on staging. During the check it stands on the start page as the next conference. Task 22 is yours: it needs an admin with the two-factor code.
  5. The tester works through `docs/checks/release-4.md` next to the mockup, on a computer and a phone in the order the sheet says, and sends you the filled-in sheet. Pass it to Claude.
  6. Read the new wording that the hand-over notes list (in `docs/briefs/R4-*.md`) and tell Claude what to change, or that it is approved.
  7. Type `/done R4-30`.
- **R4-31 The abstracts on live, and going live (about one hour for you, then the conference team).** After the cutover (R1-23), the release check, the privacy policy and your answers to questions 1 and 2.
  1. Upload to live with its button on GitHub (it ships the checked releases before it too).
  2. In the admin area on live, give the conference team members the role "Conference team".
  3. Make the abstracts file of one conference from the export, on your own computer, as `docs/DEPLOY.md` ("Importing the abstracts") says: only accepted abstracts, only the listed columns, no e-mail addresses, no reviews. Save it as "CSV UTF-8" named exactly `abstracts.csv`.
  4. Put it with the live hosting's file manager into `ern-live/shared/storage/app/private/imports/`.
  5. GitHub, Actions, "Import abstracts", Run workflow, branch main, step "trial run", type the conference's short name (for example `ernc26`) and the word `live`, approve. Read the numbers: they name rows, never people. If it says a column is unknown, delete that column in your spreadsheet and place the file again. Repeat until green.
  6. Step "import". The file is deleted from the server. Delete your own copy too. Then do the same for the other conference.
  7. Tell the conference team: the abstracts arrived as drafts. They check them, publish them, link the recordings of talks whose presenters agreed (question 2) with the date of the agreement, build and publish the program, upload the Books of Abstracts and enter the sponsors.
  8. Never paste an abstracts file or a row of it into Claude Code, a chat, an e-mail or GitHub. Type `/done R4-31`.

### Release 4 after the launch

- **When an author asks for a correction or removal:** the conference team corrects the abstract, or presses "Hide" (it disappears at once); if the author wants it deleted, an admin deletes it. If the talk's video is on YouTube or Twitch, take it down there on the same day.
- **When presenters take back their agreement to show a recording:** the conference team unticks the agreement (the recording leaves the page at once) and you take the video down on YouTube or Twitch.

## Release 8: General Assembly and board

The statutes (summary in `docs/STATUTES.md`) allow digital assemblies and secret online voting (§ 13 (6), § 15 (2)). How long attendance lists, results and the record of who voted are kept was decided on 9 December 2026 (`docs/DECISIONS.md`). The open questions at the top of release 8 in `docs/BACKLOG.md` are answered, and the release is built.

The platform collects no date of birth, postal address or phone number, although the statutes list them (§ 4 (5)); you confirmed on 9 December 2026 that less is better. If the board keeps them, it keeps them outside the platform, and the privacy policy says so.

- **R8-23 Privacy policy for the General Assembly and the photos (about 30 minutes for you, plus the board).**
  1. When R8-22 is built, Claude gives you `docs/privacy-release-8.md`: a plain list of what release 8 stores, who sees it and when it is deleted.
  2. The board writes section 5 of the privacy policy from it (the draft in `docs/privacy-policy-draft.md` is updated by R8-22), and adds: the kind of membership and the honorary mark; the switch for invitations by post; that the member export now holds e-mail addresses; the profile photo (optional, members only, on About Us only with the member's own switch); that attendance lists with names, and the names and counts of candidates, are kept as long as the association exists, also after a member leaves; what happens to an About Us entry when a former board member leaves (question 5).
  3. Confirm or change the keeping period Claude proposed for e-mails to all members (2 years; invitations as long as their assembly). **Confirmed 26 December 2026.**
  Where to start: `docs/privacy-release-8.md` is written (R8-22). Part 8 lists the points the board decides. In the draft policy, every new sentence for release 8 carries the marker "[applies once release 8 is live]", and the periods not yet confirmed carry "[proposed: the board confirms]". Two new placeholders (30 and 31) are at the top of the draft.
  4. Type `/done R8-23`. Must be done before release 8 goes live.
- **R8-24 The statutes check (about one hour for the board).** Claude's summary of the statutes is a working summary; the German text is binding. Please check these points against it and tell Claude the answers (they are not secrets):
  1. **The 14 days (§ 13 (4)).** The platform refuses to send an invitation unless 14 whole days lie between the day it is sent and the day of the assembly (so: sent on 1 March, assembly on 16 March at the earliest). Is that the right reading, or is one day less enough?
  2. **Majorities (§ 15).** More than half of the votes cast; three quarters of the votes cast for statute changes, dissolution, merger or split, and change of legal form; abstentions do not count. Exactly half is not enough. Right? An unopposed election (one candidate for one place) is a Yes/No/Abstain question: the candidate is elected when more Yes than No are cast.
  3. **Who is left out.** The member who is the subject of an expulsion or honorary membership vote does not vote. Should board members also be left out of the vote on the discharge of the board (§ 13 (3))? The platform lets an admin leave out further members for one vote, but does not do it by itself.
  4. **How the board is elected (§ 9 (1)).** One election for the whole board, or separate elections for 1st chair, 2nd chair and deputies (question 4)?
  5. **The limit of secrecy.** Nobody using the platform, admins included, can see who voted what. Someone with access to the hosting's database itself while a vote is open could, with effort, match the moment a member voted with the moment a ballot appeared. Admin rights in the platform do not give this access; the hosting account does. The board accepts this, or tells Claude. The same access could also read the hidden transaction number InnoDB (the database engine) writes on every row: the voter row and the ballot row of one cast get the same number, so the two rows could be matched until they are deleted when the result is confirmed and the space is reused. No page, query or export of the platform shows this number. The nightly backup and the weekly copy leave out the voter and ballot rows, so the record of who voted never sits in a backup.
  6. **Quorum for dissolution (§ 14).** The statutes say dissolution needs three quarters of the members present. That is a minimum number present, separate from the three-quarter majority of the votes cast. The platform does not check it: it counts only the votes cast. Please look at it and decide how the chair makes sure of it (the result card shows "Ordinary members present and entitled").
  **Answered 21 December 2026** (recorded in `docs/DECISIONS.md`): 1 strict, 2 as built, 3 the board does not vote on its own discharge, 4 whole board first, then 1st and 2nd chair among the elected, the others deputies by votes, 5 accepted, 6 the chair checks the attendance from the result card and records it in the minutes. Claude added the tasks R8-35 to R8-38 for the differences.
  7. Type `/done R8-24`.
- **R8-25 Mailbox limit and database logs (about 15 minutes, an e-mail to all-inkl).**
  1. Confirm the sending limit of ERN's mailbox for ERN's own package (the forum figure is 1,000 e-mails per 10 minutes, then 10 minutes pause; see R1-45 above). The platform sends at most about 40 a minute.
  2. Ask all-inkl: "Does the MySQL/MariaDB server of our package keep a binary log or a general query log, and if so, for how long?" Tell Claude the answer. It matters for the secrecy of votes (R8-24, point 5).
  3. Type `/done R8-25`.
- **R8-26 The list of ordinary and extraordinary members (live only, after the cutover).** Real member data goes to the live site only.
  1. The board decides for every member: ordinary or extraordinary, and whether honorary (§ 4).
  2. Make a spreadsheet with three columns: `email`, `kind` (the word `ordinary` or `extraordinary`) and `honorary` (`yes` or `no`, best in every row; empty means not honorary, but Excel sometimes leaves empty cells at the end out, and the import then refuses the file). Use the e-mail addresses the members have on the platform. Save it as "CSV UTF-8" named exactly `membership-kinds.csv`. `docs/DEPLOY.md` ("Setting the kinds of membership") has the details.
  3. Put it with the live hosting's file manager into `ern-live/shared/storage/app/private/imports/`.
  4. GitHub, Actions, "Set kinds of membership", Run workflow, branch main, step "trial run", type `live`, approve. Read the numbers: they name rows, never people. Fix the rows it names and repeat until green.
  5. Step "import". The file is deleted from the server. Delete your own copy too.
  6. If the board's list is ready before the cutover, it can instead go into the member import file of R1-19 as the two extra columns `kind` and `honorary`.
  7. Never paste the list into Claude Code, a chat, an e-mail or GitHub. Type `/done R8-26`.
- **R8-17 PHP settings for profile photos (about 15 minutes, before R8-29).** **Checked on staging on 21 December 2026:** the System page shows all four PHP limits as "enough" (41M, 42M, 300, 256M). On live, check the same block once after its first upload. **Changed 21 December 2026:** the values come from the `.user.ini` that R4-38 ships (memory limit 256 MB, the most the Premium package allows); check them on the System page after that upload. After the R4-38 upload, wait 5 minutes and check the values on the System page, block "PHP limits" (all-inkl has no PHP setting in the customer area; the values come from `.user.ini`). For reference, what the platform needs: the upload limit (`upload_max_filesize`) at least 11 MB, the post limit (`post_max_size`) at least 12 MB (the signed minutes of an assembly may be 10 MB, R8-15) and the memory limit (`memory_limit`) at least 256 MB. A photo of 4,000 by 4,000 pixels needs about 150 MB while it is made small (the picture is held in memory three times: as decoded, as turned upright, and as the small copy), and a lower upload limit would show members a plain "too large" message for photos under 5 MB. Also check that the extensions `gd` and `exif` are switched on there (the upload tells you if one is missing).
- **R8-29 Release check with a trial vote (about two hours for the tester, 30 minutes for the board).**
  1. Start the upload to staging.
  2. Give the tester the admin role on staging, and set up two more staging accounts for them (an ordinary and an extraordinary member). Staging sends real e-mail: the tester uses e-mail addresses of their own and invented names.
  3. The tester works through `docs/checks/release-8.md` and sends you the filled-in sheet. Pass it to Claude. The check needs **two sittings**: an assembly can only be invited at least 15 days ahead (the day of sending does not count) and only started on its own date. So the first sitting prepares and invites, the second (on the assembly date you pick) runs the assembly. Before the first sitting, also set up the invented members the sheet names (D, E, F, G and I: invented names, ordinary members, "(example)" after their institutions, no real mailbox needed, e-mail addresses at the reserved domain example.org such as `member-d@example.org`), and one open membership application from an invented person (task 1 approves it). "Become a member" takes at most five applications an hour from one internet connection: do them in two rounds, or let some people apply from another connection (a phone without Wi-Fi).
  4. **Trial vote among the board:** each board member who takes part applies on staging with their own e-mail address (invented names are fine), and you approve them as ordinary members before the first sitting (approved later, they show on "Invite in writing" instead of getting the invitation). The trial vote takes place in the second sitting, on the assembly date, while the tester's assembly is in session: the tester runs one question and one election. Afterwards, look at the admin pages together: nobody should be able to tell who voted what. Tell Claude anything that felt unclear.
  5. Remove the board members' staging accounts afterwards with "End membership", if they want.
  6. Type `/done R8-29`.
- **R8-30 General Assembly on live.** After the cutover (R1-23), the release check, the privacy policy (R8-23) and the list of kinds (R8-26).
  1. Upload to live with its button on GitHub.
  2. Prepare the first assembly as a draft, then check on the admin overview that the line "members have no kind of membership set" is gone, or use the filter "Kind not set" on the member list and set the remaining ones by hand. (The line shows only while an assembly is a draft or invited.)
  3. Prepare the first real assembly early enough that the invitation goes out at least 15 days ahead (the platform refuses a later one, because the day of sending does not count); invite the members on the list "Invite in writing" by letter on the same day.
  4. Type `/done R8-30`.

## Decisions from the check of 25 December 2026 (R1-86)

- **"Report a Concern", before the site goes live.** The page now says: "The Ombudsperson shares your report with the ERN executive committee or with authorities only if you agree, or if the law requires it." Ask the Ombudsperson to confirm the sentence.
- **After the next upload to staging,** look at "About Us": the board of 2027, and four new names under "Former ERN Board Members". A list that somebody changed on staging is left as it is; then change it under Content, People.
- **Introduction, review, facts and video link of a conference** have no form yet. Needed by November 2027, before ERNC27 becomes a past conference.

## Decisions the board still owes

See section 7 of `docs/PRODUCTION_PLAN.md`.

## Release 6: Feeds and calendar

This release brings three things for members (the new journal articles, the esports press, and e-mails for saved searches) and a better events page for everyone. It needs the database on the live site first (R2-26), because new articles and the e-mails come from real entries.

The open questions at the top of release 6 in `docs/BACKLOG.md` are answered, and the release is built.

The press part reads the public news feeds of press websites. No member data goes to those websites. Staging may read the real public feeds: they hold only public headlines.

- **Questions 1 to 5** are answered (`docs/BACKLOG.md`, release 6). In short:
  1. An editor approves each press headline before members see it.
  2. New saved searches start with "Every week" (as in the mockup); older ones start with "No e-mail". The e-mail names the member's own search in the text, never in the subject line.
  3. The "Unsubscribe" link in the e-mail stops all saved-search e-mails of that member.
  4. The events page stays a list (with months, the visitor's own time and "Add to calendar"), no month grid.
  5. For the press, only headline, link, date, source and one category are kept: 12 months for shown headlines, 30 days for the others.
- **R6-15 Privacy policy for release 6 (about 30 minutes for you, plus the board).**
  1. When R6-14 is built, Claude gives you `docs/privacy-release-6.md`: a plain list of what this release stores, who sees it and when it is deleted.
  2. The board adds to the privacy policy: that members can get e-mails about their saved searches, how often, that the e-mail goes only to their own address and names their own searches, and that one click stops them without signing in; that the platform reads the public news feeds of the chosen press websites once a day and keeps only headlines with their links, dates and sources for 12 months; that opening a headline takes the member to that website, which then sees the visit; that the events page works out the visitor's own time in the browser only.
  3. The new sentences in `docs/privacy-policy-draft.md` carry the marker "[applies once release 6 is live]".
  4. Type `/done R6-15`. Must be done before release 6 goes live.
- **R6-16 The press sources and their terms (about one hour for the board, spread over a week).**
  1. The board chooses the press websites whose headlines members should see. The mockup names The Esports Radar and The Esports Advocate. At most ten. **Chosen 21 December 2026:** The Esports Advocate, to start (see step 3).
  2. For each, someone reads the website's terms of use, or asks the website by e-mail, whether showing its headlines with a link to the article is fine. Keep the answer in the ERN folder. If a website says no, leave it out.
  3. Find the address of each website's news feed (often the website's address followed by `/feed`, or a link called "RSS"). Open it in a browser: it should show a page of text starting with `<?xml`. Send Claude the two public addresses of each source (the feed and the website). They are not secrets. **Changed 21 December 2026:** start with The Esports Advocate only (`https://esportsadvocate.net/feed`, website `https://esportsadvocate.net`). Its terms allow quoting and linking; for keeping headlines in the platform, Tobi asks them by e-mail for written permission. The Esports Radar and Esports Pulse stay out until they give written permission. Step 4 (the editors) is still open.
  4. The board names the editors who check the headlines every day or two. They need the role "Editor".
  5. Type `/done R6-16`.
- **R6-17 The sending address and the mailbox limit (about 15 minutes in the all-inkl customer area).** **Done 21 December 2026:** SPF and DKIM valid (MXToolbox), the test e-mail is signed; DMARC policy "none" for now. The mailbox limit stays in the all-inkl ticket. **21 December 2026:** all-inkl signs mail sent from its mailboxes itself. Tobi sends the test e-mail from the System page and checks its headers for `dkim=pass` and `spf=pass`. The mailbox limit is still asked of all-inkl support (see "Questions for all-inkl support").
  1. Large mail services (Gmail, Outlook, Yahoo) show their own "Unsubscribe" button only for e-mails whose sending domain is checked with SPF and DKIM, and they may treat other e-mails as spam.
  2. In the all-inkl customer area, open the domain of the platform's sending address (for example `esportsresearch.net`) and check that DKIM is switched on and that an SPF entry exists. If you are unsure, ask all-inkl support: "Are SPF and DKIM set up for mail sent from <the mailbox> through your server?"
  3. If R8-25 has not done it yet, also ask for the sending limit of ERN's mailbox (the forum figure is 1,000 e-mails per 10 minutes). The platform sends at most about 80 e-mails a minute in all, and the saved-search e-mails wait while e-mails to all members or decisions are going out.
  4. Tell Claude what you found (these are not secrets). Type `/done R6-17`.
- **R6-20 Release check (two sittings a week apart, about one and a half hours for the tester in all).**
  1. Start the upload to staging with its button on GitHub.
  2. In the admin area on staging, give the tester the roles "Editor" and "Database Lead". The tester also needs a second account as a plain member (their own second e-mail address, an invented name). Staging sends real e-mail.
  3. An editor enters the press sources of R6-16 on staging and presses "Collect now" once.
  4. The tester works through `docs/checks/release-6.md` next to the mockup, on a computer and then on a phone. The first sitting saves two searches with "Every week"; during the week the tester as Database Lead publishes a few found articles; the second sitting, one week later, checks the e-mail and the "Unsubscribe" button. The tester sends you the filled-in sheet. Pass it to Claude.
  5. Read the e-mail text and the new wording that the hand-over notes list (in `docs/briefs/R6-*.md`) and tell Claude what to change, or that it is approved.
  6. Type `/done R6-20`.
- **R6-21 Going live (about 20 minutes, then a check a week later).** After going live, the board decides whether the DMARC policy of the domain goes from "none" to "quarantine" or "reject" (R6-17). After the cutover (R1-23), the database on live (R2-26), the release check, the privacy policy, R6-16 and R6-17.
  1. Upload to live with its button on GitHub (it ships the checked releases before it too).
  2. In the admin area on live, give the editors of R6-16 the role "Editor" if they do not have it.
  3. An editor opens Admin area, Content, Press, "Press sources", adds each source with its two addresses, and presses "Collect now". The next morning, the editor checks the first headlines ("Show to members" or "Leave out").
  4. Save one search with your own member account and set it to "Every week". A week later, check that the e-mail arrived, then try its "Unsubscribe" button: the search shows "No e-mail" afterwards.
  5. Type `/done R6-21`.

### Release 6 after the launch

- **Every day or two:** an editor checks the new headlines (Admin area, Content, Press). Headlines that nobody checks are deleted after 30 days and members never see them.
- **When a press source fails for three days:** the admin overview says so. Usually the website moved its feed; the editor finds the new address and corrects it. If the website stopped its feed, pause or remove the source.
- **When a website asks ERN to stop showing its headlines:** an editor removes the source. Its headlines leave the member area at once.
- **When a member says they still get saved-search e-mails after unsubscribing:** ask them to sign in and choose "No e-mail" for each search in their saved library, and tell Claude the date (never the member's address).
- **After a restore:** follow `docs/DEPLOY.md` (R6-10): before 05:30 UTC an editor checks the press sources and the list of headlines, because changes made after the backup date are lost.

## Release 9: Atlas of esports research

The atlas becomes a part of the platform, with the works of the literature database behind it. Both questions are answered.

- **The questions were answered on 24 December 2026.** Question 1: what an objection takes away. Question 2, as recommended:
  - Two or three people with the role "Database Lead" review the works, the unclear ones first.
- **R9-02 The export from the literature database (in your other chat; can start now).**
  1. Give that chat the section "Importing the literature database" of `docs/DEPLOY.md` and the two files `resources/atlas/topics.json` and `resources/atlas/map.json` (the allowed topics, themes, methods and countries). It makes four kinds of files: people, works (in parts of at most 5,000 rows), ERN abstracts, links.
  2. Ask it for these lists, for you and not for Claude Code: works without a year, works without an author, works without a venue, and works with an `http` address that has no `https` version. Works without a year or an author stay out until they are repaired.
  3. Ask it for one page on the sources: for each source (OpenAlex, Crossref, OpenAIRE, CiNii, DOAJ, Europe PMC, ERIC, HAL, DataCite, Semantic Scholar, arXiv, NVA), under which terms its data may be shown publicly, whether it must be named, and where that is written. If a source does not allow it, its works stay out or come from another source.
  4. **Has anybody objected to being named in the pre-alpha?** Look into the board's mailbox. Mark each of them in the people file with `yes` in the column `objected`. Do not send their names to Claude Code.
  5. Keep the files in the ERN folder. Never put them into Claude Code, GitHub or an e-mail: they hold real names.
  6. Tell Claude only the number of files and rows, the language codes in use, and the one page about the sources. Type `/done R9-02`.
- **R9-28 Privacy policy (about 45 minutes, plus the board).**
  1. Read `docs/privacy-release-9.md`. It is ready, with eleven points to decide. The draft of the policy (`docs/privacy-policy-draft.md`) already has the matching sentences, marked.
  2. The board adds to the policy: that the atlas names researchers from public sources, which ones, why, what is shown, how to object and what an objection changes.
  3. Someone with data protection experience answers two questions: Is ERN's interest in the atlas a sufficient reason to name people? Is it right that the name stays in the citation after an objection? Keep the written answer in the ERN folder, together with your confirmation of 24 December 2026 that the public notice is enough (`docs/privacy-release-9.md`, part 9, point 1).
  4. The pre-alpha already names people today. Ask the same person whether its short note is enough until then.
  5. Type `/done R9-28`. Claude then links the section "Researchers in the atlas" from the atlas page. This must be there before release 9 goes live.
- **R9-31 Import and release check on staging (about two hours, plus the tester).** Staging must be reachable again.
  1. Upload to staging.
  2. In the hosting's file manager, open `ern-next/shared/storage/app/private/imports/`. Place `literature-people.csv` there: the real one, with the column `objected` filled in for everybody who objected. On GitHub: Actions, "Import the literature database", staging, people, "trial run", then "import". The file is deleted afterwards.
  3. The same with works: rename the first part to `literature-works.csv`, trial run, import. Then the next part, until all are in. Then `literature-abstracts.csv`, then `literature-links.csv`. Wait for the green tick before each next start. On staging use a small invented abstracts file (ask Claude for it) and type the word `invented`: the abstracts there are invented, and no real person may end up under one. The real file goes to live only.
  4. If a trial run names rows, repair them in the other chat and start that file again. Tell Claude only the row numbers and the short reason.
  5. The next morning, open the System page: "Atlas: made on ..." with the number of works. It should be about 9,500: the 9,886 of the old atlas without its 364 ERN abstracts. On live the abstracts that are in the platform by then come on top.
  6. Someone who did not build it works through `docs/checks/release-9.md`. For part 5 you choose one person together and import the people file and the first part of the works a second time, each with a trial run first: keep copies, the server deletes the files after an import. Do **not** mark this person in your people file, or they will be missing on live too. Look at ten people you know yourself: are their works really theirs?
  7. Type `/done R9-31`.
- **R9-32 Going live (about one hour).** After the cutover (R1-23) and the database on live (R2-26).
  1. Give the people of question 2 the role "Database Lead".
  2. Look into the board's mailbox and the staging reports for new objections and add them to the people file.
  3. Upload to live, then the same imports as on staging, typing the word `live` each time. Do them on one afternoon.
  4. The next morning, open `/atlas`, look at each of the four questions, and check that nobody who objected is there.
  5. Type `/done R9-32`. Claude then closes the import, so that later files cannot publish unreviewed works.
- **R9-34 Forward the pre-alpha (15 minutes).**
  1. In the customer area, forward `atlas.esportsresearch.net` permanently (301) to `https://esportsresearch.net/atlas`. Forward every address of it to exactly this page. The part after `#` in shared addresses is kept by the browser.
  2. Test `https://atlas.esportsresearch.net/#theme-burnout`: the new atlas opens at Burnout.
  3. Then delete the files of the pre-alpha from the hosting, above all the folder `data`: it still names people who objected later.
  4. Type `/done R9-34`.

### Release 9 after the launch

- **Every week:** the Database Lead looks at the reports. Objections come first and are done within a few days, at the latest within one month. **After every objection, mark the person with `yes` in the column `objected` of your people file, the same day.** Then no later import can bring them back, also after a restore.
- **The review:** 20 works take about half an hour. The atlas shows how many are done.
- **After a restore:** the output says how many objections were applied again, how many found nobody, and how many people must be checked again. Follow "The atlas after a restore" in `docs/DEPLOY.md` before the next import.
- **A new export:** new works wait in the review list. People who objected stay out.
