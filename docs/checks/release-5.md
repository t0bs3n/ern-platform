# Release 5: check sheet

This sheet is for a person who did not build the platform. Work through it on the staging site. Keep the mockup open next to it: https://claude.ai/artifact/3xy2XMMyknQ2jHrQ7wqD9R. The column "Compare with" names the page in the mockup. You reach it by adding the name to the mockup's address, for example `#ernc27`.

Release 5 adds the way of an abstract: the form on the Submit tab, drafts and private links, reviews, the final decision, the revision, the e-mails to the authors, and the file for the Book of Abstracts. Do all twenty-six tasks on a computer, in the order of the numbers. Three tasks also need a phone: repeat task 3 there. In tasks 6 and 20 open the link on the phone **before** you press "Submit now" or "Submit the revision" on the computer, look at the form and the preview, then finish on the computer.

For every task, write down one of these:
- **OK**: it works as described.
- **Different**: it works, but looks or reads differently from the mockup. Say what differs.
- **Broken**: it does not work. Say what you did and what you saw.

Send the filled-in sheet to Tobi. He passes it to Claude, and each finding becomes a new task.

## Before you start
- **One person does this sheet.** The conference TEST28 can be made only once.
- You need the address of the staging site and its directory password. Tobi gives you both.
- You need **six accounts** on staging, each with its own e-mail address that you or a second tester can read:
  - **T** has the roles "Conference team" and "Reviewer". T never reviews: the second role is needed for tasks 12 and 16.
  - **R1** and **R2** have the role "Reviewer".
  - **E** has the role "Final editor". No admin role: an admin sees more.
  - **A** is an admin (needs the two-factor code). Usually Tobi.
  - **M** is a plain member with an invented name.
- You need **two more e-mail addresses** without an account, here called **X** and **Y**, and later a third one, **Z**. Many mail providers accept `yourname+x@…` for this.
- Use one browser window for each person, or sign out and in. The visitor without an account needs a browser in which nobody is signed in.
- **Staging holds example data** when Tobi has loaded it: the past conference EXAMPLE26, two teaching units, two events and twelve members, all with "(example)" in the title or the institution. Leave them as they are, give these members no role, and do not report them as findings. Where this sheet says that a list shows only your own entries, example entries may stand there too.
- **Only invented data.** Never use a real person's name or a real abstract. Write "(example)" after any institution or title that you invent.
- **The example data has no submissions.** So you first make an invented conference, `TEST28`. ERNC27 stays "the next conference", so TEST28 is not listed on the page "Conferences": open it by typing its address. There is no button to delete a conference: TEST28 stays on staging.
- **The clock.** The conference uses New York time. A deadline "23:59" is early the next morning in Europe.

## Not part of this check
Do not report any of these as broken:
- panels and workshops: they are sent by e-mail, not with this form
- a revision cannot be saved as a draft
- the reviewers are not told what the final editor decided
- the reminder when a deadline comes near: there is none
- the import of abstracts from a file (release 4), and the live page during a conference (release 6)

## Set up (conference team)

Sign in as T. Open "Admin area", then the tab "Conference".

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 1 | Press "Add a conference". Short name `TEST28`, theme `Trying things out (example)`, place `University of Nowhere (example)`, first day 2 October 2028, last day 3 October 2028, format "Hybrid", time zone "America/New_York", time zone name `Nowhere time`. Press "Create as a draft", then "Publish the conference". | "Created as a draft: TEST28. Nobody else sees it until you publish it.", then "Published: TEST28". | `#admin` |
| 2 | Press "Edit" at TEST28. Under "Submissions" tick "Take submissions on this site" and press "Save". Then fill in: deadline in seven days, `23:59`; "Decisions on" in ten days; "Revised abstracts due on" in fourteen days; "Authors register by" in thirty days; strands `Teams and training` and `Fans and communities`, one per line; word limit `100`. Under "Registration" enter host `University of Nowhere (example)`, button text `Register at Nowhere`, address `https://example.org`. Tick the box again if it is not ticked, and save. | First: "Add a deadline and at least one strand first." Then: "Saved: TEST28". | `#admin` |

## An author without an account

