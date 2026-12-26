# What release 5 stores: a list for the board (R5-20)

Status: draft of 20 December 2026, written from the notes of release 5 and checked against the code (`docs/DATA_MODEL.md` "Release 5: Submissions and review" with every "As built" paragraph, `docs/DECISIONS.md` sections 2 and 4, the build notes `docs/briefs/R5-01.md` to `R5-14.md`, `R5-16.md` to `R5-19.md`, `R5-38.md` and `R5-39.md`, and the answers of Tobi of 13, 15 and 20 December 2026). It is a plain list, not policy text. The board turns it into the new text in the privacy policy (R5-21). Release 5 is not live. No real personal data was used: the list describes kinds of data, never people.

The spreadsheet export of accepted abstracts for the Book of Abstracts (R5-15) was built on 22 December 2026. The matching sentences in `docs/privacy-policy-draft.md` carry the marker "[applies once release 5 is live]".

How to read it: where a point could not be confirmed in the code or in the notes, it is marked **[not confirmed]**. A keeping period the board has not yet confirmed is marked **[proposed: the board confirms]**. Points the board must decide are collected in part 9. Where the notes and the code disagreed, this list follows the code and says so in `docs/briefs/R5-20.md`.

Who is meant in this list:

- **Author:** the person who sends an abstract. The platform knows one author per submission, the **corresponding author**, who types the other authors' names as **co-authors**.
- **Member:** approved, membership not ended. A member can send an abstract while signed in; then it is linked to the account.
- **Reviewer:** a member who holds the role Reviewer and was asked to review one abstract.
- **Final editor:** a member who holds the role Final editor. Decides on each abstract.
- **Conference team:** members who hold the conference team role (the ERN conference committee), and admins. They run the Conference tab.
- **Admin:** holds every right. Board members hold this role.
- **Visitor:** anyone who opens the public pages, with or without an account.

---

## 1. What is stored, per kind of person

### 1.1 The corresponding author and the co-authors (table `submissions`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Name, e-mail address and institution of the corresponding author. For a signed-in member the name and address are those of the account at the time of saving | To read the author's work, to send the e-mails of part 2, and to print the byline if the abstract is accepted | The author (through the private link, or as the member). The conference team and the final editor see name and institution. The e-mail address is shown only inside the contact box on the page of one submission, and only to the conference team and admins (decided 15 December 2026). Reviewers see name and institution, never the address | No |
| Co-authors: names and institutions, one per line, typed by the corresponding author (at most 29 lines) | The byline of the abstract | As above, without any address. The platform stores no e-mail address of a co-author | Only if the abstract is accepted and the conference team publishes it (1.6) |
| The abstract: title, format (talk, online talk, poster), strand, the six sections, references, three to five keywords | The thing that is reviewed | The author, the conference team, the final editor, and the two reviewers of this abstract | Only after acceptance, as an abstract draft that the conference team publishes (1.6) |
| The days on which the authors cannot present | Planning the program | The author, the conference team and the final editor. **Not the reviewers** | No |
| Two confirmations: "At least one author registers if the abstract is accepted" and "My co-authors agree to this submission... the abstract with the names and institutions of all authors is published in the Book of Abstracts and on this site" | Question 5 of release 5 | The author, the conference team and the final editor (as ticked boxes) | No |
| Reference number (for example ERNC28-001), status, the times of submitting, last saving of a draft and revising | Following the submission | The author, the conference team, the final editor. Reviewers see the number | No |
| The version before a revision: title, format, strand, institution, co-authors, the six sections, references, keywords, days | So the final editor and the team can see what changed | The author, the conference team and the final editor. **Reviewers keep seeing the version they reviewed**, with no hint of a revision (decided 15 December 2026) | No |
| For a signed-in member: the link to the account (`user_id`) | The member's own page `/submissions/mine/{id}`, the overview and "Download my data". Set when the member sends or saves while signed in, never by matching an address. One exception: when a member of the review team confirms a new account address, abstracts sent without signing in with the old one are linked | The member | No |
| A mark that the final editor declared a conflict of interest (`editor_conflict`) | So only an admin decides this abstract. Who declared it is kept as a member number, so that this person no longer sees the abstract, until the abstract or the membership ends | The conference team and admins (the mark only) | No |
| A mark that an abstract draft was made from it, and when | The button "Create abstract drafts from the accepted submissions" makes each abstract once | The conference team | No |

