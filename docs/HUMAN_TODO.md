# What waits for Tobi

Everything in the build that only you can do. Each point belongs to a task in `docs/BACKLOG.md`. When you have done one, tell Claude Code: `/done <task>`.

Never type a password, a key or anything from the real member list into Claude Code. Passwords go into the `.env` file on the server and into GitHub's secrets. Claude reads neither.

## Every run: merge the pull request

When a run ends, Claude gives you a link to a pull request on GitHub. Wait for the green tick of the automatic test run, read the summary, press "Merge". If the tick is red, tell Claude: it repairs it.

## Once, after R0-03: protect the main branch

Claude tells you the three clicks in the hand-over note. Afterwards nothing can reach main without a green test run.

## R0-09 Prepare the hosting (about 45 minutes)

Before you start, type `/next` in Claude Code. Claude then walks you through these steps one at a time and waits for you after each one. You never type a password into the chat.

In the all-inkl.com customer area (KAS):

1. **Look before you build.** Note which folder the main domain `esportsresearch.net` points to, for example `/` or `/wordpress/`. Tell Claude the folder name (it is not a secret). Claude needs it to make sure that the new site's private files can never be opened through the main domain.
2. **Create the subdomain** `next.esportsresearch.net`. Set its folder to `ern-next/current/public`. If the customer area creates these folders by itself, leave them: the first upload replaces them.
3. **Switch on SSL** for the subdomain (Let's Encrypt), and tick "force HTTPS" (SSL erzwingen), so that every visit is encrypted. Set the PHP version of the subdomain to 8.3 or newer. Tell Claude which version you set.
4. **Create a new MySQL database.** Note its name, user and password for step 8. Tell Claude the MySQL version that the customer area shows (not a secret).
5. **Create a mailbox for outgoing mail**, for example `platform@esportsresearch.net`. Note its password, the mail server name the customer area shows for it (something like `w0123456.kasserver.com`), and the login name it shows for the mailbox (something like `m0123456`, or the address itself), for step 8.
6. **Check SSH access** in the customer area: your Premium package includes it. Note the SSH host name and user name. Claude explains how to make the key pair for uploads when you reach this step, and how to store its public half at the hosting. You carry it out yourself. The private half goes nowhere except into GitHub's secrets in R0-10.
7. **Protect the whole `ern-next` folder** (create it first, if step 2 did not) with a directory password (Verzeichnisschutz), not only the subdomain's folder. Then the staging site is not public, and the protection survives every upload. Give the user name and password to the people who test, never to Claude.
8. **Create the settings file**, only after step 7, so that it is protected from the first moment. On the server, create the folder `ern-next/shared` and in it the file `.env`, as a copy of `.env.staging.example` from the repository. Fill in only these lines, with the hosting's file manager or a file transfer program:
   - `APP_URL=https://next.esportsresearch.net`
   - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from step 4
   - `MAIL_HOST` (the mail server name), `MAIL_USERNAME` (the login name of the mailbox), `MAIL_PASSWORD`, and `MAIL_FROM_ADDRESS` (the mailbox address) from step 5

   Leave `APP_KEY` empty: the first upload creates it on the server by itself.

   A Mac does not let you save a file whose name starts with a dot. Create the file directly in the hosting's file manager (WebFTP), or upload it as `env.txt` and rename it there to `.env`.

When you are done, type `/done R0-09`. The secrets for GitHub follow in R0-10, once Claude has written `docs/DEPLOY.md` with their names.

## R0-10 First upload to staging

1. On GitHub, set up the two environments `staging` and `live`, with yourself as the required reviewer for `live`. Store the five secrets and the variables in them, exactly as `docs/DEPLOY.md` ("Once: set up GitHub") describes. This is the only place they are typed in. Never into a chat.
2. On GitHub, open "Actions", choose "Deploy to staging", press "Run workflow". Green means it worked. If it is red, copy the lines that start with `STOPPED:` to Claude. The log contains no passwords.

## R0-11 Hosting test

Everything is described in `docs/DEPLOY.md`:
1. Enter the scheduled job (cron) at the hosting ("Scheduled jobs").
2. Create the first admin with its button on GitHub, set its password with "Forgot your password?", and sign in ("Creating the first admin").
3. On the page "System" in the admin area, send yourself the test e-mail ("Test e-mail").

Check that it arrived and that the page "System" in the admin area shows a scheduled job that ran in the last hour. If one of these fails, tell Claude what you saw. If it cannot be fixed, the production plan names the alternative.

## R0-13 Architecture review (optional, 20 minutes)

Switch the model to Fable 5.2 with `/model`, then type `/review-architecture`. Read the answer. Switch back to Sonnet.

## Release 1

- **R1-05 Privacy policy.** The text has to come from the board. It must also say that members keep the city from their application, seen only by the member and the admins, and that nightly backups of the database are kept for 30 days (so deleted data stays in them for up to 30 more days). Until then the page says that it is being prepared, and the platform must not go live.
- **R1-17 Concern form.** Get the Ombudsperson's agreement and the address the form sends to. The address goes into the server's `.env`.
- **R1-19 Member import.** Export the current member list. Place the file on the server yourself, with the hosting's file manager. Start the import with its button on GitHub, first as a trial run. The file never touches the repository or the chat.
- **R1-22 Release check.** You, or better someone who did not build it, click through staging next to the mockup, on a computer and on a phone.
- **R1-23 Cutover.** After the ERNC27 decisions are out. Claude gives you the checklist.

## Release 2

Before Claude starts this release, answer the five open questions at the top of release 2 in `docs/BACKLOG.md`. A short "yes, as recommended" is enough. Claude can build most of the release without the answers; tasks that need an answer wait for it.

- **R2-05 Export from papers.esportsresearch.net (about 20 minutes).**
  1. Sign in to the old database site and look for an export (often called "Export", "Download" or "Backup"). Choose a spreadsheet file (CSV) if offered, otherwise BibTeX or RIS.
  2. Save the file on your computer. Open it and check that it holds only publication details: titles, authors, years, journals, DOIs, topics. If it also holds e-mail addresses, names of people who entered the records, or private notes, tell Claude which columns those are (only the column names) so the import can leave them out, or remove those columns before you go on.
  3. Tell Claude the file type and the first line of the file, the one with the column names. Nothing else from the file. Keep the file safe; you place it on the server in R2-25.
  4. Type `/done R2-05`.
- **R2-21 Settings for the article search and the article check (about 30 minutes).**
  1. **Contact address.** Crossref, OpenAlex and PubMed ask automated programs for a contact address, so they can write if something goes wrong. Use a shared address of ERN, for example `database@esportsresearch.net`, not a personal one. It is sent with every request. If it does not exist yet, create it as a forwarding address in the customer area.
  2. **Anthropic key (only if your answer to question 5 is yes).** In the Anthropic console, under ERN's organization, create one key named "ERN staging" and later one named "ERN live". Set a monthly spending limit, for example 10 US dollars. Copy the key straight into the file in the next step. Never paste it into Claude Code, a chat, an e-mail or GitHub.
  3. **OpenAlex.** If Claude reports in R2-15 that OpenAlex now needs a free key, register for it with the contact address from step 1.
  4. In the hosting's file manager, open `ern-next/shared/.env` and add these lines with your values: `ERN_API_CONTACT_EMAIL=...`, and if you have them `ANTHROPIC_API_KEY=...`, `OPENALEX_API_KEY=...`. Save.
  5. Start the upload to staging once more with its button on GitHub, because the platform reads these settings during an upload.
  6. Next morning, open the Database tab in the admin area. It shows when each source was last searched and whether the article check is on. Type `/done R2-21`.
- **R2-22 Privacy policy.** Claude gives you a plain list of what the database part stores, for how long and who sees it. The board adds it to the privacy policy: members' saved publications and searches (seen only by the member, deleted when removed or with the account, included in "Download my data"); if question 2 is yes, the list a visitor keeps in their own browser after pressing "Save" (never sent to ERN unless they move it into their account); problem reports (stored without name or address, deleted 30 days after they are dealt with); and that titles and abstracts of public articles, never member data, are sent to Anthropic for the article check. Done before the live upload of release 2. Type `/done R2-22`.
- **R2-25 Release check.**
  1. With the hosting's file manager, place the export from R2-05 into `ern-next/shared/storage/app/private/imports/`.
  2. On GitHub, open "Actions", choose "Import publications", environment `staging`, leave "Trial run" ticked, press "Run workflow". Read the counts. If they look right, run it again without "Trial run". The workflow deletes the file afterwards.
  3. Start the upload to staging. Then someone who did not build it works through `docs/checks/release-2.md`.
- **R2-26 Database on live.** After the cutover (R1-23) and the release check. Follow the steps Claude writes into `docs/DEPLOY.md`: upload to live, put the settings of R2-21 into the live `.env` (with the live key), run "Import publications" on live (trial run first). If your answer to question 1 is yes, set up a forwarding in the customer area from `papers.esportsresearch.net` to `https://esportsresearch.net/database`.

## Decisions the board still owes

See section 7 of `docs/PRODUCTION_PLAN.md`.
