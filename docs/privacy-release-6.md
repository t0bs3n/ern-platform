# What release 6 stores: a list for the board (R6-14)

Status: draft of 21 December 2026, written from the notes of release 6 and checked against the code (`docs/DATA_MODEL.md` "Release 6: Feeds and calendar" with every "As built" paragraph, `docs/DECISIONS.md` sections 2 and 4, the build notes `docs/briefs/R6-01.md` to `R6-13.md`, and the answers of Tobi of 20 December 2026). It is a plain list, not policy text. The board turns it into the new text in the privacy policy (R6-15). Release 6 is not live. No real personal data was used: the list describes kinds of data, never people.

Everything listed here is built. The matching sentences are in `docs/privacy-policy-draft.md` without a marker, because releases 1 to 6 and 8 go live together.

How to read it: where a point could not be confirmed in the code or in the notes, it is marked **[not confirmed]**. A keeping period the board has not yet confirmed is marked **[proposed: the board confirms]**. Points the board must decide are collected in part 9.

Who is meant in this list:

- **Member:** approved, membership not ended, holds the member role.
- **Editor:** a member who holds the role Editor (or Admin). Chooses the press sources and checks the headlines.
- **Visitor:** anyone on the public pages, signed in or not.

## 1. What is stored, per feature

### 1.1 Saved-search e-mails (members; new columns on `saved_searches`, table `digest_stop_links`)

Saved searches exist since release 2 (the search words, a label, the feed address). Release 6 adds e-mails about new matches.

| What | Why | Who sees it | Public? |
|---|---|---|---|
| How often the member wants an e-mail for each saved search: "Every week", "Every month" or "No e-mail" | So the member gets the e-mails they chose | The member, on `/saved` | No |
| When the platform last looked for new entries for that search (`digest_checked_at`) | So an entry is mailed once, and only entries added after the last look count as new | Nobody on a page. In "Download my data" | No |
| One row per e-mail sent: the member's account number, the time, and a fingerprint (sha256) of the stop link's secret part | So the stop link in that e-mail works without signing in | Nobody. It is shown nowhere. "Download my data" lists the **days** on which an e-mail was sent, never a link | No |

What starts where (question 2, decided by Tobi on 20 December 2026): a search saved after release 6 starts at "Every week", as in the mockup, and the page says so at once ("You get an e-mail when new entries match."). Searches saved before release 6, and searches moved from the browser into the account, start at "No e-mail", so nobody gets an e-mail they did not ask for.

**The e-mail.** It goes only to the member's account address, one recipient, at once (never queued, so its text is stored nowhere). Its subject names only the number of new entries ("New in the ERN database: 3 entries for your saved searches"), never a search word. Its body names each of the member's own searches by its label (for example "doping, Psychology") with up to 10 new public database entries each. It holds nothing about other members. It is sent by the job `ern:send-search-digests` at most 20 a minute, only to members whose membership has not ended and who have not asked to end it.