The author never sees the reviewers' names and never sees a review as such. The author sees the final editor's decision and feedback, but only after the decision was sent. The final editor may take the reviewers' comments over into that feedback (button "Take over the reviewer comments"). They then appear without names as "Reviewer 1: ..." and "Reviewer 2: ...", and the author reads them on the submission page and finds them in "Download my data" (part 1.8).

What is never stored: the typed text of a preview (the preview is a page that holds the text and nothing is saved or sent), the text of a form that was refused (it comes back on the page, not through the session), the "honeypot" field of the robot check, an internet address or browser detail, a request of "Send me my link again", and a reason for a declared conflict of interest.

**Drafts.** An author can save a draft with only an e-mail address. Everything typed in a draft is stored as typed, but the two confirmations are not (they are ticked again at "Submit now"). The conference team and the final editor never see a draft (the page answers "not found"). A draft keeps its private link until it is submitted, deleted or its deadline plus 30 days has passed.

**The word limit and the days.** No free text is checked for e-mail addresses. Anything an author types into a section or the co-author lines is stored and, after acceptance, copied. **[not confirmed: the form does not look for e-mail addresses or other personal details inside the text]**

### 1.2 The private link

| What | Why | Who sees it |
|---|---|---|
| Only a fingerprint (sha256) of the link's secret part (`token_hash`) | So the link finds its submission without the platform keeping the link | Nobody. It is hidden on the model and shown nowhere |

The link itself exists only in the e-mail that carries it and in the author's browser. The platform cannot show it again. A new link (the author asks for one, or the conference team makes one, or a decision is sent) replaces the fingerprint, so the old link stops working at once. Anyone who holds the link can read and, for a draft or a revision, change the submission, so the e-mails say "Do not forward it." The pages that carry a link tell the browser not to pass on the address (`Referrer-Policy: no-referrer`), not to store the page (`no-store`) and not to be listed in search engines (`noindex`), and the link is never stored as the address to return to after sign-in.

### 1.3 Reviewers: the assignment and the review (table `submission_reviews`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Which reviewer was asked to review which abstract, who asked (the team member's number), when | To run the review | The reviewer sees their own rows in "My reviews". The conference team, the final editor and admins see every row with the reviewer's name and institution | No |
| The recommendation (Acceptance, Acceptance subject to revisions, Rejection) and the comments "for the final editor" (at most 4,000 characters), the time of the last save | The review | The reviewer (own only). The conference team and the final editor see both reviews. A team member or final editor who is also a reviewer of this abstract sees both too (decided 13 December 2026). **Never the other reviewer, never in an e-mail. The author does not see the review itself, but the final editor may copy the comments, without the reviewer's name, into the feedback the author reads after the decision was sent (1.4)** | No |
| "Handed back: conflict of interest": the row stays, the recommendation and comments are emptied, and the reviewer stays on the row | So the person is never offered the abstract again. No reason is stored | The conference team ("<name> handed this review back") and the reviewer | No |

Reviewers read the author's name, institution and co-authors with the abstract (question 1, 13 December 2026). Only a person's own abstract is blocked by the platform; every other conflict is declared by the reviewer, and the platform does no matching of names or institutions (question 2). A review can be changed until the final editor has saved a decision (a saved decision locks it; "Change the decision" opens it again). A finished review can also be handed back until then. A reviewer who is not able to review any more (membership ended, role removed, "End my membership" sent) is not offered as a reviewer, and an open assignment of theirs counts as a free place.

The review page tells the reviewer that the abstract is confidential, and about the comments: "The final editor and the conference team read them. The editor may pass them on to the authors, without your name." (R5-46, 26 December 2026). The reviewer's own reviews (recommendation, comments, times, also the handed-back ones) are in their "Download my data" as `reviews_written` (1.8).

