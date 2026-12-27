# Elementor widget updates

The frozen elementor-update-widget tool accepts pages and Elementor Pro elementor_library templates. It still needs the document's current expected_modified_gmt; published documents also need confirm_live: true. The tool checks edit_post for the exact post ID, creates an Elementor checkpoint, verifies the saved widget, regenerates CSS, and restores the checkpoint after a failed save, verification, or CSS update.

For Elementor Pro form widgets, a changed delivery setting needs confirm_recipient with the exact new destination. This includes email_to, numbered email_to_2 variants, email_cc, email_bcc, email_reply_to variants, webhook fields, and equivalent recipient keys. A single distinct destination can be confirmed per call, matching the forms-write protection. A missing confirmation returns wpcmcp_recipient_confirmation_required; a different value returns wpcmcp_recipient_confirmation_mismatch. Changes to form labels, placeholders, or button text do not need the extra field.

Call elementor-get-widget-tree to find a widget ID and settings, or use elementor-get-widget to read only one widget. The update tool patches existing top-level settings on one widget and leaves the rest of the document intact.

The form rule covers the Elementor Pro form widget and the Elementor V4 form element (`e-form`, with `webhook_url` and `email`).

Dynamic tags cannot be added or changed: `__dynamic__` and V4 values with `$$type: dynamic` return wpcmcp_elementor_setting_blocked. A V4 dynamic value can be replaced by a plain value.

A page that someone has open in an editor returns wpcmcp_content_locked (409) with retry_after, also in a dry run.

The rest of the page is stored exactly as it was, including scripts and embeds that the connected user may not add. After a failure, rollback_success is true only when the stored data equals the start.
