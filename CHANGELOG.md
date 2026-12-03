# v0.2.0 (2026-12-02)

- Upgrading from v0.1: follow [MIGRATION.md](MIGRATION.md#from-v01) before deploying. Right after deploying, clear CiviCRM's caches (`cv flush`, or delete the `CachedCiviContainer.*.php` files in `templates_c`): a service container compiled for v0.1 can make every request fail with v0.2's code. Then run the extension's pending upgrade. MIGRATION.md also says how to go back to v0.1.
- Removed: account auth token support. Providers send only with an API key: site-wide (`CIVICRM_TWILIOSMS_ACCOUNT_SID`, `_API_KEY_SID`, `_API_KEY_SECRET`) or an API key SID and secret on the provider with `AccountSid=AC…`. A provider whose Username is an Account SID refuses to send, and the error names it.
- Removed: the `twiliosms_webhook_auth_token` setting (`CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN`).
- Removed: `From` with several `|`-separated numbers. A provider sends from one number or through a Messaging Service; one without a Messaging Service whose `From` lists several refuses to send (a Messaging Service provider does not use `From`). Empty entries are ignored, so `From=+15005550006|` sends from that number. `fromNumbers()` returns at most one number, and `fromNumberFor()` the provider's `From`.
- Changed: incoming messages and delivery-status callbacks are accepted only when signed with a webhook SharedKey (`X-Twilio-Webhooks-Signature-Settings`, HMAC-SHA1 or HMAC-SHA256), applied by a webhook Rule: an exact-match Rule for the site's callback URL, or the account's DEFAULT Rule. README describes the setup through Twilio's Webhooks API and what each kind of Rule changes.
- Changed: a request naming a signature algorithm Twilio does not sign with is logged as a warning, like a wrong signature, rather than as a configuration error.
- Changed: `twiliosms.php` is registered as a resource of CiviCRM's compiled service container, so a site in the default `CIVICRM_CONTAINER_CACHE=auto` mode rebuilds the container when a later release changes it. README's upgrade steps now clear caches after every deploy.
- Added: secrets stored in the database (the API key and SharedKey secrets, however they are saved, and provider Passwords) are encrypted with CiviCRM's credential key (`CIVICRM_CRED_KEYS`), and re-encrypted when the key is rotated (`System.rotateKey`, tag `CRED`), which also reports values it cannot decrypt. The SMS provider form shows the Password decrypted. Values from the environment are read as they are.
- Added: an upgrade step that encrypts the secrets stored in plain text and deletes the stored values of the removed setting. It changes only the database and can be run again safely.
- Added: System Status checks for providers with an Account SID as Username, providers with several `From` numbers, secrets stored unencrypted, a stored secret that cannot be decrypted, and the removed environment variable still being set. Checks about what is stored run even when no provider is active.
- Added: when Twilio refuses a message because the recipient opted out (Twilio errors 21610 and 30630), the error names the recipient and the sending number (or Messaging Service), says they opted out by texting STOP and can text START to receive texts again, and is logged as a warning rather than an error. When Twilio reports the opt-out later in a delivery status, the "SMS delivery" activity's subject says the same, and a later delivery clears it. Twilio keeps the opt-out list: the extension stores nothing and does not change contacts.
- composer: the package declares its install folder name (`installer-name`), so a `civicrm-ext` installer path ending in `{$name}` installs it as `com.blackbricksoftware.twiliosms` without a mapping for this package (the path must be inside CiviCRM's extensions directory). License id `AGPL-3.0-or-later` in `composer.json` and `info.xml` (was `AGPL-3.0`).
- Composer installs leave out the tests and CI files (`export-ignore`).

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
