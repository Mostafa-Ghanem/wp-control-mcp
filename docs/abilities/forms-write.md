# Forms Write

This module creates and updates Contact Form 7 forms. Both abilities require `manage_options` and Contact Form 7's form edit capability. There is no form-delete ability.

## Contact Form 7

Use `form-create` with `title`, and optionally the `form`, `mail` and `mail_2` properties. Use `form-update` with a `form_id` from `form-list` and only the properties to change. `form` is the full Contact Form 7 template; fields omitted from an update remain unchanged. The supported mail properties are `active`, `recipient`, `sender`, `subject`, `body`, `additional_headers`, `attachments`, `use_html` and `exclude_blank`. Arbitrary plugin settings, additional settings, payment settings and API keys cannot be supplied.

Start with a `dry_run: true` call. For `form-update`, omit all change fields to read the current state, or include the proposed changes to preview them. For `form-create`, include the proposed title and settings. The result includes `state_hash`, the form definition and a separate `recipient_changes` list. Apply the same input with `confirm: true` and the returned `expected_state_hash`. A new recipient route also requires `confirm_recipient` to match its new address or mail-tag exactly. A call can confirm one distinct new recipient value; make separate calls when several different recipients change.

The guarded state contains the title, form template, both mail templates and messages. It fingerprints Contact Form 7's additional settings and any unexposed custom properties as `restricted_properties_hash`; those values are not returned or changed. A successful update writes a state checkpoint. A failed verification restores the writable definition, and the checkpoint restorer can restore an existing form. If verification of a new form fails, the same call removes only the form it just created as rollback cleanup.

Mail subjects, sender and recipient fields reject control characters. Additional headers accept one `Reply-To`, `Cc` or `Bcc` line per header; a changed `Cc` or `Bcc` destination is treated as a recipient change. Other additional header names are refused. This limits changes that can redirect submitted data.

## Elementor Pro

Set `provider: "elementor-pro"`, provide `bridge_arguments` matching the Elementor ability schema, and pass `bridge_ability` with the exact ability name returned by `tools-search`. If omitted, FO2 uses a matching create or update ability only when exactly one is registered. FO2 calls it through `tools-execute` only when the external bridge has an enabled `write` profile with callable state and restore callbacks. Otherwise it returns `wpcmcp_elementor_bridge_unavailable` with status 409.

An Elementor dry run returns the selected ability schema and any visible recipient changes from its bridge state callback. Recipient fields named `recipient`, `mail_to`, `email_to`, `to`, `cc` or `bcc` must be confirmed with `confirm_recipient` before a changed route is executed. The bridge applies its own checkpoint and rollback rules; the outer FO2 `expected_state_hash` is not used for this provider.

## Contact Form 7 documentation

The official guides describe form templates made from HTML and form-tags, and mail fields that support mail-tags. They also note that editing the template does not update mail settings automatically. Mail setup documents `To`, `From`, `Subject`, message body, attachments, Mail (2), and additional headers such as Cc and Bcc. FO2 keeps template and mail updates separate, and adds explicit recipient confirmation for redirects. Its additional-header support is narrower than Contact Form 7's admin screen: only Reply-To, Cc and Bcc are accepted. The official guides do not specify a PHP write API; FO2 uses Contact Form 7's `WPCF7_ContactForm` class and its sanitizers.

References: [Contact Form 7 docs](https://contactform7.com/docs/), [Editing form template](https://contactform7.com/editing-form-template/), [Setting up mail](https://contactform7.com/setting-up-mail/), [Adding Cc, Bcc and other mail headers](https://contactform7.com/adding-cc-bcc-and-other-mail-headers/), and the [Contact Form 7 form class](https://github.com/rocklobster-in/contact-form-7/blob/trunk/includes/contact-form.php).
