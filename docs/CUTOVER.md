# The move to the new platform (R1-23)

For Tobi. Go through it from top to bottom and tick each line. Every step says where, what to do, what you see, and what to do if you see something else. Claude has no access to the hosting, the domain or the live site. It helps with what you copy out of a log.

Three rules for the whole time:

- **Real member data goes to live only.** Never to staging, GitHub or a chat.
- **Passwords and keys** stay in the hosting's file manager, in GitHub's protected settings and on the USB sticks. Never in a chat.
- **If a step does not show what is written here, stop.** Until step 27 nothing is lost by waiting: the old website runs as before.

The names of the menus at all-inkl may differ a little from the words here. They were not checked.

## Names used here

| Name | Meaning |
|---|---|
| Old website | The WordPress site, folder `/esportsresearch.net/` at the hosting |
| Staging | The test site `next.esportsresearch.net`, folder `ern-next` |
| Live | The new platform with real data, folder `ern-live` (new) |
| `live.esportsresearch.net` | A temporary address for live, until the domain moves |

**Where another document says `ern-next` for live, read `ern-live`.** Some messages of an upload also say `ern-next` when they mean live. Both sites are on the same server: if live got the folder `ern-next`, it would overwrite staging.

## Before you choose the day

| Date | What |
|---|---|
| Before 4 January 2027 | The call on the old website says that the deadline is the end of the day anywhere on Earth, and that revised abstracts go to ernc@esportsresearch.net |
| 5 January 2027, 13:00 German time | Close the old form at this time or later. The call ends at 12:59 |
| 15 March 2027 | ERNC27 decisions, made by hand or on the old website |
| 28 March 2027 | The clocks change. Do not move in this week |
| 31 March 2027 | Revised abstracts by e-mail. The move does not have to wait for them |
| 3 April 2027 | Registration opens at NC State |

**No move before every ERNC27 decision is sent and the submissions of ERNC26 and ERNC27 are exported.**

**The day: Tuesday, 13 April 2027, in the morning** (decided by Tobi on 26 December 2026), with two free days after it. If the release checks or the privacy policy are not finished by then, take a later Tuesday or Wednesday.

### Questions to answer first

| # | Question | Recommendation |
|---|---|---|
| 1 | The first upload to live brings everything at once: conferences, database, teaching, member area, General Assembly. There is no switch per release. Finish all release checks and the whole privacy policy first, or hide unfinished areas? | Finish them first. If time is short, Claude builds a task that hides an area. **Answered 24 December 2026: finish everything first** |
| 2 | Folder `ern-live` and the address `live.esportsresearch.net`, open to anybody for about a week? | **Answered 24 December 2026: yes** |
| 3 | Which day? | **Answered 26 December 2026: Tuesday, 13 April 2027** |
| 4 | Invitations on the same day or the next morning? | **Answered 24 December 2026: the next morning,** after the first night's backup |
| 5 | Who is the second admin, the second keeper of the backup key, and the helper on the day? | **Planned 24 December 2026: the second chair of the board for all three.** They still have to agree |
| 6 | What do the forms of the old website store: applications, concern reports, reviews? | **Partly answered 26 December 2026:** the submissions are stored in WordPress. The membership applications are not in WordPress: "Become a Member" leads to a Google form. Still open: the concern form (page `/concern/`). See "The old website". **Concern reports are opened by the Ombudsperson only** |
| 7 | How long is the copy of the old website kept, by whom, and encrypted? | **Answered 26 December 2026:** public pages without a limit. Personal data encrypted, only what is needed, kept by Tobi until 9 February 2028 (90 days after ERNC27 ends), then deleted. The board confirms the date |
| 8 | What happens to applications that are open on the old website on the day? | **Answered 24 December 2026: decide them before the export.** Later ones apply again |
| 9 | Build the open tasks R1-46, R1-50 and R1-51 before the move, as the architecture review advises? | Done, all three are built |
| 10 | One platform mailbox for staging and live? | **Answered 24 December 2026: yes for now,** and no large e-mails from staging |

## Weeks before

