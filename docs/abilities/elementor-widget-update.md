# Elementor widget updates

The frozen elementor-update-widget tool accepts pages and Elementor Pro elementor_library templates. It still needs the document's current expected_modified_gmt; published documents also need confirm_live: true. The tool checks edit_post for the exact post ID, creates an Elementor checkpoint, verifies the saved widget, regenerates CSS, and restores the checkpoint after a failed save, verification, or CSS update.

For Elementor Pro form widgets, a changed delivery setting needs confirm_recipient with the exact new destination. This includes email_to, numbered email_to_2 variants, email_cc, email_bcc, email_reply_to variants, webhook fields, and equivalent recipient keys. A single distinct destination can be confirmed per call, matching the forms-write protection. A missing confirmation returns wpcmcp_recipient_confirmation_required; a different value returns wpcmcp_recipient_confirmation_mismatch. Changes to form labels, placeholders, or button text do not need the extra field.

Call elementor-get-widget-tree to find a widget ID and settings, or use elementor-get-widget to read only one widget. The update tool patches existing top-level settings on one widget and leaves the rest of the document intact.
