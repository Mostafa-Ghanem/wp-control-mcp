# Forms read

This module lists form definitions and reads one form's entries at a time. Every ability requires `manage_options`, because entry values can contain personal data. The service role does not receive that capability.

## Abilities

- `form-list` returns form IDs, names, statuses and whether the provider stores entries. It can list all active supported providers or one `provider`.
- `form-entry-list` takes `provider`, `form_id`, `page` and `per_page`. It returns only an entry ID, submission time and status; `per_page` is at most 50. Entries are newest first (highest ID), and a page past the end has no items.
- `form-entry-get` takes `provider`, `form_id` and `entry_id`, and returns that entry's field values. Each successful read writes an audit entry with the ability, provider/form/entry identity and status. The audit record does not contain entry values. When the audit entry cannot be written, the call returns `wpcmcp_form_audit_failed` and no values.

Provider names are `elementor-pro`, `contact-form-7`, `wpforms`, `gravity-forms` and `fluent-forms`. Use the `form_id` returned by `form-list`; for Elementor Pro it is `<post_id>_<widget_element_id>` because a form widget lives inside a page or template. The other providers use a plain number. An ID in any other form is refused as not found, because IDs are written to the audit log. Widget IDs containing an underscore cannot be read safely in every Elementor Pro version, so those forms can be listed but their entries return `wpcmcp_elementor_form_id_unsupported`.

## Provider adapters

- **Elementor Pro:** Forms are Form widgets found in WordPress posts' `_elementor_data`, read through WordPress post APIs. Submissions use Elementor Pro's `ElementorPro\Modules\Forms\Submissions\Database\Query` object. The official [submissions guide](https://elementor.com/help/form-submissions/) describes the WordPress admin list and CSV export, but does not document a public PHP read API. The adapter uses Elementor's internal query object and does not read its tables directly; that internal API may change between Elementor Pro releases. `form-list` lists configured widgets in every post type, including templates and popups, whether or not they have submissions. It also lists forms from Elementor's `__elementor_forms_snapshot` post meta, so entries of a form that was removed from its page stay reachable. Entries of a form placed as a global widget are stored under the template's post ID and the ID of the element in the page; such a form is listed under that ID. The template itself is listed too, usually without entries.
- **Contact Form 7:** Form definitions use `WPCF7_ContactForm::find()` from the [official plugin source](https://github.com/rocklobster-in/contact-form-7/blob/trunk/includes/contact-form-functions.php). Contact Form 7 does not store submitted messages itself, so entry abilities return `wpcmcp_form_entries_not_stored`. The separate [Flamingo integration](https://contactform7.com/save-submitted-messages-with-flamingo/) can store messages, but this adapter does not read Flamingo data.
- **WPForms:** Form summaries use the WordPress `wpforms` post type. Entries use `wpforms()->obj( 'entry' )->get_entries()` and one entry uses `get()`; versions before 1.9.1 use `wpforms()->entry`. WPForms Lite has no entry object: its forms have `entries_supported: false` and entry reads return `wpcmcp_form_entries_not_stored`. Entries marked as spam or trash are not in the list, as in WPForms' own query. The status is the stored one (for example `partial`), or `read`/`unread` for a normal entry. Values are keyed by field ID. See [WPForms developer documentation](https://wpforms.com/developers/) and its [entry API example](https://wpforms.com/developers/how-to-display-form-entries/).
- **Gravity Forms:** Forms and entries use `GFAPI::get_forms()`, `GFAPI::get_form()`, `GFAPI::get_entries()` and `GFAPI::get_entry()`. Active and inactive forms are listed, trashed forms are not. Values are keyed `field_<input ID>`; names, addresses and checkboxes have one key per input, such as `field_1.3`. See [GFAPI forms](https://docs.gravityforms.com/getting-forms-with-the-gfapi/) and [GFAPI entries](https://docs.gravityforms.com/searching-and-getting-entries-with-the-gfapi/).
- **Fluent Forms:** Forms and entries use `fluentFormApi('forms')->forms()`, `find()`, `entryInstance()->entries()` and `entry()`. Fluent Forms' PHP API does not check capabilities, so this module performs the `manage_options` check before calling it. The form nonce, referer, embedding page ID and captcha tokens that Fluent Forms stores with the answers are left out. See the [Fluent Forms PHP API](https://developers.fluentforms.com/php-api/).

The supported plugin APIs are used instead of direct table reads. Contact Form 7 is the exception in behavior: it has no built-in entry store to read. Elementor Pro also has no documented public PHP reader, so its internal query class is the available plugin-side query path.

## Data handling

Entry summaries are built from explicit ID/date/status fields and discard provider field data before returning. The individual entry result is the only ability that returns field values. Those values are passed to the client but are never passed to `WPCMCP_Audit::log()`.

There is no all-entry export. Each entry-list call returns no more than 50 summaries.
