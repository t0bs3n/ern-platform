# Release 1: check sheet

This sheet is for a person who did not build the platform. Work through it on the staging site. Keep the mockup open next to it: https://claude.ai/artifact/3xy2XMMyknQ2jHrQ7wqD9R. The column "Compare with" names the page in the mockup. You reach it by adding the name to the mockup's address, for example `#news`.

Do all thirty-six tasks once, on a computer, in the order of the numbers. Then do the visitor tasks 1 to 8 a second time on a phone. The applicant tasks cannot simply be repeated: an address that has applied once is not taken again.

For every task, write down one of these:
- **OK**: it works as described.
- **Different**: it works, but looks or reads differently from the mockup. Say what differs.
- **Broken**: it does not work. Say what you did and what you saw.

Send the filled-in sheet to Tobi. He passes it to Claude, and each finding becomes a new task.

## Before you start
- You need the address of the staging site and its directory password. Tobi gives you both.
- You need **two e-mail addresses of your own** that you can read during the check, called A and B below. The applicant tasks send real e-mails to them.
- You need the test admin account that Tobi set up on staging.
- For the security tasks (21 to 33) you also need:
  - **An authenticator app** on your phone (any app that makes six-digit codes). Tobi can tell you which ones work.
  - **A third address, C**, that you can read. It can be a second mailbox of your own, or Tobi gives you one. Use invented names and details only. Never use the data of a real member.
  - **A second browser** (for example Firefox next to Chrome). A private window is not enough where the sheet says "second browser".
- **Two-factor on the test admin.** Before you start, Tobi confirms that the test admin has no two-factor sign-in yet, or removes it first (`docs/DEPLOY.md`, "When an admin cannot sign in with two-factor"). **The first time you sign in as the test admin (task 15 or 17), do task 22 first.** From then on the test admin signs in with a code from the authenticator app.
- **Keep the eight recovery codes** (task 22) until the whole check is over. A used recovery code never works again. When you are done, give the unused codes to Tobi or ask him to remove the two-factor sign-in. If every way in is lost, Tobi can use the GitHub workflow "Reset two-factor sign-in" for staging as the last resort.
- If the join page shows "Too many tries" (task 21 and the creation of C), wait an hour.
- **Expected limits, not faults:**
  - After five applications within an hour, the join page shows "Too many tries". If that happens, wait an hour.
  - The mockup shows more than this release builds. Only content that someone has entered appears on staging. Lists without entries are simply not shown.
- **Built since this sheet was written:** Teaching, Report a Concern and the later releases are on staging too. They have their own sheets in `docs/checks/`.
- **The Database pages work but are empty on staging** until the import of release 2 (R2-25): the example publications are not loaded on the server. That is not a fault.

## As a visitor (not signed in)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 1 | Open the start page. Scroll to the end. | You see the welcome block, the next conference with its dates, the latest news and "Coming up". At the bottom are the footer with the board's e-mail address and the links Imprint, Privacy Policy and Code of Conduct. | `#home` |
| 2 | Make the window narrow, or use the phone. Open the menu at the top right and choose "About Us". | The menu opens, lists every section and closes again. The About Us page shows the board and the volunteers. The page never scrolls sideways. | `#about` |
| 3 | Open "News", then open any post. | The list shows the posts, newest first. The post opens with its date, its text and its picture, if it has one. "All news" leads back to the list. | `#news` |
| 4 | Open "Conferences" and press "Read the Call for Abstracts". | The ERNC27 page shows the call, with the key dates under "At a glance". The tabs "Submit" and "Program" are always there. Registration and Sponsors appear only when the conference team has filled them in. From 1 February 2027 (12:59 German time) the page says "The call is closed." instead of showing the button. "Submit an abstract" leads to the submission form on the current website. | `#conferences`, `#ernc27` |
| 5 | On "Conferences", press "Summary" next to ERNC25. | The summary of that conference opens, with its place, dates and description. | `#ernc25` |
| 6 | Open "Live" and "Podcast". | Before you start anything, the Live page shows a picture and the text "The player comes from Twitch. It loads only when you start it…". The player appears only after you press "Start the player here". The Podcast page lists the episodes. | `#live`, `#podcast` |
| 7 | On the start page, under "Coming up", press "All events and deadlines". Then press "Subscribe to the calendar (.ics)". | The page lists the coming dates, nearest first. The button gives a calendar file. Your calendar program can open it, and the dates appear on the right days (and at the right times, for events that have one). | `#events` |
| 8 | Type an old address of the current website into the browser: the staging address followed by `/getinvolved`, then `/ernc25-summary`. Then type an address that does not exist, such as `/nothing-here`. | The old addresses lead to the new Get Involved page and to the ERNC25 page. The address that does not exist shows "Page not found" with a way back to the home page. | (not in the mockup) |

