# Sharing the staging site with a group of testers

For Tobi, before the first tester gets the address. The check sheets in this folder say what each tester does.

## What must be there first

1. The latest version is uploaded to staging, and the page "System" in the admin area shows no red line.
2. The example data is loaded (`docs/DEPLOY.md`, "Example data (staging only)").
3. Staging sends e-mail. Press "Send me a test e-mail" under "System" and look at your mailbox. Without this, no tester gets a link to choose a password.
4. Every tester has an account of their own, with an invented name and an e-mail address they can read. They apply under "Become a member", you approve them under "Members" and give them the roles their sheet names.
5. **Two people never share an admin account.** The sign-in code is tied to one phone. Who checks as an admin gets an admin account of their own.
6. For sheet 9 only: the literature database is imported (R9-31). Until then the Atlas says that its drawings are being made, and shows no works. Give out sheet 9 after that.

## Who does what

| Sheet | About | Persons | Must not run at the same time as |
|---|---|---|---|
| [1](release-1.md) | The public pages, joining, signing in, the basics of the admin area | One after the other, each with two new e-mail addresses | 4 |
| [2](release-2.md) | The Database, the saved library, the work of the Database Lead | Any number for tasks 1 to 14, one person for the rest | |
| [3](release-3.md) | Teaching units and the lecture series | One person | |
| [4](release-4.md) | A conference with its program, abstracts and book | One person | 1, 5 |
| [5](release-5.md) | Submissions and their review | One person with six accounts, or a small group | 4 |
| [6](release-6.md) | News from the field, events, calendar, saved searches by e-mail | One person, and a second short visit a week later | |
| [8](release-8.md) | The General Assembly and the board | One person, and the board for the trial vote. Two dates, at least 15 days apart | 1 (task 26 changes About Us) |
| [9](release-9.md) | The Atlas | One person | |

There is no sheet 7. A person with little time can do the tasks for visitors in sheets 1 and 2: they need no account, and a phone is enough.

## What to write to the testers

> Hello, and thank you for helping. This is the test version of the new website of the Esports Research Network. Nothing you do here reaches the real website.
>
> - The browser first asks for a user name and a password. I send you both separately. Please do not pass them on.
> - Use invented names and texts only, and write "(example)" after every institution you make up. Use an e-mail address you can read.
> - Everything that says "(example)" is invented. The publications, the news and the people on "About Us" are real.
> - Two buttons lead out of the test version: "Submit" at ERNC27 opens the real call for papers, and "Report a Concern" writes to the real Ombudsperson. Please look, but send nothing.
> - Your sheet lists the tasks and what should happen. Write "OK", "Different" or "Broken" at each task. For the last two, say what you did, what you saw, and on which device. A picture helps.
> - Found something that is not on the sheet? Write it down too.

## After the test

- Pass the filled-in sheets to Claude. Each finding becomes a task.
- Under "Members", end the accounts of the testers or take their roles away.
- Change the password that protects the staging site if it went to many people.
