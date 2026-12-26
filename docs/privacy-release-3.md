# What the teaching part stores: a list for the board (R3-27)

Status: draft of 9 December 2026, written from the code and the notes of release 3. It is a plain list, not policy text. The board turns it into text for the privacy policy and approves the three permission texts in part 6.

How to read it: where a point could not be confirmed in the code, it is marked **[not confirmed]**. Points the board must decide are collected in part 7.

Who is meant in this list:

- **Guest proposer:** someone without an ERN account who sends a lecture proposal.
- **Member proposer:** a signed-in member who sends a proposal.
- **Speaker added by hand:** a speaker whom the lecture team enters itself (for example the selected speakers of 2027, because the form is first used for the 2028 call).
- **Lecture team:** members who hold the "Lecture team" role, and admins. They run the Teaching tab.
- **Visitor:** anyone who opens the public teaching pages.

"Speaker" below means any of the first three.

---

## 1. What is stored, per kind of person

### 1.1 Guest proposer

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Name and e-mail address | To contact the speaker and to send the private link | The speaker (with the private link) and the lecture team | The name becomes public only when the lecture is listed in the published program (see 1.5) |
| The proposal: title, short description, intended students, format and length, what students can do afterwards | To review the proposal | The speaker and the lecture team | Title, description and level become public only with the published program |
| Expertise, availability, time zone (free text), materials offered, support wished | To plan and review | The speaker and the lecture team | Never |
| Which autumn series the proposal belongs to, the date it was sent, its step and outcome | To run the review | The speaker (as status) and the lecture team | Never |
| A coded form of the private link (the link itself is not kept) | So the private link finds the proposal | Nobody can read it | Never |
| Feedback that the lecture team writes | To tell the speaker what the team thinks | The speaker (in "My lectures") and the lecture team. Never sent by e-mail | Never |
| The lecture team's internal notes and the name of the "ERN owner" of the proposal | Internal work | The lecture team only. Never shown to the speaker | Never |

Not stored: the internet address of the sender, browser details, the hidden spam-trap field. The proposal form has no CAPTCHA and uses no outside spam service.

The form tells the sender: "We use your details only for this proposal." and links to the privacy policy.

### 1.2 Member proposer

Everything in 1.1, and in addition:

- The proposal is linked to the member's account. The name and e-mail address of the account are copied into the proposal at that moment (the name is cut to 150 characters). Later changes to the account do not change the copy.
- The member sees their own proposals in "My lectures" after signing in, without the private link. The private link works as well.
- The member's proposals are part of "Download my data" (part 4).
- A signed-in account without the member role (for example a team-only account) proposes as a guest.

### 1.3 Speaker added by hand by the lecture team

Everything in 1.1, entered by a member of the lecture team: the lecture texts, the speaker's name and e-mail address, expertise, availability and time zone, and the step the proposal starts at (Proposed, Selected or Scheduled). The form has a required box "The speaker agreed that name, title and description are published."; the time it was ticked is stored with the proposal. The proposal is marked "added by hand" and is never linked to a member account, even when the speaker is a member.

Two points the board should see:

- **Data about the person is stored before the person is told.** The e-mail "Your lecture on the ERN platform" is the first notice (only if the team ticks "Send the speaker the link now"; if not, the speaker is told when the team makes a private link later).
- **The name, title and description can become public** when the lecture team publishes the program (1.5). For a speaker added by hand, the lecture team must tick a box saying that the speaker agreed. The platform stores the time of the tick and does not publish such a speaker without it. A speaker who sends the form agrees by sending it; the form does not yet say so in plain words **[open: a sentence on the form, for the board]** (see part 7, point 1).

### 1.4 Speaker after "Scheduled": permissions and materials

From the step "Scheduled", a speaker can give permissions and send materials in "My lectures".

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Three permission answers (yes or no each), with the date, the version of the permission text, and the date of the last withdrawal | Proof that the speaker agreed | The speaker and the lecture team | The effects are public (recording shown, slides in the package), the record is not |
| Slides file (PDF, PowerPoint or OpenDocument, at most 25 MB). Only possible after "The slides may be shared in the teaching package" is ticked. The name of the file on the speaker's computer is not stored | For the lecture team to check, and for the teaching package if the board and speaker agree | The lecture team (downloads it to check it). Not scanned for viruses | Not by itself. Only after the lecture team accepts it into a teaching unit and publishes the unit, and only if sharing is allowed |
| Three texts: reading list, two questions to prepare, an idea for the activity (each at most 3,000 characters), each with the time it was saved | Material for the teaching unit | The speaker and the lecture team | Not by itself. The lecture team works them into the unit by hand. They are never published automatically |
| The time the speaker pressed "Submit changes for review", and the time the team accepted them | Work flow | The speaker and the lecture team | Never |

