# Elementor single-widget read

elementor-get-widget returns one widget's ID, elType, widgetType, redacted settings, parent ID and path, parent context, the document's modified_gmt, and a state hash. It accepts post_id and widget_id; it works with pages and elementor_library templates. The document must be editable by the current user (edit_post for that exact post ID), and it must be built with Elementor.

Call elementor-get-widget-tree first when you need to discover widget IDs. The single-widget read then avoids returning the rest of the page or template. A missing widget returns wpcmcp_elementor_widget_not_found; a document that is not built with Elementor returns wpcmcp_not_elementor_page.

Elementor widget reads redact settings whose keys look like passwords, secrets, tokens, API keys, authorization data, or private keys.
