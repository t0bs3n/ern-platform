---
description: Tobi confirms that he has done his part of a waiting task
argument-hint: <task id, for example R0-09>
---

Tobi says that his part of task $ARGUMENTS is done.

1. Read the task in `docs/BACKLOG.md` and its entry in `docs/HUMAN_TODO.md`.
2. If the task names a check that you can run, run it. You have no access to the server: checks there happen through the upload workflows that Tobi starts.
3. If the task also has a "Do" part for you, do it now by the loop in `CLAUDE.md`.
4. If everything holds, mark the task `[x]` with today's date and "confirmed by Tobi", add a line to `docs/CHANGELOG.md`, commit and push on the run's branch (the branch of the open pull request if there is one, otherwise `build/<date>-<task id>` from the current main).
5. If the check fails, leave the mark as it is and tell Tobi in plain words what you saw and what to try.

Never ask Tobi to paste a password, a key or personal data into this chat.