- [ ] **1. Release checks.** R1-22 is done, with the internet address check on the System page. The checks of the other releases are done, or you know what is missing (question 1).
- [ ] **2. Privacy policy.** The board has approved it and a person with experience in data protection has read it. It covers everything that is public on the first day. Claude puts it into `database/seeders/content/privacy.md`. Until then, the upload to live refuses with "The privacy policy is still the placeholder."
- [x] **3. Page list of the old website.** Done on 22 December 2026 from its public page list: `docs/old-site-addresses.txt`. Every page has an answer on the platform. If a page is added to the old website before the move, tell Claude.
- [x] **4. The old news posts.** Done on 22 December 2026: 68 of the 69 are on the platform with their full texts (R1-71). One post of 9 July 2020 stays off, decided by Tobi. Its old address ends at "Page not found". If a post is added to the old website before the move, tell Claude. The pictures were left out: say which ones ERN may use (list in `docs/briefs/R1-71.md`).
- [ ] **5. Ticket to all-inkl** with the questions in `docs/HUMAN_TODO.md`.
- [ ] **6. The helper** does one upload to staging and one restore on staging, with `docs/DEPLOY.md` only. They need a GitHub account that may write to the repository. You approve each run, that is the only thing you do. If they get stuck, the document is improved, not the helper.
- [ ] **7. The rehearsal** at the end of this document.
- [ ] **8. GitHub settings.** Tick the list "4. GitHub settings" in `docs/DEPLOY.md` again. If one differs, do not upload and tell Claude.
- [ ] **9. A new SSH key for live.** On your Mac, in the Terminal: `ssh-keygen -t ed25519 -f ~/.ssh/ern_live`. Press Enter twice when it asks for a passphrase. Store the content of `ern_live.pub` at all-inkl, next to the key for staging. Test: `ssh -i ~/.ssh/ern_live -o IdentitiesOnly=yes -o BatchMode=yes USER@HOST "echo GEHT"` with your own user and host. You see `GEHT`. If you see "Host key verification failed." instead, your Mac does not know the server yet: run the command once without `-o BatchMode=yes`, compare the fingerprint with the one all-inkl names, type `yes`, and run the test again.
- [ ] **10. GitHub, Settings, Environments, `live`.** You are the required reviewer, and only the branch main is allowed.

  | Kind | Name | Value |
  |---|---|---|
  | Secret | `SSH_HOST`, `SSH_USER`, `SSH_HOST_FINGERPRINT` | The same as for staging |
  | Secret | `SSH_PRIVATE_KEY` | The content of the file `ern_live` |
  | Secret | `DEPLOY_PATH` | `/www/htdocs/alsob/ern-live` |
  | Variable | `PHP_BIN` | `php85` |
  | Variable | `SITE_URL` | `https://live.esportsresearch.net` (changes in step 30) |
  | Variable | `MAIN_DOMAIN_PROBE_URL` | `https://alsob.de/ern-live` |

- [ ] **11. At all-inkl:** a **new** database. The subdomain `live.esportsresearch.net` with the folder `ern-live/current/public`, a certificate, forced HTTPS and PHP 8.5. No directory password on `ern-live`. Web statistics not public. If all-inkl has put its own page `index.htm` into `ern-live/current/public`, delete that one file.
- [ ] **12. Protect the settings first, then write them.** Nothing blocks this folder before the first upload, so do it in this order:
  1. Create the folder `ern-live/shared` and in it a file `.htaccess` with the single line `Require all denied`.
  2. Put a harmless file `test.txt` next to it and open `https://alsob.de/ern-live/shared/test.txt`. You see "Forbidden". If you see the text of the file, stop and tell Claude.
  3. Delete `test.txt`. Only now create the file `ern-live/shared/.env`, a copy of `.env.staging.example`, readable for the owner only (600):

  | Line | Value |
  |---|---|
  | `APP_ENV` | `production` |
  | `APP_DEBUG` | `false` |
  | `APP_URL` | `https://esportsresearch.net` (already now) |
  | `ERN_TEMPORARY_HOST` | `live.esportsresearch.net`, without `https://`. A new line. Without it the site answers "400" at the temporary address and step 14 ends red. It stays until step 42, because the way back needs it |
  | `APP_KEY`, `ERN_ERASURE_KEY` | Leave empty. The first upload makes them |
  | `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The **new** database |
  | `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | The platform mailbox |
  | `ERN_CONCERN_ADDRESS` | The address of the Ombudsperson |
  | `ERN_SCHEDULE_TOKEN` | A new one from `openssl rand -hex 32`, not the one of staging |
  | `ERN_PHP_CLI` | `/usr/bin/php85` |
  | `ERN_API_CONTACT_EMAIL`, `OPENALEX_API_KEY` | As in `docs/HUMAN_TODO.md`, R2-21 |
  | The four `ERN_BACKUP_` lines | Step 13 |

  All other lines stay as they are. `SEED_PASSWORD` must not be there.

  **Now compare the line `DB_DATABASE` in `ern-live/shared/.env` and `ern-next/shared/.env`. The two must differ.** No program checks this. If they are the same, live would write real member data into the test site's database.