## As an applicant

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 9 | Open "Get Involved", then "Become a Member". Use only the keyboard: Tab to move, Enter to press. Press "Send application" without filling anything in. | You can always see where you are. The form is not sent. At the top you see "Please check the marked fields." Each missing field shows its own message under it. | `#join` |
| 10 | Fill in the form with address **A** and invented details. Tick the box for the Code of Conduct and the privacy policy. Press "Send application". | The page thanks you by your first name and says that the application is received. An e-mail confirming it arrives at address A. | `#join` |
| 11 | Open "Become a Member" again and send the form with address **A** once more. | The page answers the same way, so it does not reveal that the address already applied. No second e-mail arrives. | `#join` |
| 12 | Wait until the admin has approved you (task 18). Open the link in the welcome e-mail, choose a password and press "Set password and sign in". Then press "Sign out" and open the same link a second time. | The first time, the page "Welcome to ERN" asks for a password. After that, you are signed in and see the member area. The second time, the page says "This link was already used". | `#members` |

## As a member (with address A)

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 13 | Sign in on the sign-in page. Then sign out, and use "Forgot your password?" to set a new password. Sign in with it. | Signing in leads to the member area, with your membership. Notices appear there once one is published (task 20). The password e-mail arrives, and the new password works. After you set it, an e-mail "A new password was set for your account" arrives at A. | `#members` |
| 14 | In the member area, open "My profile" (the page "My details"). Change your research interests, tick "Show me in the member directory" and press "Save changes". | The message "Your details are saved." appears. The member directory now lists you, with the details you allowed. | `#members` (profile) |
| 15 | Ask the admin to tick "Show me in the member directory" in the admin's own profile (or do it yourself with the test admin). The form "Send through ERN" is only for members who are open to collaboration, so also tick "I am open to collaboration requests" there, and leave "Members may write to me" ticked. Then, as member A, search the member directory for the admin's name, open their page and send a short message with "Send through ERN". | The search finds the admin. You see "Your message is sent. … gets it by e-mail and can answer you directly." The admin's e-mail address is never shown to you. If you untick "I am open to collaboration requests" or "Members may write to me" for the admin, their page no longer shows the form. If the test admin has a real e-mail address, the message also arrives there. | `#members` (directory) |
| 16 | On "My profile", press "Download my data". | A file downloads that holds your own details, and no other member's. | `#members` (profile) |

## As an admin

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 17 | Send one more application through "Become a Member", now with address **B**. Then sign in with the test admin and open "Admin area". | Under "Needs attention" you see "2 membership applications wait for the board" (A and B) with "Confirm or decline". Members who want to leave, drafts, and other lines such as problem reports in the database appear only when there are some. The tiles show "Applications to confirm", "Members" and "Drafts". | `#admin` |
| 18 | Open "Members". Under "Applications to confirm", press "Approve" for the application with address A (choose the kind of membership first, "Ordinary member"), and "Decline" for the one with address B. | "Approved, welcome e-mail sent" appears, and the welcome e-mail with a link to choose a password arrives at A. "Declined." appears for the other, and a polite e-mail arrives at B. | `#admin` (Members) |
| 19 | In the member list, press "Edit rights" next to member A. Tick "Editor" and press "Save the rights". Sign in as member A and look at the member area. Afterwards, as admin, remove the right again. Then press "Export the list" on the members page. If "Confirm your password" appears, type the password, press "Confirm", then press the button again (task 24 checks this in detail). | The message "Rights saved for …: Member, Editor." appears. Member A now sees "Admin area" in the member area, and there the Content tab. The export is a spreadsheet file of the members. | `#admin` (Members) |
| 20 | As admin, open "Content". Press "New post", write a post, choose "Draft" and press "Save". Look at the news page as a visitor. Then edit the post, choose "Published", leave the date empty and press "Save". Do the same with "New notice". | The draft does not appear on the news page. Once published, it appears there at once, with today's date. A published notice appears in the member area under "Notices". | `#admin` (Content) |