### 1.5 What becomes public, and after which step

| Public item | Where | Only after |
|---|---|---|
| Date and topic of each lecture of a series | Teaching page, lecture pages, events list, calendar file | The lecture team presses "Publish the series". No person is named at this point |
| Speaker's name (no institution), title, description and level of a lecture | Teaching page (program) and the lecture page | The lecture team presses "Publish the program". Until then, "My lectures" says the lecture is "not public yet". Later changes to the proposal stay private until the next publication |
| The speaker's name is never in the events list and never in a calendar file | | (decided 8 December 2026) |
| Teaching unit: title, speaker line (names and institutions as the lecture team types them), topic, level, recording, chapters, transcript (the speaker's spoken words), readings, class plans | Unit page, teaching package, single files | The speaker has given "The recording and its transcript may be shown and linked", and the lecture team has published the unit. Without that permission a unit is never public |
| The speaker's slides | Package and single file | The same, plus "The slides may be shared in the teaching package", plus an uploaded and accepted slides file |

Early removal: if a speaker withdraws, or the team sets the outcome "Withdrawn" or "Canceled", the lecture leaves the public program at once (decided by Claude in the safe direction, waiting for Tobi's confirmation: `docs/DECISIONS.md` section 4). Deleting a proposal also clears the public copy of lectures that are still ahead. Past lectures keep their public copy.

### 1.6 Lecture team members

- Their role (member or admin account) decides what they see: every proposal with its contact details, texts, feedback, notes, materials and slides.
- Their account number (not the name) is stored in the record of teaching actions as "who did it", for 2 years (part 3). Feedback keeps the account number of the author, shown only in the admin area. The "ERN owner" of a proposal is one of them.
- The lecture team gets no e-mail from the platform about proposals. It sees what waits for it on the admin overview.
- When an account is deleted, these account numbers are emptied. The proposal keeps its own copy of the speaker's name and address.

### 1.7 Visitors of the teaching pages

- No account, no tracking, no analytics, no outside fonts or scripts. Only the session cookie that every page of the site sets.
- The pages of units, the library, the course guide and the lecture pages are the same for guests, members and the lecture team.
- Library filters and the transcript search send their words in the web address (topic, level, search words). The platform does not store or log them. [The hosting keeps no access logs: checked by Tobi on 8 December 2026.]
- Downloads (single files and the zip) are built on request. A short-lived file made for the zip is deleted afterwards. Nothing is recorded about who downloaded what.
- The page of a private link (My lectures) is never stored by the browser, never indexed by search engines, and sends no referrer to other sites. The private link is not kept in the session table either.

---

## 2. E-mails sent and what they contain

All e-mails are fixed texts. **Nothing a person typed ever goes into an e-mail** (not the title, not the name, not feedback, not notes). They go at once (not queued) to the speaker's address alone. If sending fails, the log keeps the proposal number, the kind of mail and the kind of error, never the address or the text.

**E-mails with a private link (the link works as a key to the proposal):**

| E-mail | When | What it says |
|---|---|---|
| "Your lecture proposal to the Esports Research Network" | Right after a guest or member sends the form | Thank you, the lecture team reviews all proposals together, you hear from us after the review, the private link to "My lectures", "Anyone with this link can see and change this proposal. Do not forward it.", whom to write to if you did not send it |
| "Your lecture on the ERN platform" | The lecture team adds a speaker by hand and ticks "Send the speaker the link now" | The team added your lecture; the private link to see it, give permissions and send materials; the same warning about forwarding |
| "Your new link to My lectures" | (a) The speaker uses "Send me my link again". (b) The lecture team presses "Make a new private link". (c) The lecture team changes the e-mail address of a proposal (this goes to the new address) | A new link per proposal (listed by the date it was sent, without titles or names). Earlier links no longer work (not said in case (c)). Same warning about forwarding |

**E-mails without a link (decided by Tobi on 8 December 2026):**

| E-mail | When | What it says |
|---|---|---|
| "News about your lecture proposal" | The lecture team writes feedback; moves a proposal to "Selected"; sets "Needs changes", "Declined", "Deferred" or "Canceled"; publishes a program that lists the speaker for the first time; or an admin records a permission "Given on paper" after the speaker had withdrawn it online | One fixed sentence per case (for example: "The lecture team has written feedback on your proposal.") and, for outcomes, "The status of your proposal is now: ...". It tells the speaker to open "My lectures" with the link from the first e-mail, or to use "Send me my link again". No e-mail is sent when the speaker withdraws or the team sets "Withdrawn". The "listed" e-mail says the lecture is now listed in the public program with the name and the title and description of the proposal, and holds no date or title itself |
| "The e-mail address of your lecture proposal was changed" | The lecture team changes the address (this goes to the old address) | A fixed notice that the address was changed by the lecture team; it holds no new address and no link |

Why no link in news e-mails: a link is stored only in coded form, so ERN cannot repeat the old one, and a new link in every e-mail would end the old one.

E-mails pass through ERN's mailbox at the hosting and then through the speaker's own mail provider. **[not confirmed: whether the hosting keeps copies of sent mail and for how long]**

---

## 3. How long things are kept

### 3.1 Proposals

A daily job deletes proposals by these rules. Counted in days or months from the date given. Proposals that are still ahead on the published program are never deleted by it.

| Case | Deleted |
|---|---|
| Withdrawn, declined or canceled | 90 days after the outcome |
| Deferred to next autumn | 18 months after the outcome, unless the lecture team reopens it first |
| "Needs changes" that the speaker never revises | 12 months after the outcome. A revision stops this |
| "Proposed", "Under review" or "Selected" (no date yet), no outcome, nothing changed | 12 months after the last change of step |
| "Scheduled" or later, with a lecture date | 12 months after the lecture |
| "Scheduled" or later, **without** a lecture date (rule 6) | 12 months after the last change of step. It stays when someone worked on it in that time (permission, slides or materials saved), when a teaching unit was made from it, or when a published lecture ahead names it. (Decided by Tobi on 9 December 2026) |
| A proposal that the lecture team deletes as spam | At once. Possible only for new proposals and for declined or withdrawn ones |

What does not restart the clock: a renewed private link, a changed name or address, notes, an owner, feedback, permissions or materials. A changed or cleared lecture date does.

Deleting a proposal removes, with it: the contact details, all texts, the feedback, the internal notes and the speaker's slides file. The texts that were accepted into the draft of a teaching unit ("From the speaker") are removed from that draft too.

### 3.2 What stays after a proposal is deleted

| What stays | How long |
|---|---|
| **The published program copy** of lectures that took place: the public name, title, description and level | No deletion rule exists. It is what was published. **[Open: see part 7, point 4]** |
| **The teaching unit** with its speaker line and everything public in it | As long as the speaker's permission stands. Nothing deletes a unit by age (decided 8 December 2026). An admin can delete a unit by hand |
| **The permission record on the unit:** which permissions, the date (or the paper date), whether given online or on paper, the version of the permission text, the date of a withdrawal | As long as the unit exists (proof of consent) |
| **Lines in the teaching record:** who did what in the Teaching tab and in "My lectures" (account number, an action word, proposal or unit number, a short detail such as a step name or a count). No names, no titles, no texts | 2 years |
| Lines of the daily deletion job: only a count | 2 years (part of the same record) |
| **Database backups** | Every night, kept 30 days, so deleted data stays in them up to 30 more days. A weekly encrypted copy goes to ERN's cloud storage, kept 30 days (already in the R1-05 list) |
| Slides files | They are files on the server, not in the database backup **[not confirmed: whether the hosting backs up files]** |

### 3.3 Other technical data touched by the teaching part

- Counters for limits (for example 3 proposals an hour per network) are kept only in the cache, in coded form, with no address, and expire within hours or a day.
- The session table holds no internet address and no browser details (already in the R1-05 list). The private link is not written into it.
- **Record of withdrawn permissions (pseudonymous).** When a speaker or the lecture team takes a permission away, one line is added to a small file on the server (`withdrawals-YYYY-MM.txt` in the protected folder next to the list of ended memberships, outside the database). It holds the time, "unit" or "proposal", the row number and creation time, the permission (recording, sharing or adapting) and who did it (speaker or team): no name, address, title or text. Together with the database a number points to a speaker, so it counts as pseudonymous data. Purpose: after a restore of an older backup, the withdrawal is applied again, so a lecture does not go public again by mistake. Kept: a month's file is deleted by the nightly backup when the month ended more than 45 days ago (the backups are kept 30 days, plus 15 days for the safety copies and the weekly off-site copy). The off-site copy may carry these files too, with the same keeping.
- Technical error logs: 14 days. They can hold the values of a failed database request (SEC-29), so a proposal's text could appear in one. Failed e-mails and failed deletions are logged without addresses or texts.

---

## 4. Rights and how they work

### 4.1 "My lectures"

Open with the private link (anyone who has the link can see and change the proposal), or as a signed-in member for the member's own proposals.

The speaker can: read the proposal, its status and the feedback; **withdraw** the proposal before it is scheduled (one click, no "Are you sure?"; the lecture team can reopen it); **send a revised proposal** (the lecture parts only, not name, address, expertise, availability or time zone); and from "Scheduled": give or withdraw permissions, upload slides, save texts and submit them for review.

Changing the **name or e-mail address** of a proposal is done by the lecture team on request. A new address gets a new private link and the old address gets a notice.

### 4.2 "Send me my link again"

On the page "My lectures" and on the page of a link that no longer works. The speaker types the e-mail address used for the proposal. The answer is always the same: "If we have a proposal from this address, we sent you the link." Every proposal with that address gets a new link in one e-mail, and the old links stop working. Limits apply (5 an hour per network, 2 an hour per address, 50 e-mails a day for the whole site). Nothing is stored or logged about such a request. Anyone who knows an address can use up its requests (known and accepted).

### 4.3 "Download my data" (members only)

In the profile. It gives a file with everything the platform stores about the member. For proposals linked to the account it lists: the sent date, series, status, lecture date, all the texts the speaker typed, name, e-mail address, the three permission answers with date, text version and withdrawal date, the three materials texts with their saved times, the upload time of the slides, the feedback (date and text) and the last change.

It **leaves out** the lecture team's internal notes, the ERN owner, who wrote each feedback, the technical link code, the proposal number, where the slides are stored, and the slides file itself (only the upload time is listed). The profile says: "A file with everything the platform stores about you, except the lecture team's internal notes. Ask the board for those."

Limits of the download:

- Proposals sent as a guest are not in it, even with the same address, because they are not linked to the account. The speaker can reach them with "Send me my link again".
- A guest has no download. **[not confirmed in the code: any way for a guest to ask for a copy other than writing to the lecture team]**
- After a membership has ended there is no account to download from.

### 4.4 Withdrawing permissions

In "My lectures" the speaker unticks a box and presses "Save my permissions". It is allowed at every step and even after the proposal was declined or withdrawn.

| Withdrawn | What happens |
|---|---|
| "The recording and its transcript may be shown and linked" | The teaching unit goes offline at once (its page, its files and its package answer "not found" from the next request). The unit is not deleted. The date of the withdrawal is stored. Admins and the lecture team see a line on the overview |
| "The slides may be shared in the teaching package" and also "Teachers may adapt the slides" | Both slide permissions off: the speaker's uploaded slides file and the slides file of the unit are deleted from the server, and the package has no slides afterwards |
| Only "Teachers may adapt the slides" | The slides stay; they may then be used in class but not changed |

What a withdrawal cannot do:

- **Packages that teachers have already downloaded cannot be called back.**
- **The video stays on YouTube or Twitch** until Tobi sets it to "unlisted" or deletes it there by hand, on the same day (decided 8 December 2026).
- After a withdrawal online, the lecture team cannot give the permission back on its own. Only the speaker (in "My lectures") or an admin who records a paper permission dated after the withdrawal can.

If a speaker's permission was given on paper (older talks, or speakers added by hand), the paper is kept outside the platform by the lecture team. The platform stores only "Given on paper" and the date. **[Open: see part 7, point 3]**

### 4.5 After a proposal has been deleted

The unit keeps the permission record, but the speaker no longer has a proposal or a page where they could change it. **To change or withdraw a permission, the speaker writes to the lecture team**, who record it in the unit. The speaker can no longer use "My lectures" for that.

### 4.6 When a membership ends

When the board ends a membership, the member's account is anonymized (name and contact details removed). The member's lecture proposals **stay** and are only unlinked from the account (the account number is emptied). The proposal still holds its own copy of the name and e-mail address. The speaker keeps access through the private link, and "Send me my link again" still works. The proposals follow the deletion rules in part 3. A restore of an older backup applies this again.

### 4.7 Correction and deletion on request

There is no self-service button to delete a proposal. The lecture team can delete a proposal at once only when it is new (not yet reviewed) or declined or withdrawn. **[not confirmed in the code: any way to delete a proposal that is scheduled or later before its deletion period ends]**

---

## 5. Outside services

- **YouTube or Twitch.** Recordings are stored only as a video code, never as a free web address. Nothing from YouTube or Twitch loads when a page opens. The visitor presses "Play here". Only then does the player load, from `www.youtube-nocookie.com` (YouTube) or `player.twitch.tv` (Twitch), and the provider sets its own cookies. The page says this next to the button: "The player comes from YouTube. It loads only when you start it, and YouTube then sets its own cookies." These are the only two outside frames the site's security policy allows. The "Watch on YouTube" or "Watch on Twitch" button and the chapter links open the provider's site in a new tab; the visitor's own click sends them there. Without scripts, the chapters are plain links to the provider. The lecture page of a live lecture mentions the Twitch chat (needs a free Twitch account). **[not confirmed: whether the lecture page also links to the separate ERN Live player]**
- **The hosting (all-inkl.com).** Keeps no access logs for the site (checked by Tobi on 8 December 2026), so web addresses such as private links are not recorded there. If logging is ever switched on, private links must be looked at again. Error logs kept on the server: 14 days. The hosting's own backups: its period is still to be asked of all-inkl (open since R1-05). It also relays all e-mail (part 2).
- **Anything else the code sends.** The teaching code makes no requests to any other service. No analytics, no outside fonts, no outside scripts, no outside spam check, no AI service. (Other parts of the platform do contact outside services: the leaked-password check, and the article search of release 2. They have their own entries in the R1-05 and R2-22 lists and are not part of the teaching library.)

---

## 6. The three permission texts (draft, for the board to approve)

**Draft, for the board to approve.** Current version number stored with every permission: **`q2-2026-12-07`**. After the board approves or changes the wording, Claude replaces the text and sets a new version number in a small follow-up commit. Nothing goes live before that.

**Decided by Tobi on 9 December 2026 and built in task R3-34:** the draft carries plain sentences saying that the speaker's name and the title appear in the public program, that withdrawing the recording takes the unit offline at once, that a video on YouTube or Twitch stays there until it is taken down there, and that withdrawing both slide permissions deletes the slides. The version number stays as it is until the board has decided.

A speaker sees, in "My lectures" under "Permissions" (from "Scheduled"), these lines first. The lecture team sees the same lines in the editor of a teaching unit, under "Permissions of the speaker":

> Packages that teachers have already downloaded cannot be called back.
>
> Your name and the title of your lecture appear in the public program.
>
> If you withdraw the permission for the recording, the teaching unit goes offline at once.
>
> A video on YouTube or Twitch stays there until it is taken down there.
>
> If you withdraw both slide permissions, the slides are deleted.

and then three tick boxes:

1. **The recording and its transcript may be shown and linked.** Needed before anything about the lecture is public. Without it the unit is never public. **Decided by Tobi on 9 December 2026:** the add-by-hand form gets a required checkbox for the speaker's agreement, and the program does not publish a hand-added speaker without it (task R3-34). The board still decides how the lecture team gets the agreement (for example by e-mail) and how long it keeps that e-mail.
2. **The slides may be shared in the teaching package.** Optional. Slides go into the package and the single files only with it. **Decided by Tobi on 9 December 2026:** proposals keep name and e-mail until their normal deletion date, so the lecture team can still reach the speaker; the policy says so plainly.
3. **Teachers may adapt the slides.** Optional, and only possible together with number 2. In the package the slides then carry the line "You may adapt them for your class." Without it: "Use them in class. Changes need the consent of the speaker."

Buttons and messages around the text (also new wording): "Give these permissions", later "Save my permissions"; "You gave these permissions on <date>."; "Thank you. Your permissions are saved."

Points about the wording for the board to look at:

- The text does not say how long the recording stays online. In the plan it stays as an archive as long as the permission stands (part 3).
- The sentence about the program names the speaker's name and the title. The program also shows the description of the lecture; the proposal form does not yet say so in plain words **[open: a sentence on the form, for the board]**, and the listing e-mail does not name it. The board may want the permission text to name the description too.
- The sentence about the video says that it stays on YouTube or Twitch until it is taken down there. It does not say who takes it down. Tobi does this by hand (part 4.4).
- The text does not mention the transcript's speaker words being public, other than "its transcript may be shown".

---

## 7. Open points for the board

**Answered by Tobi on 26 December 2026: points 1, 3 and 4.** The answers are in `docs/DECISIONS.md` ("Sixteen privacy answers") and in the policy draft. The board confirms the whole text once at the end.

1. **Agreement of speakers added by hand before their name is published.** The program shows name, title and description once the lecture team publishes it. For the 2027 speakers entered by hand, the platform asks the lecture team to tick that the speaker agreed, stores the time, and does not publish the speaker without it (task R3-34). It does not store how the agreement was given or the proof. The board should decide how the lecture team gets it (for example in writing, before "Publish the program"), where that is kept, and for how long. The first e-mail may be the only notice before the speaker's data is stored.
2. **Members who end their membership.** The account is anonymized (name and contact details removed), but proposals keep their own copy of name and e-mail address until the deletion periods run out, which can be up to 18 months or more. The policy sentence about ending a membership ("name and contact details removed within one month") should say that lecture proposals follow their own periods, or the board should decide that proposals are deleted or anonymized with the account. Tobi decided on 8 December 2026 that they stay unlinked; the board must write it into the policy.
3. **Paper permissions.** For speakers whose permission was given on paper, the platform stores only the date. Where is the paper kept, who has access, and for how long? The same for written agreement under point 1.
4. **Past lectures keep the speaker's name.** The public program copy of lectures that took place (name, title, description) has no deletion period, and lecture pages are meant to be permanent. Decide whether that is acceptable, and what happens if a speaker asks to have the name removed later. **[not confirmed: whether the lecture team can change a past lecture's public copy in the admin area]**
5. **Rule 6.** A scheduled proposal with no lecture date and no activity for 12 months is deleted. An active speaker could lose a proposal if the lecture team never enters a date. The unit keeps the permission record. Tobi confirmed this on 9 December 2026; the board should know it.
6. **The speaker cannot act after deletion.** After the proposal is deleted, only the lecture team can change or withdraw a permission, on request. The board should name who in the lecture team answers, and how fast. (The policy needs the lecture team's address; the platform's setting is `ERN_LECTURE_TEAM_EMAIL`, with `board@esportsresearch.net` as default.)
7. **Restore of a backup.** After a restore, permissions that speakers withdrew since the backup are back, and a recording may be public again until someone notices. Today the restore only prints a warning and the guide says to check by hand.  **Built on 9 December 2026 (task R3-32):** a restore now applies withdrawals made after the backup again.
8. **Withdrawal does not delete the unit's content.** Taking the recording permission away hides the unit; the title, transcript and texts stay on the server until an admin deletes the unit. The board should decide whether a withdrawal should lead to deleting the unit (for example after a period).
9. **Copy of a speaker's data on request.** Members get "Download my data"; guests do not. The download leaves out internal notes (the board answers a request for those) and the slides file itself. The board should decide how guests ask for a copy, and whether to give the notes on request.
10. **Hosting items still open from earlier lists:** the hosting's own backup period (R1-05), and whether the hosting keeps copies of sent e-mail (part 2). Also, a processing agreement with the hosting is not something the code can show. **[not confirmed]**
11. **Exact wording to confirm (from the briefs):** the sentence on the proposal form ("We use your details only for this proposal."), the fixed e-mail texts, and the sentence under "Download my data". They are approved as written in the build notes of 8 December 2026 unless the board changes them.
12. **Staging check.** "Send me my link again" should answer at once for known and unknown addresses alike; this depends on the hosting and was not measured. It is part of the release check on staging, not a policy matter.
