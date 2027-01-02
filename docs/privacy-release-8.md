# What release 8 stores: a list for the board (R8-22)

Status: draft of 12 December 2026, written from the code and the notes of release 8 (`docs/DATA_MODEL.md`, `docs/DECISIONS.md` section 4, the build notes R8-01 to R8-21, R8-31 and R8-32). It is a plain list, not policy text. The board turns it into section 5 of the privacy policy and the lines on the photo, About Us and the export (R8-23). Release 8 is built but not live. No real personal data was used: the list describes kinds of data, never people.

How to read it: where a point could not be confirmed in the code or in the notes, it is marked **[not confirmed]**. A keeping period the board has not yet confirmed is marked **[proposed: the board confirms]**. Points the board must decide are collected in part 8. The matching sentences are in `docs/privacy-policy-draft.md` without a marker, because releases 1 to 6 and 8 go live together.

Who is meant in this list:

- **Member:** approved, membership not ended. **Ordinary member** and **extraordinary member** are the two kinds (statutes § 4). Only ordinary members vote and can be elected.
- **Leaving member:** a member who sent "End my membership" and whose account is not yet anonymized.
- **Former member:** the membership has ended and the account is anonymized.
- **Candidate:** an ordinary member added by an admin to an election.
- **Subject of a vote:** the member a vote is about (expulsion, honorary membership, making an extraordinary member ordinary).
- **Board member or volunteer on About Us:** a person shown on the public page "About Us", with or without a link to a member account.
- **Admin:** holds every right. Board members hold this role.
- **Editor:** may change the entries of About Us.
- **Visitor:** anyone who opens the public pages.

---

## 1. What is stored, per kind of person

### 1.1 Every member

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Kind of membership (`ordinary`, `extraordinary`, or empty, shown as "Not set") and the honorary mark | Only ordinary members vote or stand for election (§ 15 (4), § 9 (2)). The honorary mark is association data (§ 4 (3), (4)) | The member (profile, read only, and "Download my data"). Admins (member page, member list, export) | Never. Not in the directory either |
| Who sets them | Approval of an application, the board's list in a file (R8-02), the member import, the admin's card on the member page, a confirmed vote of the General Assembly (R8-16) | | |
| The switch "Send assembly invitations by post, not by e-mail" and the time it was last turned on | Proof that the member expressly excluded e-mail (§ 13 (4)) | The member and admins. Admins see the list "Invite in writing" | Never |
| Who sets the switch | The member under "My details", or an admin for a member who wrote a letter | | |
| The profile photo (400 by 400 pixels, JPEG) with the time it was saved | Optional. Shown next to the name inside the member area | The member. Signed-in members see it in the member directory and on the researcher page, only when the member is listed. The member overview shows the member's own photo | Only on About Us, and only with a linked entry and the switch "Show my photo on About Us" (off by default, has an effect only while linked) |
| The switch "Show my photo on About Us" | The member's own choice | The member and admins | Decides the public photo |
| Log lines (ids and action words only, no names, kept 2 years): `kind_set`, `honorary_set`, `honorary_removed`, `by_post_on`, `by_post_off`, `kinds_imported` | Proof of who changed what | Admins | Never |

How the photo is made: the server reads the upload with PHP (GD) and writes a new picture. The new JPEG has no location, camera or other hidden data. The file has a random name in a private folder, never the name from the member's computer. A member can change the photo 10 times an hour. The photo is deleted at once when the member removes or replaces it, and when the membership ends.

The board's list of kinds (R8-02) is a file with e-mail addresses, kinds and the honorary mark that Tobi puts on the server. It is read once and deleted after a successful run. A file that fails stays until the problem is fixed. **[not confirmed: where the board keeps its own copy of that file, outside the platform]**

### 1.2 At an assembly: attendance and the record of who voted

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Attendance row: the name and kind copied at check-in, the first check-in time, the leaving time, `added_by` (the admin who added the member, empty if the member checked in), `removed_by` (the admin who removed the member) | The minutes must name the members present and count them (§ 15 (6)) | Admins: the attendance page with kind and times, and the result sheet with times and the removed rows. Members after the assembly ended: names and numbers, no times, no removed rows | Never |
| Log lines `attendance_added`, `attendance_removed` (member id, assembly id, 2 years) | Proof of admin changes | Admins | Never |
| Who has voted in a vote (vote number and account, nothing else) | So nobody votes twice | Nobody. Admins see only "N of M have voted" | Never |
| Members left out of a vote (vote number and account) | Admins may leave out members (the subject of a vote is refused through the vote itself) | Admins | Never |

