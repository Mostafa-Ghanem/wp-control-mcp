# Link check

These report-only abilities scan published content for HTTP and HTTPS links and image URLs. They read post and page HTML with `WP_HTML_Tag_Processor` and read saved Elementor data through `WPCMCP_Elementor_Support`. Relative URLs resolve against each item's permalink. `mailto:`, `tel:`, and fragment-only references are skipped.

## Abilities

| Ability | Input | Result |
|---|---|---|
| `link-scan-start` | none | Starts a scan and returns `scan_id`, `status`, and the number of URLs discovered so far. URL discovery and checks continue through WP-Cron. |
| `link-scan-status` | `scan_id` | Returns scan state, discovered URL count, processed findings, counts by finding status, and remaining post discovery work. |
| `link-scan-results` | `scan_id`, optional `offset` (default 0) and `limit` (default 100, maximum 100) | Returns a page of processed findings. Each finding includes its initial URL, final URL, status, and source posts. |

Findings use these statuses:

- `ok`: a 2xx response, a locally resolved internal post, or an existing local file.
- `redirected`: a redirect chain ended at a working page or an internally resolved post or file. `final_url` gives the last URL.
- `broken`: a 4xx response other than 401, 403, 408, and 429; a 404 or 410; or a DNS failure.
- `unknown`: rate limiting, server errors, timeouts, access denied responses, unsafe destinations, missing redirect locations, or redirect loops.

An internal URL is checked with `url_to_postid()` and the filesystem before an HTTP request. Password-protected, unpublished, and missing targets do not count as locally working. External requests send no site credentials. A 403, 405, or 501 HEAD response falls back to a GET limited to 4 KB.

## Limits and safety

- Each scan covers at most 2,000 distinct URLs and keeps one source entry per post for each URL.
- A cron step discovers at most 100 posts and checks at most 20 URLs. Each HTTP request has a 5 second timeout. Requests run sequentially, so no host has more than one request in flight from a step.
- Only the three newest scan states are retained.
- Only HTTP and HTTPS URLs on standard safe ports are eligible. Loopback, private, link-local, metadata, reserved, and unsafe DNS destinations are rejected before a request. Redirects are disabled inside each HTTP request; the module follows each redirect itself after validating that destination.
- Scans do not sign in, use cookies, or edit content. Responses requiring authentication or access are reported as `unknown`.

WordPress cron needs to run for queued scans to advance. A timeout is recorded as `unknown`, and the next cron step resumes with the next URL.
