# What release 4 stores: a list for the board (R4-23)

Status: draft of 13 December 2026, written from the notes of release 4, checked against the code where possible (`docs/DATA_MODEL.md` "Release 4: Conference pages", `docs/DECISIONS.md` sections 2 and 4, the build notes R4-01 to R4-06, R4-09 to R4-16, R4-18 to R4-21, R4-32, R4-34 and R4-35, and the answers of Tobi of 12 and 13 December 2026). It is a plain list, not policy text. The board turns it into the new section 8 of the privacy policy (R4-24). Release 4 is not live. No real personal data was used: the list describes kinds of data, never people.

Not built yet when this list was written, so described as planned and marked **[planned]**. All of them are built since 22 December 2026: the import of accepted abstracts (R4-08, with its program places in R4-17), the program in the visitor's own time (R4-33), the redirect of the old book addresses (R4-36) and the upcoming-conference tabs of R4-22. The matching sentences are in `docs/privacy-policy-draft.md` without a marker, because releases 1 to 6 and 8 go live together.

How to read it: where a point could not be confirmed in the code or in the notes, it is marked **[not confirmed]**. A keeping period the board has not yet confirmed is marked **[proposed: the board confirms]**. Points the board must decide are collected in part 8.

Who is meant in this list:

- **Author:** a person named in the byline or the author list of an abstract, as printed in a Book of Abstracts. Not necessarily a member.
- **Presenter:** a person who gave a talk that was recorded. Usually also an author.
- **Keynote speaker or moderator:** a person named in the "speaker line" of a program item that has no abstract.
- **Member:** approved, membership not ended. Only members have an agenda in their account and can claim an abstract.
- **Conference team:** members who hold the conference team role (the ERN conference committee), and admins. They run the Conference tab.
- **Admin:** holds every right. Board members hold this role.
- **Sponsor:** a company or organization shown on the Sponsors tab.
- **Visitor:** anyone who opens the public pages, with or without an account.

---

## 1. What is stored, per kind of person

### 1.1 Authors (abstracts as printed in a Book of Abstracts)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Names of the authors and the byline with their institutions ("Authors as printed"), as in the book. The author list (up to 30 names) is also used for "More by this author" and related talks | An abstract page shows what the book prints | The conference team (editor, list) and, once published, every visitor | Yes, once the conference team has published the abstract. A draft, a hidden abstract and an abstract of a draft conference answer 404 |
| The abstract itself: title, format, sections of text, keywords, references, the page in the book, the place in the book | The archive of a conference | As above | Yes, as above |
| The reference number of the old site's export (`ref`, only for imported abstracts) | So a second import skips an abstract that is already there | Not shown on any page | No |
| A DOI in a reference is matched against the research database when the page is shown | A link to the database entry | Visitors see the link | Nothing is stored about the match |
| Log lines `created`, `edited`, `published`, `hidden`, `deleted` (kind `abstract`, ids only, no title or name) | Proof of who changed what | Admins | Never |

Where the data comes from. The ERNC26 book (65 entries) and the accepted ERNC27 abstracts come from the current site's export, through one import that runs on the live site only, started by Tobi (decided 12 December 2026, **[planned]**, part 3). Other abstracts are typed in by the conference team. Seeders and tests use invented abstracts only, and the real abstracts never reach staging.

What is never stored: an e-mail address of an author or presenter, a review, an abstract that was not accepted. No e-mail is sent to authors by this release. **[not confirmed: the abstract editor does not check free text for e-mail addresses. If a book prints addresses, they are shown exactly as printed (decided 12 December 2026, part 8 point 1). An address typed into a byline or a section by hand would be shown too]**

The two ERNC26 talks named in `docs/DECISIONS.md` section 3 have abstract pages as printed in the book, but never a recording, a transcript or a teaching unit link (1.2).

How an author asks for a correction or removal. The platform has no form for it. The author writes to the conference team (the address in the settings is `ernc@esportsresearch.net`, the one the registration and sponsor pages already name).