The "who has voted" rows and the left-out rows are deleted when the result is confirmed or the vote is canceled (part 3).

A leaving member (one who sent "End my membership") may read the assembly pages but cannot check in and cannot vote.

### 1.3 Subject of a vote

The vote stores `subject_user_id` (the member the vote is about). It is emptied when the membership ends. The wording of the vote is typed by an admin and usually names the member. It is part of the result that members read, and it is kept as long as the association exists. Honorary membership for a person who is not a member: the name is in the wording only (topic "General").

### 1.4 Candidates

| What | Why | Who sees it | Public? |
|---|---|---|---|
| The name copied when the candidate is added, the votes, the rank, the outcome (elected, tie, not elected). For an unopposed candidate (one person, one place) the Yes count is stored as the votes (R8-31) | The minutes name who was elected and the exact result (§ 15 (6)) | Signed-in members only. On the ballot only for members who may vote now, and only while the vote is open. In the result afterwards, for every member who can open the assembly page. Admins see candidates on the draft | Never. Not in any e-mail |
| The admin's tick "Accepted the election" and its time | § 15 (6) | Admins and, in the record, members | Never |
| Log lines `acceptance_set`, `acceptance_removed` (ids only, 2 years) | Proof | Admins | Never |

After "Update the board list" the elected people appear on About Us (1.5). That is the published result.

### 1.5 About Us entries (board and volunteers)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| A link to a member account (optional) | So name, institution and photo stay as the member keeps them | Editors and admins | The link itself is not shown. Its effects are |
| The name (a copy, refreshed from the account on every save) | | Everyone | Yes |
| Term from and term until | A board entry whose term has ended moves to "Former ERN Board Members" | Editors and admins | The years of a former board entry |
| The institution, read live from the member's profile while linked | | Everyone | Yes |
| The photo, only with the member's switch | | Everyone | Yes. A browser or cache may keep the photo up to 5 minutes after it is switched off or removed |
| A link to the researcher page | | Signed-in members, only when the member is listed | No |
| Log lines `linked`, `unlinked` (ids only, 2 years) and `board_updated` (admin and assembly, no names) | Proof | Editors and admins | Never |

A former board entry shows "<name>, Board member 2024 to 2026" with no institution, photo or link.

**Decided (12 December 2026, task R8-32):** a member linked to an entry is told on "My details" that name and institution are shown publicly: "You are on About Us: your name and institution are shown there publicly." The line shows only while About Us really shows the member (a volunteer entry, or a board entry whose term is open). It does not show for a former board member. This closes the earlier open point about the profile's Visibility text. What remains open for former board members is in part 8, point 3.

### 1.6 The assembly itself

