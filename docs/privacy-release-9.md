# What release 9 stores: a list for the board (R9-27)

Status: draft of 24 December 2026, written from the notes of release 9 and checked against the code (`docs/DATA_MODEL.md` "Release 9: Atlas of esports research" with every "As built" paragraph, `docs/DECISIONS.md`, the build notes `docs/briefs/R9-01.md` to `R9-26.md`, and the answers of Tobi of 24 December 2026). It is a plain list, not policy text and not legal advice. The board turns it into the new text in the privacy policy (R9-28). Release 9 is not live. No real personal data was used: the list describes kinds of data, never people.

Everything listed here is built. The matching sentences in `docs/privacy-policy-draft.md` carry the marker "[applies once release 9 is live]". A period or a legal basis that the board has not yet confirmed is marked **[proposed: the board confirms]**. Points the board must decide are collected in part 9.

Who is meant in this list:

- **Researcher:** somebody who wrote a published work about esports. Most of them are not members and do not know this platform.
- **Database team:** members with the role Database Lead, and admins.
- **Member:** approved, membership not ended.
- **Visitor:** anyone on the public pages, signed in or not.

**What is new compared with the releases before.** Until now the platform held names of authors only in the author line of a publication. The atlas adds records of single people: how many works somebody has, on which topics, with whom they write, and a page of their own. For most of them ERN has never been in contact.

## 1. What is stored, per feature

### 1.1 Researchers (tables `researchers`, `work_researchers`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Name and address of the page (made from the name) | To show who studies what | Everyone, once the person has at least four works in the atlas and has not objected | Yes, from four works on |
| Institution, as the source gives it | To tell people of the same name apart | As above | Yes, from four works on |
| Which works the person wrote, and in which order they stand | For the count, the topics and the co-authors | As above | Yes, from four works on |
| The place in the drawing (two numbers), worked out by the platform from who wrote with whom | So that people who write together stand near each other | As above, only as a point in the drawing | Yes, from four works on |
| Family name, a short form of the name for comparing, the ORCID iD, the id in the ERN literature database | To find the same person again at a later import | The database team sees the family name, and at two similar names whether their ORCID iDs differ, never the ORCID iD itself. The rest is shown nowhere. No public page and no file of the atlas holds any of the four | No |
| The state (shown, held, objected) and the day of an objection | So that an objection lasts | The database team | No |

People with fewer than four works are stored too, because they can reach four later and because their works count. No page, list or file names them as a person.

**Where the names come from.** From the ERN literature database: published works about esports, collected from research databases and publishers, and the public abstracts of ERN's own conferences, which count as works too. The database team brings them in as files. Nothing comes from the member list, and nothing is guessed from an account. By hand the team connects the people of an article that is published later, and types the name and institution of a second person when works of two people stood under one name.

**What is not collected:** e-mail addresses, photos, gender, age, nationality, or whether somebody is a member. The countries of the atlas belong to works, not to people.

### 1.2 The pages and the drawing

- "Who studies it?" draws the people and who wrote together. The lists under `/atlas/people` and the page of a person show the same without a drawing: institution, works, topics, co-authors.
- Search engines are told not to list the pages of single people (`noindex`). The pages of topics, themes and countries may be found, and each names up to ten people with the most works on it.
- The browser of a visitor loads the works and people of the whole atlas once, as files, and draws them itself. The files hold only what the pages show. A shared cache on the way may not keep them; the browser keeps them for five minutes at most.

### 1.3 "I do not want to be listed" and "Report a problem" (table `publication_reports`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Kind of the note, the person or the work it is about, the text (at most 1,000 characters), the day | So the database team can act | The database team | No |

**Nothing about the sender is stored:** no name, no e-mail address, no internet address, nobody's account number, also when a member writes. So there is no answer; the form says so and names the board's address for whoever wants one. No reason and no proof is asked for.

**What happens after an objection.** Nothing happens by itself. The Database Lead takes the person out. Open objections stand first in the list and on the overview, and after 21 days with a warning, because the law gives one month.

**What an objection does,** at once and for good (a page of the atlas that somebody has open shows the name until it is closed, and a browser may keep the files for five minutes):

- The person is gone from "Who studies it?", from the lists of people, from the drawing, from the search for people, and their page is gone. A member's link to that page is removed.
- Institution, place in the drawing and every connection to a work are deleted.
- A later import does not bring the person back.

**What stays:**