- **Correction:** the conference team edits the abstract in the Conference tab. The change shows at once.
- **Removal from the site:** the conference team presses "Hide". The page, its place in the program and the keyword and author links disappear from the conference pages at once. Nothing is deleted (decided 12 December 2026).
- **Deleting the record:** an admin can delete the abstract, after the fresh password check. Its page, its place in the program, its recording link, its agreement history and the agenda rows and author claims that point to it are removed with it.
- **The published PDF stays.** The Book of Abstracts as a file is the record of what was published (decided 12 December 2026). It is a public document, served from our server. A hidden or deleted abstract is not removed from it. The books of ERNC21 and ERNC22 print the authors' e-mail addresses; they are shown as printed (Tobi, 21 December 2026), and an address is taken out of the PDF on request (decided by Tobi on 26 December 2026). The books of ERNC24, ERNC25 and ERNC26 print none. There was no ERNC23.

### 1.2 Presenters: recording, transcript and the record of their agreement

| What | Why | Who sees it | Public? |
|---|---|---|---|
| The recording: provider (YouTube or Twitch) and the video code, length in minutes. Never a free web address | A talk's page can play its recording | Conference team. Visitors only when the agreement is ticked | Yes, only with the agreement (below) |
| The transcript: the spoken words of the presenter and of anyone who spoke in the recording (questions), as lines with times, and whether a person has checked it | The text of the talk, searchable on the page | As above | Yes, only with the agreement |
| "The recording is in preparation" | A note on the page | As above | Only with the agreement. A talk without it shows nothing about a video, not even this note |
| The agreement: "The presenters agreed that this recording is shown", where ("At registration" or "In writing") and the date | Question 2, answered 12 December 2026. Without it no recording and no transcript is shown | Conference team and admins | Never |
| The history of the agreement, one row for each change (agreed with place and date, or withdrawn), and the number of the team member who saved it. No name, no e-mail address | Proof of how the agreement came about | Conference team and admins on the abstract editor ("Earlier agreements", newest first). Never visitors, never exported | Never |
| Log lines `edited` and `agreement` (ids only) | Proof | Admins | Never |

Rules:

- **Unticking** takes the recording and its transcript off the page at once. The link, transcript, place and date stay stored so the box can be ticked again, and the history keeps every earlier agreement.
- **The two withheld talks** can never be saved with a recording, a transcript, "in preparation", an agreement or its source and date. The database refuses it and the page checks again each time it is built.
- **The agreement itself** is given outside the platform: for ERNC26, Tobi confirms from the board's records that the presenters of the talks on the ERN YouTube channel agreed; for ERNC27, the host's registration terms or a short form at the conference say it (question 2). The platform stores only that it was given, how, and when. They are kept in the ERN folder as long as the content is online, then 3 years (decided by Tobi on 26 December 2026).
- **A video on YouTube or Twitch stays there** until it is taken down there, whatever the platform shows. Taking the recording off the platform does not remove the video from the provider. The teaching rule (the policy, section 7) is the model: ERN takes it down on the same day. The same holds for conference recordings (decided by Tobi on 26 December 2026).
- **A teaching unit can link to its abstract** and the abstract to the unit (R4-21), only when both are public and neither title is withheld.

### 1.3 Keynote speakers and moderators (the speaker line)

