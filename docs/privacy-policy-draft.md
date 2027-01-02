# Privacy policy: draft for the board

## Note to the board (not part of the policy)

This is a draft, written on 9 December 2026 from the platform's technical documents (`docs/STATUTES.md`, `docs/DECISIONS.md`, `docs/DATA_MODEL.md`, `docs/HUMAN_TODO.md`, `docs/BACKLOG.md`, `docs/privacy-release-3.md`, `docs/privacy-release-8.md`, `docs/privacy-release-4.md`, `docs/privacy-release-5.md`, `docs/privacy-release-6.md`) and checked against the platform's code where possible. It is not legal advice. Please check every section, and if possible have someone with data protection knowledge read it before it is published. The German statutes are binding; the summary used here is a working summary.

How to read it:

- Text in square brackets, like `[postal address of the association]`, is a fact only the board knows. Fill it in or delete the sentence.
- Releases 1 to 6 and 8 go live together, so their sections carry no marker any more (changed on 25 December 2026). Sections marked `[applies once release 9 is live]` describe the atlas. Leave them out of the published text until the atlas goes live. Text marked `[until ... is live]` is true only until then: delete it when that part goes live.
- The policy goes into the admin area as the page "Privacy Policy". The live upload stays blocked until the placeholder text there is replaced.

### Placeholders to fill in

