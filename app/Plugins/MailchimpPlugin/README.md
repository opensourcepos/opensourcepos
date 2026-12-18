# Mailchimp Plugin

Syncs OSPOS customers to a Mailchimp list.

## Behavior

- A customer is pushed to Mailchimp on save only when the customer has given consent and a status is chosen on the Mailchimp tab. `CLEANED` is set by Mailchimp and cannot be selected.
- Revoking consent is not propagated: removing consent from a customer does not unsubscribe or remove them from Mailchimp. Unsubscribe the customer from the Mailchimp tab or in Mailchimp itself.
- Deleting a customer sends a single delete request for that email to the configured list.
- The API key is stored encrypted. The configuration form never shows it; leave the field untouched to keep the stored key, or type in it and then clear it to remove the key.
- On install, a `mailchimp_api_key` and `mailchimp_list_id` left in the legacy `app_config` table by earlier OSPOS versions are imported into the plugin settings when the plugin has no key yet.