**The stop link.** Every e-mail carries a link that stops **all** saved-search e-mails of that member (question 3), and the same address in the mail headers (`List-Unsubscribe`), so a mail program can show its own "Unsubscribe" button. Opening the link only shows a page; pressing "Stop these e-mails" (or the mail program's button) switches every search of that member to "No e-mail". The searches stay in the library. The link works without signing in: its secret is the only key, it can do nothing but stop the e-mails, and it stops working after 180 days, or at once when the membership ends. The link itself exists only in the e-mail; the platform keeps only its fingerprint and cannot show it again. Anyone who holds the e-mail can stop that member's e-mails, but cannot see or change anything else.

What is never stored: the stop link itself, which member opened which e-mail or entry (no tracking pixel, no counted links), the search words in a log line, in the subject, in a record file or in the stop link row.

### 1.2 Press headlines (members see them; tables `press_sources`, `press_items`)

| What | Why | Who sees it | Public? |
|---|---|---|---|
| The press source: name, the address of its public feed and of its website, active or paused, the times of the last collection and the last success, a fixed word for the last problem, the number of failed days, the two caching values the feed sends back (so the next request can ask "anything new?"), the account number of the editor who added it | To collect the headlines and to link only to that site | Editors and admins. Members see the name only | No |
| Per headline: the headline as plain text (at most 300 characters), the link to the article on the source's site, the article's date, the first category word, when the platform found it, its state (waiting, shown, left out), and the account number of the editor who decided and when | So members see esports press that an editor approved | Members see shown headlines (headline, source, date, category, link). Editors and admins see all | No |

**Where the headlines come from.** Once a day (05:30 UTC), and when an editor presses "Collect now", the server asks each active press site for its public feed. The request carries the server's own internet address and a fixed program name (`ERN-Platform/1.0 (+https://esportsresearch.net)`), and nothing about members or visitors. It is never made while a member's or visitor's page loads. The server fetches only from the sites the editors entered, over `https`, and only from public internet addresses.

**What is kept (question 5).** Only the headline, the link, the date, the source and one category. Never the summary, the text, an image, the author or any HTML from the press site. Headlines can name public people (players, managers, officials); they are the press site's own public headlines.

**An editor approves each headline (question 1).** New headlines wait in a list in the Content tab. Members see a headline only after an editor pressed "Show to members". An editor can take a headline down at any time.

**Opening a headline.** A member who clicks a headline leaves the platform: the article opens on the press site in a new tab, and that site then sees the visit (the member's internet address and browser details, and its own cookies), as with any link. The link is opened with `noreferrer`, so the press site is not told the address of the member area. The platform does not record which member opened which headline. No image of the press site is loaded into a platform page.

### 1.3 New articles in the member area (`/members/articles`)

No new data. The tab lists public database entries by the date they were added. Nothing is recorded about who opened the tab or an entry.

### 1.4 The events page (`/events`) and its calendar files

| What | Why | Who sees it | Public? |
|---|---|---|---|
| Nothing new is stored | | | |

**The visitor's own time.** The page shows each time in the event's own time zone. With JavaScript on, the visitor's browser adds the time in the visitor's own zone and names that zone in the line above the list. This is worked out in the browser only and is never sent to ERN.

**"Add to calendar" (one entry).** Each event and conference row has a button that downloads a calendar file of that one entry (`/events/{entry}.ics`): title, kind, time, place and link, the same as in the calendar subscription `/events.ics`. A lecture row links to the lecture's own calendar file of release 3, which never names the speaker. The file holds the same public text as the page and adds no name. The file is made on request; nothing is stored, no cookie is set and no session is started. The request is counted per network to stop misuse (60 a minute), in coded form only, like the other limits.

### 1.5 The member area's news page box

No new data. Members see links to "New articles" and "Esports press"; visitors see a short sentence about what members find there.

### 1.6 "Download my data"

Adds, for each saved search: how often e-mails are sent (`emails`) and when the platform last looked (`emails_checked_at`); and the days on which a saved-search e-mail was sent to the member (`saved_search_emails_sent_on`, dates only, from the stop link rows, at most 180 days back). Never a stop link or its fingerprint. An editor's decisions on headlines and the sources they added are team work and are not in the download (as with the database team's decisions).

### 1.7 When a membership ends (`AnonymizeMember`, also after a restore)

- The member's saved searches go, with their e-mail settings (as before).
- The member's stop link rows are deleted at once, so no old e-mail link works any more.
- An editor's account number on a source they added and on headlines they decided stays as a number (team work, like the database team's decisions). It points to an anonymized account.
- No e-mail is sent after the end: the job checks the membership again before every e-mail.

## 2. E-mails sent and what they contain

| E-mail | To | Contains | Never contains |
|---|---|---|---|
| New entries for your saved searches | The member's own account address, one recipient | In the subject the number of new entries. In the body the labels of the member's own searches due now, up to 10 new public entries each (title, authors, kind and year, link), "and k more", the stop link, a link to `/saved` to change the setting | A search word in the subject, anything about another member, a tracking image |

When the mail server refuses e-mails, the job stops and tries again; after three refused runs in a row for the same member, that member is skipped for this round. The platform keeps five values, nothing else: the time the sending first failed, the account number of the member whose e-mail was refused, a count, the account number of the member who was skipped last, and the time of the last try. An admin overview line appears after 30 minutes (R6-11). These five values are forgotten when the next e-mail goes out and after a restore.

## 3. Limits

- The stop link page and its button: 30 a minute per network (coded key).
- "Collect now" for a press source: six an hour per editor account.
- One-entry calendar file: 60 a minute per network (coded key).

The keys are coded with the platform's secret key (`LimitKey`), never a plain internet address, and expire within minutes or an hour.

## 4. How long things are kept

| What | Deleted |
|---|---|
| E-mail setting and last look of a saved search | With the search: when the member removes it or the membership ends |
| Stop link rows (account number, time, fingerprint) | 180 days after the e-mail was sent; at once when the membership ends |
| Press headlines waiting for a check | 30 days after they were found (question 5) **[proposed: the board confirms]** |
| Press headlines left out or taken down | 30 days after the editor's decision **[proposed: the board confirms]** |
| Press headlines shown to members | 12 months after the article's date (question 5) **[proposed: the board confirms]** |
| A press source | When an editor removes it; its headlines go with it |
| Log lines of editors' press actions (account number, action word, headline or source number) | 2 years, as all team logs |
| Restore record files `searches-YYYY-MM.txt` and `press-YYYY-MM.txt` | 45 days after their month ends |
| The five values about refused e-mails | When the next e-mail goes out, or at a restore |
| Nightly backups and the weekly encrypted copy | 30 days, as before |

