# pdf.js (the Book of Abstracts viewer)

The platform's own copy of Mozilla's pdf.js, used only by the viewer on the "Book as PDF" tab (R4-32). The files are committed
exactly as released. No npm, no build step, nothing loads from another server.

- Version: **5.4.624** (the folder name `5.4.624` and `App\Conference\PdfJs::VERSION` say the same; a test fails when they differ)
- Released: 2026-02-01
- Package: `pdfjs-dist`, the legacy build (works in older browsers)
- Source: https://registry.npmjs.org/pdfjs-dist/-/pdfjs-dist-5.4.624.tgz
- Registry integrity (sha512): `sha512-sm6TxKTtWv1Oh6n3C6J6a8odejb5uO4A4zo/2dgkHuC0iu8ZMAXOezEODkVaoVp8nX1Xzr+0WxFJJmUr45hQzg==`
- Archive sha256: `5c387457cd03cc2e7b9c9b1ed642e8148d1ba44c3b8e5b5b771526feb24b61b9`
- License: Apache 2.0 (the file `LICENSE` beside the scripts)

## Files

| File | Path in the archive | sha256 |
|---|---|---|
| `pdf.min.mjs` | `package/legacy/build/pdf.min.mjs` | `246b088f414359637e6403753a1e815caa4bd20e9c645be4b5ef4c89f405aafa` |
| `pdf.worker.min.mjs` | `package/legacy/build/pdf.worker.min.mjs` | `88b29a656ecf0b104c2ef1b620be099c523be2a57f27fbb8a42bdac6b8c9a4c0` |
| `LICENSE` | `package/LICENSE` | `0d542e0c8804e39aa7f37eb00da5a762149dc682d7829451287e11b938e94594` |

The folder holds these three files and nothing else. The `.htaccess` in this folder makes Apache send `.mjs` as JavaScript.

## Why the legacy build

It runs in older browsers (Safari and Chrome versions a few years old). The newer build needs very recent browsers.

## What is left out, and what that means

`wasm/`, `standard_fonts/`, `cmaps/`, `iccs/`, the sandbox and `web/` are not copied. Effects: JPEG 2000 images inside a PDF stay blank,
ICC colors are approximate, and fonts that a PDF does not embed come from the visitor's own system. Books made with Word or LaTeX
are not affected. The text layer styles in `public/css/ern.css` are copied from this version's `web/pdf_viewer.css`.

## Fetching and checking a version

1. Download the archive into a new, empty folder: `curl -fsSL -o pdfjs.tgz https://registry.npmjs.org/pdfjs-dist/-/pdfjs-dist-<version>.tgz`
2. Read the published integrity: `curl -fsSL https://registry.npmjs.org/pdfjs-dist/<version> | php -r 'echo json_decode(stream_get_contents(STDIN))->dist->integrity;'`
3. Check that `echo "sha512-$(openssl dgst -sha512 -binary pdfjs.tgz | base64 -w0)"` gives the same value.
4. Extract only the three paths: `tar -C <new empty folder> -xzf pdfjs.tgz package/legacy/build/pdf.min.mjs package/legacy/build/pdf.worker.min.mjs package/LICENSE`. Run nothing from inside the archive.
5. Copy the three files into `public/vendor/pdfjs/<version>/`, record each sha256 here, and delete the old version folder.

## Updating

Take the newest release that is at least two weeks old, read its release notes, then follow `docs/DEPLOY.md`, section "Updates on the four fixed dates". Nothing watches this package automatically: not Dependabot, not `composer audit`.
