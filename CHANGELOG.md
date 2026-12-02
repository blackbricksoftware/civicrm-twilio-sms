# v0.1.0 (2026-12-02)

- First release: a Twilio SMS provider (`com.blackbricksoftware.twiliosms`) for CiviCRM 6.10+ on PHP 8.3–8.5.
- Sends through Twilio's REST API using CiviCRM's bundled Guzzle (7 or later); no Twilio SDK. Any failure reaches CiviCRM as a `CRM_Core_Exception`, so a reminder run or SMS mailing carries on to the next recipient.
- Site-wide API key credentials (`CIVICRM_TWILIOSMS_ACCOUNT_SID`, `_API_KEY_SID`, `_API_KEY_SECRET`); per-provider API key or auth token as a fallback.
- Clear errors for missing, partial or malformed credentials and senders, naming the setting or field to fix.
- `From` with several `|`-separated numbers: each recipient always gets the same one. `MessagingServiceSid` supported.
- API parameter values may contain `=`; parameters the provider does not use are ignored.
- Incoming messages and delivery-status callbacks must carry a valid `X-Twilio-Signature`, checked against webhook SharedKey secrets (HMAC-SHA1/SHA-256) or auth tokens; several of each for rotation or several accounts; optional public base URL for rewriting proxies. A body that is not form fields must be covered by the signature's `bodySHA256`.
- Delivery status: undelivered or failed messages mark their "SMS delivery" activity Unreachable with the Twilio error code.
- Repeated incoming messages (same `MessageSid`) are recorded once.
- Every setting can come from a `CIVICRM_TWILIOSMS_*` environment variable; the settings page freezes those fields, never shows secrets, and can remove an older value stored in the database behind one. An empty variable means the setting's default, and an unrecognised boolean counts as on.
- Allowed-recipients list, sending lockdown outside the `Production` environment (on by default) and a test mode that records without sending. Refusals are logged as warnings, other failures as errors. A phone stored without a country code matches only a full number on the list.
- System Status checks for credentials, senders, webhook secrets, test mode and lockdown; advice that applies to several providers is one message listing them.
- Disabling the extension deactivates its providers (in every domain) and enabling restores exactly those; uninstalling keeps provider rows and removes the extension's settings.
- [MIGRATION.md](MIGRATION.md): step-by-step guide for moving from another Twilio extension.
- Generated with civix 26.10.3; the release zip holds a single `com.blackbricksoftware.twiliosms/` folder, so `cv dl key@url` can install it.