Title, date and time with the time zone, format, place, video link (in the invitation and on the members' page, never on a public page), agenda, the four boxes naming statute topics, the board's words, the chair and minute taker (names typed by an admin), the signed minutes as a PDF (private folder, random name, the uploaded name is not kept), the times the assembly started and ended, and admin ids (`created_by`, `opened_by`, `closed_by`, `confirmed_by`, `applied_by`). Members see an assembly only from "invited" on. Drafts and canceled assemblies are never shown to members. Kept as long as the association exists.

### 1.7 Admins

Admin account numbers are kept in e-mails to all members (`created_by`, `sent_by`), votes, attendance (`added_by`, `removed_by`), the "make ordinary" result (`applied_by`) and the log lines. When an admin's own membership ends, these stay as numbers.

### 1.8 The member export

Release 8 adds the e-mail address, the kind, the honorary mark and the post switch to the member export, besides the earlier columns. Who is in it: members who are approved, not ended and have not sent "End my membership". The file is streamed to the admin and never stored on the server. Every export writes one log line `list_exported` (admin id and the number of rows, no name, no address). The page tells the admin: "The file holds e-mail addresses. Keep it on your own computer, do not forward it, and delete it when you are done, after 30 days at the latest." Admin only, with a fresh password check.

### 1.9 Visitors

Only About Us is public: names, roles and institutions of linked entries, photos with the member's switch, and the names and years of former board members. No candidate, result, attendance list or assembly is on any public page or feed. The overview lines of R8-21 read data and store nothing. R8-21 and the release 8 overview add nothing to this list.

---

## 2. E-mails sent and what they contain

- **E-mail to all members** (`MemberMailingMail`). It goes to every current member (approved, not ended, no "End my membership"; imported members who have not yet set a password are included). One recipient per e-mail, the bare address, sent at once and never queued. Content: the subject and text typed by the admin (Markdown, raw HTML is shown as text) and a fixed footer. No name, no greeting, no unsubscribe link, no token. The text is the admin's and may name people. It is kept with the mailing.
- **Test to me.** The same e-mail, once, to the admin's own address, with "[Test]" before the subject. 5 an hour per admin.
- **Invitation** (`AssemblyInvitation`). It goes to current members who have not switched on the post switch. Content: date and time with the zone, the place and/or the video link (on purpose, § 13 (5): the e-mail can be forwarded, so the board should use a waiting room or a passcode), the numbered agenda, one line naming the statute topics, the board's words, the sentence "Only ordinary members vote (statutes § 15). All members may attend and speak.", a sign-in link to the assembly page and the footer. Never in it: a vote, a result, a candidate, the member's kind of membership, another address, a password link.
- **No other e-mail** in release 8: none for kinds, check-in, votes, results, minutes, photos, About Us or the board list. The step "make ordinary" from a vote sends nothing.
- **What the platform keeps about sending:** no address list. It keeps the subject and text, the status, counts, times, the cursor (the number of the last member handled), the admin numbers, while a mailing is paused after a refused address the number of that member (`refused_user_id`, emptied when the mailing goes on, is stopped, the member is skipped or the membership of that member ends), and a list of members whose address could not be used. For an invitation the list also holds members who were left out because of the post switch at their turn (reason `by_post`). The pages show the names, never an address. Technical log on a failure: the mailing id, the member id, the error class and the numeric server code, never an address or an error text (technical log: 14 days).
- E-mails pass through ERN's mailbox at the hosting provider. **[not confirmed: whether the hosting keeps copies of sent mail and for how long; placeholder 7]**

---

## 3. Secret ballots: what is recorded, what can never be linked, and the limits

What is recorded:

- That a member voted in a vote (the "who has voted" row), until the result is confirmed or the vote is canceled.
- The ballot: the answer (yes, no, abstain) or the sorted candidate numbers, with a random id. No person, no time. Until the result is confirmed or the vote is canceled.
- The counts, for good (in the vote and per candidate). They are written when the vote is closed.

What is never recorded anywhere: what a member voted, linked to that member. There is no log line for casting a ballot. Nothing is written to the session, the cache, the jobs table, an address or an e-mail. A refused ballot is shown again from the page data, not from the session. While a vote is open, nobody sees counts per answer or candidate: admins see "N of M have voted", members see no count at all.

Never in a backup: the "who has voted" rows and the ballots (only the table structures are in the dump). The weekly encrypted copy leaves them out too.

The left-out rows (`assembly_vote_exclusions`) are not left out of the backups. They are in the nightly backup and in the weekly encrypted copy for up to 30 days. Only `assembly_voters` and `assembly_ballots` are skipped (`SKIP_ROWS` in `app/Backup/SqlDumper.php`). A restore deletes them for votes that were open or closed, as described below.

The log lines for votes, the assembly and mailings hold ids and counts only, never names, answers or addresses.

After a restore of a backup:

- A vote that was open in the backup is set to canceled, and its voter, ballot and exclusion rows are deleted. It must be held again.
- A vote that was closed in the backup and not yet confirmed is set to confirmed with the counts written at closing (no recount, because the ballots are not in the backup). `confirmed_by` stays empty.
- An invitation or e-mail that was going out is stopped.

**Limits of secrecy** (for R8-24 point 5 and R8-25):

- A person with direct access to the database server while a vote is open could watch rows appear and match the moment a member voted with the moment a ballot appeared.
- A binary log or query log at the hosting, if there is one, holds the two inserts next to each other. **[not confirmed: whether the hosting keeps such a log and for how long; asked in R8-25; new placeholder 30 in the policy draft]**
- The database engine (InnoDB) gives the voter row and the ballot row of one cast the same hidden transaction number. No query of the platform can read it, but a person with access to the database files could match the two rows until they are deleted and the space is reused.
- When very few people vote, or everybody votes the same way, the counts show how people voted. This is true of any secret vote.
- Admin rights in the platform give none of this access. The hosting account does.

"Download my data" has no line for votes (decided 9 December 2026), because the platform does not know how anyone voted.

---

## 4. How long things are kept

| What | Kept until |
|---|---|
| Who has voted, ballots | The result is confirmed, or the vote is canceled. Never in a backup |
| Members left out of a vote | The result is confirmed, or the vote is canceled. They are in the nightly backup and the weekly encrypted copy for up to 30 days |
| Assemblies, votes with their counts, candidates with names and counts, attendance with names, the signed minutes (PDF) | As long as the association exists (decided 9 December 2026), also after a member leaves |
| E-mails to all members (subject, text, counts) | 2 years after sending, or after creation for drafts and canceled ones (decided by Tobi on 26 December 2026) |
| Invitation mailings | As long as their assembly (decided by Tobi on 26 December 2026) |
| List of members an e-mail could not reach | General e-mail: 90 days after finishing. Invitation: 90 days after the assembly date. At once when the member's membership ends |
| Kind, honorary mark, post switch and its time | Until the membership ends |
| Photo and the About Us switch | Until the member removes or replaces the photo (the file is deleted at once), or the membership ends |
| About Us link, name copy, terms | The entry stays. A former board entry (name and years) has no end date (decided by Tobi on 26 December 2026) |
| Log lines of this release (`member_admin_log`, `content_log`) | 2 years |
| Technical log | 14 days |
| Counters for limits | Hours |
| Nightly database backups | 30 days. Photos and the minutes PDF are files and are not in them. The voter and ballot rows are left out |
| The hosting's own file backups | **[not confirmed: placeholder 6]** |

---

## 5. What people can do themselves

Members can:

- switch invitations by post on or off;
- add, replace or remove the photo (10 uploads an hour; removing has no limit);
- switch the photo on About Us on or off (only while linked);
- read their own kind of membership (not change it: they write to the board);
- check in and leave while the assembly is in session;
- vote once per vote (a vote cannot be changed);
- read the results and the record of the assembly, and download the signed minutes;
- use "Download my data": kind, honorary mark, post switch and its time, photo, the photo switch for About Us, and the assemblies attended with the times they came and left and whether an admin added them.

Members cannot:

- remove their name from an attendance list or from a result (the minutes need it, § 15 (6));
- see who voted what (nobody can);
- unsubscribe from e-mails to all members. For invitations they can choose post.

A leaving member reads the assembly pages and does not vote or check in.

Candidates have no self-service. An admin adds or removes them before the vote opens, and an admin records the acceptance.

---

## 6. When a membership ends (`AnonymizeMember`, also after a restore)

- Kind, honorary mark, post switch and its time, and the photo columns are cleared. The photo file is deleted.
- The member's rows in the list of unreachable addresses are deleted.
- Attendance, candidate and subject links are emptied. The copied names and the results stay.
- Linked board entries on About Us are unlinked. They keep the member's current name, lose the institution, and show no photo. An open board term ends that day. The former board entry (name and years) stays.
- A linked volunteer entry is removed from About Us (decided by Tobi on 12 December 2026). The content log keeps only the number of the entry.
- The "who has voted" rows of an open vote stay until its confirmation, so the counts match. Left-out rows stay until the same moment.
- Admin numbers in mailings, votes, attendance and logs stay as numbers.

---

## 7. Outside services

None new. The photo is cleaned on our own server with PHP (GD, exif). The hosting provider (all-inkl) holds the database, the photo and minutes files, and relays every e-mail.

---

## 8. Open points for the board

**Answered by Tobi on 26 December 2026: points 1, 3 and 7.** The answers are in `docs/DECISIONS.md` ("Sixteen privacy answers") and in the policy draft. The board confirms the whole text once at the end.

1. **Keeping periods for e-mails to all members (2 years) and for invitations (as long as their assembly).** Proposed in the safe direction. Confirm in R8-23 step 3.
2. **The limit of secrecy and the hosting's database logs.** Confirm the wording of the paragraph "Limits of secrecy" after R8-24 point 5 and R8-25.
3. **Former board members keep name and years with no end date.** Confirm, and decide what happens if a former board member asks to be removed. The draft says the name and years stay as part of the association's history (marked for the board to confirm). The profile of a former board member says nothing about this (question (a) in the R8-32 build note, for R8-29).
4. **The text admins type into e-mails to all members** is kept 2 years and may name people. Decide whether the board wants a rule for what may be typed there.
5. **Where the signed original of the minutes is kept**, and that the board keeps its own copy. The PDF is not in the backups, so after a restore members read "The signed minutes follow." until it is uploaded again (new placeholder 31 in the policy draft).
6. **Postal addresses for members who chose post.** The platform holds none: the board writes the letters from its own records (placeholder 13).
7. **The member export holds e-mail addresses and lives on admins' computers.** Decide who may have it and when it is deleted.
8. **The board's list of kinds** (the file used once, R8-26): where the board keeps its own copy and for how long.