### 1.4 The final editor: the decision (table `submission_decisions`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Per round (1 after the reviews, 2 after a revision): the result (Acceptance, Acceptance subject to revisions, Rejection), the feedback for the authors (at most 4,000 characters, required for revisions), the final editor's number, the time it was saved | The decision | The conference team and the final editor see it, with "Saved by <name>". The author sees the result and the feedback only **after it was sent**. A saved decision that is not sent shows the author "In review" | No |
| The date "Revised abstracts due on" as it was when the decision was sent | The author was told this date; a later change of the conference's date does not shorten it | As above | No |
| Marks for sending: who pressed "Send all saved decisions", when, and how many sends failed | The every-minute job sends decisions in small batches. After 3 failed runs the request is emptied and the decision is listed for the final editor | The conference team and the final editor | No |

The form has a second button, "Take over the reviewer comments". It puts the comments of every finished review into the feedback text as "Reviewer 1: <comment>", "Reviewer 2: <comment>" (numbered by position, no name, a handed-back review left out), after any text already typed. The final editor can edit the text before saving. Once the decision is sent, the author reads this text on the submission page and it is in the author's "Download my data" under `decisions`. The reviewer's name, recommendation and times never go with it. An unsent decision can be changed or deleted ("Change the decision"). A sent decision is history and never changes. The final editor's own decisions are **not** in the final editor's "Download my data" (decided 20 December 2026), because that work is done for ERN in a team role.

### 1.5 The conference team and admins in this release

Their numbers are in the log lines of this release (part 6) and in two columns: who asked a reviewer (`assigned_by`) and who saved or sent a decision (`decided_by`, `send_requested_by`). When such a member's membership ends, these numbers are kept (the rows are ERN's record of its own process). The team sees the author's e-mail address inside the contact box. The platform does not record who opened the box. **[not confirmed: no log line is written when the box is shown. Part 9 point 12]**

A person never works on their own submission in a team role. If a reviewer, team member, final editor or admin is the author (by account, or by the account's address), every team page and review page of that abstract answers "not allowed" and the row says "Your own submission". The conference team cannot change the address of a submission that belongs, by account or address, to a member of the review team (decided 15 December 2026).

### 1.6 The copy into the conference abstracts

When an abstract is accepted and the decision was sent, the conference team can press one button (decided 13 and 20 December 2026). Each accepted abstract becomes **one** abstract draft in the conference's archive, once. Copied: title, format, keywords, the six sections, references, the reference number, and the byline (the corresponding author's name and institution, and each co-author line as typed). Never copied: the e-mail address, the link to the account, the strand, the days, the first version, any review, any decision, any feedback, any date. The copy is a draft. It is public only when the conference team publishes it, under the release 4 rules (`docs/privacy-release-4.md`, part 1.1). The copy goes by the author's own confirmation of the co-authors' agreement (the box of question 5), not by a separate agreement of each co-author.

An abstract that was copied stays in the conference archive when its submission is deleted. If an admin deletes the abstract later, the button does not make it again (decided 20 December 2026).

