# Twilio SMS for CiviCRM

An SMS provider that sends CiviCRM's text messages through
[Twilio](https://www.twilio.com/) and records the replies.

- **API key credentials.** Send with a Twilio API key restricted to creating
  messages, set once for the whole site, instead of the account's auth token.
- **Signed webhooks.** Every incoming message and delivery-status request must
  carry a valid `X-Twilio-Signature`, checked against a webhook
  [SharedKey](https://www.twilio.com/docs/usage/webhooks/webhook-shared-keys)
  secret (HMAC-SHA256 or HMAC-SHA1) or the account auth token. Unsigned or
  mis-signed requests are answered with 403 and change nothing.
- **Delivery status.** Messages Twilio reports as undelivered or failed get
  their "SMS delivery" activity marked Unreachable, with the Twilio error code.
- **Environment-driven configuration.** Every setting can be supplied by a
  `CIVICRM_TWILIOSMS_*` environment variable; the settings page then shows it
  read-only and never displays secrets.
- **Safe copies of production.** Outside a `Production` CiviCRM environment,
  messages only go to an allowed-recipients list, and a test mode records
  messages without sending them. This applies to every sender: the Send SMS
  form, scheduled reminders, SMS mailings and anything else that uses the
  provider.
- **No bundled SDK.** The extension talks to Twilio's REST API over the HTTP
  client CiviCRM already ships.

Works with every place CiviCRM sends SMS. Failures are reported back to the
sender (the Send SMS form lists them; scheduled reminders and mailings log
them) with a message that names the provider and the setting to fix.

This is an [extension for CiviCRM](https://docs.civicrm.org/sysadmin/en/latest/customize/extensions/),
licensed under [AGPL-3.0](LICENSE.txt).

## Status

Beta. See [DESIGN.md](DESIGN.md) for how it works and why,
[MIGRATION.md](MIGRATION.md) for moving from another Twilio extension, and
[CHANGELOG.md](CHANGELOG.md) for releases.

## Requirements

- CiviCRM 6.10 or later, with Guzzle 7 or later (`guzzlehttp/guzzle`, which
  CiviCRM ships)
- PHP 8.3 to 8.5
- A Twilio account with at least one SMS-capable number or Messaging Service

## Installation

With composer (the package is `blackbricksoftware/civicrm-twilio-sms`, type
`civicrm-ext`), map it to `ext/com.blackbricksoftware.twiliosms` and enable it:

    cv en com.blackbricksoftware.twiliosms

Or install a release zip with `cv`:

    cv dl com.blackbricksoftware.twiliosms@https://github.com/blackbricksoftware/civicrm-twilio-sms/releases/download/vX.Y.Z/com.blackbricksoftware.twiliosms.zip

or download `com.blackbricksoftware.twiliosms.zip` from a
[release](https://github.com/blackbricksoftware/civicrm-twilio-sms/releases),
unzip it in your extensions directory (it holds a
`com.blackbricksoftware.twiliosms` folder), and enable it under Administer ›
System Settings › Extensions.

The directory name must be the extension key. The key is also the SMS
provider's name, `com.blackbricksoftware.twiliosms`.

## Setting it up

### 1. Credentials

In the Twilio Console, create an API key. A *restricted* key with only the
messaging "create message" permission is enough. Then give the site the
account SID, the key's SID and its secret:

    CIVICRM_TWILIOSMS_ACCOUNT_SID=ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
    CIVICRM_TWILIOSMS_API_KEY_SID=SKxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
    CIVICRM_TWILIOSMS_API_KEY_SECRET=...

With all three set, every Twilio SMS provider on the site sends with them, so
all the site's numbers must belong to that account: an API key only works for
the account it was created in. For numbers in several accounts, see
[MIGRATION.md](MIGRATION.md#several-accounts).

Without them, each provider uses its own Username and Password instead:
either an API key SID and secret (add `AccountSid=AC…` to its API Parameters,
or set `CIVICRM_TWILIOSMS_ACCOUNT_SID`), or an Account SID and its auth token.

### 2. Providers

Under Administer › System Settings › SMS Providers, add a provider for each
number (or Messaging Service), choosing **Twilio SMS** as its name:

| Field | Value |
|---|---|
| Title | Anything; it is how the line is shown to staff |
| Username, Password | A placeholder such as `-` when the site credentials above are set (CiviCRM requires the fields) |
| API Type | `http` |
| API Url | `https://api.twilio.com/` (not used) |
| API Parameters | One `Name=value` per line, below |

API Parameters:

| Parameter | Meaning |
|---|---|
| `From=+15005550006` | The number to send from. Several numbers separated by `\|` are allowed: each recipient is then always sent from the same one of them. |
| `MessagingServiceSid=MGxxxxxxxx…` | Send through a Twilio Messaging Service instead; Twilio picks the sender, and `From` is not sent (it may still list the service's numbers, for other extensions that read them). |
| `AccountSid=ACxxxxxxxx…` | Only with an API key in Username/Password and no site account SID. |

Values may contain `=`.

### 3. Webhooks

On each number in Twilio, set "A message comes in" to HTTP POST:

    https://example.org/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms

(The settings page shows the exact URL for your site and CMS.) Delivery status
needs no setup: each message carries its own status callback URL.

Then give the site a secret to check Twilio's signatures with. Use either of
these, or both:

- **A webhook SharedKey (recommended).** Twilio's Webhooks API can sign
  requests with a separate
  [SharedKey](https://www.twilio.com/docs/usage/webhooks/webhook-shared-keys)
  instead of the auth token, so the site never holds the auth token and
  rotating the auth token does not affect webhooks. Create the SharedKey, put
  its secret in `CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY`, and only then create
  the Setting (signature type `SHARED_KEY`, algorithm `HMAC_SHA256`) and the
  Rule that applies it to the site's callback URL.
- **The auth token** of the account (or subaccount) that owns the numbers, in
  `CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN`. A provider whose Username is an
  Account SID contributes its Password (the auth token) automatically.

Both settings take several comma-separated values. To rotate, add the new
secret, switch Twilio over, then remove the old one.

Without a secret, every webhook request is refused, and Administer ›
Administration Console › System Status says so.

### 4. Check

System Status lists anything that stops a provider from sending or receiving:
missing or malformed credentials, a provider without a sender, no webhook
secret, test mode, or the non-production lockdown.

## Configuration

Administer › System Settings › Twilio SMS. Every setting can also be supplied
by an environment variable or by `$civicrm_setting` in `civicrm.settings.php`.
Those take precedence over the database, and the settings page shows the
field read-only (secrets masked).

| Env var | Setting | Notes |
|---|---|---|
| `CIVICRM_TWILIOSMS_ACCOUNT_SID` | `twiliosms_account_sid` | `AC…` |
| `CIVICRM_TWILIOSMS_API_KEY_SID` | `twiliosms_api_key_sid` | `SK…` |
| `CIVICRM_TWILIOSMS_API_KEY_SECRET` | `twiliosms_api_key_secret` | **Secret.** |
| `CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY` | `twiliosms_webhook_shared_key` | **Secret.** SharedKey secret(s), comma-separated. Checks requests that carry `X-Twilio-Webhooks-Signature-Settings`. |
| `CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN` | `twiliosms_webhook_auth_token` | **Secret.** Auth token(s), comma-separated. Checks all other requests. Never used to send. |
| `CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL` | `twiliosms_webhook_base_url` | Only behind a URL-rewriting proxy; see below. |
| `CIVICRM_TWILIOSMS_STATUS_CALLBACKS` | `twiliosms_status_callbacks` | Default on. Ask Twilio to report delivery status. |
| `CIVICRM_TWILIOSMS_ALLOWED_RECIPIENTS` | `twiliosms_allowed_recipients` | Numbers and/or prefixes in international format (`+1500555`), separated by commas, semicolons or line breaks. When set, nothing else is texted, in any environment. A phone stored without a country code matches only a full number on the list that ends with it (10 digits or more). |
| `CIVICRM_TWILIOSMS_ENVIRONMENT_LOCKDOWN` | `twiliosms_environment_lockdown` | Default on. Outside a `Production` CiviCRM environment, only allowed recipients are texted (nothing, if the list is empty). |
| `CIVICRM_TWILIOSMS_TEST_MODE` | `twiliosms_test_mode` | Record messages as "SMS delivery" activities (result `TEST-…`) without sending them. |

Booleans: `0`, `false`, `no` and `off` are off; `1`, `true`, `yes`, `on` (or
any other value) are on; a variable that is set but empty means the default.

**Command-line runs need the same values.** Scheduled reminders and other
sends from cron (`cv core:cron`, `cv api3 Job.execute`) run outside the web
server, so variables set only in the web server's or PHP-FPM pool's
environment are not visible to them. Put the variables where both see them:
the container or user environment, or `civicrm.settings.php` (via `putenv()`
or `$civicrm_setting['domain']['twiliosms_api_key_secret'] = …`).

Set the CiviCRM environment (Administer › System Settings › Debugging and
Error Handling) to anything but `Production` on development and staging copies
of production data. That is what turns on the lockdown.

### Behind a proxy that rewrites the URL

Twilio signs the exact URL it requests. If Twilio reaches CiviCRM through a
proxy that changes the host or path (for example
`https://proxy.example.org/sms?provider=com.blackbricksoftware.twiliosms`
forwarded to CiviCRM's `/civicrm/sms/callback?provider=…`), set
`CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL` to the public URL without its query
string (`https://proxy.example.org/sms`). Signatures are then also checked
against that URL plus the request's query string, so the proxy must pass the
query string through unchanged. Delivery-status callbacks are addressed to
the base URL too.

A proxy that only terminates TLS needs nothing: each request is checked under
both `https` and `http`.

The same setting covers a webhook URL with credentials in it
(`https://user:pass@staging.example.org/…`, for a site behind HTTP
authentication): Twilio signs the URL with the credentials, which never reach
PHP as part of the URL, so set `CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL` to the
credentialed URL, without the query string and written exactly as in Twilio.
The setting is shown on the settings page, so the simpler choice is to exempt
`/civicrm/sms/callback` from the HTTP authentication: every request to it is
signature-checked anyway.

## Delivery status

Each message is sent with a status callback URL (CiviCRM's SMS callback with
`status=1`). The "SMS delivery" activity is created Completed when Twilio
accepts the message. When Twilio later reports `undelivered` or `failed`, the
activity becomes Unreachable and, if it has no subject, gets one such as
"SMS undelivered (Twilio error 30003)". A later `delivered` makes it
Completed again. The parent "SMS" activity is CiviCRM's and is not changed.

A repeated incoming message (same `MessageSid`) is recorded once.

## Migrating from another Twilio provider

Moving from another Twilio extension such as `org.civicrm.sms.twilio` means
renaming its provider rows to `com.blackbricksoftware.twiliosms` (they keep
their ids, so reminders, mailings and history are unaffected), pointing the
numbers' webhooks here, and only then uninstalling the other extension,
whose uninstall deletes rows still carrying its name. Both extensions can be
installed at once. [MIGRATION.md](MIGRATION.md) has the step-by-step guide.

## Enabling, disabling, uninstalling

- **Disable:** active Twilio SMS providers are deactivated, since they cannot
  send while the extension is off. The extension remembers which ones.
- **Enable:** exactly those providers are reactivated; ones you had switched
  off stay off.
- **Uninstall:** provider rows are left in place, inactive. The extension's
  settings, including any secrets stored in the database, are removed.

## For developers

The provider class is `com_blackbricksoftware_twiliosms`, a
`CRM_SMS_Provider`. Besides the standard methods it offers:

- `fromNumbers(): string[]`: the numbers the provider row sends from;
- `fromNumberFor(string $to): ?string`: the number a message to `$to` goes out
  from (`NULL` with a Messaging Service).

`send()` returns the Twilio message SID and throws `CRM_Core_Exception` when
the message was not sent.

Hooks are wired in `twiliosms.php`'s `hook_civicrm_container()`, one
`EventSubscriber` per feature under
`BlackBrickSoftware\CiviCRMTwilioSms\Subscriber\`. Comment out a feature's
`addSubscriber` line and `cv flush` to turn it off:

| Subscriber | Purpose |
|---|---|
| `SettingsFormSubscriber` | Freezes environment-managed fields on the settings page; masks secrets |
| `NavigationMenuSubscriber` | Adds Administer › System Settings › Twilio SMS |
| `SystemCheckSubscriber` | System Status checks: credentials, senders, webhook secret, lockdown, test mode |

Sending and the webhooks are the provider class itself, not subscribers.

## Releasing

1. Bump `<version>` (and `<releaseDate>`) in `info.xml` and add the entry to
   `CHANGELOG.md`; commit.
2. Tag `vX.Y.Z` and push the tag. The release workflow runs the tests and
   attaches `com.blackbricksoftware.twiliosms.zip` (with `vendor/`) to a
   GitHub release.

## Development

    composer install
    composer test

The unit tests run without CiviCRM: they cover signatures, credentials,
sending, the webhook handlers and settings parsing, with fakes for the
database. Signature handling is checked against Twilio's published example.

To send yourself a signed test webhook, compute the signature with the
extension's validator. The URL must match the one you post to exactly:

```bash
URL='https://example.org/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms'
SIG=$(cv ev "echo \BlackBrickSoftware\CiviCRMTwilioSms\Twilio\RequestValidator::computeSignature(
  getenv('CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN'), '$URL',
  ['MessageSid' => 'SM00000000000000000000000000000000', 'From' => '+15005550010', 'To' => '+15005550006', 'Body' => 'Hello']);")
curl -H "X-Twilio-Signature: $SIG" \
  --data-urlencode MessageSid=SM00000000000000000000000000000000 \
  --data-urlencode From=+15005550010 --data-urlencode To=+15005550006 \
  --data-urlencode Body=Hello "$URL"
```

A `200` with an empty `<Response/>` means it was accepted; `403` means the
signature did not match (the CiviCRM log says why).
