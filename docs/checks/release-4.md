# Release 4: check sheet

This sheet is for a person who did not build the platform. Work through it on the staging site. Keep the mockup open next to it: https://claude.ai/artifact/3xy2XMMyknQ2jHrQ7wqD9R. The column "Compare with" names the page in the mockup. You reach it by adding the name to the mockup's address, for example `#ernc26`.

Release 4 adds the conference pages: abstracts as pages with search, citation and recording, the program with a personal agenda, registration, sponsors, the Book of Abstracts inside the page, "Is this your abstract?" for authors, and the conference team's work in the admin area. Do all twenty-two tasks on a computer, in the order of the numbers. Repeat tasks 8 to 11 and 17 to 19 on a phone, **each one right after** you did it on the computer: later tasks change what these pages show. In task 10 you see only the open button on the phone.

For every task, write down one of these:
- **OK**: it works as described.
- **Different**: it works, but looks or reads differently from the mockup. Say what differs.
- **Broken**: it does not work. Say what you did and what you saw.

Send the filled-in sheet to Tobi. He passes it to Claude, and each finding becomes a new task.

## Before you start
- **One person does this sheet.** The conference TEST27 can be made only once. While it is published as the next conference (tasks 4 to 14), it stands in the place of ERNC27 on the start page and under "Conferences" for everybody: best play this sheet when nobody plays the sheets of release 1 and 5.
- You need the address of the staging site and its directory password. Tobi gives you both.
- You need **two accounts** on staging:
  - **T** has the role "Conference team". Everything under "conference team" is done as T.
  - **M** is a plain member with an invented name.
- You need **two browsers** (for example Chrome and Firefox): one for T, one for the visitor and M. A private window is not a second browser. For task 19 you also need Safari, and you need a phone.
- Tobi gives you a **link to a short YouTube video** that may be shown and its length in minutes, a **PNG logo** of ERN, and a **Book of Abstracts as PDF** with its number of pages. You also need any small file that ends in `.svg` (if you have none, choose another file that is not a picture). If the browser does not let you choose a wrong file on purpose (tasks 7 and 16), switch the file window to "All files", or rename a copy so that it ends in `.png` (logo) or `.pdf` (book).
- **Staging holds example data** when Tobi has loaded it: the past conference EXAMPLE26, two teaching units, two events and twelve members, all with "(example)" in the title or the institution. Leave them as they are, give these members no role, and do not report them as findings. Where this sheet says that a list shows only your own entries, example entries may stand there too.
- **Only invented data.** Never use a real person's name. Write "(example)" after any institution, sponsor or title that you invent.
- **The next conference starts without abstracts and without a program.** Only the past example conference EXAMPLE26 has them. So you first make an invented conference, `TEST27`, with three abstracts. It lies before ERNC27, so for the time of the check it is "the next conference" on the start page and on Conferences. That is intended. There is no button to delete a conference: TEST27 stays on staging.
- **Your own time.** Behind each program time stands your own time in brackets, for example "10:00 (16:00 your time)". It follows the clock of your computer. The sheet names the conference times only.
- **Do not send anything through "Submit".** The buttons "Submit" and "Submit an abstract" of TEST27 lead to the real form of ERNC27 on the current website. They are not part of this check.

## Not part of this check
Do not report any of these as broken:
- the import of the abstracts from a file: it runs on the live site only, and Tobi checks it there with a trial run
- the submission form, reviews and decisions (release 5), and the live page during a conference (release 6)
- "Videos" of the older conferences leads to YouTube. "Abstracts (PDF)" opens a page with a button to the file on the current website, without the viewer, until the book is uploaded
- the talks "Being an Esports Fan Across Borders" and "Equality Work in Esports" never get a recording (task 3 tries it on purpose)
- open author claims do not show under "Needs attention": they show in the tab "Conference"
- what happens when the browser blocks a part of the book viewer: this was tested by script

## Set up (conference team)

