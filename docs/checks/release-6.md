# Release 6: check sheet

This sheet is for a person who did not build the platform. Work through it on the staging site. Keep the mockup open next to it: https://claude.ai/artifact/3xy2XMMyknQ2jHrQ7wqD9R. The column "Compare with" names the page in the mockup. You reach it by adding the name to the mockup's address, for example `#events`. Where the mockup has no such page, the column says "no mockup page" and the words in quotation marks are the words on the screen.

Release 6 adds feeds and the calendar: the events page by month with your own time and "Add to calendar" for one entry, "New articles" and "Press" in the member area, the box on the news page, e-mails about new matches of a saved search with a one-click stop link, the press sources and the editor's check of headlines, and new lines on the admin overview.

For every task, write down one of these:
- **OK**: it works as described.
- **Different**: it works, but looks or reads differently from the mockup or this sheet. Say what differs.
- **Broken**: it does not work. Say what you did and what you saw.

Send the filled-in sheet to Tobi. He passes it to Claude, and each finding becomes a new task. Tobi also wants to know about any wording that reads oddly, even when it matches the sheet.

## Two sittings

The saved-search e-mail goes out once a week. So the check is done in two sittings, one week apart.

- **Sitting 1** (about one hour) covers tasks 1 to 18. In it you save two searches with "Every week".
- **During the week** (about 10 minutes, on any day after sitting 1), as the Database Lead, you publish a few found articles (task 19).
- **Sitting 2** (about 30 minutes), at least seven full days after sitting 1, covers tasks 20 to 24: the e-mail and stopping it.

Write the date of sitting 1 here: ______________ and of sitting 2: ______________

## Before you start

- You need the address of the staging site and its directory password. Tobi gives you both.
- **Staging holds example data** when Tobi has loaded it: the past conference EXAMPLE26, two teaching units, two events and twelve members, all with "(example)" in the title or the institution. Leave them as they are, give these members no role, and do not report them as findings. Where this sheet says that a list shows only your own entries, example entries may stand there too.
- You need **two e-mail addresses of your own** that you can read, and a **second browser** (for example Firefox next to Chrome). A private window is not a second browser. You also need a phone with a calendar app, and a computer with a calendar app (Apple Calendar, Outlook or Google Calendar in the browser).
  - **A** is your own account with the roles "Editor" and "Database Lead" (Tobi gives you both). Everything under "as the editor" or "as the Database Lead" is done as A, in the first browser.
  - **B** is a plain member (your second address, an invented name, approved by Tobi). Everything under "as the member" is done as B, in the second browser.
- Tobi or an editor has entered the press sources the board chose (R6-16) on staging and pressed "Collect now" once. Write the names of the sources here: ______________
- Use only invented data for anything you type. If you see a real person's private details anywhere, stop and tell Tobi. Press headlines may name players or managers: that is public news and not a fault.
- **Staging sends real e-mail, but only to the addresses of the accounts on it.** (The one exception is "Report a Concern", which writes to the real Ombudsperson. Do not use it.) The saved-search e-mail goes to B only.
- **Limits that are not faults:**
  - The press sources are collected once a day, early in the morning (Berlin time). "Collect now" collects at once. Each editor can press "Collect now" six times an hour, for all sources together; after that the answer is "You collected six times in the last hour. Please try again later."
  - Members see a headline only after an editor pressed "Show to members". That is on purpose.
  - The saved-search e-mail never names a search word in its subject. That is on purpose.
  - Entries published in the last five minutes before the e-mail is sent wait for the next e-mail. That is on purpose.
  - A link in an e-mail that was sent before a backup restore may stop working. Its page then says how to stop the e-mails after signing in.
- **Not checked by this sheet.** The nightly deletion of old headlines (30 days or 12 months) and of old stop links (180 days), the overview lines that need days to pass (a source that failed for three days, e-mails stuck for 30 minutes), and a backup restore. The final privacy policy (R6-15), the choice of sources (R6-16) and the mail settings of the domain (R6-17) are separate tasks of Tobi and the board. Do not report them.

