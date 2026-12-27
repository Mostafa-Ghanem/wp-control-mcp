# Page or post duplication

page-duplicate copies an editable page, post, or eligible public custom post into a new draft. It accepts source_id and optional title and slug. It always creates the new post as draft; publishing is a separate action.

Start with dry_run: true. The dry run returns a hash of the source fields and approved metadata. To create the draft, send the same source and duplicate options with confirm: true and that expected_state_hash. The write checks edit_post on the source, checks that the user can create the content type, checkpoints the source state, verifies the draft, and audits the result. If verification fails, it deletes the draft created by that call.

The duplicate copies the source title, content, excerpt, parent, and the current user's author ID. It copies _wp_page_template, _thumbnail_id, the Elementor data and settings keys (_elementor_data, _elementor_edit_mode, _elementor_template_type, _elementor_version, _elementor_pro_version, _elementor_page_settings, and _elementor_controls_usage), and approved theme layout metadata. Known Astra full-width, sidebar, title, breadcrumb, featured-image, transparent-header, header, and footer layout keys are supported. Additional site-*, ast-*, theme-*, adv-*, stick-*, header-*, and footer-* metadata is copied only when the key indicates a layout setting.

Lock, edit-last, WPML, transient, cache, checkpoint, internal, and sensitive metadata is excluded. The response gives the new draft ID, edit URL, Elementor editor URL, copied metadata key summary, CSS regeneration result, checkpoint ID, and audit request ID. When Elementor is active and the source has _elementor_data, the new draft's Elementor CSS is regenerated before success is returned.