- [ ] **13. The key for the encrypted backup copy,** as in `docs/DEPLOY.md`, "Encrypted copy off-site". The public line and the three Koofr values go into the file of step 12. The private file goes to two people on USB sticks, then delete it from the computer. Remove the test values and the test key of staging, then run "Deploy to staging" once so that this takes effect.

## The week before

- [ ] **14. GitHub, Actions, "Deploy to live".** Type `live`, then approve under "Review deployments". You see "Loaded the site content (first upload only)." and "Checks passed." On a second try the first sentence may be missing, that is right.
  - "Not ready to go live": repair the points it lists and start again.
  - "is a real folder with files in it": look into `ern-live/current/public`. If only the hosting's own `index.htm` is in it, delete that file and start again. If anything else is there, ask Claude first.
- [ ] **15. "Create the first admin",** site `live`. Open `https://live.esportsresearch.net`, use "Forgot your password?", set up the second factor and keep the eight codes. **Until step 29, share this address with the helpers only, and send nothing from Teaching, Submissions or General Assembly:** the links in those e-mails already point to `esportsresearch.net`, which is still the old website.
- [ ] **16. The second admin** applies with "Become a Member". You approve, give the role, and they set up their second factor.
- [ ] **17. Copy `ERN_ERASURE_KEY` and `APP_KEY`** from `ern-live/shared/.env` in the file manager to the offline place of the two key keepers. Without the first one, a restore stops.
- [ ] **18. The scheduled job** at all-inkl, every minute: `https://live.esportsresearch.net/system/run-schedule/` followed by the token of step 12. Leave the e-mail address empty.
- [ ] **19. Admin area, System.** Wait five minutes. "Last scheduled run" is recent, "Database clock: UTC. This is right.", all PHP limits "enough", the fingerprint of the backup key is the one you noted. The red line "No encrypted backup copy has reached the off-site storage yet" is normal until step 22. Press "Send me a test e-mail".
- [ ] **20. The protection test** in `docs/DEPLOY.md`, by hand, with `https://alsob.de/ern-live/`. Nothing may open. If anything opens, stop and tell Claude.
- [ ] **21. Content on live.** The Books of Abstracts of ERNC21, 22, 24, 25 and 26 (Admin area, Conference, "Book"). Read the ERNC27 call once: no link to the old form or to a file of the old website.
- [ ] **22. The next morning.** The System page shows last night's backup and a time next to "Sent off-site". The file is in Koofr.
- [ ] **23. "Deploy to live" a second time.** It says "Saved the database first". Then "Restore a backup", site `live`, file `latest`, once. This is the last chance to practice it without member data.
- [ ] **24. Tell the board and the Ombudsperson** the day, and that a test report will come.
- [ ] **25. Save the old website.** Export the submissions of ERNC26 and ERNC27. Make a full copy of its files and its database. Read the section "The old website" first. **Download the copy directly. Never leave a database file or a zip in a folder on the server:** such a file can often be opened by anybody who guesses its name. Look afterwards that none is left.

## The day

Start about 09:00. **No upload on this day.**

- [ ] **26. A last look at `live.esportsresearch.net`.** The site opens and last night's backup is there. **Write down the full name of that backup:** in the hosting's file manager, folder `ern-live/shared/storage/app/backups`, the newest file that begins with `db-`. You need it for the way back. **If anything is red, do not move today.**
- [ ] **27. Old website:** close the application form (the Google form behind "Become a Member": in Google Forms, stop accepting responses) with a sentence that it opens again tomorrow. On the next day the new platform takes the applications, so the Google form stays closed for good. Export the member list. If it is kept inside the old WordPress, do it now: its admin pages cannot be opened after step 29.
- [ ] **28. Write down how the domain is set today:** folder, **PHP version**, HTTPS. Take a picture of the screen, also of the DNS page. You need this for the way back. **Also write down every subdomain of `esportsresearch.net` and its folder.** `2027.esportsresearch.net` is in use for the ERNC27 call. Today it forwards to `https://esportsresearch.net/ernc27_cfa/`, and the new platform leads that address to the ERNC27 page. So it keeps working if the forwarding stays as it is. If another subdomain points into the folder of the old website, ask Claude before the day.
- [ ] **29. Move the domain.** In the settings of `esportsresearch.net`: folder `ern-live/current/public` and PHP 8.5. HTTPS stays forced. **Change nothing else**, see "E-mail". Open the site in a private window.
  - An error page: check the PHP version first.
  - Still the old website after 15 minutes: check the folder.
  - Not solved after 30 minutes: take the way back.