## Not part of this release

Do not report any of these as broken. They are not built, on purpose.

- A month grid (calendar view) of events. The events page stays a list with month headings.
- A public press page or a public press feed. Press is for members only. The start page has no "For members" block.
- Summaries, pictures or authors of press articles. Only the headline, its link, date, source and one category are shown.
- Members suggesting press sources. Editors add them.
- E-mails about new articles other than for a saved search, and e-mails about news or events.
- The tag "First presented at ERNC26" on new articles.
- General Assemblies added to the events by themselves. An editor adds them as "Association" events.
- Stopping the e-mails of only one search from the e-mail. The link stops all of them; the member can switch single searches on again in the saved library.
- A Discord bot and Ernie (the assistant).

## Sitting 1: as a visitor (signed out, first browser)

**Before you start:** tasks 1, 2 and 5 need an event with a time of day. The example data has one ("Example evening", about three weeks after Tobi loaded it). If it is not there or is over, enter one as the editor under "Content", "Events" first (invented, for example "Test evening (example)"). Tasks 9, 19 and 20 need the nightly article search: wait one night after it was switched on. The "Unsubscribe" button of the mail program (tasks 22 and 24) cannot work on staging, because the staging site asks for the directory password. Use the link of task 23 there.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 1 | Open "Events": it is not in the menu, so press "All events and deadlines" on the start page. Read the line above the list. Look at the headings and the order. Then set your computer's time zone to another one (for example New York) and reload the page. | Headings by month ("January 2027", "March 2027", ...) in order, each entry under the month of its first day. The line says "Times are local to the event, with your own time (<your zone>) in brackets. Dates without a time are deadlines that end with the day." Each entry with a time shows the event's own time and zone. Only where your own time differs from the event's time (after you changed the time zone), "(<time> your time)" follows. All-day entries (deadlines, conference days) never show an own time. Set the time zone back afterwards. | `#events` |
| 2 | Press the chips "Conferences", "Lectures", "Deadlines", "Association" and "Everything" one after the other. | Each chip shows only its kind, and the month headings above them stay. The chip you pressed is marked. | `#events` |
| 3 | In your browser's settings switch JavaScript off (or ask Tobi how), and open "Events" again. | The line says "Times are shown in the time zone of the event, which is named next to the time. Dates without a time are deadlines that end with the day." There is no "your time". The chips still work. Switch JavaScript on again afterwards. | `#events` |
| 4 | On a **deadline** (for example an abstract deadline) press "Add to calendar". Open the downloaded file in the calendar app of your computer. | A file named `ern-conference-...ics` (a conference date) or `ern-event-...ics` (a deadline an editor entered) downloads. The calendar app offers to add one all-day entry on the right day with the deadline's title. Nothing else is added. | `#events` |
| 5 | On a **timed event** (an Association event or a lecture) press "Add to calendar" and open the file in your calendar app. Do the same on the phone. | One entry, at the right time in your own time zone (the calendar app converts it), with its title and place. A lecture's file is named `ern-lecture-<year>-<n>.ics`, its place is "Live on ERN Live", it links back to the lecture page and never names the speaker. An Association event links back only if the editor gave it a link. | `#events` |
| 6 | At the end of the page press "Subscribe to the calendar (.ics)". | The calendar file of all upcoming entries opens or downloads, as before this release. | `#events` |
| 7 | Open "News". Look at the box below the posts. | A box "More for members" with the tag "Members only" and the sentence "Members also get new journal articles and the esports press, picked up every day.", with "Become a member" and "Sign in". | `#news` |

## Sitting 1: as the member (signed in as B, second browser)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 8 | Open "News". | The box is now "More in your member area" with "New journal articles and the esports press, picked up every day." and the buttons "New articles" and "Esports press". | `#news` |
| 9 | Open "Member area" and the tab "New articles". Click one entry. | The line says "<n> articles since <date>, picked up automatically from Crossref, OpenAlex and PubMed. A click opens the entry in the database." and, if there are none, "No new articles in the last 60 days." below it. The newest come first. A click opens the entry's page in the database. With more than one page there are "Older articles" and "Newer articles". | `#members`, tab "New articles" |

