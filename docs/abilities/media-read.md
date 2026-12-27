# Media listing

media-list returns a bounded page of WordPress media attachments. It accepts optional mime_type and search filters, page (starting at 1), and per_page (default 50, capped at 100). The search applies to attachment titles and content.

Each item contains id, title, url, mime_type, and alt_text. When attachment metadata or a readable local file supplies them, the result also contains width, height, and filesize in bytes. The response includes page, per_page, and has_more; it does not load the full media library.

The caller needs upload_files. The existing media-list-missing-alt ability remains available for image attachments that need alt text.