- [ ] **30. Two addresses follow.** In the scheduled job, replace `live.esportsresearch.net` with `esportsresearch.net`. On GitHub, environment `live`, change `SITE_URL` to `https://esportsresearch.net`.

### The first hour

- [ ] **31.** Home page, News, Conferences, About Us, Imprint, Privacy Policy: on a computer and on a phone.
- [ ] **32.** Sign in again (the address is new). System: "Last scheduled run" is not older than two minutes.
- [ ] **33.** Open every old address in the table below. `/submission/` says "The call is closed." Then `https://www.esportsresearch.net/conference/`: it leads to `https://esportsresearch.net/conferences` without a warning about the certificate.
- [ ] **34.** The test e-mail. "Forgot your password?" with your own account. One test application, then decline it. One test report with "Report a Concern", and the Ombudsperson says that it came.
- [ ] **35.** Send an e-mail from outside to board@ and one to ernc@. Both arrive.
- [ ] **36. Protect the old website** with a directory password on `/esportsresearch.net/`. Otherwise it can still be opened through `alsob.de`.
- [ ] **37. The members.** Only if 31 to 35 are fine. The file goes into `ern-live/shared/storage/app/private/imports/` (create the folder `imports` first if it is not there). Then "Import members" as in `docs/DEPLOY.md`: first the step "trial run", until it is green, then "import". Look that the file is gone from the server. Delete your own copy.

## The days after

- [ ] **38. The next morning:** last night's backup is there. Then "Import members", step "send invitations", batch 25. Ask one member whether the link opens. Then 50 per hour until it says that every imported member has an invitation.
- [ ] **39. Every day of the first week:** the System page, "Needs attention", and what members write.
- [ ] **40. Delete the dates of birth** from the old member list, wherever it is kept. Look at the answers of the Google form for applications and the table behind it too. Claude suggests deleting both once the import is checked; the board decides.
- [ ] **41. After 14 days, decide:** does the old website go for good? See "The old website".
- [ ] **42. Then:** remove the line `ERN_TEMPORARY_HOST` from `ern-live/shared/.env` and run "Deploy to live" once, so that this takes effect. Then look at the scheduled job in the customer area: it must call the new address (step 30). If it still calls `live.`, change it first. Otherwise neither backups nor e-mails run afterwards, and nobody notices. After that, remove the address `live.esportsresearch.net`. **Only the address, never the folder `ern-live`:** that folder is the live site. The next steps of the releases follow: R8-26, R2-26, R3-31, R4-31, R5-28, R6-21, R8-30, and for the atlas R9-32 and R9-34. Leave two weeks between them.

## The way back

| When | What you do | What happens to the data |
|---|---|---|
| Before step 29 | After step 27: open the application form of the old website again. Before that: nothing | Nothing |
| After 29, before the members are imported | At all-inkl: the folder and the PHP version of step 28. The scheduled job and `SITE_URL` back to `live.esportsresearch.net`. Take the password off the old folder (step 36) and open the application form again | New applications stay on live. Read them at `live.esportsresearch.net/admin` |
| After the import, before the first invitation | The same. To take the members off live: "Restore a backup" with the **name you wrote down in step 26**, not `latest`. The next morning, `latest` already holds the members | What was entered after that backup is only in the safety copy |
| **After the first invitation** | **Do not go back to the old website.** Members have chosen passwords. Repair the platform: "Go back to the previous version", or "Restore a backup" made **after** the import. **Never restore a backup from before the import now, and never import again:** a member's invitation could then open another member's account. Ask Claude first | After a restore, members who chose a password after that backup choose a new one with "Forgot your password?", and "send invitations" is run again. If going back to the old website cannot be avoided: nothing flows back into WordPress, and the links in the invitations do not work. Do not delete the live database |
| After the old website is deleted | There is no way back | Only the copy is left |