Two daily jobs delete by these rules (`ern:delete-old-press`, `ern:delete-old-stop-links`), also right after a restore.

## 5. What a backup restore does

The same rule as for withdrawn permissions, ended memberships and deleted submissions: a restore repeats what took something away. The platform keeps two small record files (numbers and times only, no search words, no name, no address, no link):

- `searches-YYYY-MM.txt`: a member set a search to "No e-mail", removed a search while e-mails were on, or used the stop link.
- `press-YYYY-MM.txt`: an editor took a shown headline down.

After a restore, these are applied again: e-mails a member stopped after the backup stay stopped, and headlines taken down after the backup stay down. The restore never switches e-mails on and never shows a headline. It sets every search with e-mails on to count "new" from the moment of the restore, so nobody gets an entry twice, and it forgets the three values about refused e-mails. Lost by a restore and done again by hand: headlines shown or left out after the backup, sources added, changed or removed after it, and e-mails switched on after it. The stop links of e-mails sent after the backup no longer work; their page tells the member how to stop the e-mails after signing in.

## 6. Log lines

- Kind `press_source` (added, edited, paused or resumed, removed) and kind `press` (shown, left out, taken down, and the count of headlines deleted by the rules): the editor's account number (none for the deletions by rule and for a take-down applied again by a restore), the action word and the number of the source or headline. No headline, no address.
- The member's own actions (the e-mail setting, the stop link) write no log line, and the sending job writes none when an e-mail goes out.
- A failed collection writes a technical log line with the source number and a fixed word only, never an address, an answer or an error text from outside. A failed or skipped e-mail (it failed, could not be addressed, or was refused three times) logs the account number, the class of the error and its code only.

## 7. Who sees what, in one table

| Data | Member (own) | Other members | Editor | Admin | Visitor |
|---|---|---|---|---|---|
| E-mail setting of a saved search | Yes | No | No | No | No |
| Days on which a saved-search e-mail was sent | In "Download my data" | No | No | No | No |
| Stop link | Only in their own e-mail | No | No | No | No |
| Press sources | Name only | Name only | All | All | No |
| Shown headlines | Yes | Yes | Yes | Yes | No |
| Waiting and left-out headlines, who decided | No | No | Yes | Yes | No |
| "Saved-search e-mails could not be sent since ..." (no name) | No | No | No | Yes | No |
| Events and their calendar files | Yes | Yes | Yes | Yes | Yes |

## 8. Outside services

- **The press sites the board chooses** (R6-16; the mockup names The Esports Radar and The Esports Advocate): the server reads their public feeds once a day. They receive the server's address and the program name, nothing about members. They are not processors: ERN reads public data from them. A member who opens a headline visits the press site directly (1.2).
- **Mail:** the e-mails go out through ERN's mailbox at all-inkl.com, as all platform e-mails (processor, see the policy draft section 13). Large mail services show the "Unsubscribe" button only when the sending domain has SPF and DKIM (R6-17).
- No new outside service is loaded into a page. The content security policy is unchanged.

## 9. Open points for the board

1. **Legal basis of the saved-search e-mail.** The member chooses it per search, and new searches start at "Every week" with a visible sentence. Decide whether the basis is the membership service (Art. 6 (1) (b) GDPR) or consent (Art. 6 (1) (a)), and whether starting at "Every week" fits that basis. The policy draft marks it for the board's advisor.
2. **Search words in an e-mail.** The e-mail names the member's own search in its body (decided by Tobi on 20 December 2026). Search words can be sensitive (for example a health topic). Confirm the policy sentence that they go only to the member's own address, and that a copy stays in the member's mailbox and possibly in the hosting's sent copies (placeholder 7).
3. **The stop link without sign-in.** Anyone who has a member's e-mail can stop that member's saved-search e-mails (nothing else). Confirm that this is acceptable.
4. **Press headlines that name people.** Headlines are kept for 12 months (shown) or 30 days (others). Confirm the periods and the legal basis (legitimate interest of ERN in showing members current esports press, Art. 6 (1) (f) GDPR), and that a person named in a headline can ask an editor to take it down (an editor can do this at once).
5. **The press sites' terms.** Showing headlines with a link must be allowed by each site's terms (R6-16). This is the board's check, not a privacy point, but the privacy policy should name the sites (or say "selected esports news sites") so members know where a click takes them. On 21 December 2026 the board started with The Esports Advocate only, to test the feature (its terms allow quoting and linking; Tobi asks by e-mail about keeping headlines in the platform). The Esports Radar and Esports Pulse stay out until they give written permission.
6. **The server's program name.** The press sites see `ERN-Platform/1.0 (+https://esportsresearch.net)`. Confirm that naming the platform is fine (it is the polite way for a feed reader).
7. **Hosting items still open:** sent copies of e-mail (placeholder 7) and the hosting's own backup period (placeholder 6). **[not confirmed]**