An item without an abstract (a keynote, a panel, a break) has a title and an optional "speaker line": the name of the keynote speaker or moderator, typed by the conference team. It is public with the published program. It never goes into a calendar file. The program editor says "Shown with the item. Public." **[not confirmed: the platform stores no record that the person agreed to be named. The conference team's contact with the speaker is outside the platform. Part 8 point 5]**

### 1.4 Members: the personal agenda

| What | Why | Who sees it | Public? |
|---|---|---|---|
| For each talk or program item the member added: the account, the program slot, the time it was added | The member's own plan ("My agenda", the tile "Talks in my agenda", the clash notice, the calendar file) | Only the member. Never the conference team, never an admin, never in a log line or an e-mail | Never |

Limits and rules:

- At most 200 per member and conference. The member adds and removes talks with the plus button.
- The agenda of a conference closes 90 days after its last day (decided 13 December 2026): no buttons, no "My agenda", no tile after that.
- "Download my data" has the section `conference_agenda`: conference name, title of the talk or item, start time (UTC) and when it was added. Never an id, a room or an author.
- Nothing is written to any log. The daily job `ern:delete-old-agendas` prints only a number.
- After a restore of a backup, a talk removed after the backup date is back and one added after it is gone (`docs/DEPLOY.md`). The daily deletion runs again with the restore.

### 1.5 Members: claiming an abstract as the author

| What | Why | Who sees it | Public? |
|---|---|---|---|
| The member's claim: which author of which abstract ("Author 2: <name as printed>"), the optional note to the team (at most 500 characters), the status (waiting, confirmed, not confirmed), the reason if not confirmed, the times | So a member can link an abstract to the researcher page (R4-35). No matching by name | The member (on the abstract and under "My details") and the conference team. Never other members | No |
| The link that follows a confirmed claim: on the abstract page the author's name is followed by "Researcher page: <name>" | Finds the member's researcher page | Signed-in members only, and only when the member is listed in the directory. A guest sees plain names | Not to visitors without an account |
| On the researcher page: the section "Abstracts and talks" | Lists the member's confirmed abstracts | Signed-in members who can open the researcher page, only for a member who is listed | Not to visitors |
| Log lines `confirmed` and `refused` (kind `abstract_claim`, the claim id only) | Proof of the decision | Admins | Never |

Rules:

- The link is never stored. It is worked out on every page from the confirmed claim, the member's listing in the directory, the abstract being public and the author name still standing at the claimed position. Unlisting the profile, hiding the abstract or reordering the author list removes the link at once.
- **No e-mail about a claim, ever** (decided 12 December 2026).
- A claim stays until the member withdraws it or the membership ends. A refused claim is deleted 90 days after the decision. The note is emptied when the team decides.
- A team member never decides on their own claim.
- "Download my data" has `abstract_claims`: conference, abstract title, author as listed, note, status, reason, claimed and decided times. Never an id, never who decided.
- After a restore, a claim withdrawn after the backup can be back. The conference team checks "Author claims" (`docs/DEPLOY.md`).

### 1.6 Sponsors (company data and the agreement date)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Name, level (Host, Partner, Main sponsor, Sponsors, Supporters), link, order | The Sponsors tab, the band, the level Main sponsor on the start page | Conference team and admins. Visitors only while "Show on the site" is ticked | Yes, only while shown |
| The logo, as a new PNG at most 800 by 400 pixels (the server draws it again: no hidden data, no original file name). Kept on the private disk under a random name | Shown on the pages | As above | Yes, only while shown, served by our own server without a cookie |
| The day the sponsor agreed to be shown (`agreed_on`) | "Show on the site" cannot be ticked without it, and a future day is refused | Conference team and admins | Never |
| Log lines (kind `sponsor`, ids only): `created`, `edited`, `deleted`, `agreement`, `published`, `hidden` | Proof | Admins | Never |

Not stored: a contact person, an address, a contract, the agreement itself. The agreement (an e-mail is enough, R4-25) stays outside the platform. It is kept in the ERN folder as long as the content is online, then 3 years (decided by Tobi on 26 December 2026).

Sponsors of past conferences stay on that conference's pages as a record, never on the start page or a new conference (decided 12 December 2026). The conference team removes a sponsor (the logo file goes with it) or unticks "Show on the site" at any time. A sponsor is a company or an organization. **[not confirmed: if a sponsor is a person or a sole trader, the name is personal data. The platform does not tell them apart]**

### 1.7 Registration (nothing stored)

Registration and payment happen at the host (for ERNC27: NC State University), on the host's page. The Registration tab stores nothing about any person. The button is a plain link that opens the host's page in a new tab; the host's privacy policy applies from then on. Until the launch, ERNC27 registration stays linked from the current site.

### 1.8 Conference team and admins

Their account numbers are in the log lines of the Conference tab (kinds `conference`, `abstract`, `program`, `sponsor`, `abstract_claim`), in the history of the presenters' agreement (`changed_by`), and nowhere else in this release. No names, titles or texts are in a log line. When such a member's membership ends, the number in the agreement history is emptied (`unlink`); the log lines keep the number (2 years).

### 1.9 Visitors

| What | Where | Sent to ERN? |
|---|---|---|
| The visitor's own agenda: slot numbers per conference (at most 200 per conference), written only when the visitor presses a plus. Key `ern.agenda.v1` in the browser's local storage. It is not a cookie. The note on the page: "It is kept in this browser. Sign in to keep it in your account." | Only in the visitor's browser | No. Only by "Move the N talks saved in this browser into your account" (a signed-in member, not logged) and by "Add my agenda to my calendar" (the slot numbers of one conference, once, not stored, not logged, not cached) |
| The calendar file of the agenda | Made on request and downloaded. Titles, times, rooms and links of public slots. **No author, no speaker line, no name, no e-mail address**, no calendar name, not a feed | The visitor's numbers are in the request body only |
| The program in the visitor's own time **[planned, R4-33]** | The browser works it out from its own time zone and adds "(19:25 your time)". Nothing is stored, nothing is sent | No |
| Search words and filters: the abstract search, keyword and day filters, the transcript search (`?tq=`) | Part of the web address | Not stored and not logged by the platform. Same as the rest of the site |
| The session cookie | The one cookie of the site. The sponsor logo address and the Book of Abstracts file answer without a session and without a cookie | n/a |

Agenda lists of closed conferences stay in the visitor's browser until the visitor clears the site's data. The site never writes without a press, so it does not remove them (R4-15). They hold slot numbers only.

---

## 2. E-mails sent and what they contain

None. Release 4 sends no e-mail: not about an author claim, not about times or rooms, not to authors or presenters. The platform stores no e-mail address of an author or presenter. The conference team tells presenters what changed, outside the platform.

---

## 3. The import of accepted abstracts [planned, R4-08]

Decided on 12 December 2026 (question 1). Not built when this list was written. The plan:

- **What goes in:** one spreadsheet per conference that Tobi prepares from the export of the current site, with only the accepted abstracts and only the columns printed in a Book of Abstracts. The layout is written in `docs/DEPLOY.md` by R4-08 (waiting for R4-07).
- **What never goes in:** an e-mail address, a review, an abstract that was not accepted. The import refuses the whole file when it has a column it does not know, before any row is read, and says only the column number.
- **Where it runs:** on the live site only, started by Tobi on GitHub, with a trial run first. It never runs on staging. The file is on the server only until the import has succeeded and is deleted right afterwards. The trial run keeps it. The output holds counts and row numbers only, never a title or a name. One log line `conference` / `imported` with no actor.
- **What it makes:** drafts. The conference team checks them and publishes. A second file only adds abstracts whose reference number is new and never overwrites a correction.
- **Outside the platform:** the export and the prepared spreadsheet are on Tobi's computer. **[not confirmed: where and how long Tobi keeps the export with its e-mail addresses and reviews, which is the old site's data. Part 8 point 7]**
- The file is not in the repository and not in a log.

