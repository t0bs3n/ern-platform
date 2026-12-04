# Data model

The tables of the platform and how they connect, written release by release. Release 0 and 1 tables are described in their migrations under `database/migrations`.

## Release 2: Database

Planned on 30 November 2026 by `/plan-release 2`. Eight new tables, one search interface, no change to existing tables. All migrations run on SQLite and MySQL. Times in UTC.

### Overview

```
users ─┬─< saved_publications >── publications ──< reading_list_publication >── reading_lists
       ├─< saved_searches                │  └── merged_into_id → publications
       └─(actor)─< database_log          ├──< publication_reports
                                         └──< publication_candidates (publication_id, once published)
```

Personal data in this release: `saved_publications` and `saved_searches` (what a member reads and looks for), the free text of `publication_reports` (a reporter may write their own name into it), and actor ids in `database_log`. Authors of publications are real, public bibliographic data, not member data.

### publications

One entry of the database. Never deleted by the application: hidden or merged instead, so that shared links keep working.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(120), unique | The address `/database/{slug}`, made once from first author's surname and year (`thillier-2026`, then `thillier-2026-b` up to `-z`, then `-27`, `-28` and so on; `entry-<year>` when the surname has no Latin letters). Never changes after creation, not even when the author is corrected. |
| legacy_id | string(64), nullable, unique | The id on papers.esportsresearch.net, for later redirects. Null for new entries. |
| type | string(16) | `article`, `book`, `chapter`, `proceedings`, `report` (labels as in the mockup's `TYPE`). |
| title | text | |
| authors | text | The author line in APA form, as in the mockup's `au` (`Thillier, C., Besombes, N., & Vitiello, D.`). |
| year | smallint unsigned | |
| venue | string(500) | Journal with volume, publisher or book title (mockup `v`). |
| doi | string(255), nullable, unique | Stored in lower case without `https://doi.org/`. |
| url | string(2048), nullable | Only when there is no DOI. https only. |
| language | string(8), default `en` | ISO 639-1 code. |
| topic | string(40), nullable | One of `Publication::TOPICS` (the six topics of the mockup). Null shows as "Not sorted yet". |
| open_access | boolean, default false | |
| summary | text, nullable | Written by the ERN database team. Plain text, never the publisher's abstract. |
| status | string(12), default `published` | `published`, `hidden`, `merged`. Only `published` is public. |
| merged_into_id | foreignId, nullable, → publications, nullOnDelete | Set when merged. `/database/{slug}` of a merged entry redirects (301) to the kept one. |
| source | string(16) | `import`, `crossref`, `openalex`, `pubmed`, `manual`. Feeds "Details from" in "About this entry". |
| source_id | string(64), nullable | Id at the source (OpenAlex work id, PubMed id). |
| added_at | timestamp, nullable | When it became public. Null for the first import ("With the first import"). |
| checked_at | timestamp, nullable | "Last checked": set by import, by every edit and by a publish from the queue. |
| created_at, updated_at | timestamps | |

Indexes: `slug` unique, `doi` unique, `legacy_id` unique, `(status, added_at)`, `(status, year)`, `(status, topic)`, `(source, source_id)`. On MySQL only, a FULLTEXT index `publications_search` on `(title, authors, venue, summary)`; the migration checks the driver and skips it on SQLite.

### reading_lists and reading_list_publication

| reading_lists | Type | Notes |
|---|---|---|
| id | bigint | |
| slug | string(80), unique | `/database/lists/{slug}` |
| name | string(150) | |
| note | string(500) | The line under the name. |
| order | string(12), default `newest_first` | `oldest_first` or `newest_first` (the starter list is oldest first). |
| status | string(12), default `draft` | `draft` or `published`. Drafts are seen only in the admin area. |
| position | unsigned int, default 0 | Order on `/database/lists`. |
| timestamps | | |

`reading_list_publication`: `reading_list_id` (cascadeOnDelete), `publication_id` (cascadeOnDelete), `added_at` (nullable); primary key `(reading_list_id, publication_id)`. Hidden or merged entries are left out when a list is shown; a merge moves the rows to the kept entry.

### saved_publications (personal data)

| Field | Type | Notes |
|---|---|---|
| user_id | foreignId → users, cascadeOnDelete | |
| publication_id | foreignId → publications, cascadeOnDelete | |
| created_at | timestamp | |

Primary key `(user_id, publication_id)`. At most 500 per member. Seen only by the member. In "Download my data". Deleted when the member removes it, and with the user row (cascade). A merge moves rows to the kept entry without duplicates.

### saved_searches (personal data) (task R2-12, not built yet)

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| user_id | foreignId → users, cascadeOnDelete | |
| params | json | The normalized `PublicationQuery` (q, type, topic, years, oa, author, lang). Never a page number or sort. |
| params_hash | char(64) | sha256 of the normalized params. Unique with `user_id`, so the same search is saved once. |
| created_at, updated_at | timestamps | |

At most 50 per member. Seen only by the member. In "Download my data". Deleted on "Remove" and with the user row. The search terms never go into a log line or an e-mail. Release 6 adds the e-mail frequency column.

Guests: saved publications and searches of a visitor without an account live in the browser's local storage only (key `ern.saved.v1`, written only when the visitor presses a save button; subject to open question 2 of release 2). The server never stores them until a signed-in member presses "Move into my account".

### publication_reports (may hold personal data in the text)

"Report a problem with this entry". No reporter data is stored: no user id, no name, no e-mail, no internet address (the rate limit lives in the cache and expires by itself).

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| publication_id | foreignId → publications, cascadeOnDelete | |
| note | text | At most 1,000 characters. |
| status | string(8), default `open` | `open` or `done`. |
| closed_by | foreignId → users, nullable, nullOnDelete | |
| closed_at | timestamp, nullable | |
| created_at | timestamp | |

Index `(status, created_at)`. Deleted by a daily job 30 days after `closed_at`.

### publication_candidates (task R2-16, not built yet)

The queue of articles found automatically. Nothing here is public.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| source | string(16) | `crossref`, `openalex`, `pubmed` |
| source_id | string(64) | Unique with `source`. |
| doi | string(255), nullable, index | Lower case. |
| type, title, authors, year, venue, language, open_access, url | as in publications | As delivered by the source, cleaned. |
| abstract | text, nullable | The source's abstract, for the Database Lead and the classifier only. Never published. |
| status | string(12), default `new` | `new`, `published`, `rejected`, `duplicate` |
| esports | boolean, nullable | Classifier's answer. Null: not classified. |
| suggested_topic | string(40), nullable | One of `Publication::TOPICS`, otherwise null. |
| classifier_note | string(255), nullable | One short reason from the classifier. |
| classify_attempts | unsigned tinyint, default 0 | Stops after 3. |
| classified_at | timestamp, nullable | |
| publication_id | foreignId → publications, nullable, nullOnDelete | Set when published. |
| decided_by | foreignId → users, nullable, nullOnDelete | |
| decided_at | timestamp, nullable | |
| found_at | timestamp | |

Indexes: `(source, source_id)` unique, `doi`, `(status, found_at)`. A daily job deletes candidates 180 days after `decided_at`, so the queue does not grow forever; the publications keep `source` and `source_id`.

### database_log

Who did what in the Database tab. Ids and an action word only, like `member_admin_log`.

| Field | Type | Notes |
|---|---|---|
| id | bigint | |
| actor_id | foreignId → users, nullable, nullOnDelete | Null for the scheduler. |
| action | string(24) | `published`, `rejected`, `undone`, `edited`, `hidden`, `shown`, `added`, `merged`, `imported`, `report_closed`, `list_changed` |
| publication_id | foreignId, nullable, nullOnDelete | |
| candidate_id | unsigned bigint, nullable | No foreign key, the candidate may be pruned. |
| detail | string(60), nullable | For example the kept id of a merge, or a count. Never free text from a person. |
| created_at | timestamp | |

### Values in `system_values` (no new table)

`db_fetch.<source>.last_success` (time), `db_fetch.<source>.last_error` (short text without addresses or keys), `db_fetch.<source>.failures` (count of days in a row), `db_fetch.<source>.last_found` (count).

### Code that connects it

- `App\Search\PublicationSearch` (interface), `App\Search\FulltextPublicationSearch` (MySQL, MATCH ... AGAINST in boolean mode), `App\Search\LikePublicationSearch` (SQLite, uses `App\Support\Like`). Bound by database driver in `AppServiceProvider`. Release 4 adds ERNC abstracts behind the same interface.
- `App\Search\PublicationQuery`: one validated value object for the search page, the saved searches and the feeds. URL parameters: `q`, `type`, `topic`, `years`, `oa`, `author`, `lang`, `sort`, `new`, `more`.
- `App\Database\Citation`: APA line and BibTeX entry, as `apa()` and `bibtex()` in `js/30-db.js`.
- `App\Database\Sources\{Crossref,OpenAlex,PubMed}`: the framework's HTTP client with timeouts and polite headers. `App\Database\Classifier` (task R2-18, not built yet): Haiku through the framework's HTTP client, no extra package.
- Gates: `manage-database` (Database Lead, Admin) for everything under `/admin/database`; `use-member-area` for everything under `/saved/*` that writes. Saved rows are always looked up through `$request->user()`, so another member's id answers 404.