Sign in as T. Open "Admin area", then the tab "Conference".

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 1 | Press "Add a conference". Type `TEST 27` (with a space) as the short name and press "Create as a draft". Then fill in: short name `TEST27`, theme `Trying things out (example)`, place `University of Nowhere (example)`, first day 4 October 2027, last day 5 October 2027, format "Hybrid", time zone "America/New_York", time zone name `Nowhere time`. Press the button again. In the other browser, signed out, open the staging address with `/conferences/test27` at the end. | First: "Use letters and digits only, for example ERNC28." and a message at each empty field. Then: "Created as a draft: TEST27. Nobody else sees it until you publish it." The visitor sees "page not found". | `#admin` |
| 2 | Press the chip "Abstracts", then "Add an abstract". Add three, one after the other. For each: "Authors as printed" `Alex Example, University of Nowhere (example); Sam Sample, Example Institute (example)`; "Author names" `Alex Example` and `Sam Sample`, one per line; page 1, 2 and 3; section 1 with the heading `Introduction` and the text `An invented text about a kettle.`; one line under "References": `Example, A. (2020). An invented article. Journal of Examples. https://doi.org/10.1234/example`. **First:** title `Team voices in small leagues (example)`, "Presentation", keywords `fandom, community`. **Second:** `Fan letters to a town club (example)`, "Presentation", keyword `fandom`. **Third:** `A panel on fair play (example)`, "Panel", keyword `rules`. Go back to the list and press "Publish all drafts", then "Publish 3 drafts". | Each time "Added as a draft." The position counts up by itself. At the end "Published 3 abstracts.", and the list shows three times "Published". | `#admin` |
| 3 | Add a fourth abstract with the title `Equality Work in Esports`, any invented author, "Presentation" and one sentence in section 1. Look at the part "Recording" below the form. Change the sentence in section 1 and press "Save". Press "Publish". | There are no fields for a recording, only: "This talk must never show a recording or a transcript: its presenters asked not to be uploaded." After the change: "Saved." The abstract itself can be published. | none (new) |
| 4 | Press "Details". At the bottom press "Publish the conference". In the other browser, open "Conferences", then TEST27 and its tab "Program". | "Published: TEST27". The visitor sees TEST27 at the top of Conferences. The Program tab says "The program is published here after the review." | `#conferences`, `#ernc27` |
| 5 | Press the chip "Program". Add `Room A` and `Room B`, then `Room A` once more. Press "Add a session" three times: `Opening` (Plenary, 4 October, 09:00 to 09:30), `Session 1` (Parallel session, 4 October, 10:00 to 11:30), `Session 2` (Parallel session, 5 October, 20:00 to 21:00). | The second `Room A` is refused at its field: "This conference already has a room with this name." The sessions stand under their days, in the order of time. | `#admin` |
| 6 | Press "Talks" at Opening. Under "Add an item" add `Welcome` with the speaker line `The invented team`. Press "Talks" at Session 1. Press "Add the talk" without choosing anything. Then add "Team voices" in Room A, 10:00 to 10:30, and "Fan letters" in **Room A**, 10:15 to 10:45. Press "Edit" at "Fan letters", change the room to Room B and save. In Session 2 add the panel in Room A, 20:00 to 21:00. Go back to the program, press "Remove" at Room A, then "Publish the program". | Without a choice: "Choose the talk to place." and "Choose the room." The second talk is added, with a note that it overlaps with "Team voices". In Room B the note is gone. Room A is not removed: "The room Room A has 2 talks and cannot be removed. Move the talks to another room first." At the end: "The program is public. Changes show at once." | `#admin` |
| 7 | In the tab "Conference" press "Sponsors" at TEST27, then "Add a sponsor": `Main Sponsor (example)`, level "Main sponsor", link `https://example.org`, tick "Show on the site", choose the `.svg` file. Press "Add the sponsor". Enter today's date under "The sponsor agreed to be shown on", choose the `.svg` file again and press the button. Then choose the PNG logo and press it once more. Add a second sponsor `Host (example)`, level "Host", without a logo, with the same link, today's date and the tick. Then open "Edit" at TEST27. Under "Registration" enter host `University of Nowhere (example)`, button text `Register at Nowhere`, opening day 1 September 2027, address `https://example.org`, and as fact 1 `Fees` / `None (example)`. Press "Save". | First: "Enter the day the sponsor agreed before you tick "Show on the site"." Then: "The logo must be a PNG or JPEG file. SVG files are not accepted." Then "Added: Main Sponsor (example)." After the last step "Saved: TEST27". | `#admin` |

## As a visitor

Use the other browser, signed out.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 8 | Open the start page and scroll down. Open "Conferences". Open TEST27 and its tab "Sponsors". Press the logo. | The start page has the band "Thank you to our sponsors" with the logo. Conferences shows "TEST27 is hosted by", the host and the logo. The Sponsors tab lists the levels "Host" and "Main sponsor". The logo opens example.org in a new tab. | `#home`, `#conferences`, `#ernc27` |
| 9 | Open the tab "Program". Look at both days. Press the plus at "Welcome", "Team voices" and "Fan letters". Reload the page. Press "My agenda". Press "Add my agenda to my calendar" and open the file. | The line on top says "All times are Nowhere time, with your own time in brackets." (without the second half if your clock is on New York time). The day chip changes the day. After the third plus a notice says "Two talks in your agenda overlap" and names both. After the reload "My agenda" shows 3 and only these three. The calendar entries have the right day and time. | `#ernc26` (Program) |
| 10 | Open the tab "Registration". Then, **as T**, change the opening day to today and save. Reload the page as the visitor and press the button. | First the button is gray, with "The button opens the registration page of University of Nowhere (example) from 1 September 2027." After the change it opens example.org in a new tab. | `#ernc27` (Registration) |
| 11 | At the foot of the page, under "Explore", press "Events and deadlines". | TEST27 stands on 4 October 2027. | `#events` |

## As a member

