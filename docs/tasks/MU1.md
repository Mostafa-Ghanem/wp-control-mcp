# MU1: media-upload: safe image upload

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 4 | Claude Sonnet 5.6 Medium | GR1 | Required | `task/MU1` |

> **Sensitive: security (file upload, unauthenticated route).** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Building a page needs images, and the plugin has no upload. A model cannot send megabytes as base64, so large files go through a one-time ticket.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `media-upload`, ability `media-upload`, mode `write`, capability `upload_files`, guarded like `content-create` (`dry_run`, `expected_state_hash`, `confirm`). Input: `filename`, `sha256`, `bytes`, `alt_text`, `title`, and optionally `data_base64`.
- `data_base64`: at most 256 KB decoded, stored at once. Without it, a confirmed call returns a ticket: `upload_url`, header name and token, `expires_at` (10 minutes). At most 5 open tickets per user.
- Route `POST /wp-json/wp-control-mcp/v1/media-upload`, raw body, token only in the header `X-WPCMCP-Upload`. Store only the SHA-256 of the token, with user, expected hash, size, file name and expiry. Consume it with an atomic delete before reading the body. Compare with `hash_equals()`. Set the ticket's user only during the request, and check `upload_files` again.
- Both ways use one method `ingest()`: size at most 10 MB, checked from `Content-Length` and from the body; exact `bytes` and `sha256`; real type by `getimagesize()` and `wp_check_filetype_and_ext()`; JPEG, PNG, WebP or GIF; at most 40 megapixels, checked before decoding; not an animated file that would lose frames.
- Re-encode with `wp_get_image_editor()`, so metadata (GPS) and appended data are gone. A site without an image editor refuses the upload. Then `wp_handle_sideload()`, `wp_insert_attachment()`, metadata, and the alt text.
- Same `sha256` already uploaded (meta `_wpcmcp_source_sha256`): return the existing attachment if the user can edit it.
- On a failure delete the file and the attachment that this call made. Audit start and end. Register a guardrail target of type `attachment`. Clean up expired tickets.

## Do not

- No SVG, no PDF, no remote URL, no ZIP.
- No token in a URL, the audit log or an error message.
- Use `wp_tempnam()`, `WP_Filesystem` and `wp_delete_file()`: the verifier forbids `fopen()`, `file_put_contents()`, `unlink()` and `rename()`. No exemption.

## Files you own

- `wp-control-mcp/modules/media-upload/**` (new)
- `docs/abilities/media-upload.md` (replace the F03 stub)
- `tests/acceptance/MU1-media-upload-test.php` (new)
- `tests/staging/phase9/MU1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/reference/functions/wp_check_filetype_and_ext/>
- <https://developer.wordpress.org/reference/functions/wp_handle_sideload/>
- <https://developer.wordpress.org/reference/classes/wp_image_editor/>

## Acceptance criteria

- Uninstall removes the tickets: options start with `wpcmcp_`.
- The stored file name comes from `sanitize_file_name()`, and the extension comes from the real type.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/MU1-media-upload-test.php` from this list before the code, and commit it while it fails. Cover every line:

- PHP code after valid JPEG data: the stored file does not contain it.
- `shell.php.jpg`, `../../x.png`, a PNG named `.jpg`, an SVG named `.png`: refused or stored with the safe name and real extension.
- Wrong hash, wrong size, 10 MB + 1 byte, wrong `Content-Length`: refused, no file left.
- A 50-megapixel image of 1 MB: refused before decoding.
- Ticket used twice, at the same time, or after 10 minutes: only one success.
- The user loses `upload_files` between ticket and upload: refused.
- No ticket or a wrong one: the same 401, no detail.
- Same image twice: one attachment.
- Metadata generation fails: file and attachment removed.
- The token is in no audit entry.
- A guardrail on `attachment`: refused for both ways.

## Staging check

Upload a phone photo with GPS data by ticket and a small PNG by base64. Check EXIF, sizes, and the front end.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh MU1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh MU1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
