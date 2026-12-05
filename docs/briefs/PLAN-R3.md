# Plan of release 3: Teaching library (5 December 2026)

Made with `/plan-release 3` by the `planner` agent. No application code was written.

## What changed
- `docs/BACKLOG.md`: the outline of release 3 became 27 detailed tasks (R3-01 to R3-27), with five open questions at the top.
- `docs/DATA_MODEL.md`: a section "Release 3" with the seven new tables and how they connect to what exists.
- `docs/HUMAN_TODO.md`: a section "Release 3" with your steps.

## Proposed changes to docs/DECISIONS.md (not made yet)
`docs/DECISIONS.md` is binding, so these wait for your agreement. Point 1 depends on open question 1. When you agree, say so and Claude applies them.

1. Section 2 (address plan): replace the three rows `#lectures`, `#course` and `#propose, #mylectures` with these. This depends on question 1. If Tobi says no, keep `/teaching/series/{n}`, where it then means the series currently shown.

| `#lectures` | `/teaching`; unit `/teaching/{slug}` with its teacher guide `/teaching/{slug}/teacher-guide`, the package `/teaching/{slug}/package.zip` and one file `/teaching/{slug}/files/{file}`; lecture of the autumn series `/teaching/series/{year}/{n}` with its calendar file `/teaching/series/{year}/{n}.ics`. Unit slugs never take the words guide, propose, my-lectures or series. The old address `/lectures` redirects to `/teaching`. |
| `#course` | `/teaching/guide` |
| `#propose`, `#mylectures` | `/teaching/propose`; `/teaching/my-lectures` (a member's own proposals); the speaker's private link `/teaching/my-lectures/{token}`; "Send me my link again" `/teaching/my-lectures/link` |

2. Section 2, the `#admin` row: add at the end "; the Teaching tab as `/admin/teaching/proposals` (one proposal `/admin/teaching/proposals/{id}`), `/admin/teaching/program`, `/admin/teaching/library` (one unit `/admin/teaching/units/{id}`)".

3. Section 1, after the line about `intl`:

- PHP extension `zip`, required by R3-08 (`composer.json`): the teaching package is built on the server with PHP's own `ZipArchive`. No Composer package is added. The upload stops with a plain message if the server lacks it.

4. Section 4 (Decided during the build), new entries:

- **Recordings in the teaching library (release 3 plan, 5 December 2026).** A recording is stored as a YouTube or Twitch video id, never as a free web address. Nothing from YouTube or Twitch loads before the visitor presses "Play here". The player then comes from `www.youtube-nocookie.com` or `player.twitch.tv`, the only two outside frames the security policy allows. Without scripts, chapters and transcript passages are links that open the recording at that moment.
- **The two withheld ERNC26 talks in code (release 3 plan).** `App\Teaching\WithheldTalks` holds the two titles of section 3. A teaching unit with either title cannot be saved, and the public pages leave such a unit out even if one gets into the database. Release 4 uses the same class for recordings and transcripts on abstract pages.
- **The speaker's private link (release 3 plan).** The token is stored twice: as a sha256 hash to find the proposal, and encrypted with the application key so that "Send me my link again" can send the same link. It is never shown in the admin area and never written to a log.
- **Teaching packages (release 3 plan).** A package holds text files built from the unit, plus the speaker's own slides when the speaker allowed sharing them. Packages as PDF, Word and PowerPoint stay left for later (production plan section 2).
- When questions 2 to 5 of release 3 are answered, record each one here with its date.

## Tensions the planner found and did not decide
- **Lecture addresses (question 1).** DECISIONS has `/teaching/series/{n}`. A series repeats every autumn, so lecture 1 of 2027 and 2028 would share one address, while the page promises a permanent link.
- **Proposal confirmation (question 3).** The mockup sends "a copy of your proposal". For "Become a Member" you decided on fixed texts, because of the same misuse risk.
- **Timeline (question 5).** The mockup's call for autumn 2027 closes in February 2027, before the platform goes live in May 2027.
- **Who checks speaker materials.** The mockup says an editor. The plan uses the lecture team and admins only, because the small decision from R0-06 ("should editors also manage teaching?") is still open.
- **Package formats.** The mockup names PDF, Word and PowerPoint. The production plan leaves those for later, so the package holds text files plus the speaker's own slides where allowed.

## Depends on release 2
Only on the finished R2-01 and R2-04 (publications, their pages and citations, used for the readings of a unit). Release 3 can start while the open release 2 tasks still wait.