**[built, R5-15]** A spreadsheet export of the accepted, sent abstracts, in the layout of the release 4 import, for whoever lays out the Book of Abstracts. Content: the columns of the import layout only; never an e-mail address, a review, the text of a decision or the days. For the conference team and admins, ten times an hour at most; a person's own submission is not in their own file. The export is a file that lands on the downloader's computer. One log line (`exported`, the conference's number). The wording in the policy draft is marked "[applies once release 5 is live]".

### 1.7 A signed-in member's own page

A member who sends or saves while signed in finds the submission at `/submissions/mine/{id}`, in the overview row "For you" and in the tile "<conference> submissions". Only the member's own rows are found (by the account link, never by address; abstracts linked when a member of the review team changed the account address show there, too). The member can save or delete a draft, submit and revise there. A member who sends from there gets the confirmation e-mail with the address of the member page instead of a private link, and no new link is made (decided 20 December 2026).

### 1.8 "Download my data" (R5-16)

Two new parts, for members:

- **`submissions`:** the member's own rows, drafts included: conference, reference, status, title, format, strand, name, e-mail address, institution, co-authors, the six sections, references, keywords, days, the two confirmations, the times, the version before a revision, and the **sent** decisions with their feedback and due date. Never: an id, the private link's fingerprint, `editor_conflict`, any review, any reviewer name, an unsent decision, who decided, and the link to a copied abstract.
- **`reviews_written`:** the member's own reviews as a reviewer: conference, reference, status (Open, Done, Handed back), recommendation, comments, times. Never the title, authors or text of the abstract, another review or the decision.

Not in a download: the final editor's own decisions, a team member's actions, an author's data who is not a member (they write to the conference team), and a submission that is no longer linked to the account (1.9). The profile page sentence "A file with everything the platform stores about you, except the lecture team's internal notes" is no longer exact (part 9 point 3).

### 1.9 When a membership ends (`AnonymizeMember`, also after a restore)

- A submission of the member **stays**, with its own copy of name and e-mail address and its private link, until its normal deletion (part 4). The account link is emptied. The submission keeps working through its private link. The member's page for it no longer exists. (The same as for lecture proposals.)
- A review the member wrote **stays** as "Reviewer 1" or "Reviewer 2" with its text, and the reviewer's number is emptied. An open assignment becomes a free place.
- The numbers of team members in `assigned_by`, `decided_by` and `send_requested_by` and in the log lines stay.
- Nothing is deleted at once (decided by Tobi on 26 December 2026). An admin deletes a submission earlier on request; a finished review goes only with its submission.

---

## 2. E-mails sent and what they contain

Every e-mail comes from ERN's mailbox at the hosting provider, is sent at once and is never put in a queue (so no link is stored to be sent later), and goes to the bare address: no name, no copy, no blind copy. A failure is logged with the submission's number and the kind of error, never with an address or a text. None of them repeats anything the author typed: no title, no name, no abstract text, no feedback, no comment of a reviewer.

| E-mail | To | When | What it contains |
|---|---|---|---|
| Your draft is saved | The typed address | A draft is saved on the Submit tab. "Save the draft" through the link sends nothing | Conference name, deadline, the private link, the sentence that drafts are deleted 30 days after the deadline, the team address |
| Your abstract is submitted | The stored address | "Submit now" (also from the member page) | Conference name, reference number, the private link (a member page address when sent from the member page), the team address |
| Revised abstract received | The stored address | The author sent a revision | Conference name, reference number, the team address. **No link** |
| Decision on your abstract | The stored address | A decision is sent: "Send to the author", or "Send all saved decisions" | Conference name, reference number, the decision in the author's words (Accepted, Revisions requested, Not accepted), the due date for a revision, whether feedback is waiting, and **a new private link that replaces the old one**. No title, no feedback text |
| Your new links | The address typed in "Send me my link again" | The author asked. The same answer on the page for a known and an unknown address | Conference name and reference number (or "Draft") of every submission with this address, and a new private link for each. The old links stop |
| A new link to your submission | The stored address, or the new one | The conference team made a new link, or changed the address | Conference name, reference number, the new private link, the reason, the team address |
| The address of your submission was changed | The **old** address | The conference team changed the address | Conference name, reference number, the team address |
| Please review an abstract | The reviewer's account address | A reviewer is assigned | Conference name and the address of "My reviews" (no title, no author, no deadline) |

No e-mail is sent: to the conference team when a review is handed back (decided 13 December 2026), when the team removes an open assignment, when a draft is deleted (by the author or by the rule), when a submission is deleted on request, when an abstract draft is made, when the final editor declares a conflict of interest, or an admin lets the final editor decide again, or after a restore.

The link in an e-mail stays in the receiver's mailbox, and the hosting provider may keep a copy of every sent e-mail. **[not confirmed: placeholder 7 of the policy draft. Part 9 point 7]** A link in an old e-mail stops working when a new one is made.

---

## 3. Limits and robot checks

Counters live in the cache only. Their keys are coded with the site's secret key (an HMAC), so no internet address and no e-mail address is stored, and they run out by themselves.

| Counter | Limit | Keeps |
|---|---|---|
| Per network (the address for IPv4, the first 64 bits for IPv6, coded) | 10 sends an hour (decided 13 December 2026) | At most one hour |
| Per e-mail address (coded) | 5 a day | At most one day |
| Per member | 5 a day | At most one day |
| The whole site | 150 a day | At most one day |
| "Send me my link again", the link page and the member pages | Their own limits, with coded keys | Hours |

A robot (a filled honeypot field) and the same address with the same title within 24 hours get the same "Thank you" answer, store nothing and send nothing.

---

## 4. How long things are kept

| What | Kept until |
|---|---|
| A draft that was never submitted | 30 days after the conference's submission deadline (the daily job `ern:delete-old-submissions`). Or at once: the author presses "Delete this draft" (4.1) |
| A submission that was not accepted | 90 days after the day its "Rejection" was sent |
| A submission with "Revisions requested" that was never revised | 90 days after its revision due day (the later of the day the author was told and the conference's current day) |
| Every other submission, accepted ones included | 90 days after the conference's last day |
| The same rules when a date is missing (for example the team emptied the deadline) | 90 days after the conference's last day. Nothing is kept for good (decided 20 December 2026) |
| Reviews and decisions | With their submission, never longer |
| On request | At once, by an admin after the fresh password check (4.2) |
| An abstract draft made from an accepted submission, and what was published | With the conference archive, no end date, as in release 4 (`docs/privacy-release-4.md`, part 4) (decided by Tobi on 26 December 2026) |
| Log lines of this release (`content_log`) | 2 years. Numbers and action words only |
| Restore record files `submissions-YYYY-MM.txt` | 45 days after the end of their month |
| Nightly database backups | 30 days. They hold submissions, reviews and decisions, so deleted data stays in them for up to 30 more days |
| The encrypted weekly copy outside the hosting | 30 days. It also carries the restore record files |
| The hosting's own backups, and copies of sent e-mail | **[not confirmed: placeholders 6 and 7]** |

The daily job counts from stored dates only (the deadline, the day a decision was sent, the revision due day, the conference's last day), never from the time a row was last changed, so a renewed link or an edit never extends a period. There is no exception: an accepted abstract, a declared conflict, a waiting send or an open review does not keep a submission. A submission can be older than a year when it is deleted (it is kept until 90 days after the conference's last day). The job writes one line `deleted_by_rule` with the number of rows deleted and the output holds counts only.

### 4.1 An author deletes their own draft

On the draft page the button "Delete this draft" (a confirmation page comes first) deletes the draft at once. It works only on a draft. A submitted abstract can only be deleted by an admin (4.2). No e-mail is sent. One log line (`deleted`, no actor, the submission's number) and one line in the restore record (4.4).

### 4.2 Deletion on request, by an admin

An author asks the conference team (the address in the settings is `ernc@esportsresearch.net`). An admin presses "Delete" on the submission page after the fresh password check. The submission, its reviews and its decisions go at once. Not possible for a draft (an admin cannot see drafts) and not for the admin's own submission. An abstract copied from it stays in the archive until the conference team deletes it (release 4). The reference number is never given to someone else. One log line (`deleted`, the admin's number, the submission's number) and one record line (4.4). No e-mail.

### 4.3 What the database keeps after a deletion

The log line (the admin's number and the submission's number, 2 years), the record line (4.4, 45 days), and the backups (30 days). The reference number counter of the conference only goes up and holds no person.

### 4.4 The restore record

The record lines are `<unix seconds> submission <id> <created_at> deleted`, in `storage/app/erasures/submissions-YYYY-MM.txt`. No name, no title, no address, no reference number, no member number. The lines are pseudonymous: the number points to a person only through the database. They are written after the commit of an admin's delete and of an author's draft delete, never by the daily rule (it depends on stored dates, and a restore runs it again).

---

## 5. What a backup restore does

(`ern:restore-backup`, `docs/DEPLOY.md`, built by R5-18 and R5-19.)

- **Stays deleted:** every submission an admin deleted on request, and every draft an author deleted, after the backup date. Each line must match the submission's number and creation time, or it is left alone. The output says "Submissions deleted again: N."
- **The daily rule runs again** after the restore, so submissions that ran out of their keeping period since the backup go too.
- **Nothing is sent by itself.** Every decision that was waiting to be sent loses its mark. The final editor checks and presses "Send all saved decisions" again. A decision that was sent after the backup is unsent again, and its new link no longer works (the fingerprint went back). Those authors must be sent the decision again. The output says how many decisions wait.
- **The reference number counter never goes back.** A submission made after the backup is lost, but its author holds the number. The restore keeps the higher of the two counters, so the number is not given twice (decided 20 December 2026). A gap in the numbers is fine.
- **Lost and done again by hand:** submissions, drafts, revisions, reviews, declared conflicts, renewed links and changed addresses made after the backup. The platform keeps no other copy. The authors got an e-mail that said the abstract or revision was received. The conference team adds a line to the Call text ("If you submitted, saved a draft or sent a revision after <date>, please do it again."), and the final editor checks the decisions and the revised abstracts before sending.
- **If the backup is older than the record** (45 days) the restore says so, and the admins must remember which submissions they deleted.
- The reviewer and conference team roles are now watched, so a role that came back with the restore shows on the System page.

---

## 6. Log lines (kind `submission`)

Words: `assigned`, `unassigned`, `reviewed`, `conflict`, `decided`, `decision_removed`, `editor_conflict`, `editor_cleared`, `sent`, `contact_changed`, `link_renewed`, `deleted`, `deleted_by_rule`, `copied` and `exported`. Plus `abstract` / `created` for each abstract made. They hold the acting member's number and the submission's number only (the conference's number for `exported`, a count for `deleted_by_rule`). Never a name, address, title, recommendation or word of a comment. The author's own actions write no log line, except the deletion of a draft (no actor), and a deletion done again by a restore (no actor). The lines are shown to admins on the Logs page and kept 2 years.

---

## 7. Who sees what, in one table

| | Author (link or account) | Reviewer | Final editor | Conference team | Admin |
|---|---|---|---|---|---|
| Own submission, full text | Yes | No | No | No | No |
| Another submission's text | No | Only the two assigned, with names and institutions, without days and address | All submitted ones | All submitted ones | All submitted ones |
| E-mail address of the corresponding author | Own | Never | Only with the team role (contact box) | Contact box | Contact box |
| Days when authors cannot present | Own | No | Yes | Yes | Yes |
| Drafts | Own | No | No | No | No |
| Reviews and comments | Not as a review. Only what the final editor copied into the feedback, without names, after sending | Own only | All | All | All |
| Reviewer names | Never (the copied comments say "Reviewer 1" or "Reviewer 2") | Own name | Yes | Yes | Yes |
| Decision and feedback | After sending | No | Yes | Yes (read only) | Yes |
| Who saved a decision | No | No | Yes | Yes | Yes |
| Own submission in a team role | As author | Refused | Refused | Refused | Refused |

A member who also holds a team role sees everything of other people's abstracts that the team sees, and never anything of their own abstract in that role.

---

## 8. Outside services

None added by this release. The pages load nothing from outside, no analytics, no outside fonts or scripts, no outside spam check, no AI service. E-mails pass through the hosting provider's mail server and then the receiver's own mail provider. The export (R5-15) is a download from our own server.

---

## 9. Open points for the board

**Answered by Tobi on 26 December 2026: points 1, 2, 5, 6, 8, 9, 10 (the periods) and 14.** The answers are in `docs/DECISIONS.md` ("Sixteen privacy answers") and in the policy draft. The board confirms the whole text once at the end.

1. **Members who leave.** A member's submissions and written reviews stay after the membership ends, unlinked from the account but with their own name and address, until their normal deletion (up to 90 days after the conference's last day). This is the same rule as for lecture proposals. Decide whether this is right, or whether leaving should offer to delete the member's submissions and reviews at once. The member can no longer open the submission through the account (the private link still works), and "Download my data" is no longer available to them.
2. **An author asks to see the reviews.** The platform shows no review to the author and never a reviewer's name. But the final editor may copy the reviewers' comments, without names, into the feedback, and the author then reads them and can download them. A request for access (Art. 15) can reach the reviewers' comments about a named person. Decide how the board answers such a request and whether the privacy policy says that reviews go to the final editor and the conference team, and that the final editor may pass comments on without names.
3. **The sentence on "My details".** It says "A file with everything the platform stores about you, except the lecture team's internal notes." The download also leaves out the final editor's decisions, who decided, a submission no longer linked, the log lines and the sign-in records. Decide the new sentence. The policy draft (section 14) lists what is not in it.
4. **Reviewers' names and the handed-back mark.** The conference team and the final editor see the reviewers' names. A reviewer who hands back a review stays on the row for good ("<name> handed this review back: conflict of interest"), without a reason. Confirm that the team may see this, and that the mark stays until the submission is deleted.
5. **The conflict-of-interest sentence and a confidentiality rule.** The platform blocks only a person's own submission. Everything else is declared by the reviewer (R5-22 writes the board's sentence). Reviewers read unpublished work with names. Decide whether the board wants a written confidentiality rule for reviewers (the review page has only the conflict sentence **[not confirmed: no confidentiality sentence was found in the views]**). Reviewers should also know that their comments may be passed on to the author word for word: the review page now says only "Authors see only what the editor writes to them". Decide whether it should say that the editor may take the comments over, without the reviewer's name.
6. **Co-authors.** The corresponding author types the co-authors' names and institutions and ticks one box that the co-authors agree and that the names are published after acceptance. The co-authors are never asked and never get an e-mail. Decide whether this is enough, and how a co-author asks for a correction or removal (they write to the conference team; the abstract page follows the release 4 rules).
7. **Copies of e-mails and links.** The private link sits in e-mails (draft saved, submitted, new link, decision) and stays in the receiver's mailbox and possibly in the hosting's sent copies (placeholder 7 of the policy draft: ask all-inkl). Anyone with a link can read the submission. Decide whether the policy should say this plainly, and whether the decision e-mail, which names the result (Accepted, Revisions requested, Not accepted) in plain mail, is acceptable.
8. **Who deletes on request.** Authors can delete only a draft. A submitted abstract is deleted by an admin after a request to the conference team. Decide who answers the address `ernc@esportsresearch.net` (placeholder 32), how fast, and whether the policy names this address for submissions.
9. **An abstract that was copied.** After acceptance the abstract draft in the archive has no end date and is not deleted with the submission (release 4 rules, point 8 of that list). An author who asks for removal after publication uses the release 4 route (hide, then an admin deletes). Confirm that this fits, and that the printed Book of Abstracts stays as the record.
10. **Keeping periods.** Confirm 30 days after the deadline for drafts, 90 days after the decision for rejected abstracts, 90 days after the revision day, and 90 days after the conference's last day for all others, with the same rule when a date is missing (decided 20 December 2026). Note that a submission with its e-mail address, text and reviews can be kept for more than a year (the call opens months before the conference), and that accepted ones are kept as long. Confirm the legal bases for the policy (section 12): the contract-like step of taking part in a call (Art. 6 (1) (b)) for authors, and legitimate interest (Art. 6 (1) (f)) for reviewing and for the reviewers' own data.
11. **Backups and a restore.** Submissions and reviews deleted by the rules or on request stay in the nightly backups for up to 30 more days and in the encrypted copy up to 30 more days (and in Koofr's trash, placeholder 29). After a restore, submissions, drafts and revisions made after the backup are lost and authors must send them again, though their e-mail said "received". Confirm the wording of the line for the Call text, and that a backup older than the 45-day record only warns the admins.
12. **Who looks at the e-mail address.** The conference team and admins see the author's address in the contact box, and the platform does not record who opened it. Decide whether to keep it so, or to write a log line when the box is shown (this would be a new task).
13. **Hosting items still open:** the hosting's own backup period (placeholder 6), copies of sent e-mail (placeholder 7) and the processing agreement with the hosting. **[not confirmed]**
14. **The export (R5-15).** A downloaded spreadsheet holds names, institutions and texts of accepted abstracts, without an e-mail address, and lives on the computer of whoever lays out the book. Decide who may download it, where it is kept and when it is deleted. Built: the conference team and admins may download it, and the page asks them to delete their copy when the book is done.
15. **Search engines.** The private link pages and the member pages say `noindex` and pass on no address. The Submit tab is a public page of the conference. **[not confirmed: whether the Submit tab is indexed. Only the live site is ever listed]**
