# d3 (the drawings of the atlas)

The platform's own copy of d3, used only by the atlas page (R9-17). The file is committed exactly as released. No npm, no build
step, nothing loads from another server.

- Version: **7.9.0** (the folder name `7.9.0` and `App\Atlas\D3::VERSION` say the same; a test fails when they differ)
- Released: 2024-03-12
- Package: `d3`
- Source: https://registry.npmjs.org/d3/-/d3-7.9.0.tgz
- Registry integrity (sha512): `sha512-e1U46jVP+w7Iut8Jt8ri1YsPOvFpg46k+K8TpCb0P+zjCkjkPnV7WzfDJzMHy1LnA+wj5pLT1wjO901gLXeEhA==`
- Archive sha256: `7e36605710a2ba54846797c8c6d888911341b215ae53257dc32a49a0b824355e`
- License: ISC (the file `LICENSE` beside the script)

## Files

| File | Path in the archive | sha256 |
|---|---|---|
| `d3.min.js` | `package/dist/d3.min.js` | `f2094bbf6141b359722c4fe454eb6c4b0f0e42cc10cc7af921fc158fceb86539` |
| `LICENSE` | `package/LICENSE` | `3e6849627f74ff73c257a3ae1efb574015d94fc1035c05ec3c15805165efcbc4` |

The folder holds these two files and nothing else.

## Fetching and checking a version

1. Download the archive into a new, empty folder: `curl -fsSL -o d3.tgz https://registry.npmjs.org/d3/-/d3-<version>.tgz`
2. Read the published integrity: `curl -fsSL https://registry.npmjs.org/d3/<version> | php -r 'echo json_decode(stream_get_contents(STDIN))->dist->integrity;'`
3. Check that `echo "sha512-$(openssl dgst -sha512 -binary d3.tgz | base64 -w0)"` gives the same value.
4. Extract only the two paths: `tar -C <new empty folder> -xzf d3.tgz package/dist/d3.min.js package/LICENSE`. Run nothing from inside the archive.
5. Copy the two files into `public/vendor/d3/<version>/`, record each sha256 here, and delete the old version folder.

## Updating

Take the newest release that is at least two weeks old, read its release notes, then follow `docs/DEPLOY.md`, section "Updates on the four fixed dates". Nothing watches this package automatically: not Dependabot, not `composer audit`.
On 24 December 2026 version 7.9.2 (3 November 2026) was the newest. The atlas was drawn and tried with 7.9.0, so the first update date takes the step.