---

## 4. How long things are kept

| What | Kept until |
|---|---|
| A member's agenda rows | The member removes a talk; the slot or its abstract is deleted; the membership ends; or 90 days after the conference's last day (daily job, also after a restore) |
| A visitor's agenda | Never on the server. In the browser until the visitor clears the site's data |
| Slot numbers in a request for a calendar file | Not kept. Made, sent, forgotten |
| Abstracts (names, institutions, text), with the recording link, the transcript and the agreement record | With the conference's archive, no end date (decided by Tobi on 26 December 2026). Hidden at once on request. Deleted by an admin on request |
| The agreement (source and date) | As long as the abstract exists, also after the box is unticked (proof) |
| The history of the agreement | As long as the abstract exists. Deleted with it. The number of the team member is emptied when that membership ends |
| An author claim | Waiting or confirmed: until the member removes it, the abstract is deleted or the membership ends. Refused: 90 days after the decision. The note is emptied at the decision |
| Program (rooms, sessions, slots, speaker lines) | With the conference's archive. Removed by the conference team |
| Sponsors and their logos | With the conference's archive. Removed by the conference team (the file goes with the row) |
| The Book of Abstracts file | Until the conference team removes it. The original is kept in the ERN folder |
| The import file | Deleted by the import right after it succeeded |
| Log lines of this release (`content_log`) | 2 years |
| Nightly database backups | 30 days. They hold abstracts, agendas, claims, agreements and sponsors, so deleted data stays in them for up to 30 more days. Logo files and book files are not in them |
| The hosting's own file backups | **[not confirmed: placeholder 6]** |

