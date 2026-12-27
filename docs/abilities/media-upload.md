# media-upload

Adds one image to the media library. Mode `write`, capability `upload_files`, guarded like `content-create` (`dry_run`, `expected_state_hash`, `confirm`).

## Input

`filename`, `sha256` (hex, of the file), `bytes`, `alt_text`, `title` (empty: the file name), and for a small file `data_base64`. All but `data_base64` are required.

## Two ways in

- **Small file** (at most 256 KB decoded): send `data_base64`. It is stored in the same call.
- **Large file** (at most 10 MB): leave `data_base64` out. A confirmed call returns `ticket`: `upload_url`, `header`, `token`, `expires_at`. Then send the raw bytes:

```bash
printf 'X-WPCMCP-Upload: %s\n' "$TOKEN" > header.txt   # keeps the token out of the process list
curl --request POST --header @header.txt --header 'Content-Type: application/octet-stream' --data-binary @photo.jpg "$UPLOAD_URL"
```

A ticket lasts 10 minutes, works once (also when the upload fails), and one user can have 5 open. The request needs `Content-Length`; chunked uploads are refused. The database holds only the SHA-256 of the token. No ticket, a wrong, used or expired one give the same 401.

The route runs this same ability as the ticket's user, so `upload_files`, guardrails, the checkpoint and the audit apply at upload time too. A rule added after the ticket was issued refuses the upload.

## Result

`attachment`: `id`, `url`, `mime_type`, `width`, `height`, `reused`. `reused: true` means the same file (same SHA-256) was uploaded before and you may edit that attachment; nothing new was made, and its title and alt text are unchanged.

## What happens to the file

1. Size and SHA-256 must match.
2. JPEG, PNG, WebP or GIF, by `getimagesize()` and `wp_check_filetype_and_ext()`. At most 40 megapixels (the JPEG frame, every GIF frame and the WebP canvas are measured, not only what `getimagesize()` says), checked before decoding. Animated GIF, PNG and WebP are refused.
3. Rotated by its EXIF orientation, then re-encoded with `wp_get_image_editor()`. A site without an editor for the type refuses the upload.
4. Metadata (GPS, camera data, comments, XMP) and appended data are removed from the result. This is needed besides the re-encode, because the Imagick editor keeps EXIF. A colour profile stays when the editor keeps it: Imagick does, GD drops it, so a wide-gamut photo can look duller.
5. The name is `sanitize_file_name()` of yours, with other dots replaced and at most 50 characters; the extension comes from the real type.

## Errors

`wpcmcp_upload_input`, `_base64`, `_mismatch`, `_too_large`, `_type`, `_pixels`, `_animated`, `_no_editor`, `_failed`, `_ticket_limit`, `_busy`, `_length`, `_unauthorized`.

## Limits

- No SVG, PDF, ZIP or remote URL.
- A JPEG with broken data between its segments is refused, even if a browser would show it.
- Without the PHP `exif` extension, the orientation cannot be read and a phone photo may be stored sideways.
- The site must give `WP_Filesystem()` direct access; with FTP credentials the upload is refused.
- WordPress reads the request body into memory before the route runs. The web server's body limit is the only guard before that. A `post_max_size` below the file size can leave the body empty, which is reported as a mismatch and uses up the ticket.
- The checkpoint cannot be restored. Delete the attachment in wp-admin to undo.
- If PHP stops mid-upload (out of memory, timeout), files can be left in the temp or upload folder.