Use the browser in which nobody is signed in. Type the staging address with `/conferences/test28/submit` at the end.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 3 | Read the page. Press "Preview and submit" without filling in anything. | The deadline stands on top, with "(Nowhere time)". Then: "Not sent. Please check the marked fields.", and a message at every field with a star, for example "Every abstract has this section." and "Please confirm this." | `#ernc27` (Submit) |
| 4 | Fill in the form: title `Kettles and team spirit (example)`, any format and strand, the name `Zoë Müller`, the e-mail address `not an address`, the university `Universität Nirgendwo (example)`, the co-author `Sam Sample, Example Institute (example)`, one sentence in each of the six sections, a single keyword, both boxes at the end. Press "Preview and submit". Correct the address to **X** and the keywords to `kettle, team, spirit`. Paste a long text of more than 100 words into "Methods" and press the button again. | First: "Enter an e-mail address, for example you@university.edu." and "Enter three to five keywords, separated by commas." Then: "The abstract has … words. The limit is 100, including references." Nothing you typed is lost. The counter below the sections follows while you type. | `#ernc27` (Submit) |
| 5 | Shorten "Methods" and press "Preview and submit". Read the preview, press "Back to edit", then "Save as a draft". | The preview says "Check your abstract. This is how the reviewers will see it." and counts the words. Your text is still there after "Back to edit". Then: "Your draft is saved", with the time and the address X. | `#ernc27` (Submit) |
| 6 | Open the link in the e-mail to X. Press "Preview and submit", tick the two boxes again, press it once more, then "Submit now". | "Your draft is open again, as you left it." The two boxes are empty on purpose: "Please confirm this." At the end "Thank you, your abstract is submitted" with the reference number TEST28-001. | `#submission` |
| 7 | Open the link in the second e-mail to X. Below, under "Lost the link?", type X and press "Send me my link again". Do it once more with an address that never submitted anything. Then open the **old** link and the new one from the e-mail. | The page shows "In review" and the steps up to the registration. Both times the same answer: "If we have a submission from this address, we sent you the link." The old link says "This link does not work anymore." The new one works. The other address gets no e-mail. | `#submission` |
| 8 | Submit a second abstract from the same form: title `Tea in the arena (example)`, name `Sam Sample`, address **Y**, everything else as you like. | Number TEST28-002. | `#ernc27` (Submit) |

## A member

Sign in as M.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 9 | Open the address of the form. Fill in `A draft to delete (example)` and press "Save as a draft". Open "Overview" in the member area, open the draft there, press "Delete this draft", read the question and press the button again. | The form shows your name and address instead of fields. The overview shows "Your TEST28 draft". Then "Delete this draft?" and "The draft is deleted." It is gone from the overview, and the link in the e-mail does not work anymore. | `#members` |
| 10 | Fill in `Kettles at home (example)`, save it as a draft, open it from the overview, tick the two boxes and submit it. Read both e-mails and open both links. | Number TEST28-003. "Your submission page is in your member area." The e-mail says that you sign in first, and holds the address in the member area instead of a private link. The link in the draft e-mail keeps working. The overview says "In review". | `#members` |

## The conference team

Sign in as T.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 11 | Submit an abstract yourself, signed in as T: `The kettle of the team (example)`. Then open "Admin area", "Conference", "Submissions" at TEST28. | Four rows. At TEST28-004 stand only the number and "Your own submission", with nothing to open. The search and the filter "Review status" work. | `#admin` |
| 12 | Open TEST28-001. Look at the list of reviewers, choose R1 and R2 and press "Assign the reviewers". Open TEST28-002, assign only R2, then open "Change the reviewers", remove R2 and assign R1. Assign both to TEST28-003. | R1, R2 and T are in the list. "Assigned: … and …." Then "Removed. The place is free again." Each reviewer gets an e-mail "TEST28: please review an abstract" for every assignment. It holds no title and no name of an author. | `#admin` |
| 13 | Open TEST28-002. Under "Corresponding author" change the e-mail address to **Z** and press "Change name or e-mail address". Then press "Make a new private link". | "Saved. The new address got a new private link, and the old address got a notice." Then "A new private link was sent to the corresponding author. The old link no longer works." Y gets only the notice. Z gets two e-mails, and only the link in the newer one works. | none (new) |