## Security checks

Do these after tasks 1 to 20. They need the test admin, member A (task 12) and a third person, C. **Create C like this, with no real data:** open "Become a Member" in a private window, fill in invented details (an invented name and "(example)" after the institution) and address C, and send. As admin, open "Members" and press "Approve" for C. C opens the link in the welcome e-mail and chooses a password of at least 12 characters (tick "Show me in the member directory" under "My profile" afterwards, so task 33 can check the directory). Write down C's password somewhere safe for the check.

| # | What to do | What should happen | Compare with |
|---|---|---|---|
| 21 | Open the site in a **private window** (so the newest design is certain). Sign in as member A. Open "My profile", scroll to "Change password", type a **wrong** current password and a new one twice, press "Change password". Then send the empty form at "Become a Member" Then sign out, and sign in once with a wrong password. | A red box at the top says "Not saved. Please check the marked field." It holds a link. When you press the link, the page jumps to "Current password", which has a red line on its left and the red message "The password is not right." The empty application shows "Not sent. Please check the marked fields." The wrong sign-in shows "Not signed in. Please check the marked field.", also with a link. On a phone, nothing scrolls sideways. If you ever send a form and see no box and no message, mark it Broken. | (not in the mockup) |
| 22 | Sign in as the test admin. You are taken to a setup page and cannot open anything else. Press "Set up two-factor sign-in". Scan the picture with your authenticator app, type the six-digit code and press "Confirm". Write down the eight recovery codes. | The page shows eight recovery codes once. Afterwards, "My details" shows two-factor sign-in as "On since" with today's date. Keep the codes until the check is over (see "Before you start"). | (not in the mockup) |
| 23 | Sign out. Sign in as the test admin with the password. Type the code from the app. Sign out again. Sign in again, press "Use a recovery code instead" and type one recovery code. Sign out and try **the same recovery code** a second time. | The password alone does not open the admin area: a code is asked for. The app code works. A recovery code works once. The second time with the same code it is refused. | (not in the mockup) |
| 24 | Sign out and sign in as the test admin again (with a code). Wait until at least 15 minutes have passed since you signed in, or sign in fresh. Open "Members", open member A, press "Edit rights", tick "Editor" and press "Save the rights". | The page "Confirm your password" appears and **nothing is saved**. Type the password and press "Confirm". You are back on the member's page with "Password confirmed. Nothing has been saved or done yet. If you changed something on this page, change it again. Then press the button." Tick "Editor" again and press "Save the rights": the rights are saved. Remove the right again the same way. "Export the list" on the members page works the same way. | (not in the mockup) |
| 25 | As member A, open "My profile", "Change password". Type the current password and an 11-character password in both new fields, and press "Change password". Then do the same with `password1234` in both fields. | The 11-character password is refused with "Choose a password of at least 12 characters." `password1234` is refused with "This password has appeared in a data leak. Choose another one." If `password1234` is accepted, mark the task Broken, and write down that A's password is now `password1234`. | (not in the mockup) |
| 26 | Sign in as member A in two browsers, 1 and 2. In browser 1, open "My profile", "Change password". Type the current password, a new long unusual password twice, and press "Change password". Then click any link in browser 2. | Browser 1 shows "Your new password is saved. Your other sessions are signed out." and stays signed in. Browser 2 is sent to the sign-in page at its next click. The new password works. | (not in the mockup) |
| 27 | Sign in as member A in browser 2 again. In browser 1, under "Signed in elsewhere", type the password and press "Sign out my other sessions". Click any link in browser 2. | Browser 2 is sent to the sign-in page at its next click. Browser 1 stays signed in. | (not in the mockup) |
| 28 | Sign in as member A, open "My profile", then press "Sign out". Now press the browser's Back button several times. | You never see a page with member data. You see the sign-in page, or the browser loads the page again and sends you to the sign-in page. Repeat as the test admin on a page of the admin area. | (not in the mockup) |
| 29 | As admin, open Members, in the member list press "Edit rights" next to C, tick "Admin" and press "Save the rights" (confirm the password if asked). Then remove the right again the same way. | After giving the right, C gets the e-mail "The admin role was given to an account" (all admins do too). After removing it, "The admin role was removed from an account" arrives. The e-mails name C and the time, and show no member's e-mail address and no password. | (not in the mockup) |
| 30 | As admin, open "Admin area", "System", then press the chip "Logs". Switch between Members, Database, Content and Sign-ins. | You see lists of what was done, newest first, with the time and the name. After task 29 the top line of "Members" says that a role was given or removed. "Sign-ins" lists your own sign-ins with time and name, and **never an internet address**. The page has no buttons that change anything. In the second browser, sign in as member A and open the staging address followed by `/admin/system/logs/members`: the page "No access" appears. "Content" shows the post and notice from task 20. | (not in the mockup) |
| 31 | On the page "System", look at the row "Newest backup". | It shows the time of the last backup. If the last backup is older than a day, or there is none, a warning says "The newest backup is older than a day. Check the scheduled job." or "There is no backup yet. Check the scheduled job." On a staging site with the scheduled job off, the warning is expected. Write down what you saw. Also write down the internet address that the page "System" shows for you ("The platform sees your internet address as …") and give it to Tobi for his proxy check. | (not in the mockup) |
| 32 | Sign in as member C. Under "My profile", tick "I want to end my ERN membership" and press "End my membership". Sign in as the test admin, open "Admin area". In the member list, press "Edit rights" next to C, and in the card "End of membership" press "Mark as handled" (the request was sent by mistake). | After sending, the profile shows "You left ERN on <today>." and "Your account is anonymized within one month." instead of the form. The admin overview shows "1 member has left and waits to be ended", and the member page shows "Left on <today>". After "Mark as handled" you see "The request is marked as handled. The membership continues." C can still sign in and the form "End my membership" is back on the profile. | (not in the mockup) |
| 33 | As C, send the request again (same steps). As admin, in the member list press "Edit rights" next to C, press "End membership" in the card "End of membership", read the page, then press "End membership" again (confirm the password if asked). Then try to sign in as C. Then, as member A, search the member directory for C's name. | You land on the member list with "The membership has ended. The account is anonymized and signed out everywhere." C is gone from the member list. C cannot sign in, and the sign-in page does not say why. The directory does not find C. If C was signed in, C is sent to sign-in at the next click. **Do this task last: it cannot be undone.** | (not in the mockup) |

