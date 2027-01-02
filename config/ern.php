<?php

// Settings that belong to the ERN site rather than to the framework.

// The invitation to the Discord server. The footer and three pages use it.
$discord = 'https://discord.gg/N9TbYD74e8';

return [

    'discord' => $discord,

    // The social profiles in the footer, in the order shown. Each icon is one SVG path.
    'social' => [
        [
            'label' => 'X',
            'url' => 'https://x.com/esportsresnet',
            'icon' => 'M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z',
        ],
        [
            'label' => 'LinkedIn',
            'url' => 'https://www.linkedin.com/company/esportsresearchnetwork',
            'icon' => 'M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433c-1.144 0-2.063-.926-2.063-2.065 0-1.138.92-2.063 2.063-2.063 1.14 0 2.064.925 2.064 2.063 0 1.139-.925 2.065-2.064 2.065zm1.782 13.019H3.555V9h3.564v11.452zM22.225 0H1.771C.792 0 0 .774 0 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003z',
        ],
        [
            'label' => 'Twitch',
            'url' => 'https://www.twitch.tv/esportsresearchnetwork',
            'icon' => 'M11.571 4.714h1.715v5.143H11.57zm4.715 0H18v5.143h-1.714zM6 0L1.714 4.286v15.428h5.143V24l4.286-4.286h3.428L22.286 12V0zm14.571 11.143l-3.428 3.428h-3.429l-3 3v-3H6.857V1.714h13.714Z',
        ],
        [
            'label' => 'Discord',
            'url' => $discord,
            'icon' => 'M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z',
        ],
        [
            'label' => 'YouTube',
            'url' => 'https://www.youtube.com/channel/UCy2Jz5v9oUTD7Y7glRbgBZA',
            'icon' => 'M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z',
        ],
    ],

    // Where the Submit tab of a conference leads that does not take submissions on this site, until its
    // call is over (R1-64): the form on the current website. Never used once this address is our own.
    'submission_url' => env('ERN_SUBMISSION_URL', 'https://esportsresearch.net/submission/'),

    // The podcast (R1-07). Episodes are YouTube video ids; the page only links to them.
    'podcast' => [
        'title' => 'Podcast: The Esports Research Report',
        'playlist' => 'https://youtube.com/playlist?list=PLFtXu-xTaVl-MaMQdcsH0nwjMLFr3XDyp',
        'contact' => 'brian.mccauley@ju.se',
        'people' => [
            ['Host', 'Dr. Brian McCauley', 'Jönköping University, Sweden'],
            ['Producer', 'Niclas Hendelkens', 'Communications Lead, Esports Research Network (ERN)'],
            ['Sponsor', 'Media, Management & Transformation Centre (MMTC)', 'Jönköping International Business School'],
        ],
        'episodes' => [
            [1, 'Raphael Priftis', 'rZn2O_5lATI'],
            [2, 'Elena Koung', 'dFeIwfH5HJQ'],
            [3, 'Enrico Strock', 'Ke1Jxvc-zjw'],
            [4, 'Eveliina Toivonen', '0nH_Do49O0M'],
            [5, 'Dr. Kurtis Homan', 'hAOrD7B-0ho'],
        ],
    ],

    // ERN Live (R1-07): the Twitch channel and what is on next. The player loads only after a click.
    'live' => [
        'channel' => 'esportsresearchnetwork',
        'next_stream' => env('ERN_LIVE_NEXT', ''),
        'recordings' => [
            ['ERNC26 · Keynote 1', "Japan's Esports Industry: Its Journey So Far, Present Challenges, and the Road Ahead"],
            ['ERNC26 · Keynote 2', 'Game Heritage is Infrastructure: Esports & the Digital Society'],
            ['ERNC26 · Keynote 3', 'From Grassroots to the Global Stage: Keeping Community at the Heart of Esports'],
        ],
        'recordings_url' => 'https://www.youtube.com/channel/UCy2Jz5v9oUTD7Y7glRbgBZA',
    ],

    // A second address the site answers for, only until the domain has moved (R1-83, docs/CUTOVER.md, steps 12 and 42).
    'temporary_host' => env('ERN_TEMPORARY_HOST'),

    // The time zone of conference dates and the default for new events (R1-08).
    'event_timezone' => env('ERN_EVENT_TIMEZONE', 'Europe/Berlin'),

    // How long the link in the welcome e-mail works (R1-10, R1-11).
    'activation_days' => 7,

    // Invitations to the imported members (R1-19): the pause after each e-mail in milliseconds (the mailbox has
    // a limit per hour) and the largest batch one run may send.
    'invitation_pause_ms' => 2000,
    'invitation_batch_max' => 100,

    // E-mails to all members (R8-06): one run of the every-minute job sends at most `batch` e-mails (clamped to 1 to 60,
    // so at most 600 in 10 minutes, under the hosting mailbox's limit with room for sign-in mails), waits `pause_ms`
    // after each (at least 200) and stops after `max_seconds`.
    'mailing' => [
        'batch' => (int) env('ERN_MAILING_BATCH', 40),
        'pause_ms' => (int) env('ERN_MAILING_PAUSE_MS', 1000),
        'max_seconds' => 50,
    ],

    // Decisions sent to the authors (R5-11): one run of the every-minute job `ern:send-decisions` sends at most `batch` e-mails
    // (clamped to 1 to 20, so at most 200 in 10 minutes; with the e-mails to all members at most 800 in 10 minutes, under the
    // hosting mailbox's limit of 1,000), waits `pause_ms` after each (at least 200) and stops after `max_seconds`.
    'decisions' => [
        'batch' => (int) env('ERN_DECISIONS_BATCH', 20),
        'pause_ms' => (int) env('ERN_DECISIONS_PAUSE_MS', 1000),
        'max_seconds' => 30,
    ],

    // Saved-search e-mails (R6-08): one run of the every-minute job `ern:send-search-digests` sends at most `batch` e-mails (clamped to
    // 1 to 20, so at most 200 in 10 minutes), waits `pause_ms` after each (at least 200), stops after `max_seconds` and looks at
    // `max_members` members at most. The job waits while an e-mail to all members or a decision is going out, so the three senders
    // never add up: at most 800 in 10 minutes from the other two, or 200 from this one, under the hosting mailbox's limit of 1,000.
    'digests' => [
        'batch' => (int) env('ERN_DIGESTS_BATCH', 20),
        'pause_ms' => (int) env('ERN_DIGESTS_PAUSE_MS', 1000),
        'max_seconds' => 30,
        'max_members' => 200,
    ],

    // The member figures on About Us, from the mockup. Once the member list is in the
    // platform (R1-19), they can be counted from it instead.
    'member_figures' => [
        'members' => 683,
        'countries' => 70,
        'europe' => 377,
        'europe_countries' => 29,
        'as_of' => '31 October 2026',
        'largest_groups' => [
            ['USA', 134], ['United Kingdom', 72], ['Germany', 60], ['Sweden', 30],
            ['Turkey', 27], ['Australia', 27], ['Canada', 26], ['Finland', 24],
        ],
    ],

    // The version shown on the admin System page. Each upload writes a VERSION file into its
    // release (R0-10), so after going back the page shows the release that really runs.
    'version' => is_file(base_path('VERSION')) ? trim((string) file_get_contents(base_path('VERSION'))) : 'development',

    // Secret part of the scheduler's web address (R0-11, docs/DEPLOY.md). Empty: the address does not exist.
    'schedule_token' => env('ERN_SCHEDULE_TOKEN', ''),

    // Full path of the command-line PHP 8.3+ for jobs started through that web address,
    // for example /usr/bin/php83. Empty: PHP's own guess.
    'php_cli' => env('ERN_PHP_CLI', ''),

    // The list of ended memberships (R1-32): outside the database, so a restore cannot remove it.
    // The key is its own, never the application key. The upload makes it when it is empty and no list exists.
    'erasure_key' => env('ERN_ERASURE_KEY', ''),
    'erasure_list' => storage_path('app/erasures/ended-memberships.txt'),
    // The month files of withdrawn permissions (R3-32): same protected folder, no key.
    'withdrawal_folder' => storage_path('app/erasures'),

    // The mark of a restore that has not finished (R1-62, App\Backup\UnfinishedRestore). scripts/server.sh looks for the same file.
    'restore_mark' => storage_path('app/restore-unfinished.txt'),
    // Held by a restore for its whole run, and by an upload and going back (scripts/server.sh). Only one of them works at a time.
    'restore_lock' => storage_path('app/restore.lock'),
    // Every member and the switches they had turned off, while a restore runs (R1-63, R1-75, App\Members\MemberSwitches). Ids only, deleted at its end.
    'restore_switches' => storage_path('app/restore-switches.txt'),
    // The number counters and roles of before a restore, while it runs (R1-65, App\Backup\BeforeRestore). No names, deleted at its end.
    'restore_before' => storage_path('app/restore-before.txt'),

    // The encrypted backup copy (R1-34, docs/DEPLOY.md, "Encrypted copy off-site"). Only on live (and on staging for a test
    // with a throwaway key). The public key is not secret; the address, user and app password of the storage are: they live
    // only in the server's .env and never appear in a log, an output or a page. Empty: no copy, nothing is sent.
    'backup_copy' => [
        'public_key' => env('ERN_BACKUP_PUBLIC_KEY', ''),
        'dav_url' => env('ERN_BACKUP_DAV_URL', ''),
        'dav_user' => env('ERN_BACKUP_DAV_USER', ''),
        'dav_password' => env('ERN_BACKUP_DAV_PASSWORD', ''),
    ],

    // The lecture team's address (R3-14): named in the confirmation e-mail of a proposal and in the form's messages.
    'lecture_team_email' => env('ERN_LECTURE_TEAM_EMAIL', 'board@esportsresearch.net'),

    // The conference team's address (R4-02): named on the Registration tab for questions about registration.
    'conference_email' => 'ernc@esportsresearch.net',

    // The board's sentences on conflicts of interest, shown above the review form (R5-09). A plain text here, not from `.env`:
    // empty means no line. Approved by the board in R5-22 (Tobi, 21 December 2026).
    'review' => ['conflict_rule' => 'Do not review an abstract if an author works at your institution, has written with you in the last three years, or is your supervisor or student. If in doubt, press "I cannot review this: conflict of interest".'],

    // The concern form (R1-17). The address is the Ombudsperson's own mailbox and nobody else reads it
    // (Tobi, 9 December 2026). Reports go there and nowhere else; empty: the form refuses to send.
    // The fallback address is named in the message when sending fails; the Code of Conduct names it too.
    // The lists are what the form offers. "Other" stays last in both. Once a year, add the new conference
    // at the top of 'events'; old years stay, so an old report still makes sense.
    'concern' => [
        'address' => env('ERN_CONCERN_ADDRESS', ''),
        'fallback_address' => 'ernc@esportsresearch.net',
        'events' => [
            'ERN Conference 2027',
            'ERN Conference 2026',
            'ERN Conference 2025',
            'ERN Conference 2024',
            'ERN Conference 2022',
            'ERN Conference 2021',
            'ERN Supported Event',
            'ERN Discord',
            'ERN Twitch',
            'ERN Meeting',
            'Other',
        ],
        'types' => [
            'Harassment or discrimination',
            'Safety and security',
            'Code of conduct violation',
            'Other',
        ],
    ],

    // At most this many e-mails a day from the join, password and activation forms together (R1-45). App\Support\FormMailCap
    // reads it: empty or below 1 means 200.
    'form_mails_per_day' => env('ERN_FORM_MAILS_PER_DAY'),

    // While this is true, the import of the literature database publishes works nobody has reviewed, marked "Not reviewed
    // yet" (R9-09). Set to false after the first import on live (R9-33): from then on they wait in the review list.
    'literature_first_import' => true,

    // Password of the invented test users (database/seeders). Local only: empty on the server.
    'seed_password' => env('SEED_PASSWORD'),

];