- The works, with the name in the author line, in the citation, in feeds and in the search of the Database, as in a library catalog. Decided by Tobi on 24 December 2026. The same goes for the abstracts of ERN conferences. **In the atlas too** the family name can still stand in the short author line of a work ("Example et al."), and the search of the atlas finds the work by it. The board confirms this (part 9, point 4).
- One closed row: the name, the family name, the short form for comparing, the page address made from the name, the ORCID iD, the id in the literature database and the days on which the row was made, changed and closed. A later import can add an ORCID iD or a new id of the literature database to it, so that the person is recognized. Without the row the next import would bring the person back. Only the import and the database team read it. It has no end date. If the person wants this row gone too, an admin deletes it, and the page says that a later import may then bring the person back.
- The mark in the literature database itself, outside the platform. Tobi sets it on the same day.

A new person whose name is close to that of somebody who objected is not shown until the database team has looked.

### 1.4 "This is me" (members; new column on `users`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Which person in the atlas a member says they are | So that other members get from the atlas to the researcher page | Signed-in members, as a link on the person's page. The member under "My details". Admins on the member's page in the admin area, also when the person has no page at the moment | No |

- Only a member who is in the member directory can set it, only the member themselves sets it, and it can be removed at any time.
- The platform does not check the claim and proposes nobody by name.
- It is not in the files of the atlas, and a guest sees no trace of it.

### 1.5 The review of works

Who reviewed a work, and when: the account number of the team member, stored with the work. Only the database team sees it. The public page names the month, never the person.

### 1.6 Visitors

**Nothing about visitors is stored, except in the short session record.** As on every page of the site, that record holds the address of the last page: in the atlas a topic, a theme or a country, never the page of a person or a search for a person. For a signed-in member the record belongs to the account. It is deleted after about two hours, at most a day later. What somebody chooses, looks at or types into the search of the drawing is not recorded. That search runs in the browser and sends nothing.

- The search in the list of people (`/atlas/people?q=...`) and the address of a person's page do reach the server. The platform does not store them, also not in the session record. The hosting keeps no access log for the site (checked by Tobi on 8 December 2026). If logging is ever switched on, these addresses would stand in it with the internet address of the visitor.
- The drawing uses the platform's own copy of its drawing library. No outside service is loaded.
- No new cookie.

### 1.7 "Download my data" and the end of a membership

- The download names the linked person (name and address of the page), or says that there is none.
- When a membership ends, when the member asks to leave, or switches the directory off, the link is removed. The researcher stays in the atlas, because that data comes from published works and not from the membership. Who does not want that uses "I do not want to be listed".
- The account number of a team member on reviewed works stays as a number and then points to an anonymized account, as with the team's other decisions.

## 2. E-mails sent

None. The database team gets no e-mail about an objection; it stands on the overview of the admin area.

## 3. Limits

- The form for notes and objections: 5 an hour per network, together with the problem reports of the Database.
- "This is me": 10 an hour per member.

The key of the form is coded with the platform's secret key. The key of "This is me" is a simple code of the account number. Neither is a plain internet address, and both expire within an hour.

## 4. How long things are kept

| What | Deleted |
|---|---|
| A researcher with works | As long as a work of theirs is in the Database, or until an objection **[proposed: the board confirms]** |
| A researcher without any work | 90 days after the last work went, or later while a note about them is open **[proposed: the board confirms]** |
| The closed row after an objection | No end date, because it is what makes the objection last. On request by an admin **[proposed: the board confirms]** |
| Notes and objections | 30 days after they were dealt with, as all problem reports. One that nobody has dealt with stays. All notes about a person go with that person's row |
| "This is me" | See 1.7. Also at an objection |
| Who reviewed a work | With the work, which is not deleted |
| The files of the atlas | The older ones after about 15 minutes. All of them at once at an objection |
| The files of the import, with names, ORCID iDs and the marks of those who objected | Deleted by the import itself after it worked. After a trial run or a refused import the file stays until the import works or Tobi deletes it by hand |
| Log lines of the database team | 2 years, as all team logs |
| Restore record `researchers-YYYY-MM.txt` | 45 days after its month ends |
| List of the members' switches during a restore, with the account number and the number of the linked person | When the restore is complete. The lines of members who are missing in the backup: 31 days |
| Nightly backups | 30 days, as before |
| The weekly encrypted copy | Up to about 5 weeks, and 7 more days in the trash of the storage service, as before |
| The hosting's own file backups | Up to about 4 weeks. They can hold the file of an import and the files of the atlas for that time |

## 5. What a backup restore does

An objection made after the backup is applied again, from a small record file that holds numbers and times only, no name. If that record could not be written, the person is still taken out, and the technical log says so. But a later restore of an older backup would then not know of the objection, and the Database Lead has to take the person out again. A link "This is me" that was removed after the backup does not come back, as far as the database of before the restore can still be read. While the restore runs, a list outside the database names every member by number and creation time and, for a linked member, the number of the person. A member who is not on it loses the link.

