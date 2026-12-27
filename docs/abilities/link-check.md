# Link check

These report-only abilities scan published content for HTTP and HTTPS links and image URLs. They read post and page HTML with `WP_HTML_Tag_Processor` and read saved Elementor data through `WPCMCP_Elementor_Support`. Cron runs without a user, and Elementor then refuses the document; the saved `_elementor_data` of the public post is read instead. Relative URLs resolve against each item's permalink. `mailto:`, `tel:`, and fragment-only references are skipped.

## Abilities

| Ability | Input | Result |
|---|---|---|
| `link-scan-start` | none | Starts a scan and returns `scan_id`, `status`, and the number of URLs discovered so far. URL discovery and checks continue through WP-Cron. |
| `link-scan-status` | `scan_id` | Returns scan state, discovered URL count, processed findings, counts by finding status, and remaining post discovery work. `truncated` is `true` when the site has more than 2,000 URLs and some were left out. |
| `link-scan-results` | `scan_id`, optional `offset` (default 0) and `limit` (default 100, maximum 100) | Returns a page of processed findings. Each finding includes its initial URL, final URL, status, `source_count`, and up to 100 source posts. A source that is no longer public is not named. |

Findings use these statuses:

- `ok`: a 2xx response, a locally resolved internal post, or an existing local file.
- `redirected`: a redirect chain ended at a working page or an internally resolved post or file. `final_url` gives the last URL.
- `broken`: a 4xx response other than 401, 403, 408, and 429; a 404 or 410; or a DNS failure.
- `unknown`: rate limiting, server errors, timeouts, access denied responses, unsafe destinations, missing redirect locations, or redirect loops.

An internal URL is checked with `url_to_postid()` and the filesystem before an HTTP request. Password-protected, unpublished, and missing targets do not count as locally working, and neither do hidden files such as `.env`. Links inside password-protected posts are not read. External requests send no site credentials. A 403, 405, or 501 HEAD response falls back to a GET limited to 4 KB.

## Limits and safety

- Each scan covers at most 2,000 distinct URLs and keeps one source entry per post for each URL.
- A cron step discovers at most 100 posts and checks at most 20 URLs, at most 2 for each host. Hosts reached through a redirect count too; a chain that has to wait goes on in a later step from where it stopped. Each HTTP request has a 5 second timeout, and a step starts no new URL after 60 seconds.
- 2 URLs per host and step means that a scan with many links to one host takes many steps. Cron usually runs at most once a minute, so 1,000 links to one host can take more than 8 hours. Internal links that match a post or a file need no request and are not held back.
- Only the three newest scans are retained. Each one is stored in its own option.
- Only HTTP and HTTPS URLs on ports 80, 443 and 8080 are requested. Every address of the host is checked first, and one address that is not public is enough to refuse it: loopback, private, link-local, metadata (also Azure's 168.63.129.16), multicast, reserved, and IPv6 forms that carry an IPv4 address. URLs with a user name or password, with an IPv6 address as host, or with a host name that is not plain ASCII are not requested.
- cURL is told to connect to the address that was checked (`CURLOPT_RESOLVE`), so a second DNS answer cannot send the request elsewhere. If PHP has no cURL, or WordPress sends the request through a proxy, this cannot be guaranteed; the URL is then `unknown` and nothing is sent.
- If the site's own host name resolves to a private address, as on many local or staging sites, internal URLs that match no post or file are `unknown`.
- Redirects are disabled inside each HTTP request; the module follows each redirect itself, up to 5, after the same checks.
- Scans do not sign in, use cookies, or edit content. Responses requiring authentication or access are reported as `unknown`.

WordPress cron needs to run for queued scans to advance. A timeout is recorded as `unknown`, and the next cron step resumes with the next URL. If PHP stops in the middle of a step, the scan goes on after 5 minutes; a URL on which three steps in a row stopped is recorded as `unknown`.