## Sitting 1: as the editor (signed in as A, first browser)

Open "Admin area" and the tab "Content".

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 10 | Find the card "Press sources" and open "Open the press sources". Press "Add a source". Fill in the name `Test (example)` and the website `https://news.example.org`. Try the feed address `http://news.example.org/feed` and press "Save". Then try `https://192.0.2.10/feed`. Then press "Back to the press sources". | The list says "The platform reads the public feed of each active source once a day. Headlines may link only to these sites." Each source shows "collected every day" and "Last collected <date>". The first try is refused with "Enter an address that starts with https://.", the second with "Enter the name of the site, not an IP address.". The page says "Not saved." at the top with a link to the field. Nothing is added. | `#admin`, tab "Content", block "Press sources" |
| 11 | On one of the board's sources press "Collect now". Then open "Check the press headlines". | The answer is "Collected: <n> new headlines." (or 0 if nothing is new). The check page "Press headlines" lists "Waiting for a check (<n>)" with "Show to members" and "Leave out" on each headline, and "Open at the source" (opens in a new tab). | no mockup page |
| 12 | Open one waiting headline with "Open at the source" and check that it is about esports. Press "Show to members" on it. Press "Leave out" on another. Then, if there are more than two waiting, press "Show all <k> on this page" on one source's chip. | "Shown to members.", "Left out.", then "<n> headlines shown to members." The shown ones move to "Shown to members", the left-out one to "Left out in the last 7 days". | no mockup page |
| 13 | As B (second browser), open the tab "Press" of the member area. Press each source chip, then "All sources". Click one headline. | The line says "Collected automatically from the sources below, last on <date>. Each headline opens the original article at its source." Only the headlines of task 12 that were shown are listed, not the left-out or waiting ones. Each row: source, date, headline, a category tag. There is a chip for each source with a shown headline; the chips filter by source. A click opens the article on the press site **in a new tab**; the member area stays open. | `#members`, tab "Press" |
| 14 | As A, under "Shown to members" press "Take down" on one headline. As B, reload the tab "Press". | "Taken down." The headline is gone from B's Press tab. Under "Left out in the last 7 days" it can be shown again. | no mockup page |
| 15 | Back on the source list, press "Pause" on one source, then "Resume". Then add a source with an invented name `Test source (example)`, feed `https://news.example.org/feed`, website `https://news.example.org`, and press "Remove" on it, then "Remove the source". | "Paused: <name>. Its feed is not read until you resume it." and no "Collect now" while paused; "Resumed: <name>."; "Added: Test source (example)."; the remove page asks "Remove Test source (example)? Its headlines leave the member area too. This cannot be undone." and then "Removed: Test source (example).". | `#admin`, tab "Content" |
| 16 | Open the tab "Overview" of the admin area as A. | If headlines wait for a check, a line "1 press headline waits for a check" or "<n> press headlines wait for a check", with the owner "Editor" and the button "Check", which opens the check page. If none wait, no such line. (As an admin, Tobi would also see "Saved-search e-mails could not be sent since ..." if the e-mails were stuck for more than 30 minutes; that cannot be provoked here.) | `#admin`, "Needs attention" |

## Sitting 1: saved searches (as the member B)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 17 | Open "Database". Search `esports`, press "Save this search". Then search `training` with one topic chosen and press "Save this search" again. Open "Saved". For the second search choose "Every month" and press "Save" (with scripts on, it may save by itself). Then choose "No e-mail", then "Every week" again. Then, in a private window of the first browser (not signed in), search `doping`, press "Save this search" and open "Saved". | "Search saved in your library. You get an e-mail when new entries match." Both searches start at "Every week". "Saved: every month.", "Saved: no e-mail.", then "Saved: every week.". In the private window the search is kept in the browser only, and the saved library shows it with "Sign in to get an e-mail when new entries match.". Close the private window afterwards. **Leave both of B's searches at "Every week" for sitting 2.** | `#saved` |
| 18 | As B, open the tab "My profile" (page "My details"), find "Download my data" and download the file. Open it in a text editor. | Under the saved searches each search has `emails` ("Every week") and `emails_checked_at`. There is a key `saved_search_emails_sent_on` (empty for now). No link and no code of a link. | no mockup page |