---

## 5. What people can do themselves

Members can:

- add and remove talks in their agenda, and see only their own;
- download the calendar file of their agenda;
- move the talks saved in this browser into their account;
- claim an abstract, withdraw the claim, remove the link, and remove a refused claim to claim again;
- use "Download my data" for `conference_agenda` and `abstract_claims`;
- end the membership: the agenda and the claims are deleted (part 6).

Visitors can:

- keep an agenda in their browser, and delete it by clearing the site's data;
- download a calendar file made from the talks in their browser without any account;
- choose whether to start a YouTube or Twitch player ("Play here").

Authors and presenters (members or not) cannot change or remove anything themselves. They write to the conference team (1.1). Presenters can withdraw their agreement the same way: the conference team unticks the box and the recording and transcript leave the page at once. Sponsors write to the conference team, which unticks "Show on the site" or removes them.

---

## 6. When a membership ends (`AnonymizeMember`, also after a restore)

- The member's agenda rows are deleted.
- The member's author claims are deleted, so their links on abstract pages and the section on the researcher page go.
- The number in the history of the presenters' agreement is emptied (the row stays).
- Log lines keep the account number.
- An abstract where the member is an author keeps the author's name as printed. It is the record of a publication and is not linked to the account.

---

## 7. Outside services

- **YouTube or Twitch, only after "Play here".** A recording is stored as a video code only. Nothing from YouTube or Twitch loads when a page opens. When the visitor presses "Play here" on an abstract page, the player loads from `www.youtube-nocookie.com` (YouTube) or `player.twitch.tv` (Twitch), the provider receives the visitor's internet address and browser details, and sets its own cookies. The page says so next to the button: "The player comes from YouTube. It loads only when you start it, and YouTube then sets its own cookies." Without scripts, "Watch on YouTube" or "Watch on Twitch" opens the video in a new tab. These are the same two frames the teaching library uses and the only outside frames the site allows. Data may be processed in the USA (policy section 13).
- **Public streams ("Watch online").** A session may link a public stream (YouTube, Twitch or the ERN Live page, https only, a meeting link is refused). It is a plain link: the visitor's click opens it in a new tab. Nothing loads before.
- **The host's registration page, sponsors' websites.** Plain links that open in a new tab. The sponsor link carries `rel="noopener noreferrer sponsored"`. The visitor's browser contacts those sites only on a click. Sponsor logos come from our own server, never from the sponsor.
- **The Book of Abstracts viewer.** The page draws the PDF with our own copy of Mozilla's pdf.js, served from our server (version 5.4.624). It loads only on the "Book as PDF" tab. Nothing is sent to Mozilla or anyone else. "Open the PDF" opens the file in the browser's own viewer.
- **The hosting provider (all-inkl).** Holds the database, the logos, the book files and the backups. It keeps no access logs for the site (checked on 8 December 2026). Its own backup period is still to be asked (R1-05, placeholder 6).
- **Anything else the code sends.** Nothing: no analytics, no outside fonts or scripts, no outside spam check, no AI service in this release, no e-mail.