## The reviewers

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 14 | **R1:** open "Admin area", the tab "Conference", "My reviews", then TEST28-001. Press "Save the review" without choosing anything. Then choose "Acceptance subject to revisions", write a comment and save. Change the comment and save again. Review TEST28-002 ("Rejection", with a comment) and TEST28-003 ("Acceptance", with a comment). | The page shows the abstract and the rule about conflicts of interest, but no e-mail address and no other review. First: "Please choose one." and "This field is needed." Then: "Your review is saved. You can change it until the final editor decides." | `#admin` |
| 15 | **R2:** review TEST28-001 ("Acceptance", with a comment). Open TEST28-003, press "I cannot review this: conflict of interest", then "Hand back the review". | "Handed back. The conference team chooses someone else." TEST28-003 is gone from the list. T sees at TEST28-003 that R2 handed it back. | `#admin` |
| 16 | **A:** open TEST28-004 and assign R1 (T cannot: it is T's own). **R1** reviews it with "Acceptance". | T is **not** in the list here, because T wrote this abstract. R1 gets an e-mail and finds it under "My reviews". | `#admin` |

## The final editor

Sign in as E.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 17 | Open TEST28-001. Press "Take over the reviewer comments". Delete the text, choose "Acceptance subject to revisions" and press "Save the decision". Then write a sentence for the authors and save. | The comments come in as "Reviewer 1: …" and "Reviewer 2: …", without names. The empty text is refused: "Please write what the authors should change." Then "Decision saved. It is not sent yet." and the preview of the e-mail. No e-mail has gone out. | `#admin` |
| 18 | Press "Change the decision", change the sentence, save again and press "Send to the author". | "The decision is removed. You can change it now." Your text is still there. At the end "Sent to the corresponding author." The decision has no button "Change the decision" anymore. | `#admin` |
| 19 | Save "Acceptance subject to revisions" with a sentence for TEST28-003, and "Acceptance" for TEST28-004. Open TEST28-002, open "I cannot decide this: conflict of interest" and press "Hand this decision to an admin". | "An admin decides this submission now.", and the form is gone. The list shows the saved decisions as "Not sent". | `#admin` |

## The author again

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 20 | Open the link in the e-mail to X about the decision. Press "Revise the abstract". Change "Methods", tick the boxes if they are empty, press "Preview the revision", then "Submit the revision" and "Open my submission page". | "Revisions requested", with the date and the sentence of the final editor. No reviewer is named. The form has no "Save as a draft". Then "Thank you, your revision is received", and the page says "Revision received". The link stays the same. | `#submission` |

## The decisions go out

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 21 | **A:** open TEST28-002 and save "Rejection" with a sentence. Go to the list and press "Send all saved decisions", read the page and press the button there. Wait two minutes and reload the page. | "3 saved and not sent." Then "Sending 3 decisions. This takes a few minutes." After two minutes at most all three have a date under "Sent to author". Z, M and T each get one e-mail. | `#admin` |
| 22 | **M:** open your submission from the overview, press "Revise the abstract", change "Results" and submit the revision. **E:** open TEST28-001. Look at "Changed in the revision" and open "Show the first version". Save "Acceptance" and send it. Do the same for TEST28-003. **Visitor:** open the link in the new e-mail to X. | M can revise in the member area, without a private link. At TEST28-001 it says "Changed in the revision: Methods." The choice is only "Acceptance" or "Rejection" now. The author sees "Accepted", "Congratulations. Your abstract is part of the TEST28 program." and the button "How to register", which opens the Registration tab. | none (new) |
| 23 | **M:** open the overview and your submission page. Then open "My profile" and press "Download my data". **R1** does the same. | M sees "Decision: Accepted." M's file holds the submission. R1's file holds the reviews that R1 wrote. | `#members` |

## The Book of Abstracts, and taking things away

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 24 | **T:** in the list press "Create abstract drafts from the accepted submissions", then "Create the abstract drafts". Go back to the list, press "Download the accepted abstracts (CSV)". Open the file in Excel with "Data", "From Text/CSV" (comma, UTF-8), or in Numbers. In Excel do not double-click it: that can show everything in one column. | "Created 2 abstract drafts. Check each one before you publish it." T's own abstract is missing in both, and the page says so. The name of the file ends in `not-complete`. The file has two rows, with the revised text and without e-mail addresses. "Zoë Müller" and "Universität" look right. Delete the file afterwards. | `#admin` |
| 25 | **T:** open TEST28-002 and look for "Delete this submission". **A:** open it, press the link, type the password if the site asks, and delete it. Open the link from Z's last e-mail. | T does not have the link. A reads what goes with it, then "The submission is deleted." The link does not work anymore. | none (new) |
| 26 | **T:** open "Edit" at TEST28, take away the tick "Take submissions on this site" and save. **Visitor:** open ERNC27 (if it does not stand under "Conferences", type `/conferences/ernc27` after the staging address) and its tab "Submit". | **Until 31 January 2027** ERNC27's tab leads to the form on the current website. **This is the real form. Look at it, type nothing and send nothing.** The tab "Submit" of TEST28 leads there too until its own deadline. **After that day** it says "The call is closed." and since when, with the address for questions. | `#ernc27` (Submit) |

## The e-mails

Look at all e-mails that came in during the check. Tick each one: it arrived, it reads as it should, and it does **not** repeat your title, your text, a comment of a reviewer or the name of a reviewer or editor.

| Subject | Who got it |
|---|---|
| TEST28: your draft is saved | X, M (twice) |
| TEST28: your abstract TEST28-… is submitted | X, Y, M, T |
| Your new link to My submission | X |
| TEST28: please review an abstract | R1 (four), R2 (three) |
| TEST28: the e-mail address of your submission TEST28-002 was changed | Y |
| TEST28: a new link to your submission TEST28-002 | Z (twice) |
| TEST28: decision on your abstract TEST28-… | X (twice), M (twice), Z, T |
| TEST28: your revised abstract TEST28-… is received | X, M |

Did one of them land in the spam folder? Write down which one and at which provider.

## At the end
- Did every page look right on the phone, with nothing cut off and no sideways scrolling? Look at the form, the preview and the submission page.
- Could you fill in the whole form with the keyboard only, and see where you were?
- Did any page show you something that you should not see: a reviewer's name as an author, an e-mail address as a reviewer?
- Was any text hard to read, unclear or different from the mockup? Note the page and the words.
- As A, take the roles away again from the test accounts.