Lost by a restore: notes and objections that came in after the backup and were not yet dealt with. The form therefore says: write to the board if the name is still there after a month. A person who came into the platform after the backup and objected is not in the backup; that is why the mark in the literature database is needed too.

## 6. Log lines

`database_log` holds the team member's account number (none for an import and a restore), an action word (reviewed, taken out, shown, separated, deleted, imported) and the number of the work or person. Never a name. A note, an objection by the form and "This is me" write no line. When an admin removes a "This is me", the members log gets one line with the number of the member (R9-35).

## 7. Who sees what, in one table

| Data | The person | Visitor | Member | Database team |
|---|---|---|---|---|
| A person with four works or more | Yes, on the page | Yes | Yes | Yes |
| A person with fewer works | On request to the board | No | No | Yes |
| ORCID iD, id in the literature database | On request to the board | No | No | No, only whether two ORCID iDs differ |
| The state (shown, held, objected) | On request to the board | No | No | Yes |
| Somebody who objected | The name in their works only | The name in their works only | The name in their works only | Yes, by a search |
| Which member is this person | As a member | No | Yes, while the member is in the directory | As a member |
| Notes and objections | No, there is no answer | No | No | Yes |
| Who reviewed a work | No | No | No | Yes |

## 8. Outside services

None new. The platform sends no name of a researcher anywhere.

**Outside the platform,** and so not covered by the code: the literature database with its people file is kept and prepared by Tobi, also with the help of an AI service. The board should know where that file lies, who has it, and which service has worked on it **[not confirmed]**.

## 9. Open points for the board

1. **Must the people named be told?** The names were not collected from the people themselves, except in the abstracts of ERN's own conferences. The law then normally asks that each person is told, within a month at the latest and possibly already before the atlas is published (Art. 14 GDPR). There is an exception when telling everybody would be a disproportionate effort, and it names research and statistics. Then the information must at least be public. For ERN that would mean: the section "Researchers in the atlas" in the policy, linked from the atlas. The atlas names more than a thousand people, and the platform holds no e-mail address for them. **Tobi's decision of 24 December 2026: the public notice with an easy objection is enough, nobody is written to one by one.** Tobi confirmed it the same day from their own experience with data protection. The reason:
   - The atlas names more than a thousand people. ERN holds no address of them for this purpose, and would have to collect one from each just to write to them. That means more personal data, not less.
   - The data are details of published works: names, institutions, topics, co-authors. Nothing private is among them.
   - Everybody can object on their own page in the atlas, without an account, a proof or a reason, and is then out for good.
   - Search engines are asked to leave the pages of people out, so nobody's name leads there from outside.
   - The information is public: the section "Researchers in the atlas" in the policy, linked from the atlas before it goes live.

   This point is closed. The board takes note of it, and the reason is kept in the ERN folder.
2. **Legal basis.** Proposed: the legitimate interest of ERN and of research in an overview of the field, Art. 6 (1) (f) GDPR. It needs a short written weighing of interests. Points for it: only published works, only from four works on, no search engines on the pages of people, an easy objection without a reason. Points against: people did not ask for it, and the drawing shows who works with whom.
3. **Who may object for whom.** The form asks for no proof. Answered by Tobi on 24 December 2026: every objection is honored, and the board is asked only if it looks as if somebody else sent it.
4. **What stays after an objection.** The name in the citation, the family name in the short author line inside the atlas, and the closed row. Confirm all three, and that the row has no end date.
5. **Somebody who wants the name out of the citation too.** The platform has no button for it. Answered by Tobi on 24 December 2026: Tobi decides such a request, case by case. A citation without its author is normally wrong.
6. **Objections by e-mail or letter.** They come to the board's mailbox, not into the list of the platform. Answered by Tobi on 24 December 2026: Tobi passes them on to the Database Lead within the month, until somebody else takes this over.
7. **The people file on staging.** Allowed by Tobi on 24 December 2026: published names, with the marks of those who objected, behind a password. Confirm, and delete it there after the release check.
8. **Members and the atlas.** A member who ends the membership or switches off the directory can still stand in the atlas as a researcher. Confirm the sentence in the policy.
9. **"This is me" is not checked.** A wrong claim shows a link from one person's page to another person's researcher page, to members only. Since R9-35 an admin can remove the link. The platform sends no e-mail about it: the board writes to the member.
10. **The literature database outside the platform** (part 8): where it lies, who has it, which AI service has worked on it, and whether that needs a contract.
11. **Accuracy.** Two people under one name, or one person under two, can happen. The form has a choice for it. Confirm that the database team corrects it in the same month.