---

## 8. Open points for the board

**Answered by Tobi on 26 December 2026: points 1 to 6, 8 and 11.** The answers are in `docs/DECISIONS.md` ("Sixteen privacy answers") and in the policy draft. The board confirms the whole text once at the end.

1. **Books that print e-mail addresses.** The books are shown exactly as printed (decided 12 December 2026). Tobi checks whether any book prints authors' e-mail addresses in R4-27 (about 20 minutes, with the upload limits). If one does: the PDF shows them, the platform's abstract pages do not (the import refuses an e-mail column), and a hand-typed byline could. Decide whether to keep the PDF as printed, and what to do for an address that someone asks to have removed.
2. **An author asks to be taken out of a published book.** Hiding the abstract page does not change the PDF (decided 12 December 2026). Decide who answers such a request, in what time, and whether a book may ever be replaced by a version without a name. The policy draft says the PDF stays as the record, marked for the board to confirm.
3. **Where the proof of the presenters' agreement is kept.** The platform stores that it was given, how and when. The board's records for ERNC26 and the host's registration terms or a short form for ERNC27 are outside the platform. Decide where they are kept, by whom, and for how long. Check that the host's registration terms really say that recordings are shown with the presenter's name, and that the sentence works for online presenters.
4. **A recording on YouTube or Twitch after a withdrawal.** Unticking removes it from the platform at once, but the video stays on the provider until it is taken down there. The teaching part promises "ERN takes it down on the same day". Decide whether the same promise is made for conference recordings, and who does it.
5. **Keynote speakers and moderators.** Their name is public in the program. The platform stores no proof that they agreed. Decide whether the board wants one (a tick box and a date, as for presenters) or leaves it to the conference team's contact with them.
6. **Where the sponsors' agreements are kept.** The platform stores the day only. The e-mail of each sponsor stays outside. Decide where and for how long. If a sponsor is a person, the name is personal data: decide whether that case needs its own line.
7. **The export from the old site.** It holds e-mail addresses, reviews and abstracts that were not accepted. It lives on Tobi's computer until the import files are made. Decide where it is kept afterwards and for how long. The ERNC26 and ERNC27 spreadsheets (only accepted abstracts, no e-mail address) are deleted from the server by the import.
8. **No end date for abstracts.** Names and institutions of authors stay as long as the conference archive stays, also after the author leaves ERN or was never a member. Confirm, with the legal basis in section 12 of the policy (legitimate interest in the archive of the conference, Art. 6 (1) (f)).
9. **Backups and a restore.** Done in R4-37 (decided by Tobi on 13 December 2026). The platform keeps a small record outside the database (`abstracts-YYYY-MM.txt`, lines of a time, the abstract's number and creation time, and one word: withdrawn, agreed, hidden, shown or deleted; no name, no title). After a restore, an agreement that was unticked, an abstract that was hidden and an abstract that an admin deleted after the backup are applied again before the site comes back, unless the last change of that abstract was to tick the agreement or to publish it again. The restore never ticks and never publishes: what was given after the backup date is lost and the conference team does it again. The files are deleted 45 days after their month ends and are in the encrypted weekly copy. The lines are pseudonymous (the number points to the authors through the database). A sponsor unticked after the backup shows again: that stays a manual check in `docs/DEPLOY.md`. A backup older than 45 days prints a warning telling the conference team to check by hand.
10. **Search engines.** The conference pages are public pages. **[not confirmed: whether they are indexed. The code sets no special instruction for abstract pages that was found.]** Decide whether authors should be told on the abstract page that it is public.
11. **Who may correct.** The conference team edits and hides. Admins delete. Decide who in the board answers the address `ernc@esportsresearch.net` for these requests and how fast, and whether the privacy policy names that address for them.
12. **Hosting items still open from earlier lists:** the hosting's own backup period (placeholder 6) and a processing agreement with the hosting. **[not confirmed]**