## During the week (as the Database Lead, A)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 19 | On any day after sitting 1, open "Admin area", the tab "Database", the queue of found articles. Choose a topic for three or four articles about esports and press "Publish" on each. Write down their titles: ______________ | "Published in the database." The articles appear at the top of B's tab "New articles" at once. | no mockup page |

## Sitting 2: the e-mail (at least seven days after sitting 1)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 20 | Open B's mailbox. Find the e-mail from ERN. Read the subject and the text, in the mail program on the computer and on the phone. | One e-mail, also for two searches. Subject "New in the ERN database: <n> entries for your saved searches" (no search word). Text: "New entries in the ERN database match your saved searches.", then each search as a heading with its words (for example "esports") and the new entries under it (the articles of task 19 among them), at most 10 per search; only when there are more than 10, "and <k> more. See them in the database". At the end "You get this e-mail because you chose "Every week" or "Every month" for a saved search.", then "Change how often in your saved library:" and "Stop all these e-mails:", each followed by its address as a link, and "Esports Research Network". On the phone nothing runs off the screen. If nothing matched, no e-mail comes: then tell Tobi which articles you published. | no mockup page |
| 21 | Click a title in the e-mail. Then click the address after "Change how often in your saved library:". | The title opens the entry in the database. The address opens the saved library. If you are signed out, it shows the list kept in this browser: press "Sign in", then open "Saved" again. | `#saved` |
| 22 | Look at the top of the e-mail in your mail program (Gmail, Outlook or Apple Mail) for an "Unsubscribe" button next to the sender. Do **not** press it yet. Write down whether it is there: ______ | Large mail programs may show it. Whether they do depends on the sending domain's settings (R6-17), so "not there" is not a fault of the platform; write it down. | no mockup page |
| 23 | Click the address after "Stop all these e-mails:" in the e-mail (signed out, or in another browser). Read the page. Press "Stop these e-mails". Then open the same address again and press the button again. | The page "Stop the e-mails for your saved searches?" says "If you press the button, you get no more e-mails about new entries for any of your saved searches. Your searches stay in your library." After the button: "You get no more e-mails for your saved searches." and "To choose again, sign in and open your saved library." Opening the address again shows the question page again; pressing the button again gives the same answer. Nothing asked for a password. | no mockup page |
| 24 | As B, open "Saved". Then download "Download my data" again. Then set one search to "Every week" again. If the "Unsubscribe" button of task 22 was there, press it in the mail program and look at "Saved" again. If it was not there, set that search to "No e-mail" yourself. | Both searches show "No e-mail" and both are still in the library. The download now lists the day of the e-mail under `saved_search_emails_sent_on`. After "Unsubscribe" in the mail program, every search shows "No e-mail" again; without the button, "Saved: no e-mail.". No more e-mails come. | `#saved` |

## At the end

- Did every page of this release look right on the phone, with nothing cut off and no sideways scrolling? Especially the events page, the two member tabs, the saved library and the e-mail.
- Did you reach every chip, tab, "Add to calendar" and "How often" with the Tab key and see where you were?
- Switch JavaScript off once more (as in task 3) and, as B, open the two member tabs, press a chip and change "How often" with its "Save" button. Did everything still work?
- Did any e-mail contain something it should not (another member's search, a search word in the subject)? Did any e-mail go to someone who should not have got it?
- Did a headline show anything besides headline, source, date and category (a picture, a summary, an author)?
- Was any text hard to read, unclear, or different from this sheet or the mockup? Note the page and the words. Tobi especially wants to know about the wording of the e-mail and of the stop page.
