<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // The public sources of the article search (R2-15). Without the contact address the search
    // asks no source at all. Crossref and PubMed receive the address; OpenAlex no longer uses it.
    // An OpenAlex key is free and strongly recommended: without one the daily budget is a tenth.
    'sources' => [
        'contact_email' => env('ERN_API_CONTACT_EMAIL'),
        'openalex_key' => env('OPENALEX_API_KEY'),
        'ncbi_key' => env('NCBI_API_KEY'),
    ],

    // The article check (R2-18). No key: switched off, no request at all. The monthly spending
    // limit is set in the Anthropic console, not here.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ERN_CLASSIFIER_MODEL') ?: 'claude-haiku-5-5',
        'daily_limit' => is_numeric(env('ERN_CLASSIFIER_DAILY_LIMIT')) ? (int) env('ERN_CLASSIFIER_DAILY_LIMIT') : 200,   // empty means 200; "0" means nothing is sent
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