1. Answered 21 December 2026: Unteres Schloß 3, 57072 Siegen, Germany.
2. Answered 21 December 2026: Amtsgericht Siegen (VR 6678).
3. Answered 21 December 2026: board@esportsresearch.net.
4. Answered 21 December 2026: the board (a role, no name).
5. Answered 21 December 2026: none appointed, not required.
6. Answered 21 December 2026: database copies up to about 12 days, file copies up to about 4 weeks (all-inkl's backup page; depends on the package).
7. [whether and how long the hosting keeps copies of sent e-mail] (open: ask all-inkl)
8. Answered 21 December 2026: Koofr's free account, without a processing agreement. Reason: the copy is encrypted before it is uploaded, the key is kept offline by ERN only, and Koofr stores on ISO 27001 certified servers in Germany. The data protection review before going live checks this point on purpose. Storage location in the policy: Germany.
9. Answered 21 December 2026: two members of the board (the second one is still to be named).
10. Answered 21 December 2026: until the case is closed, at most 3 years.
11. Answered 21 December 2026: 3 years after the membership ends.
12. Answered 21 December 2026: as long as the membership lasts, plus 3 years.
13. Answered 21 December 2026: the association does not collect or keep them. The old member list still has dates of birth: that column is removed after the cutover (`docs/HUMAN_TODO.md`, R1-19).
14. (resolved: release 8 adds a profile switch for this, see section 5)
15. (decided by Tobi on 9 December 2026: see section 5)
16. Answered 21 December 2026: by e-mail, kept as long as the teaching unit is online, then 3 years (the 3 years: 26 December 2026).
17. Answered 21 December 2026: scanned in the ERN folder, kept as long as the teaching unit is online, then 3 years (the 3 years: 26 December 2026).
18. Answered 21 December 2026: yes, as part of the archive, as long as the unit is online.
19. Answered 21 December 2026: YouTube (Google) and Twitch (Amazon) under the EU-US Data Privacy Framework; [safeguard for Anthropic] stays open until the article check is switched on. To be confirmed in the final data protection review.
20. [how the Discord member role is given] (open: Discord is being tidied up in a separate project)
21. Answered 21 December 2026: a short standard paragraph (section 3, "Social media"). Extended on 26 December 2026 by ERN's own pages; the final data protection review checks it.
22. [date of this version] (set when the policy is published)
23. Answered 21 December 2026: the 1st and the 2nd chair, each alone, in and out of court (statutes § 9 (5)).
24. Answered 21 December 2026: ALL-INKL.COM - Neue Medien Münnich, Hauptstraße 68, 02742 Friedersdorf, Germany.
25. Answered 21 December 2026, changed on 26 December 2026: ERN hands out nothing. The board forwards the message to that member, who decides whether to answer (the easier way is "Send through ERN").
26. Answered 21 December 2026: no, only what members make public themselves (directory, board on About Us).
27. Answered 21 December 2026: yes, in the board minutes, as long as the association exists.
28. Answered 21 December 2026: only with the reporter's consent, or where the law requires it.
29. Answered on 21 December 2026: Koofr keeps deleted files in its trash for 7 days, then deletes them for good. The text in section 10 now says so.
30. [whether the hosting's database keeps a transaction log or a query log, and for how long] (R8-25; open: ask all-inkl)
31. Answered 21 December 2026: in the board's ERN folder, as long as the association exists.
32. Answered 21 December 2026: ernc@esportsresearch.net (confirmed).
33. Answered 21 December 2026: in the ERN folder, as long as the content is online, then 3 years.
34. Answered 21 December 2026 (changed the same day): The Esports Advocate only, to test the feature. The Esports Radar and Esports Pulse stay out until they give written permission.

### Points where the statutes and the platform differ, or where the board must decide

1. **Applying (§ 5).** The statutes speak of a written application and a written confirmation. The platform takes applications online and confirms by e-mail. **Decided by Tobi on 9 December 2026:** the online application counts as written.
2. **Leaving (§ 6).** Leaving is a right, by written declaration, without the board's agreement. Done by R1-53 on 9 December 2026: the profile, the e-mail to the admins and the admin pages now say that the member has left; the board confirms, and the account is anonymized within one month. This draft says what the statutes say. **Decided by Tobi on 9 December 2026:** the request sent with "End my membership" counts as the written declaration.
3. **Data the association keeps (§ 4 (5)).** The statutes list date of birth, address and phone number. The platform collects none of these. It collects other data the statutes do not list (institution, country, city, career stage, research interests, ORCID iD, Discord name). Decide whether the association keeps the listed data anywhere else (for example the old member list), and whether the statutes or the policy should list what is really kept.
4. **Kind of membership (§ 4, § 15). Built in release 8.** The platform stores whether a member is ordinary or extraordinary, and the honorary mark. Members who were already there start as "Not set" until the board's list is loaded (R8-26). New members get a kind when they are approved or with the import. It does not store association penalties. Section 5 describes it.
5. **E-mail invitations (§ 13 (4)). Built in release 8.** Members can switch on "Send assembly invitations by post, not by e-mail"; admins see the list "Invite in writing". The platform holds no postal address, so the board writes the letters from its own records (placeholder 13).
6. **Contact details for other members (§ 4 (5) sentence 3).** The statutes allow giving a member's name, address, phone and e-mail to another member who asks. The platform never shows e-mail addresses and lists only members who choose to be listed. **Decided by Tobi on 26 December 2026:** ERN hands out nothing and forwards the message to the member, who decides whether to answer.
7. **Publication in association media (§ 4 (5) sentence 2).** The statutes allow publishing name, date of birth and association data. **Decided:** ERN does not do this, and it never publishes a date of birth (Tobi, 21 and 26 December 2026).
8. **Minutes (§ 15). Built in release 8.** The platform keeps the attendance list, the results and the signed minutes as PDF; members read them on the assembly page; all kept as long as the association exists (decided by Tobi on 9 December 2026). The PDF is not in the backups: the board keeps the signed original (placeholder 31).
9. **Online voting and its limits.** The board checks the voting rules and the limit of secrecy against the German statutes (R8-24). The paragraph "Limits of secrecy" in section 5 depends on that answer and on all-inkl's answer about database logs (R8-25, placeholder 30).
10. **Teaching library.** Answered on 26 December 2026 (`docs/DECISIONS.md`, "Sixteen privacy answers"): proof of a hand-added speaker's agreement, paper permissions, past lectures keeping the speaker's name. Guests ask for a copy of their data by e-mail (section 14).
11. **Hosting and processors.** Ask all-inkl for its own backup period and whether it keeps copies of sent e-mail. Check that a processing agreement (Auftragsverarbeitungsvertrag) with all-inkl exists. The same for the cloud storage of the encrypted copy.
12. **Built, live with the next upload:** the switch "Members may write to me" (R1-47) and the role history in "Download my data" (R1-49). Release 8 (General Assembly, profile photos, About Us links, the export with e-mail addresses) goes live with the same first upload, so its parts carry no marker any more.
13. **Concern form wording (9 December 2026, built in R1-17; changed by Tobi on 25 December 2026, R1-89).** The form keeps the text the board and the Ombudsperson approved on the current site, including "represented by its Chairperson" as controller, except for one sentence: the Ombudsperson shares a report with the "executive committee" or with authorities only if the person agrees, or if the law requires it. The Ombudsperson still confirms that sentence before the site goes live. The website sends a report only to the Ombudsperson's mailbox, which only the Ombudsperson reads. Section 9 follows what was built. Points 10 and 28 are answered (21 December 2026).
14. **Social media.** Written on 26 December 2026 (section 3). The final data protection review checks it, above all the sentence on LinkedIn.
15. **E-mails to all members: keeping period (R8-23).** E-mails to all members are kept 2 years after sending and invitations as long as their assembly; both periods were decided by Tobi on 26 December 2026. The text an admin types may name people.
16. **Former board members (R8-23).** A former board member keeps name and years on "About Us" with no end date. **Decided by Tobi on 26 December 2026:** they stay. If somebody asks to be removed, Tobi decides the single case, ideally the second chair.
17. **About Us and the profile (decided 12 December 2026, R8-32).** A linked member is told on "My details" that name and institution are shown publicly on "About Us". The profile of a former board member says nothing about the years that stay; the board decides whether it should.
18. **The member export (R8-23).** It holds e-mail addresses and lives on admins' computers: **decided by Tobi on 26 December 2026:** admins only, deleted after use and after 30 days at the latest.

19. **Conference pages (R4-23). Built in release 4, with the import of accepted abstracts (R4-08, R4-17).** The points of `docs/privacy-release-4.md`, part 8, were answered on 26 December 2026, except the export of the old site (point 7), search engines (10) and the hosting (12). Section 8 carries no marker any more: release 4 goes live with the first upload.
20. **Sending an abstract and review (R5-20). Built in release 5, not live, with the spreadsheet export (R5-15).** Most points of `docs/privacy-release-5.md`, part 9, were answered on 26 December 2026. Still open: the sentence on "My details" (point 3), the handed-back mark (4), copies of e-mails and links (7), the legal bases (10), backups (11), who looks at the e-mail address (12), the hosting (13) and search engines (15).

---

Still open on 21 December 2026: 7 and 30 (ask all-inkl), 20 (Discord, a separate project), 22 (set when published), and the safeguard for Anthropic in 19. The data protection review checks point 8 (Koofr without a processing agreement) on purpose. Before going live, someone with data protection experience reads the whole policy once.

# Privacy Policy

This privacy policy explains what personal data the Esports Research Network e.V. processes on esportsresearch.net, why, for how long, and what rights you have. We have tried to write it in plain words. If anything is unclear, write to us (section 1).

## 1. Who is responsible

The controller under the General Data Protection Regulation (GDPR) is:

Esports Research Network e.V. (ERN e.V.)
Unteres Schloß 3, 57072 Siegen, Germany
Registered association, VR 6678, Amtsgericht Siegen (register court)
Represented by the 1st chair and the 2nd chair, each alone (statutes § 9 (5)).

E-mail for data protection questions: board@esportsresearch.net
Contact for data protection: the board
ERN has not appointed a data protection officer; it is not required to.

For all other questions you can write to board@esportsresearch.net.

## 2. What this policy covers

This policy covers:

- the public website esportsresearch.net, including the research database, the teaching library, the events list and the feeds;
- the member area and the member platform (applying, your profile, the member directory, messages between members, the General Assembly pages);
- the esports press headlines and the e-mails about new matches of your saved searches;
- the atlas of esports research, which names researchers with their published works [applies once release 9 is live];
- the conference pages (abstracts, program, sponsors, the Book of Abstracts, your agenda);
- sending an abstract to a conference, and the review of it (authors, reviewers, the final editor and the conference team);
- the admin area, as far as it holds data about you;
- the association's member register, as far as the platform is part of it.

It does not cover other websites that we link to, such as YouTube, Twitch, ORCID, Discord, X or LinkedIn. They have their own privacy policies. What ERN itself does on its own pages there is in section 3, "Social media".

Where a section is marked "[applies once ... is live]", it describes a part of the platform that is planned but not yet in use.

## 3. Visiting the site without an account

### What is stored when you visit

You can read the public pages without an account. We do not use analytics, tracking or advertising. The pages load no fonts, scripts or images from other companies.

**Cookies.** The site sets one cookie: the session cookie. It is needed for the site to work, for example to protect forms against misuse (CSRF protection) and to keep you signed in. It contains a random identifier, not your name. It ends about two hours after your last page view or when you sign out. There is no "remember me" cookie and no separate CSRF cookie. Because only this technically necessary cookie is set, the site has no cookie banner.

**The session record.** For each session the server keeps a short record (for example the protection code for forms, the address of the last page you opened on this site with its search words, the text of a form that was sent back to you for a correction and, if you are signed in, your account). It holds no internet address and no browser details. It expires about two hours after your last page view and is deleted within a day after that.

**Limits against misuse.** To stop automated misuse, the site counts some requests, for example sign-in attempts, form sends, searches in the research database and requests for the feeds, per network, or per member account for some pages of the member area. These counters are kept only in coded form (a keyed code, not your address) and expire within hours, at most within a day.

**Server logs.** Our hosting provider keeps no access logs for this site (checked on 8 December 2026). The site keeps its own technical error log. It records errors and warnings so we can fix them. It is deleted after 14 days. An entry can contain the values of a database request that failed, so in rare cases it can contain text that someone typed into a form.

**Search and filters.** Search words and filters in the research database and the teaching library are part of the web address. The platform does not log them. Only the short session record holds the last address you opened, until it is deleted.

### Saving publications without an account

If you press "Save" on a publication or "Save this search" without an account, your browser keeps the list on your own device (its local storage). It is not a cookie, and it is not sent to ERN unless you sign in and choose to move it into your account. You can remove entries with "Remove" or delete the list by clearing this site's data in your browser.

**Your conference agenda without an account**. If you press the plus on a talk in a conference program without an account, your browser keeps the numbers of those talks on your own device (local storage, one entry for all conferences). It is not a cookie and nothing is sent to ERN when you press. It is sent only if you sign in and press "Move the talks saved in this browser into your account", or ask for a calendar file (below). Lists of conferences that are over stay in your browser until you clear this site's data. They hold numbers only. [marked for the board: confirm]

### Feeds and calendar files

The site offers RSS feeds (news, new database entries, saved searches) and calendar files for events. They contain public content only. The feed address of a saved search contains its words. Anyone who has the address can read the feed, which lists only public entries.

**One event in your calendar**. On the events page, "Add to calendar" gives you a file with that one event or deadline: title, kind, time, place and link, as in the calendar subscription. It holds the same public text as the page and adds no name (a lecture's file never names the speaker). It is made on request; nothing is stored, and no cookie is set. To stop misuse, these requests are counted per network in coded form, like the other limits.

**Times in your own time zone**. The events page can show each time also in your own time zone. Your browser works this out itself; your time zone is never sent to ERN.

**Your agenda as a calendar file**. "Add my agenda to my calendar" gives you a file to download. For a member it is made from the account's agenda, for a visitor from the talk numbers the browser sends with the button. It holds titles, times, rooms and links of public program entries, and no name, no author and no speaker. It is made on request. It is not stored, logged or kept, and there is no address to subscribe to.

### Embedded videos

Videos from YouTube and Twitch (on the ERN Live page and in the teaching library) do not load when the page opens. Nothing is sent to YouTube or Twitch until you press the button ("Start the player here" on ERN Live, "Play here" in the teaching library). Only then does your browser load the player, from www.youtube-nocookie.com or player.twitch.tv. From that moment YouTube or Twitch receive your internet address and browser details, and they set their own cookies. Data may be processed outside the EU, in particular in the USA (section 13).

The same holds for a recording on the page of a conference abstract ("Play here"). A session of a conference program may link a public stream ("Watch online"). It is a plain link: your browser contacts YouTube, Twitch or ERN Live only when you click.

Buttons such as "Watch on YouTube", the podcast episodes, ORCID iDs and the social media icons in the footer are plain links. Your browser contacts those sites only when you click.

### Services the server contacts

The server itself contacts a few outside services. None of these requests contain data about visitors or members:

- **Crossref, OpenAlex and PubMed:** once a day the server asks these research databases for new articles with fixed search words ("esports", "e-sports", "electronic sports", "competitive gaming"). When a team member adds an entry by its DOI, the server asks Crossref for that DOI. To complete the database, the server also asks Crossref and OpenAlex once for the abstract of each entry with a DOI; only the DOI goes along. The requests carry ERN's shared contact address, as these services ask automated programs to do.
- **Esports press sites chosen by the board**: once a day, and when an editor asks for it, the server reads the public news feeds of the esports news sites the board chose (at present The Esports Advocate). The request carries only the server's own address and the program name "ERN-Platform/1.0", never anything about members or visitors.
- **Have I Been Pwned:** when someone sets a password, the server checks whether it is a known leaked password (section 10). Only the first five characters of a code made from the password leave the server. Nothing about the person is sent.
- **Article check with Anthropic's Claude Haiku [applies once the article check is switched on]:** the titles and abstracts of public articles found by the daily search are sent to Anthropic, so that a language model can suggest whether an article is about esports and which topic fits. Never member data, never anything about visitors. The check is switched off at present.

### Social media

ERN has pages on X, LinkedIn, Twitch, Discord and YouTube. This website only links to them: the icons in the footer are plain links, and nothing from these services loads until you click. Videos from YouTube and Twitch load only after you press "Play here" (see "Embedded videos"). For the pages themselves, the providers' own privacy policies apply too.

**On ERN's own pages there.** If you follow ERN, comment or write to us on one of these services, we see your profile name and what you wrote. We use it to answer you and to run our pages, because we have a legitimate interest in talking with people about esports research (Art. 6 (1) (f) GDPR). We do not copy it into the platform. The provider also processes your data for its own purposes, and possibly outside the EU. Some services show us visitor numbers without names. For those numbers on LinkedIn, LinkedIn and ERN are responsible together (Art. 26 GDPR). You can use this website without these services, and you can always write to us by e-mail instead.

## 4. Membership

### What the association keeps under its statutes

Under § 4 (5) of our statutes, the association keeps, only for its purposes and electronically:

- personal data: name, date of birth, address with phone number, and e-mail address;
- association data: date of joining and leaving, association penalties and honors.

The association does not collect or keep dates of birth, postal addresses or phone numbers. If you exclude e-mail for assembly invitations, the board asks you for a postal address for the letter, uses it only for that and does not store it on the platform. [the board confirms]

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

Only admins (board members hold this role) see applications. If the board confirms your application, the application becomes your member account and the application itself is deleted. If the board declines it, you get an e-mail and the application is deleted 30 days later. In both cases the platform keeps a short record of the decision: the date of the application, the time of your agreement, the time of the decision and which admin decided. It names nobody by itself. It is kept as long as the membership lasts, plus 3 years; after a declined application 3 years. If someone else applied with your e-mail address, write to us: an admin deletes the open application without an e-mail. It stays in backups for the time given in section 11.

**Your member account** holds the details from your application, plus what you add or change under "My details": your ORCID iD, your directory settings, your password (only as a code that cannot be turned back into the password), and, if you switch it on, two-factor sign-in. It also holds the dates when you became a member, confirmed your e-mail address and, if you came from the earlier member list, when you were imported and invited. Your city is seen only by you and the admins, never in the directory. It also holds your kind of membership (ordinary or extraordinary) and whether you are an honorary member (section 5), your choice of invitations by post with the date you made it, and, if you add one, your photo.

If you were on the association's member list before the platform started, your name, e-mail address and the details the list held (institution, country, city, career stage, research interests, ORCID iD, Discord name, member since) were imported once into the platform. You then received an invitation e-mail.

**Who sees your account.** You see and change your own details. Admins see member accounts in the admin area and can export a member list as a spreadsheet. That list holds name, e-mail address, career stage, institution, country, member since, kind of membership, whether you are an honorary member, whether you asked for assembly invitations by post, roles. Members who asked to end their membership are not in it. The board uses it to invite members to the General Assembly and to keep the register of members. Every export is recorded. The file is deleted after use, after 30 days at the latest.

### The member directory and researcher pages

The directory can be seen only by signed-in members. You appear in it only if you switch on "Show me in the member directory" under "My details". It is off when your account is created.

If you are listed, other members see: your name, institution, country, career stage, research interests, ORCID iD and whether you are open to collaboration. They also see your photo, if you added one. Your Discord name is shown only if you also switch on "Show my Discord name in the member directory". Your e-mail address and your city are never shown. The directory never shows anyone who is not listed, not even by direct address.

### Your profile photo



You can add one photo under "My details". It is optional. The platform makes it small (400 by 400 pixels) and writes it as a new picture, which removes the place where it was taken, the camera details and any other hidden data. It is stored in a private folder on the server under a random name. You see it on your own pages. Signed-in members see it next to your name in the member directory and on your researcher page, only if you are listed. It appears on "About Us" only as described below. You can replace or remove it at any time; the old file is deleted at once. It is deleted when your membership ends, and it is part of "Download my data". Photos are not in our nightly backups; the hosting provider's own file backups may keep a deleted photo for up to about 4 weeks (section 10).

### "Send through ERN": messages between members

A signed-in member can write to a listed member who is open to collaboration, with the form on that member's page. ERN forwards the message by e-mail. The platform does not store the message. The e-mail shows the sender's name and e-mail address, so the recipient can answer directly. The recipient's address stays private until they answer. If sending fails, a technical note without the message is written to the error log.

A listed member can switch off "Members may write to me" and stay listed; the form then disappears. Every message e-mail says how to report misuse.

### Requests for another member's contact details

Under § 4 (5) sentence 3 of the statutes, the association may give a member's name, address, phone number and e-mail address (never the date of birth) electronically to another member who asks for it. The platform does not do this by itself. Such requests go to the board. The board hands out no contact details. It forwards your message to that member, who decides whether to answer. The easier way is "Send through ERN" (above).

### Publication in association media

Under § 4 (5) sentence 2 of the statutes, the association may publish a member's name, date of birth and association data (joining, leaving, honors, penalties) in its media when there is an occasion. ERN does not do this: it publishes what members make public themselves (the member directory, the board on About Us). News posts can name people in connection with an event, for example a board election or a talk; posts from the earlier website are kept. ERN never publishes a date of birth. If you want your name removed from a post, write to board@esportsresearch.net.

### About Us: the board and volunteers

The "About Us" page shows the names and roles of the board and the volunteers, with their agreement. An entry can be linked to a member account. Then the page shows the name and the institution from that member's profile, as they are now, and the photo only if the member switches on "Show my photo on About Us" under "My details" (off by default). A photo can stay in browsers and caches for up to 5 minutes after it is switched off or removed. Signed-in members also get a link to the member's researcher page, if the member is listed. Each board entry has a term. When it ends, the entry moves to "Former ERN Board Members" with the name and the years only, without institution, photo or link. After a board election an admin can update the board list from the result; this does not change anyone's admin rights. If a former board member leaves ERN, the entry is unlinked, the institution and the photo are removed, and the name with the years stays under "Former ERN Board Members" as part of the association's history. If you want to be taken out, write to board@esportsresearch.net; ERN decides each case. If you are a volunteer on the page and linked to your account, the entry is removed from "About Us" when your membership ends.

### Leaving

Leaving is your right (§ 6 of the statutes). You declare it to the board in writing; no notice period applies and the board does not have to agree. You can do this under "My details" with "End my membership"; sending it is your written declaration and ends your membership. From that moment you are no longer in the member directory and nobody can write to you through it. Your photo and the link to your page on "About Us" go at once; a volunteer's entry itself goes when the board confirms. The board confirms by e-mail. You can also do it by letter or e-mail to the board.

When you send the request on the platform, the admins receive an e-mail with your name, e-mail address and member-since date. The board keeps these e-mails for 3 years after the membership ends.

Within one month of your declaration, an admin ends your membership on the platform. Your account is then anonymized: your name, e-mail address, institution, country, city, career stage, interests, ORCID iD, Discord name, directory settings, two-factor data and password, your kind of membership, your choice of invitations by post and your photo are removed. Your saved publications and searches and your sessions are deleted. What stays:

- a numbered, empty account row, so that the records in section 11 stay consistent;
- the date your membership ended;
- lines in the records of admin actions (numbers and action words only, no names), until their period of 2 years ends;
- your name on the attendance lists of assemblies you attended, and, if you were a candidate or a vote was about you, your name in that result: the minutes need them (§ 15 (6) of the statutes);
- if you were on the board, your name and years under "Former ERN Board Members" on "About Us". A linked volunteer entry does not stay: it is removed from "About Us";
- your lecture proposals, if you sent any. They are unlinked from your account, keep their own copy of your name and e-mail address, and follow the deletion periods of section 7. You can still reach them with the private link.
- your abstracts sent to a conference and the reviews you wrote, if any. They are unlinked from your account in the same way: a submission keeps its own copy of your name and e-mail address and its private link, a review stays as "Reviewer 1" or "Reviewer 2" with its text, and both follow the deletion periods of section 8. If you want a submission deleted earlier, write to ernc@esportsresearch.net.

The platform also keeps a list of ended memberships outside the database. It holds only coded values for each ending (the account and its application) and the date, no names and no member numbers. If an older backup is ever restored, the platform uses this list to anonymize the account again, and to delete the membership application it came from, before the site comes back.

### Expulsion

A member can be expelled by the General Assembly on the board's request; the member is heard first (§ 7 of the statutes). After an expulsion the account is anonymized in the same way as when a member leaves. The board records an expulsion in its minutes, which are kept as long as the association exists.

## 5. General Assembly



**Your kind of membership.** The platform records whether you are an ordinary or an extraordinary member, and whether you are an honorary member (§ 4 of the statutes). Only ordinary members vote and can be elected to the board (§ 15 (4), § 9 (2)); extraordinary members may attend and speak. Admins set the kind when they confirm your application, with the import of the earlier member list, from the board's list, or by hand. When the General Assembly votes an extraordinary member into an ordinary one (§ 5 (6)), an admin applies that result. You see your own kind under "My details". It is never shown in the directory or on a public page. Each change is recorded with numbers and action words only, for 2 years.

**Invitations.** The board invites all members at least 14 days ahead (§ 13 (4)). An e-mail is enough unless you have expressly excluded it. You can do this under "My details" with "Send assembly invitations by post, not by e-mail". The platform stores the switch and when you turned it on. It holds no postal address: the board asks you for the address for the letter. Admins see the list "Invite in writing" with the names of these members, of members whose invitation could not be delivered by e-mail, and of members who joined after the invitation went out.

**E-mails to all members.** Admins can send one message to all current members, for example news of the association or the invitation. Each e-mail goes to one address only, and nobody sees another member's address. The e-mails go out in small batches through ERN's mailbox at the hosting provider. The platform keeps the subject and the text, when it was sent, by which admin and to how many members, but no list of addresses. If your address cannot be used, your name is kept on a short list so that the board can reach you another way. The invitation holds the date, the place or the video link of the meeting, the agenda and a link to sign in. It holds nothing about you, and never a vote, a result or a candidate. There is no unsubscribe link: messages of the association reach every member, and for invitations you can choose post instead.

**Attendance.** While an assembly is in session, you press "I am present" on its page, and "I am leaving the assembly" when you leave. An admin can add or remove members. The platform keeps your name and kind as they were at that moment, the times you came and left, and whether an admin added or removed you. The minutes must name the members present (§ 15 (6)): after the assembly, every member can read the names and the numbers on the assembly page. Only admins see the times.

**Who may vote.** Only ordinary members on the attendance list vote. The member a vote is about (for example an expulsion or an honorary membership) is left out of that vote (§ 7 (6), § 4 (4)). An admin can leave out further members when the board decides so. A member who has sent "End my membership" does not vote.

**Secret online voting.** Votes are secret, also in elections (§ 15 (2)). For each vote the platform keeps two separate records: who has voted, so that nobody votes twice, and the ballots, which say what was voted. They share nothing except the number of the vote. A ballot holds no name, no account, no time and no internet address, and ballots are stored in random order. Nobody using the platform, admins included, can link a ballot to a person. While a vote is open, admins see only how many have voted, never how. The platform writes no log line, e-mail or other record of what anyone voted. When the result is confirmed, the record of who voted and the ballots are deleted; only the counts stay. Neither record is ever in our own backups. The hosting provider makes its own copies of the whole database and keeps them for up to about 12 days; a copy made while a vote is open can hold both records, still without a link between them. The separate list of members left out of a vote is not secret. It is in our backups for up to 30 days, and in the hosting provider's copies of the database for up to about 12 days.

**Limits of secrecy.** [the board confirms this paragraph after the statutes check] Someone with direct access to the database server at the hosting provider (an admin of the platform has no such access) could, while a vote is open, watch the records appear and match the moment a member voted with the moment a ballot appeared. The database may also keep technical traces that pair the two records until they are deleted. [whether the hosting's database keeps a transaction log or a query log, and for how long] When very few people vote, or everybody votes the same way, the counts themselves show how people voted. This is true of any secret vote.

**Candidates and results.** Only ordinary members can be candidates. Their names are shown only to signed-in members: on the ballot of members who may vote while the election is open, and in the result afterwards. They are never on a public page and never in an e-mail. A result shows the exact counts; for an election, each candidate's votes, whether they were elected, and whether an elected person accepted. A vote about a member names that member in its wording. Only the elected board appears on "About Us", after an admin updates the board list (section 4).

**Results and minutes.** After a vote closes, every member can read its result on the assembly page. The minutes are written and signed outside the platform. An admin uploads the signed minutes as a PDF, and every member can download it from the assembly page (§ 15 (7)). The platform's result sheet for the minute taker holds the chair, the minute taker, the names of the members present and the results. No page shows who voted or when anyone voted.

**How long.** Assemblies, attendance lists with names, votes with their counts, candidates with their names and counts, and the signed minutes are kept as long as the association exists, as the record of its decisions, also after a member leaves. The record of who has voted, the ballots and the list of members left out of a vote are deleted when the result is confirmed or the vote is canceled. Copies of the list of members left out stay in our backups for up to 30 days and in the hosting provider's copies for up to about 12 days. E-mails to all members are kept for 2 years after sending; an invitation is kept as long as its assembly. The short list of members an e-mail could not reach is deleted 90 days after sending (for an invitation, 90 days after the assembly), and at once when a membership ends. The signed minutes are not in our nightly backups. The board keeps the signed original in its ERN folder, as long as the association exists.

## 6. The research database

**Saved library and saved searches.** Signed-in members can save publications (up to 500) and searches (up to 50). Only you see them. They are deleted when you remove them, and when your membership ends. They are part of "Download my data". The search words of a saved search are never written to a log. For saving without an account, see section 3.

**E-mails about new matches**. For each saved search you choose "Every week", "Every month" or "No e-mail". A search you save from now on starts with "Every week", and the page tells you so; searches saved earlier, or moved from your browser, start with "No e-mail". We store your choice and when we last looked for new entries. The e-mail goes only to your account's e-mail address. Its subject gives only the number of new entries; its text names your own searches by their words, with the new public entries. The search words are never written to a log. [the board's advisor confirms the legal basis, section 12]

**Stopping the e-mails**. Every e-mail has a link (and the "Unsubscribe" button of many mail programs) that stops all your saved-search e-mails at once, without signing in. Your searches stay. For each e-mail we keep only a coded form of its link with the time it was sent, for 180 days, so the link works; the link itself is never stored. When your membership ends, these are deleted at once. "Download my data" lists the days on which such an e-mail was sent to you.

**New articles**. The member area lists the newest public database entries. Nothing is recorded about what you open.

**Esports press**. The member area shows headlines from the esports news sites in section 3. We keep only the headline, its link, its date, the site and one category, never the article's text, an image or its author. An editor checks each headline before members see it. Headlines can name people in esports; an editor takes a headline down on request. When you open a headline, the article opens on the news site in a new tab: that site then sees your visit (your internet address and browser details, and its own cookies) under its own privacy policy, but it is not told the address of the member area. We do not record which headline you open. Editors' checks are recorded with their account number and an action word, as other team actions.

**Problem reports.** Anyone can report a problem with a database entry. The report is stored without a name, e-mail address or internet address: only the text you write (up to 1,000 characters) and the entry it belongs to. Please do not write personal data into it. Database team members see reports. A report is deleted 30 days after it was dealt with.

**Authors.** The database lists the authors of published research. These are public bibliographic details, taken from the publications and from Crossref, OpenAlex and PubMed.

**Researchers in the atlas** [applies once release 9 is live]. The atlas shows who studies esports. It names a researcher once at least four of their published works are in the atlas: name, institution, works with topics, and the people they wrote with. It comes from published works, through the ERN literature database, which is built from research databases and publishers [the board names the sources, R9-02], and from the public abstracts of ERN's conferences. Except for these abstracts, we did not collect it from the people themselves. Nothing comes from the member list. To recognize a person again at a later import we also store the ORCID iD, the id in the literature database and a short form of the name; these are never shown. We ask search engines not to list the pages of single people. The pages of topics, themes and countries may be found by search engines; each names up to ten people with the most works on it. [the board's advisor confirms whether this notice is enough or people must be told one by one, Art. 14 GDPR]

**If you do not want to be listed** [applies once release 9 is live]. Use "I do not want to be listed" on your page in the atlas, or write to board@esportsresearch.net. You need no account and no reason. The database team takes you out within one month. You then disappear for good from the lists of people, the drawing of the people and the search for people, and your page is gone. Your works and your ERN abstracts stay, with your name in the citation, as in a library catalog. In the atlas, too, your family name can still stand in the short author line of a work, and the search finds the work by it. Your name in its different forms, your ORCID iD, the id in the literature database and the dates stay in a closed list that only the database team and the import use, because the next import would otherwise bring you back. If you want this entry gone too, write to the board.

**Notes about the atlas** [applies once release 9 is live]. Anyone can report a mistake: works of two people under one name, a missing work, a wrong topic. We store the text you write (up to 1,000 characters), what it is about, and nothing about you as the sender, so we cannot answer. A note is deleted 30 days after it was dealt with.

**Looking at the atlas** [applies once release 9 is live]. We do not record what you choose or search in the drawing; its search runs in your browser. As on every page, only the short session record holds the last page you opened (see section 3): a topic, a theme or a country, never the page of a person or a search for a person.

**"This is me"** [applies once release 9 is live]. A member who is in the member directory can say which person in the atlas they are. Signed-in members then see a link from there to the researcher page. Guests do not see it. Admins see it on your page in the admin area and can remove it, for example when it is wrong. The link goes when you remove it, leave the directory or leave ERN, and when that person is taken out of the atlas. Your entry in the atlas does not depend on your membership: it stays when you leave, unless you ask to be taken out.

**The article check.** See section 3. It is switched off at present.

**Records of the database team.** Actions in the database area (publish, edit, merge and similar) are recorded with the team member's account number and an action word, for 2 years. Articles found by the daily search keep the account number of the team member who decided about them for 180 days after the decision.

## 7. The teaching library and lecture proposals

### Proposing a lecture

Anyone can propose a lecture for the autumn series, with or without an account. The form asks for your name and e-mail address, the lecture (title, short description, intended students, format and length, what students can do afterwards), and optionally your expertise, availability, time zone, materials you offer and support you wish. We use your details only for this proposal. Your internet address and browser details are not stored. The form uses no outside spam service.

If you are a signed-in member, the proposal is linked to your account and a copy of your account's name and e-mail address is stored with it.

**Who sees it.** You (with your private link, or in "My lectures" as a member) and the lecture team. The lecture team also writes feedback, which you see in "My lectures", and internal notes, which only the lecture team sees.

**Speakers added by the lecture team.** The lecture team can enter a speaker itself (for example the selected speakers of 2027). It stores the same details. The lecture team must confirm that the speaker agreed to the publication of name, title and description, and the time of that confirmation is stored. The speaker learns of the entry from the e-mail "Your lecture on the ERN platform", or later when the team sends a private link. The lecture team keeps the speaker's agreement as an e-mail, as long as the teaching unit is online, then 3 years.

**The private link.** You get a private link to "My lectures" by e-mail. Anyone with the link can see and change the proposal, so do not forward it. ERN stores only a code of the link, never the link itself. "Send me my link again" sends a new link to the address of the proposal, and old links stop working. Nothing is stored about such a request.

**E-mails.** All e-mails to speakers are fixed texts and never repeat what anyone typed. They pass through ERN's mailbox at the hosting provider.

### What becomes public

- When the lecture team publishes the program: your name (without institution), the title, the description and the level of your lecture. Your name never appears in the events list or in calendar files.
- When a teaching unit is published, and only if you allowed it: the recording, its transcript (your spoken words) and the speaker line. Your slides only if you allowed sharing them.

If you withdraw, or the lecture is canceled, it leaves the public program at once. Past lectures keep their public entry (name, title, description, level) as part of the archive, also when the teaching unit is no longer online. If you want your name removed, write to board@esportsresearch.net; ERN decides each case.

### Your permissions

From the step "Scheduled", you give or refuse three permissions in "My lectures": "The recording and its transcript may be shown and linked", "The slides may be shared in the teaching package", and "Teachers may adapt the slides for their teaching, with credit to me". We store your answers, the date, and the version of the permission text. You can withdraw a permission at any time:

- Without the recording permission, the teaching unit goes offline at once. A video on YouTube or Twitch stays there until it is taken down there; ERN takes it down on the same day.
- If you withdraw both slide permissions, your slides file is deleted.
- Packages that teachers have already downloaded cannot be called back.

Older permissions may have been given on paper. Then the platform stores only "Given on paper" and the date. The paper is scanned and kept in the ERN folder as long as the teaching unit is online, then 3 years.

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

## 8. Conference pages

[marked for the board: written from `docs/privacy-release-4.md` on 13 December 2026. The board checks it in R4-24.]

ERN's conferences have pages on the site: the call, registration, the program, the abstracts and talks of past conferences, the Book of Abstracts, and the sponsors.

### Authors of abstracts

An abstract page shows what a Book of Abstracts prints: the title, the authors' names and institutions, the text, keywords and references. These pages are public once the conference team has published them. The data comes from the accepted abstracts of the conference, entered by the conference team or imported once from the earlier site. The abstract page shows no e-mail address, no reviews and nothing about abstracts that were not accepted. What the platform stores when you submit an abstract is described under submissions. The Books of Abstracts of ERNC21 and ERNC22 print the authors' e-mail addresses; they are shown as they were printed, until an author asks us to take the address out.

The Book of Abstracts as a PDF is a public document on our server. It stays as the record of what was published, also when an abstract page is hidden.

**Corrections and removal.** Write to ernc@esportsresearch.net. The conference team corrects the abstract page, or hides it on your request, and it disappears from the conference pages at once. Whether an abstract is deleted for good, or a name is taken out of it, ERN decides in each case. The published PDF stays as it was printed, with one exception: if it shows your e-mail address, we take the address out on request.

### Recordings and transcripts

A talk's page shows a recording and its transcript only when the conference team has recorded that the presenters agreed, where they agreed (at registration or in writing) and on which day. We store those three facts and the history of changes to them, with the number of the team member who saved the change, no name. The agreement itself is kept in the ERN folder as long as the content is online, then 3 years. The transcript contains the words spoken in the recording, also those of people who asked a question. Without the agreement nothing is shown, and a talk then shows nothing about a video. If you withdraw your agreement, the conference team removes the recording and the transcript from the page at once. A video on YouTube or Twitch stays there until it is taken down there; ERN takes it down on the same day. A few talks, whose presenters asked not to be uploaded, never show a recording or a transcript.

The recording loads from YouTube or Twitch only after you press "Play here" (section 3).

### Keynote speakers and moderators

The program names the keynote speakers and moderators of items that have no abstract. They agree beforehand, for example by e-mail. ERN keeps that agreement in the ERN folder as long as the content is online, then 3 years.

### Your agenda and your claims (members)

If you are signed in, the talks you add to your agenda are stored in your account: the talk and the time you added it. Only you see them. They are not in a log, not in an e-mail and not in the admin area. You can remove a talk at any time. They are deleted when your membership ends and 90 days after the conference's last day. The agenda of a conference closes after those 90 days. "Download my data" lists them.

If you claim an abstract as its author and the conference team confirms it, signed-in members see a link from the abstract to your researcher page, if you are listed. Your claim and your note are stored until you withdraw it or your membership ends; a refused claim is deleted after 90 days. We send no e-mail about a claim. A visitor without an account sees no link.

### Sponsors

The Sponsors tab, the band on the conference pages and the start page show sponsors that agreed to it: name, level, link and logo, shown only after the conference team has recorded the day the sponsor agreed. We store no contact person. The sponsor of a past conference stays on that conference's pages as a record. The agreements are kept in the ERN folder as long as the content is online, then 3 years.

### Registration

Registration and payment happen at the host of the conference, on its own page. This site stores nothing about your registration. The host's privacy policy applies there.

### Visitors

Reading the conference pages needs no account and sets no cookie beyond the session cookie. The Book of Abstracts viewer is part of our site and contacts no other server. Search words and filters are part of the web address and are not stored, except in the short session record (the last address you opened).

### Sending an abstract and the review of it

[marked for the board: written from `docs/privacy-release-5.md` on 20 December 2026. The board checks it in R5-21.]

When a conference takes submissions on this site, anyone can send an abstract, with or without an account.

**What we store.** For the corresponding author: name, e-mail address and institution, the abstract (title, format, strand, six sections, references, keywords), the days on which the authors cannot present, and two confirmations (that at least one author registers if the abstract is accepted, and that the co-authors agree and are named when it is published). The corresponding author types the names and institutions of the co-authors; we store no e-mail address of a co-author and we do not ask them. A draft can be saved with only an e-mail address. If you are signed in, the submission is linked to your account, and you find it in your member area. We do not store what you typed in a preview, the internet address you sent it from, or your request for a new link.

**Your private link.** If you are not signed in, a private link in the e-mail is your key. We store only a coded value of it, never the link. Anyone who has the link can read your submission and, for a draft or a revision, change it, so do not forward it. A new link (you ask for one, the conference team makes one, or a decision is sent) stops the old one. You can delete a draft yourself with "Delete this draft".

**Who sees it.** The conference team, the final editor and admins see the submissions that were sent (not drafts). Only the conference team and admins see your e-mail address, in the contact box of one submission. Two reviewers, who must be members with the role Reviewer, read the abstract with the authors' names and institutions, without your e-mail address and without the days. A reviewer or team member who is the author of an abstract never sees it in that role. The reviewers' comments go to the final editor and the team. You never see who reviewed your abstract. You see the final editor's decision and feedback only after the decision was sent. The final editor may include the reviewers' comments in that feedback, without the reviewers' names (as "Reviewer 1" and "Reviewer 2").

**E-mails.** We send you e-mail when you save a draft, when you submit, when you send a revision, when a decision is sent, when you ask for a new link, and when the conference team makes a new link or changes the address of your submission (the old address gets a notice). They hold the conference name, the reference number, the decision (Accepted, Revisions requested, Not accepted) and, where it fits, your private link. They never repeat the title, your name, the text of your abstract or the final editor's feedback. We send reviewers one e-mail when they are asked to review (the conference name and a link to "My reviews").

**When your abstract is accepted.** After the decision was sent, the conference team can make an abstract draft from your submission: title, format, text, keywords, references and the names and institutions of all authors as you typed them. It never takes your e-mail address, the days, a review or a decision. The abstract is public only when the conference team publishes it, and then the rules of "Authors of abstracts" above apply. It stays in the archive when your submission is deleted. The conference team can also download the accepted abstracts as a spreadsheet to lay out the Book of Abstracts: number, title, format, text, keywords, references, and the names and institutions of the authors. Only the conference team and admins can download it, and the copy is deleted when the book is done.

**Reviewers and the final editor.** We store which reviewer was asked to review which abstract, the recommendation, the comments, and the times. A review can be changed until the final editor has saved a decision. A reviewer can hand a review back because of a conflict of interest; the text is deleted, no reason is stored, and the reviewer is never offered that abstract again and no longer sees it in any role. The conference team and the final editor see the reviewers' names. The final editor's decision and feedback are stored with the editor's number and the time. The final editor may copy the comments of the reviewers, without names, into the feedback for the authors. Members find their own reviews in "Download my data". Authors can ask to see the comments on their abstract, but not who wrote them. The review page tells reviewers that abstracts are confidential and that their comments may be passed on without their name.

**Corrections and removal.** Write to ernc@esportsresearch.net. The conference team can correct your name or address, or make a new link. An admin can delete your submission at once, with its reviews and decisions, after your request. A draft you can delete yourself.

**How long.** A draft that was never submitted is deleted 30 days after the submission deadline. A submission that was not accepted is deleted 90 days after the decision was sent. A submission for which revisions were requested and never sent is deleted 90 days after the revision day. Every other submission, accepted ones included, is deleted 90 days after the conference's last day. Reviews and decisions are deleted with their submission. If a date is missing, 90 days after the conference's last day counts.

**Limits and robots.** To stop abuse we count sends by network and by address in coded form for at most a day. We do not store internet addresses.

## 9. Reporting a concern

The concern form (built in R1-17) sends your report by e-mail to the Ombudsperson's own mailbox, and to nobody else. The mailbox is read only by the Ombudsperson; it is not forwarded and not shared with the board (decided by Tobi on 9 December 2026). The e-mail is sent at once. The platform stores nothing of the report: no database entry, no session entry, no queued copy, no log line with content, no copy for admins. If sending fails, the page says so and shows your text again, so you can try later or write to ernc@esportsresearch.net. The text only stays on your screen; the platform does not keep it.

You can report anonymously. Name and e-mail address are optional. The form asks which ERN event or platform the concern is about (one or more, with a free text for "Other"), the type of concern (with a free text for "Other"), a description, and anything else you want us to know. If you give an e-mail address, the Ombudsperson can answer you; it is the only way to be answered. If you give details about other people, the Ombudsperson treats them with care.

The e-mail holds nothing about your visit: no internet address, no browser details, and no account, even if you are signed in as a member. The form page is not stored by your browser. A hidden field catches spam robots, and a limit of 10 reports an hour and 30 a day from one network protects the Ombudsperson from floods. For that limit the server keeps a coded value of your network (not readable, not an address) in a counter that expires within a day.

The e-mail passes through ERN's mailbox at the hosting provider and is kept in the Ombudsperson's mailbox. The Ombudsperson keeps a report until the case is closed, at most 3 years. The Ombudsperson shares a report only with the reporter's consent, or where the law requires it. The form says the same. The website itself sends the report nowhere else.

## 10. How we protect your data

- **Passwords** have at least 12 characters and are stored only as a code that cannot be turned back. When you set a password, the server checks it against known leaked passwords with the Have I Been Pwned service: only the first five characters of a code made from the password are sent, never the password and nothing about you. Existing passwords are not checked.
- **Two-factor sign-in** with an authenticator app is required for admins and offered to every member.
- **Sign-in limits** stop someone from trying many passwords. They count by network in coded form and keep no address.
- **Sessions.** You can sign out your other sessions under "My details". Changing or resetting your password ends your other sessions.
- **Permissions** are checked on the server for every page and every action. Team members see only what their role needs.
- **Encryption in transit.** The site is reached over HTTPS.
- **Records of team accounts.** For accounts with a role beyond member, each sign-in is recorded with the time and a coded value of the network (no address), for 90 days. Role changes, exports and content changes are recorded for 2 years, with numbers and action words only.
- **Backups.** The database is backed up every night. Backups are kept for 30 days, so deleted data stays in them for up to 30 more days. Backups lie in a private folder on the server that cannot be opened from the web. The record of who has voted and the ballots are never in these backups. The list of members left out of a vote is in the backups like other data.
- **Encrypted copy outside the hosting** [applies once this is live; built in R1-34]: once a week an encrypted copy of the newest backup goes to ERN's cloud storage (Koofr, on ISO 27001 certified servers in Germany [check the exact company name and address]). It also holds the small record files that a restore needs: the coded list of ended memberships and the records (numbers only) of withdrawn permissions, stopped e-mails and taken-down headlines, deleted submissions, abstracts taken down, and people taken out of the atlas. It is deleted at the next weekly run after 30 days, so it is kept for up to about 5 weeks, and a deleted copy stays in Koofr's trash for 7 more days before Koofr deletes it for good. The copy can be read only with a key that is kept offline by two members of the board.
- **Restores** apply again every ended membership and every withdrawn speaker permission in the teaching library made after the backup, before the site comes back. A photo, a directory entry, a Discord name or messages from other members that a member had switched off stay switched off. If the platform cannot know what a member had switched off, for example because the database was lost, it hides all of these for that member, who can switch them on again. The same is true for the link to the atlas. [the last sentence applies once release 9 is live] A restore also cancels votes that were open in the backup and confirms votes that were closed, with the counts stored at closing. A restore also applies again a presenters' agreement that was withdrawn, an abstract that was hidden on request and an abstract that was deleted after the backup. A restore also deletes again a submission that an admin deleted on request, and a draft that its author deleted, after the backup, and sends no decision by itself. Submissions, drafts and revisions made after the backup are lost and must be sent again. Lecture slides and profile photos that the restored database no longer names stay on the server for up to 60 days after the restore, where nobody can open them, so that a wrong restore can be undone. A restore also stops again the saved-search e-mails that a member stopped after the backup, takes down again the press headlines that an editor took down after it, and never switches e-mails on or shows a headline by itself. The links in saved-search e-mails sent after the backup no longer work; you can stop the e-mails after signing in. A restore also takes everybody out of the atlas again who was taken out after the backup, and, as far as the earlier database can still be read, does not bring back a link "This is me" that was removed. [applies once release 9 is live]
- **The hosting provider** keeps its own backups: database copies for up to about 12 days, file copies for up to about 4 weeks. Profile photos and the signed minutes of assemblies are files and not in our backups (only their file names in the database are), but the hosting's own file backups may keep a deleted photo for that period.

## 11. How long we keep data

| Data | How long |
|---|---|
| Session cookie | About two hours after your last page view, or until you sign out |
| Session record on the server | Expires at the same time, deleted within a day after that |
| Counters for limits (coded) | Hours, at most a day |
| Technical error log | 14 days |
| List of saved items in your browser (without account) | On your device, until you remove it |
| Open membership application | Until the board decides |
| Declined application | 30 days after the decision |
| Confirmed application | Becomes your account; the application is deleted |
| Record of the membership decision (no name) | As long as the membership lasts, plus 3 years; after a declined application 3 years |
| Member account | While you are a member; anonymized within one month after you leave |
| New e-mail address that you have not confirmed yet | Up to 2 days |
| Link to set a new password (your e-mail address and a code) | Valid for 60 minutes, deleted within a day after that |
| Saved publications and searches | Until you remove them, or your membership ends |
| Messages between members | Not stored by the platform |
| Requests to end a membership (e-mail to admins) | 3 years after the membership ends |
| Records of admin, content, database and teaching actions (numbers and action words) | 2 years |
| Sign-ins of team accounts (time and coded network) | 90 days |
| Found articles with the deciding team member's number | 180 days after the decision |
| The number of the team member who reviewed a work | With the work, without an end date; the public page names only the month. [applies once release 9 is live] |
| Problem reports | 30 days after they were dealt with |
| Researchers in the atlas | As long as a work of theirs is in the database, or until they ask to be taken out; without any work: 90 days [the board confirms]. [applies once release 9 is live] |
| The closed list of people who were taken out of the atlas | No end date, because it keeps them out; on request [the board confirms]. [applies once release 9 is live] |
| Lecture proposals, feedback, notes, slides | See the table in section 7 |
| Teaching unit and the speaker's permission record | As long as the unit exists |
| Public program entry of past lectures | As part of the archive, without an end date; if you want your name removed, ERN decides each case |
| Record of withdrawn permissions (numbers only) | About 45 days after the end of its month |
| List of ended memberships (coded, no names) | Kept for good, so an ending is never undone by a restore |
| Paper permissions | Scanned in the ERN folder, as long as the teaching unit is online, then 3 years |
| Concern reports | Not stored by the platform; the Ombudsperson keeps them until the case is closed, at most 3 years |
| Kind of membership, honorary mark, choice of invitations by post | While you are a member |
| Profile photo | Until you remove or replace it, or your membership ends; a photo that the database no longer names after a restore: up to 60 days after the restore |
| Assemblies, attendance lists with names, votes with counts, candidates with names and counts, signed minutes | As long as the association exists |
| Who has voted, ballots | Until the result is confirmed or the vote is canceled; never in our own backups, up to about 12 days in the hosting provider's copies |
| Members left out of a vote | Until the result is confirmed or the vote is canceled; then up to 30 days in our backups and up to about 12 days in the hosting provider's copies |
| E-mails to all members (subject, text, counts) | 2 years after sending; an invitation as long as its assembly |
| List of members an e-mail could not reach | 90 days after sending (an invitation: 90 days after the assembly), or when the membership ends |
| Former board members on About Us (name and years) | No end date: part of the association's history |
| Choice of e-mails for a saved search, and when we last looked | With the search: until you remove it, or your membership ends |
| Coded link of a saved-search e-mail, with the time it was sent | 180 days, or until your membership ends |
| Press headlines waiting for a check, left out or taken down | 30 days after they were found or decided [proposed: the board confirms] |
| Press headlines shown to members | 12 months after the article's date [proposed: the board confirms] |
| Record of stopped e-mails and taken-down headlines (numbers only) | About 45 days after the end of its month |
| Your conference agenda (account) | Until you remove a talk, your membership ends, or 90 days after the conference's last day. |
| Your conference agenda without an account | On your device, until you clear this site's data. |
| Author claim on an abstract | Until you withdraw it or your membership ends; refused: 90 days after the decision. |
| Abstracts with authors' names and institutions, recording and transcript, record of the presenters' agreement, sponsors | As long as the conference archive exists, hidden at once on request. |
| Draft abstract that was never submitted | 30 days after the conference's submission deadline, or when you delete it |
| Submitted abstract that was not accepted | 90 days after the decision was sent |
| Submitted abstract with "Revisions requested" that was never revised | 90 days after the revision day |
| Every other submitted abstract, accepted ones included | 90 days after the conference's last day |
| Reviews and the final editor's decisions | With their submission |
| Restore record of deleted submissions (numbers only) | About 45 days after the end of its month |
| Restore record of abstracts taken down and of people taken out of the atlas (numbers only) | About 45 days after the end of its month [applies once release 9 is live] |
| List a restore keeps of what members had switched off (numbers only) | 31 days after the restore |
| List of roles that a restore changed (member numbers and role words) | Until the next restore |
| Nightly backups | 30 days |
| Weekly encrypted copy | Up to about 5 weeks, then 7 days in the storage's trash |
| Hosting provider's backups | Database copies up to about 12 days, file copies up to about 4 weeks |
| Sent e-mails at the hosting provider | [whether and how long the hosting keeps copies of sent e-mail] |

## 12. Legal bases

[Draft: the board's lawyer or data protection advisor should confirm each basis.]

- **Membership and its administration** (applying, your account, your kind of membership, invitations, attendance, voting, leaving): Art. 6 (1) (b) GDPR, as needed for your membership under the statutes.
- **The record of the General Assembly** (attendance lists, results, candidates, signed minutes), kept after a member leaves: Art. 6 (1) (b) and (f) GDPR, because the statutes require the minutes to name the members present and the exact results (§ 15 (6)), and the association has a legitimate interest in proving its decisions. [the board's advisor confirms]
- **Legal duties** (for example keeping records the association must keep by law, answering your data protection requests): Art. 6 (1) (c) GDPR.
- **Legitimate interests** of ERN (Art. 6 (1) (f) GDPR): running a secure website (session cookie, limits, error log, backups, records of admin actions), the research database and its outside sources, the member directory's messages between members, problem reports, the lecture program and proposals, the concern form, and keeping proof of permissions given, showing the names and years of former board members on About Us, and talking with people on ERN's own pages in social media. Our interest is to run the network's activities safely and reliably. You can object (section 14).
- **Consent** (Art. 6 (1) (a) GDPR): listing yourself in the member directory and showing your Discord name; your profile photo and showing it on About Us; the speaker permissions for recordings, transcripts and slides; publishing a speaker's name in the program; loading a YouTube or Twitch player; saving in your browser without an account. You can withdraw consent at any time, with effect for the future.
- **The conference archive and pages** (authors' names and institutions, the program, sponsors): Art. 6 (1) (f) GDPR, the interest of ERN and of research in a public record of its conferences. Recordings and transcripts: your agreement (Art. 6 (1) (a)). Your agenda and your claims: Art. 6 (1) (b) and (a) [the board's advisor confirms]. Sponsors: the sponsor's agreement. You can object (section 14). [marked for the board]
- **Sending an abstract and its review**: for authors, taking part in the call for abstracts, Art. 6 (1) (b) GDPR; for reviewers and the final editor, and the review process itself, the legitimate interest of ERN in a fair review, Art. 6 (1) (f). The co-authors named by the corresponding author: the same interest and the corresponding author's confirmation that they agree; they can ask the conference team for correction or removal. [the board's advisor confirms]
- **The atlas** [applies once release 9 is live]: the legitimate interest of ERN and of research in an overview of who studies what, Art. 6 (1) (f) GDPR. It names people from published works only. You can object without giving a reason (section 6). "This is me": your choice, Art. 6 (1) (a), which you take back under "My details". [the board's advisor confirms]
- **Saved-search e-mails**: the service you chose in your saved library, Art. 6 (1) (b) GDPR, or your consent, Art. 6 (1) (a), which you withdraw with "No e-mail" or the link in each e-mail. [the board's advisor chooses one] **Press headlines**: the legitimate interest of ERN in showing members current esports news, Art. 6 (1) (f). You can object (section 14). [the board's advisor confirms]
- **Necessary storage on your device** (§ 25 (2) no. 2 TDDDG): the session cookie and the browser list are strictly necessary for features you use.

## 13. Who receives data

**Processors.** We use service providers that process data on our behalf, under a processing agreement:

- **all-inkl.com (ALL-INKL.COM - Neue Medien Münnich, Hauptstraße 68, 02742 Friedersdorf), Germany:** hosting of the website, the database, the files and backups, and ERN's mailbox that sends all e-mails from the platform.

**Storage of the encrypted backup copy.** Koofr [check the exact company name and address] stores the weekly encrypted backup copy on ISO 27001 certified servers in Germany [applies once this is live]. Koofr cannot read the copy: it is encrypted before it leaves our hosting, and the key is kept offline by ERN only. We use Koofr's free account, without a processing agreement, because Koofr never has access to readable data. [the data protection review before going live checks this point]

**Within ERN.** Admins (board members), and team members as far as their role needs it: the database team for problem reports, the lecture team for proposals, the Ombudsperson for concern reports.

**Other members.** What you choose to show in the directory (with your photo, if you added one), your name and address when you write to a member, and, after a General Assembly, the attendance list, the results (including candidates' names) and the signed minutes.

**Everyone, on the conference pages**: authors' names and institutions and abstracts, published recordings and transcripts, keynote speakers' names, and the sponsors that agreed.

**Reviewers and the final editor**: the authors' names, institutions and abstracts of the abstracts they review or decide on, without e-mail addresses for reviewers.

**Everyone.** The "About Us" page is public: the names and roles of the board and the volunteers, the institution of a linked member, and a photo only with the member's switch (section 4).

**Outside services contacted by the server** (Crossref, OpenAlex, PubMed, Have I Been Pwned, and Anthropic if the article check is switched on) receive no personal data about visitors or members (section 3).

**E-mail.** E-mails we send pass through your own mail provider.

**Transfers outside the EU.** We do not transfer your personal data outside the EU ourselves. When you start a YouTube or Twitch player, your browser connects to YouTube or Twitch, which may process data in the USA. YouTube (Google) and Twitch (Amazon) take part in the EU-US Data Privacy Framework. [to be confirmed in the final data protection review] If the article check is switched on, public article titles and abstracts (no personal data) are sent to Anthropic in the USA. [safeguard for Anthropic]

## 14. Your rights

You have the right to:

- **access** the data we hold about you (Art. 15 GDPR);
- **correct** wrong data (Art. 16). You can change most details yourself under "My details";
- **deletion** (Art. 17), for example by ending your membership;
- **restriction** of processing (Art. 18);
- **data portability** (Art. 20);
- **object** to processing based on legitimate interests (Art. 21);
- **withdraw consent** at any time, with effect for the future (Art. 7 (3)), for example by switching off your directory listing or withdrawing a speaker permission;
- **complain** to a supervisory authority (Art. 77). The authority for ERN is the Landesbeauftragte für Datenschutz und Informationsfreiheit Nordrhein-Westfalen (LDI NRW). You can also complain to the authority where you live or work.

**"Download my data."** Members can download a file with the data the platform stores about them, under "My details". It contains your account details, your directory settings, saved publications and searches, your lecture proposals with permissions, materials and feedback, your roles, the person in the atlas you are linked to [applies once release 9 is live], your kind of membership and honorary mark, your choice of invitations by post and its date, your photo and the switch for your photo on About Us, the assemblies you attended with the times you came and left and whether an admin added you to an attendance list, and the dates of your membership, application and agreement. It also has the talks in your conference agenda (conference, title, start time and when you added it) and your claims on abstracts (section 8). It also has your own submissions in full as you typed them (also drafts, with your e-mail address, the co-authors, the version before a revision, and the decisions that were sent to you with their feedback) and, if you are a reviewer, the reviews you wrote (recommendation, comments and times, also reviews you handed back). For each saved search it also has your choice of e-mails and when we last looked for new entries, and it lists the days on which a saved-search e-mail was sent to you.

It does not contain:

- the lecture team's internal notes, the "ERN owner" of a proposal, who wrote each piece of feedback, and your slides file itself (only the upload time). Ask the board for these;
- short-lived technical data: the session record, the coded limit counters, the technical error log, and backups;
- reviews of your own abstracts (except the comments the final editor copied into the feedback you received), who reviewed them, decisions that were not sent, who decided, and the final editor's own decisions;
- the records of admin actions (except your own role history, which the download holds), and for team accounts the coded network value of each sign-in (the times are in the download);
- the note that you, as final editor, declared a conflict of interest for an abstract (only that you did, no reason is stored); ask the board for it;
- lecture proposals and abstracts that you sent without signing in: they belong to an e-mail address, not to your account. Use the private link in the e-mails you received, or write to us;
- anything about how you voted (the platform does not know it), your name in the results of assemblies, and the list of members an e-mail could not reach. The results are on the assembly pages; ask the board for the rest;
- your password and two-factor codes (only the date two-factor was switched on).

Speakers without an account, and anyone else, can ask for access by writing to board@esportsresearch.net, or to the lecture team for lecture proposals.

To use your rights, write to board@esportsresearch.net. For anything about a conference you can also write to ernc@esportsresearch.net. We aim to answer within 14 days, and we answer within one month at the latest.

## 15. Changes to this policy

We change this policy when the platform or the law changes. The current version is always on this page.

Last updated: [date of this version]
