# Privacy policy: draft for the board

## Note to the board (not part of the policy)

This is a draft, written on 9 December 2026 from the platform's technical documents (`docs/STATUTES.md`, `docs/DECISIONS.md`, `docs/DATA_MODEL.md`, `docs/HUMAN_TODO.md`, `docs/BACKLOG.md`, `docs/privacy-release-3.md`) and checked against the platform's code where possible. It is not legal advice. Please check every section, and if possible have someone with data protection knowledge read it before it is published. The German statutes are binding; the summary used here is a working summary.

How to read it:

- Text in square brackets, like `[postal address of the association]`, is a fact only the board knows. Fill it in or delete the sentence.
- Sections marked `[applies once ... is live]` describe parts that are planned but not yet built. Leave them out of the published text until that part goes live, or keep them with the marker.
- The policy goes into the admin area as the page "Privacy Policy". The live upload stays blocked until the placeholder text there is replaced.

### Placeholders to fill in

1. [postal address of the association] (the imprint already lists one: use the same)
2. [register court] (the imprint names the register number VR 6678, not the court)
3. [e-mail address for data protection questions]
4. [name or role of the data protection contact]
5. [whether ERN has appointed a data protection officer, and if so, how to reach them]
6. [all-inkl backup period]
7. [whether and how long the hosting keeps copies of sent e-mail]
8. (decided on 9 December 2026: Koofr, Slovenia; check where Koofr stores data and sign its data processing terms)
9. [roles of the people who keep the backup key]
10. [how long the Ombudsperson keeps concern reports]
11. [how long the board keeps requests to end a membership in its mailboxes]
12. [how long the record of membership decisions is kept]
13. [how and where the association keeps date of birth, address and phone, if it keeps them]
14. (resolved: release 8 adds a profile switch for this, see section 5)
15. (decided by Tobi on 9 December 2026: see section 5)
16. [how the lecture team records a hand-added speaker's agreement, and how long that proof is kept]
17. [where paper permissions are kept, and for how long]
18. [whether past lectures keep the speaker's name for good]
19. [safeguard for YouTube], [safeguard for Twitch], [safeguard for Anthropic]
20. [how the Discord member role is given]
21. [social media pages: text from the board]
22. [date of this version]
23. [who represents the association under the statutes]
24. [company name and address of the hosting provider]
25. [how the board handles requests for another member's contact details]
26. [whether and where ERN publishes member data in its media]
27. [whether and how the association keeps a record of an expulsion]
28. [when the Ombudsperson may share a report, and with whom]
29. [Koofr trash period, if any] (Tobi checks whether Koofr keeps deleted files, and for how long; the monthly step in `docs/HUMAN_TODO.md` empties the trash)

### Points where the statutes and the platform differ, or where the board must decide

1. **Applying (§ 5).** The statutes speak of a written application and a written confirmation. The platform takes applications online and confirms by e-mail. **Decided by Tobi on 9 December 2026:** the online application counts as written.
2. **Leaving (§ 6).** Leaving is a right, by written declaration, without the board's agreement. Done by R1-53 on 9 December 2026: the profile, the e-mail to the admins and the admin pages now say that the member has left; the board confirms, and the account is anonymized within one month. This draft says what the statutes say. **Decided by Tobi on 9 December 2026:** the request sent with "End my membership" counts as the written declaration.
3. **Data the association keeps (§ 4 (5)).** The statutes list date of birth, address and phone number. The platform collects none of these. It collects other data the statutes do not list (institution, country, city, career stage, research interests, ORCID iD, Discord name). Decide whether the association keeps the listed data anywhere else (for example the old member list), and whether the statutes or the policy should list what is really kept.
4. **Kind of membership (§ 4, § 15).** The platform does not store whether a member is ordinary or extraordinary, nor honors or association penalties. Only ordinary members vote, so release 8 adds the kind of membership (now planned); the board gives an admin the list of ordinary and extraordinary members.
5. **E-mail invitations (§ 13 (4)).** An e-mail invitation is valid unless the member has expressly excluded e-mail. Release 8 now plans a profile switch "Send assembly invitations by post, not by e-mail" and a list of those members for the board. The platform holds no postal address, so the board invites them from its own records.
6. **Contact details for other members (§ 4 (5) sentence 3).** The statutes allow giving a member's name, address, phone and e-mail to another member who asks. The platform never shows e-mail addresses and lists only members who choose to be listed. Decide how such requests are handled (for example: by the board, after telling the member).
7. **Publication in association media (§ 4 (5) sentence 2).** The statutes allow publishing name, date of birth and association data. Decide whether ERN does this, and whether the date of birth should be part of it.
8. **Minutes (§ 15).** Minutes name the members present and every member may read them. Decide where they are kept, how members read them, and for how long.
9. **Online voting.** The statutes summary says a digital assembly with secret online voting is allowed (§ 13 (6), § 15). `docs/HUMAN_TODO.md` asks the board to confirm this against the German text before release 8 goes live.
10. **Teaching library.** Open points from `docs/privacy-release-3.md`, part 7: proof of a hand-added speaker's agreement, paper permissions, past lectures keeping the speaker's name, how guests ask for a copy of their data.
11. **Hosting and processors.** Ask all-inkl for its own backup period and whether it keeps copies of sent e-mail. Check that a processing agreement (Auftragsverarbeitungsvertrag) with all-inkl exists. The same for the cloud storage of the encrypted copy.
12. **Not built yet:** the switch "Members may write to me" (R1-47), the role history in "Download my data" (R1-49), and the General Assembly (release 8). The policy marks these parts.
13. **Concern form wording. Settled (9 December 2026, built in R1-17).** The form keeps the text the board and the Ombudsperson approved on the current site, including "represented by its Chairperson" as controller and the sentence that in serious cases information may be shared with the "executive committee" or authorities. That sentence describes what the Ombudsperson may do later; the website sends a report only to the Ombudsperson's mailbox, which only the Ombudsperson reads. Section 8 follows what was built. Still open: points 10 and 28 (how long the Ombudsperson keeps reports, and when and with whom they may be shared).
14. **Social media.** The old policy has a section "Social Media Presence". The platform only links to ERN's pages on X, LinkedIn, Twitch, Discord and YouTube. The board writes that section, or leaves it out.

---

# Privacy Policy

This privacy policy explains what personal data the Esports Research Network e.V. processes on esportsresearch.net, why, for how long, and what rights you have. We have tried to write it in plain words. If anything is unclear, write to us (section 1).

## 1. Who is responsible

The controller under the General Data Protection Regulation (GDPR) is:

Esports Research Network e.V. (ERN e.V.)
[postal address of the association]
Registered association, VR 6678, [register court]
Represented by [who represents the association under the statutes].

E-mail for data protection questions: [e-mail address for data protection questions]
Contact for data protection: [name or role of the data protection contact]
[whether ERN has appointed a data protection officer, and if so, how to reach them]

For all other questions you can write to board@esportsresearch.net.

## 2. What this policy covers

This policy covers:

- the public website esportsresearch.net, including the research database, the teaching library, the events list and the feeds;
- the member area and the member platform (applying, your profile, the member directory, messages between members);
- the admin area, as far as it holds data about you;
- the association's member register, as far as the platform is part of it.

It does not cover other websites that we link to, such as YouTube, Twitch, ORCID, Discord, X or LinkedIn. They have their own privacy policies.

Where a section is marked "[applies once ... is live]", it describes a part of the platform that is planned but not yet in use.

## 3. Visiting the site without an account

### What is stored when you visit

You can read the public pages without an account. We do not use analytics, tracking or advertising. The pages load no fonts, scripts or images from other companies.

**Cookies.** The site sets one cookie: the session cookie. It is needed for the site to work, for example to protect forms against misuse (CSRF protection) and to keep you signed in. It contains a random identifier, not your name. It ends about two hours after your last page view or when you sign out. There is no "remember me" cookie and no separate CSRF cookie. Because only this technically necessary cookie is set, the site has no cookie banner.

**The session record.** For each session the server keeps a short record (for example the protection code for forms and, if you are signed in, your account). It holds no internet address and no browser details. It is deleted after it expires.

**Limits against misuse.** To stop automated misuse, the site counts some requests, for example sign-in attempts and form sends, per network. These counters are kept only in coded form (a keyed code, not your address) and expire within hours, at most within a day.

**Server logs.** Our hosting provider keeps no access logs for this site (checked on 8 December 2026). The site keeps its own technical error log. It records errors and warnings so we can fix them. It is deleted after 14 days. An entry can contain the values of a database request that failed, so in rare cases it can contain text that someone typed into a form.

**Search and filters.** Search words and filters in the research database and the teaching library are part of the web address. The platform does not store or log them.

### Saving publications without an account

If you press "Save" on a publication or "Save this search" without an account, your browser keeps the list on your own device (its local storage). It is not a cookie, and it is not sent to ERN unless you sign in and choose to move it into your account. You can remove entries with "Remove" or delete the list by clearing this site's data in your browser.

### Feeds and calendar files

The site offers RSS feeds (news, new database entries, saved searches) and calendar files for events. They contain public content only. The feed address of a saved search contains its words. Anyone who has the address can read the feed, which lists only public entries.

### Embedded videos

Videos from YouTube and Twitch (on the ERN Live page and in the teaching library) do not load when the page opens. Nothing is sent to YouTube or Twitch until you press the button ("Start the player here" on ERN Live, "Play here" in the teaching library). Only then does your browser load the player, from www.youtube-nocookie.com or player.twitch.tv. From that moment YouTube or Twitch receive your internet address and browser details, and they set their own cookies. Data may be processed outside the EU, in particular in the USA (section 12).

Buttons such as "Watch on YouTube", the podcast episodes, ORCID iDs and the social media icons in the footer are plain links. Your browser contacts those sites only when you click.

### Services the server contacts

The server itself contacts a few outside services. None of these requests contain data about visitors or members:

- **Crossref, OpenAlex and PubMed:** once a day the server asks these research databases for new articles with fixed search words ("esports", "e-sports", "electronic sports", "competitive gaming"). When a team member adds an entry by its DOI, the server asks Crossref for that DOI. The requests carry ERN's shared contact address, as these services ask automated programs to do.
- **Have I Been Pwned:** when someone sets a password, the server checks whether it is a known leaked password (section 9). Only the first five characters of a code made from the password leave the server. Nothing about the person is sent.
- **Article check with Anthropic's Claude Haiku [applies once the article check is switched on]:** the titles and abstracts of public articles found by the daily search are sent to Anthropic, so that a language model can suggest whether an article is about esports and which topic fits. Never member data, never anything about visitors. The check is switched off at present.

### Social media

[social media pages: text from the board]

## 4. Membership

### What the association keeps under its statutes

Under § 4 (5) of our statutes, the association keeps, only for its purposes and electronically:

- personal data: name, date of birth, address with phone number, and e-mail address;
- association data: date of joining and leaving, association penalties and honors.

[how and where the association keeps date of birth, address and phone, if it keeps them]

### What the platform stores

The platform stores less than the statutes allow. It does not ask for your date of birth, your postal address or your phone number.

**When you apply** ("Become a member"), the form asks for:

- first name and last name (required);
- e-mail address (required);
- university or organization (required);
- country (required) and city (optional);
- "I am a": PhD student, researcher with a PhD, professor, student, practitioner in industry, or other (required);
- research interests (optional);
- Discord name (optional; with it you get the member role on the ERN Discord, [how the Discord member role is given]; the platform itself sends nothing to Discord);
- that you have read the Code of Conduct and this privacy policy (required). The time of this agreement is stored.

The form has a hidden field to catch spam robots. Your internet address is not stored. You get a confirmation e-mail with a fixed text that repeats nothing you typed.

Only admins (board members hold this role) see applications. If the board confirms your application, the application becomes your member account and the application itself is deleted. If the board declines it, you get an e-mail and the application is deleted 30 days later. In both cases the platform keeps a short record of the decision: the date of the application, the time of your agreement, the time of the decision and which admin decided. It names nobody by itself. [how long the record of membership decisions is kept]

**Your member account** holds the details from your application, plus what you add or change under "My details": your ORCID iD, your directory settings, your password (only as a code that cannot be turned back into the password), and, if you switch it on, two-factor sign-in. It also holds the dates when you became a member, confirmed your e-mail address and, if you came from the earlier member list, when you were imported and invited. Your city is seen only by you and the admins, never in the directory.

If you were on the association's member list before the platform started, your name, e-mail address and the details the list held (institution, country, city, career stage, research interests, ORCID iD, Discord name, member since) were imported once into the platform. You then received an invitation e-mail.

**Who sees your account.** You see and change your own details. Admins see member accounts in the admin area and can export a member list as a spreadsheet. That list holds name, e-mail address, career stage, institution, country, member since, kind of membership, whether you are an honorary member, whether you asked for assembly invitations by post, roles. Members who asked to end their membership are not in it. The board uses it to invite members to the General Assembly and to keep the register of members. Every export is recorded.

### The member directory and researcher pages

The directory can be seen only by signed-in members. You appear in it only if you switch on "Show me in the member directory" under "My details". It is off when your account is created.

If you are listed, other members see: your name, institution, country, career stage, research interests, ORCID iD and whether you are open to collaboration. Your Discord name is shown only if you also switch on "Show my Discord name in the member directory". Your e-mail address and your city are never shown. The directory never shows anyone who is not listed, not even by direct address.

### "Send through ERN": messages between members

A signed-in member can write to a listed member who is open to collaboration, with the form on that member's page. ERN forwards the message by e-mail. The platform does not store the message. The e-mail shows the sender's name and e-mail address, so the recipient can answer directly. The recipient's address stays private until they answer. If sending fails, a technical note without the message is written to the error log.

[applies once these features are live: a listed member can switch off "Members may write to me" and stay listed; the form then disappears. Every message e-mail says how to report misuse.]

### Requests for another member's contact details

Under § 4 (5) sentence 3 of the statutes, the association may give a member's name, address, phone number and e-mail address (never the date of birth) electronically to another member who asks for it. The platform does not do this by itself. Such requests go to the board. [how the board handles requests for another member's contact details]

### Publication in association media

Under § 4 (5) sentence 2 of the statutes, the association may publish a member's name, date of birth and association data (joining, leaving, honors, penalties) in its media when there is an occasion. [whether and where ERN publishes member data in its media]

The names and roles of the board and the team are shown on the "About Us" page with their agreement.

### Leaving

Leaving is your right (§ 6 of the statutes). You declare it to the board in writing; no notice period applies and the board does not have to agree. You can do this under "My details" with "End my membership"; sending it is your written declaration and ends your membership. The board confirms by e-mail. You can also do it by letter or e-mail to the board.

When you send the request on the platform, the admins receive an e-mail with your name, e-mail address and member-since date. [how long the board keeps requests to end a membership in its mailboxes]

Within one month of your declaration, an admin ends your membership on the platform. Your account is then anonymized: your name, e-mail address, institution, country, city, career stage, interests, ORCID iD, Discord name, directory settings, two-factor data and password are removed. Your saved publications and searches and your sessions are deleted. What stays:

- a numbered, empty account row, so that the records in section 10 stay consistent;
- the date your membership ended;
- lines in the records of admin actions (numbers and action words only, no names), until their period of 2 years ends;
- your lecture proposals, if you sent any. They are unlinked from your account, keep their own copy of your name and e-mail address, and follow the deletion periods of section 7. You can still reach them with the private link.

The platform also keeps a list of ended memberships outside the database. It holds only a coded value per ending and the date, no names and no member numbers. If an older backup is ever restored, the platform uses this list to anonymize the account again before the site comes back.

### Expulsion

A member can be expelled by the General Assembly on the board's request; the member is heard first (§ 7 of the statutes). After an expulsion the account is anonymized in the same way as when a member leaves. [whether and how the association keeps a record of an expulsion]

## 5. General Assembly

[applies once the assembly features are live]

**Invitations.** The board invites members to the General Assembly at least 14 days ahead. Under § 13 (4) of the statutes an e-mail is enough, unless you have expressly excluded e-mail. [applies once release 8 is live:] You can switch this in your profile with "Send assembly invitations by post, not by e-mail". If you have, the board invites you in another written form.

**E-mails to all members.** Admins can send one message to all approved members from the admin area, for example the invitation. The e-mails go out in small batches. The platform records when a message was sent and to how many members, not the addresses. No member sees another member's address.

**Who may vote.** Only ordinary members vote (§ 15 of the statutes). For each assembly an admin marks which members are entitled to vote. Only they get a ballot.

**Secret online voting.** Votes during the meeting (in person, hybrid or by video) are secret, also in elections. The platform records that a member has voted, so nobody can vote twice. It never records what a member voted. The record of who voted is kept apart from the ballots, so nobody, admins included, can link a ballot to a person.

**Results and minutes.** After a vote closes, the counts are shown. The result goes into the minutes. Under § 15 of the statutes the minutes name the members present, the decisions and elections, who was elected and the exact results, and every member may read them.

**How long.** Results, result sheets and attendance lists are kept as long as the association exists, as the record of its decisions. The record of who has voted in a vote is deleted once its result is confirmed. Ballots are never linked to a person. [how long the record of assembly e-mails sent is kept]

## 6. The research database

**Saved library and saved searches.** Signed-in members can save publications (up to 500) and searches (up to 50). Only you see them. They are deleted when you remove them, and when your membership ends. They are part of "Download my data". The search words of a saved search are never written to a log or an e-mail. For saving without an account, see section 3.

**Problem reports.** Anyone can report a problem with a database entry. The report is stored without a name, e-mail address or internet address: only the text you write (up to 1,000 characters) and the entry it belongs to. Please do not write personal data into it. Database team members see reports. A report is deleted 30 days after it was dealt with.

**Authors.** The database lists the authors of published research. These are public bibliographic details, taken from the publications and from Crossref, OpenAlex and PubMed.

**The article check.** See section 3. It is switched off at present.

**Records of the database team.** Actions in the database area (publish, edit, merge and similar) are recorded with the team member's account number and an action word, for 2 years. Articles found by the daily search keep the account number of the team member who decided about them for 180 days after the decision.

## 7. The teaching library and lecture proposals

### Proposing a lecture

Anyone can propose a lecture for the autumn series, with or without an account. The form asks for your name and e-mail address, the lecture (title, short description, intended students, format and length, what students can do afterwards), and optionally your expertise, availability, time zone, materials you offer and support you wish. We use your details only for this proposal. Your internet address and browser details are not stored. The form uses no outside spam service.

If you are a signed-in member, the proposal is linked to your account and a copy of your account's name and e-mail address is stored with it.

**Who sees it.** You (with your private link, or in "My lectures" as a member) and the lecture team. The lecture team also writes feedback, which you see in "My lectures", and internal notes, which only the lecture team sees.

**Speakers added by the lecture team.** The lecture team can enter a speaker itself (for example the selected speakers of 2027). It stores the same details. The lecture team must confirm that the speaker agreed to the publication of name, title and description, and the time of that confirmation is stored. The speaker learns of the entry from the e-mail "Your lecture on the ERN platform", or later when the team sends a private link. [how the lecture team records a hand-added speaker's agreement, and how long that proof is kept]

**The private link.** You get a private link to "My lectures" by e-mail. Anyone with the link can see and change the proposal, so do not forward it. ERN stores only a code of the link, never the link itself. "Send me my link again" sends a new link to the address of the proposal, and old links stop working. Nothing is stored about such a request.

**E-mails.** All e-mails to speakers are fixed texts and never repeat what anyone typed. They pass through ERN's mailbox at the hosting provider.

### What becomes public

- When the lecture team publishes the program: your name (without institution), the title, the description and the level of your lecture. Your name never appears in the events list or in calendar files.
- When a teaching unit is published, and only if you allowed it: the recording, its transcript (your spoken words) and the speaker line. Your slides only if you allowed sharing them.

If you withdraw, or the lecture is canceled, it leaves the public program at once. Past lectures keep their public entry (name, title, description, level). [whether past lectures keep the speaker's name for good]

### Your permissions

From the step "Scheduled", you give or refuse three permissions in "My lectures": "The recording and its transcript may be shown and linked", "The slides may be shared in the teaching package", and "Teachers may adapt the slides". We store your answers, the date, and the version of the permission text. You can withdraw a permission at any time:

- Without the recording permission, the teaching unit goes offline at once. A video on YouTube or Twitch stays there until it is taken down there; ERN takes it down on the same day.
- If you withdraw both slide permissions, your slides file is deleted.
- Packages that teachers have already downloaded cannot be called back.

Older permissions may have been given on paper. Then the platform stores only "Given on paper" and the date. [where paper permissions are kept, and for how long]

### Materials

From "Scheduled", you can upload slides (PDF, PowerPoint or OpenDocument, after you allowed sharing them) and write a reading list, two questions to prepare and an idea for the activity. The lecture team sees them and works them into the teaching unit by hand. The name of the file on your computer is not stored.

### How long proposals are kept

A daily job deletes proposals:

| Case | Deleted |
|---|---|
| Withdrawn, declined or canceled | 90 days after that outcome |
| Deferred to next autumn | 18 months after that, unless reopened |
| "Needs changes" and never revised | 12 months after that |
| Not yet scheduled, nothing changed | 12 months after the last change of step |
| Scheduled or later, with a lecture date | 12 months after the lecture |
| Scheduled or later, without a lecture date | 12 months after the last change of step, unless someone worked on it in that time, a teaching unit was made from it, or a published lecture ahead names it |
| Deleted by the lecture team as spam | At once |

With a proposal, its feedback, internal notes and slides file are deleted.

What stays after a proposal is deleted: the public program entry of lectures that took place, the teaching unit with its public speaker line for as long as your recording permission stands, and the record of your permissions for as long as the unit exists (as proof of your consent). After the proposal is deleted, you change or withdraw a permission by writing to the lecture team at the address in the e-mails you received.

When a membership ends, the member's proposals are unlinked from the account and stay reachable by their private link until they are deleted under the rules above.

### Records

Actions in the teaching area and in "My lectures" are recorded with an account number (or none, for the private link), an action word and the proposal or unit number, for 2 years. No names, titles or texts. When a speaker withdraws a permission, a line with numbers only (no name, title or text) is written to a separate file, so that a restored backup cannot make a lecture public again. These files are deleted about 45 days after the end of their month.

### Visitors of the teaching pages

No account, no tracking. Downloads of packages and files are not recorded. The page behind a private link is not stored by the browser, not indexed by search engines, and passes no address to other sites.

## 8. Reporting a concern

The concern form (built in R1-17) sends your report by e-mail to the Ombudsperson's own mailbox, and to nobody else. The mailbox is read only by the Ombudsperson; it is not forwarded and not shared with the board (decided by Tobi on 9 December 2026). The e-mail is sent at once. The platform stores nothing of the report: no database entry, no session entry, no queued copy, no log line with content, no copy for admins. If sending fails, the page says so and shows your text again, so you can try later or write to ernc@esportsresearch.net. The text only stays on your screen; the platform does not keep it.

You can report anonymously. Name and e-mail address are optional. The form asks which ERN event or platform the concern is about (one or more, with a free text for "Other"), the type of concern (with a free text for "Other"), a description, and anything else you want us to know. If you give an e-mail address, the Ombudsperson can answer you; it is the only way to be answered. If you give details about other people, the Ombudsperson treats them with care.

The e-mail holds nothing about your visit: no internet address, no browser details, and no account, even if you are signed in as a member. The form page is not stored by your browser. A hidden field catches spam robots, and a limit of 10 reports an hour and 30 a day from one network protects the Ombudsperson from floods. For that limit the server keeps a coded value of your network (not readable, not an address) in a counter that expires within a day.

The e-mail passes through ERN's mailbox at the hosting provider and is kept in the Ombudsperson's mailbox. [how long the Ombudsperson keeps concern reports] [when the Ombudsperson may share a report, and with whom] The form's own text says that in serious cases (serious misconduct, threats to safety, legal violations) information may be shared with the ERN executive committee or appropriate authorities. That describes what the Ombudsperson may decide to do later. The website itself sends the report nowhere else.

## 9. How we protect your data

- **Passwords** have at least 12 characters and are stored only as a code that cannot be turned back. When you set a password, the server checks it against known leaked passwords with the Have I Been Pwned service: only the first five characters of a code made from the password are sent, never the password and nothing about you. Existing passwords are not checked.
- **Two-factor sign-in** with an authenticator app is required for admins and offered to every member.
- **Sign-in limits** stop someone from trying many passwords. They count by network in coded form and keep no address.
- **Sessions.** You can sign out your other sessions under "My details". Changing or resetting your password ends your other sessions.
- **Permissions** are checked on the server for every page and every action. Team members see only what their role needs.
- **Encryption in transit.** The site is reached over HTTPS.
- **Records of team accounts.** For accounts with a role beyond member, each sign-in is recorded with the time and a coded value of the network (no address), for 90 days. Role changes, exports and content changes are recorded for 2 years, with numbers and action words only.
- **Backups.** The database is backed up every night. Backups are kept for 30 days, so deleted data stays in them for up to 30 more days. Backups lie in a private folder on the server that cannot be opened from the web.
- **Encrypted copy outside the hosting** [applies once this is live; built in R1-34]: once a week an encrypted copy of the newest backup goes to ERN's cloud storage (Koofr d.o.o., Ljubljana, Slovenia [check the exact company name and address], in the EU [confirm with Koofr]). It also holds the coded list of ended memberships and the record of withdrawn permissions. It is kept 30 days [Koofr trash period, if any: files the platform deleted may stay in Koofr's trash until it is emptied] and can be read only with a key that is kept offline by [roles of the people who keep the backup key].
- **Restores** apply again every ended membership and every withdrawn speaker permission made after the backup, before the site comes back.
- **The hosting provider** keeps its own backups for [all-inkl backup period]. Profile photos are not in our backups (only the file name in the database is), but the hosting's own file backups may keep a deleted photo for that period.

## 10. How long we keep data

| Data | How long |
|---|---|
| Session cookie and session record | About two hours after your last page view, or until you sign out |
| Counters for limits (coded) | Hours, at most a day |
| Technical error log | 14 days |
| List of saved items in your browser (without account) | On your device, until you remove it |
| Open membership application | Until the board decides |
| Declined application | 30 days after the decision |
| Confirmed application | Becomes your account; the application is deleted |
| Record of the membership decision (no name) | [how long the record of membership decisions is kept] |
| Member account | While you are a member; anonymized within one month after you leave |
| Saved publications and searches | Until you remove them, or your membership ends |
| Messages between members | Not stored by the platform |
| Requests to end a membership (e-mail to admins) | [how long the board keeps requests to end a membership in its mailboxes] |
| Records of admin, content, database and teaching actions (numbers and action words) | 2 years |
| Sign-ins of team accounts (time and coded network) | 90 days |
| Found articles with the deciding team member's number | 180 days after the decision |
| Problem reports | 30 days after they were dealt with |
| Lecture proposals, feedback, notes, slides | See the table in section 7 |
| Teaching unit and the speaker's permission record | As long as the unit exists |
| Public program entry of past lectures | [whether past lectures keep the speaker's name for good] |
| Record of withdrawn permissions (numbers only) | About 45 days after the end of its month |
| List of ended memberships (coded, no names) | Kept for good, so an ending is never undone by a restore |
| Paper permissions | [where paper permissions are kept, and for how long] |
| Concern reports | Not stored by the platform; [how long the Ombudsperson keeps concern reports] |
| General Assembly records | Results and attendance: as long as the association exists; who has voted: until the result is confirmed |
| Nightly backups | 30 days |
| Weekly encrypted copy | 30 days |
| Hosting provider's backups | [all-inkl backup period] |
| Sent e-mails at the hosting provider | [whether and how long the hosting keeps copies of sent e-mail] |

## 11. Legal bases

[Draft: the board's lawyer or data protection advisor should confirm each basis.]

- **Membership and its administration** (applying, your account, invitations, voting, leaving): Art. 6 (1) (b) GDPR, as needed for your membership under the statutes.
- **Legal duties** (for example keeping records the association must keep by law, answering your data protection requests): Art. 6 (1) (c) GDPR.
- **Legitimate interests** of ERN (Art. 6 (1) (f) GDPR): running a secure website (session cookie, limits, error log, backups, records of admin actions), the research database and its outside sources, the member directory's messages between members, problem reports, the lecture program and proposals, the concern form, and keeping proof of permissions given. Our interest is to run the network's activities safely and reliably. You can object (section 13).
- **Consent** (Art. 6 (1) (a) GDPR): listing yourself in the member directory and showing your Discord name; the speaker permissions for recordings, transcripts and slides; publishing a speaker's name in the program; loading a YouTube or Twitch player; saving in your browser without an account. You can withdraw consent at any time, with effect for the future.
- **Necessary storage on your device** (§ 25 (2) no. 2 TDDDG): the session cookie and the browser list are strictly necessary for features you use.

## 12. Who receives data

**Processors.** We use service providers that process data on our behalf, under a processing agreement:

- **all-inkl.com ([company name and address of the hosting provider]), Germany:** hosting of the website, the database, the files and backups, and ERN's mailbox that sends all e-mails from the platform.
- **Koofr d.o.o., Ljubljana, Slovenia [check the exact company name and address]** for the weekly encrypted backup copy [applies once this is live]. It cannot read the copy.

**Within ERN.** Admins (board members), and team members as far as their role needs it: the database team for problem reports, the lecture team for proposals, the Ombudsperson for concern reports.

**Other members.** What you choose to show in the directory, and your name and address when you write to a member.

**Outside services contacted by the server** (Crossref, OpenAlex, PubMed, Have I Been Pwned, and Anthropic if the article check is switched on) receive no personal data about visitors or members (section 3).

**E-mail.** E-mails we send pass through your own mail provider.

**Transfers outside the EU.** We do not transfer your personal data outside the EU ourselves. When you start a YouTube or Twitch player, your browser connects to YouTube or Twitch, which may process data in the USA. [safeguard for YouTube] [safeguard for Twitch] If the article check is switched on, public article titles and abstracts (no personal data) are sent to Anthropic in the USA. [safeguard for Anthropic]

## 13. Your rights

You have the right to:

- **access** the data we hold about you (Art. 15 GDPR);
- **correct** wrong data (Art. 16). You can change most details yourself under "My details";
- **deletion** (Art. 17), for example by ending your membership;
- **restriction** of processing (Art. 18);
- **data portability** (Art. 20);
- **object** to processing based on legitimate interests (Art. 21);
- **withdraw consent** at any time, with effect for the future (Art. 7 (3)), for example by switching off your directory listing or withdrawing a speaker permission;
- **complain** to a supervisory authority (Art. 77). The authority for ERN is the Landesbeauftragte für Datenschutz und Informationsfreiheit Nordrhein-Westfalen (LDI NRW). You can also complain to the authority where you live or work.

**"Download my data."** Members can download a file with the data the platform stores about them, under "My details". It contains your account details, your directory settings, saved publications and searches, your lecture proposals with permissions, materials and feedback, your roles, and the dates of your membership, application and agreement.

It does not contain:

- the lecture team's internal notes, the "ERN owner" of a proposal, who wrote each piece of feedback, and your slides file itself (only the upload time). Ask the board for these;
- short-lived technical data: the session record, the coded limit counters, the technical error log, and backups;
- the records of admin actions, and for team accounts the sign-in record [applies once this is live: the download adds your own role history];
- your password and two-factor codes (only the date two-factor was switched on).

Speakers without an account, and anyone else, can ask for access by writing to [e-mail address for data protection questions], or to the lecture team for lecture proposals.

To use your rights, write to [e-mail address for data protection questions]. We answer within one month.

## 14. Changes to this policy

We change this policy when the platform or the law changes. The current version is always on this page.

Last updated: [date of this version]