Stay in the visitor's browser: the three talks are kept there. Sign in as M.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 12 | Look at the first page of the member area. Press "Move the 3 talks saved in this browser into your account". The program opens with "My agenda" switched on. Take "Fan letters" out with its button. Go back to the first page of the member area. | "Your 3 talks are now in your agenda." The button to move is gone and does not come back. After you take the talk out, the notice about the overlap disappears without a reload. The tile "Talks in my agenda" shows 2. | `#members`, `#ernc26` |
| 13 | In the program open "Team voices". On the right, under "Is this your abstract?", press "This is my abstract" without a choice, then choose "Alex Example" and press it again. Open "My profile" and press "Download my data". Open the file. | "Choose which author you are." Then: "You claimed this abstract as Alex Example. The conference team has not checked it yet." The profile lists it under "Abstracts I claimed". The file holds the agenda and the claim. | none (new) |

## As the conference team (more tasks)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 14 | Open "Author claims" at TEST27. Press "Refuse" without a reason. Then press "Confirm". As M, open the abstract again. | "Write a reason. The member sees it." Then "Claim confirmed." M sees "Your name Alex Example links to your researcher page." If M is listed in the member directory, the line "Researcher page: Alex Example" stands under the authors. Signed out, the line is never there. | none (new) |
| 15 | Open "Edit" at TEST27, choose "Past: shown in the archive" and save. Open the abstract "Team voices" in the admin area. Under "Recording" enter the YouTube link and the length, and under "Transcript" two lines: `0:12 Welcome to the kettle.` and `0:40 We look at small leagues.` Press "Save the recording". Look at the abstract page as a visitor. | "Saved." The visitor sees "No recording is available for this talk" and no transcript, because the presenters' agreement is missing. | `#admin` |
| 16 | Tick "The presenters agreed that this recording is shown" and save. Then choose "In writing", enter today's date, tick "A person has checked the transcript" and save. Open the chip "Book". Choose the PNG logo as the file, enter the number of pages and press "Upload the PDF". Then choose the PDF and press it again. | First: "Choose where the presenters agreed." and "Enter the date of the agreement." Then "Saved." The picture is refused with "Choose a PDF file." Then "The PDF is uploaded." | `#admin` |

## As a visitor again (TEST27 is now a past conference)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 17 | Open "Conferences", scroll to the past conferences and press "Abstracts" at TEST27. Type `kettle` and press Enter, clear it and press Enter again, choose "Mon 4 Oct", then "All days", then "With video". | Four entries. The search finds the three abstracts with that word and marks words it finds in titles and names. Monday shows 2, "With video" shows 1. "Clear all filters" brings all back. ERNC27 is the next conference at the top again. | `#ernc26` |
| 18 | Open "Team voices". Press "Play here". Type `leagues` into the search of the transcript. Press "Copy citation" and paste it somewhere. Press the link in the reference. Press the keyword `fandom`. Go back and press a talk under "Related talks", then "Previous abstract". | The video loads only after you press. The transcript finds one passage. The citation begins "Example, A., & Sample, S. (2027). Team voices in small leagues (example) [Abstract]." The link of the invented reference leads to doi.org, which does not know it: that is fine. The keyword shows two abstracts. | `#ernc26`, then open an entry |
| 19 | Open the tab "Book as PDF". Turn a few pages, type a page number, zoom in and out, search a word that is in the book and press "Next match", then search `zzzz`. Press "Open the PDF in a new tab". **Do this in Chrome, Firefox and Safari, and on the phone.** | The first page of the book is drawn inside the page, not the line "The viewer could not open this file." The search lists the pages; for `zzzz` it says "Not found in this book." The button shows the book in the browser's own PDF viewer, never a blank page. Write down the browser if one behaves differently. | `#ernc26` (Book as PDF) |

## Taking things away

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 20 | **Conference team.** Open "Team voices", take away the tick "The presenters agreed that this recording is shown" and save. Look at the abstract page as a visitor. | "The recording is no longer shown." The page shows no video and no transcript. The admin page keeps a line under "Earlier agreements". | `#admin` |
| 21 | **Conference team.** Open "Fan letters" and press "Hide". Look for it as a visitor in the abstracts, in the program and at its old address. Press "Publish". Then open "Program" and press "Take the program offline", look at the program address as a visitor, and publish it again. Open "Book" and press "Remove the file". | While it is hidden, the talk is in none of the three places. After "Publish" it is back, with its place in the program. The program address says "page not found" while the program is offline. "The file is removed.", and the tab "Book as PDF" is gone. | `#admin` |
| 22 | **Tobi or another admin** (needs the two-factor code). First the tester opens "Equality Work in Esports" in the admin area as T and looks for the link "Delete this abstract". Then the admin opens the same page, presses the link, types the password, presses "Confirm", reads the page and presses "Delete this abstract". | T does not have the link. For the admin, the site asks for the password first (not if it was typed in the last 15 minutes), then says what goes with the abstract. At the end: "The abstract is deleted." | none (new) |

## At the end
- Did every page look right on the phone, with nothing cut off and no sideways scrolling? Look at the program, the abstract page and the book.
- Could you reach every button with the Tab key and see where you were, above all the plus buttons in the program, the filters of the abstracts and the book viewer?
- Did any page show you something that only the conference team should see?
- Was any text hard to read, unclear or different from the mockup? Note the page and the words.
- As T, hide the three abstracts that are left, so that nobody takes them for real ones.
