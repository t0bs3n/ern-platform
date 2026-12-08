# Security update of three packages, 7 December 2026

## Why
`composer audit --locked` (the new check of R1-41) reported 14 advisories, published 4 and 5 December 2026, in three packages. `CLAUDE.md` says a security release is updated at once.

## Which package needs them
The direct package `laravel/fortify` requires `laravel/passkeys` v0.3.0, which requires `web-auth/webauthn-lib` (5.3.x). That library brings in `spomky-labs/cbor-php`, `spomky-labs/pki-framework` and `web-auth/cose-lib`. They serve passkey sign-in.

## What was updated
Command: `composer update spomky-labs/cbor-php spomky-labs/pki-framework web-auth/webauthn-lib --with-dependencies`. `composer.json` did not change, no new direct package.

| Package | Before | After |
|---|---|---|
| spomky-labs/cbor-php | 3.4.2 | 3.5.0 |
| spomky-labs/pki-framework | 1.6.3 | 1.6.4 |
| web-auth/webauthn-lib | 5.3.17 | 5.3.18 |
| web-auth/cose-lib | 4.8.2 | 4.9.0 |
| spomky-labs/aes-key-wrap | not installed | v7.0.1 (new, needed by cose-lib 4.9.0) |
| symfony/serializer, string, property-access | v7.4.24 | v7.4.25 |
| symfony/polyfill-mbstring, intl-grapheme | v1.43.3 | v1.44.1 |
| symfony/polyfill-php83 | v1.43.0 | v1.44.1 |
| phpstan/phpdoc-parser (development) | 2.4.2 | 2.6.1 |

The last four rows are small minor and patch updates that Composer pulled in because the three packages depend on them.

## Result
`composer audit --locked`: "No security vulnerability advisories found."

## Tests
`composer check` and the full suite on MariaDB: both passed after the update: `composer check` 1358 tests (1354 passed, 4 skipped); full suite on MariaDB 1358 tests (1354 passed, 4 skipped).
Not tested: a real passkey sign-in with a browser and device. The tests cover the code paths, not a physical passkey.