### For Tobi only (needs GitHub, not the staging site)

| # | What to do | What should happen |
|---|---|---|
| 34 | On GitHub, open Actions, the newest run of "Deploy to staging". | The run has the jobs "only main", "check", "build the package" and "upload to staging". The step "Check the PHP of the runner" shows a PHP version. The run page offers the download "ern-package" for one day. The newest run of "Check" shows "composer audit" as its first job. All are green. Open `.github/workflows/` once: every `uses:` line ends in a long hash with the version as a comment. Write down anything red. |
| 35 | Open Settings, Rules, Rulesets: the ruleset for `main` requires "composer check", "tests on MySQL", "tests on MariaDB" and "composer check on PHP 8.5". Under Settings, Code security, Dependabot security updates is on. Your GitHub notifications for failed Actions are on. Under Actions, "Check", a run from the schedule (Mondays) exists. The rest of the list is in `docs/DEPLOY.md`, "GitHub settings". | Each of these is as described. Write down anything that differs. |
| 36 | In the hosting's database tool for staging (it holds invented data only), open the table `sessions`, then the table `cache`. | In `sessions`, the columns `ip_address` and `user_agent` are empty in every row. In `cache`, no key contains "@" or an address like 1.2.3.4. |

## At the end
- Did every page look right on the phone, with nothing cut off and no sideways scrolling?
- Could you always see where you were when you used the keyboard in task 9?
- Was any text hard to read, unclear or different from the mockup? Note the page and the words.