- "Go back to the previous version" changes the version of the platform, not the domain.
- Keep the certificate of the old website. Browsers remember for a year that this address uses HTTPS.
- Concern reports are e-mails and are not touched by any of this.

## Old addresses

Each one leads to its new page in one step. With `http://` or `www.` in front, one more step.

| Old address | New page |
|---|---|
| `/conference/` | `/conferences` |
| `/getinvolved/` | `/get-involved` |
| `/concern/` | `/report-a-concern` |
| `/lectures/` | `/teaching` |
| `/submission/` | `/conferences/ernc27/submit` |
| `/ernc21-summary/`, and 22, 24, 25 | `/conferences/ernc21`, and so on |
| `/about-us/` | `/about` |
| `/codeofconduct/` | `/code-of-conduct` |
| `/podcast-the-esport-research-report/` | `/podcast` |
| `/registration/` | `/conferences` |
| `/ernc26_cfa/`, `/ernc26-summary/` | `/conferences/ernc26` |
| `/ernc27_cfa/` | `/conferences/ernc27` |
| `/conferences/`, `/imprint/` | The page of the same name, no step |
| The 68 news posts, `/year/month/day/name/` | `/news/name` |
| `/feed/` | `/feed/news.xml` |
| `/wp-content/uploads/2026/02/ERNC21-Book-of-Abstracts.pdf` | `/conferences/ernc21/book.pdf` |
| `/wp-content/uploads/2026/02/ERNC22-Book-of-Abstracts.pdf` | `/conferences/ernc22/book.pdf` |
| `/wp-content/uploads/2026/02/ERNC24-Book-of-Abstracts.pdf` | `/conferences/ernc24/book.pdf` |
| `/wp-content/uploads/2026/02/Book-of-Abstracts_ERNC25_FINAL.pdf` | `/conferences/ernc25/book.pdf` |
| `/wp-content/uploads/2026/09/ERNC26-Book-of-Abstracts.pdf` | `/conferences/ernc26/book.pdf` |

The two Word templates of the ERNC27 call lead nowhere, on purpose. `papers.esportsresearch.net` stays as it is until R2-26. The lists by category, tag and author end at "Page not found".

## E-mail: do not touch

The domain, the mailboxes and both sites are in the same all-inkl account, so the move is a change of a **folder**. It is not a change of DNS. **If all-inkl asks you for a DNS change, stop.**

Never change or delete: the domain itself, the mailboxes and forwards (board@, ernc@, the Ombudsperson's address, the platform mailbox), the MX, SPF, DKIM and DMARC lines, and the subdomains `next`, `papers` and `2027`. Compare the DNS page with your picture of step 28 afterwards.

## The old website

Decided so far:

- A full copy of the site and its database is kept in the ERN folder, and the submissions are exported first.
- The old website stays ready for two weeks, behind a password.
- ERN keeps no dates of birth, postal addresses or phone numbers of members.

- The copy with personal data is encrypted, kept by Tobi and deleted on 9 February 2028. The board confirms this date.

Not decided: what the concern form stores (question 6). A full copy of the database may hold dates of birth or concern reports that the privacy policy says ERN does not have. Answer this before step 25. Claude never sees this data.

**How to find out, without opening an entry:** sign in to the old WordPress as an admin and read only the names in the menu on the left. Is there one for concerns or reports? Do not open it. Tell Claude the names of the menu entries, never what is in them. If there is none, the form most likely only sends an e-mail: ask whoever built the old website, or the Ombudsperson whether they get the reports by e-mail.

## The rehearsal

On staging, with invented data, one or two weeks before:

- [ ] "Deploy to staging". Write down how long it takes from the button to "Checks passed."
- [ ] "Go back to the previous version", then upload again.
- [ ] "Restore a backup" with `latest`. Write down how long it takes.
- [ ] **The switch itself.** Make a folder with one invented page and give it the directory password. Set the folder of `next.esportsresearch.net` to it and see the page. Set it back to `ern-next/current/public`. Change the PHP version once and back.
- [ ] Open the old addresses of the table with `next.esportsresearch.net` in front. The addresses of the five Books of Abstracts show "Page not found" there: the files are not on staging. That is not a fault.
- [ ] Read steps 26 to 37 aloud with the helper, each with the place where you click.

The member import cannot be practiced on staging. It refuses there on purpose. Its rehearsal is the trial run on live.
