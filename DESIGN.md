# Design

How the extension works, the decisions behind it, and the CiviCRM and Twilio
behaviour it relies on.

## Layout

| Path | Role |
|---|---|
| `com_blackbricksoftware_twiliosms.php` | The `CRM_SMS_Provider` subclass. Thin: it adapts CiviCRM's provider interface to the services below. |
| `src/Service/` | Configuration, provider rows, credentials, recipient checks, sending, activity lookups, lifecycle, logging |
| `src/Webhook/` | Request parsing, signature checks, the inbound and status handlers |
| `src/Twilio/` | A minimal REST client and the signature algorithm |
| `src/Subscriber/` | Settings form, navigation menu and system checks |
| `CRM/Twiliosms/Form/Settings.php` | The settings page |
| `settings/twiliosms.setting.php` | Setting definitions (all env-loadable) |
| `managed/SmsProviderName.mgd.php` | The "Twilio SMS" option in the provider-name list |

Services are registered (autowired) in `hook_civicrm_container`, so they can
be replaced or decorated. Hooks are event subscribers, one per feature, each
on its own `addSubscriber` line. Everything in `src/` is plain PHP behind
small seams (`Config`, `ProviderRows`, `ActivityRepository`, `Log`, PSR-18
HTTP client), which lets the unit tests run without CiviCRM.

## The provider name and class

The extension key, `com.blackbricksoftware.twiliosms`, is also the provider
name stored in `civicrm_sms_provider.name` and used as `provider=` in webhook
URLs. The class is the provider name with dots replaced by underscores,
`com_blackbricksoftware_twiliosms`, as CiviCRM expects; it sits at the
extension root, outside the PSR-4 tree.

CiviCRM calls `$class::singleton($providerParams, $force)`, so the class
defines its own `singleton()`; instances are cached per `provider_id`.

## Credentials

Sending prefers a site-wide **API key** (`twiliosms_account_sid`,
`twiliosms_api_key_sid`, `twiliosms_api_key_secret`). When all three are set,
every provider row uses them and the rows' Username/Password are ignored.
Reasons:

- An API key can be restricted to creating messages and revoked on its own;
  the account auth token can do anything on the account.
- One secret per site, in the environment, instead of one per provider row in
  the database.
- CiviCRM's provider form requires Username and Password, so rows carry a
  placeholder.

Without site credentials, a row's Username/Password are used: an API key SID
(`SK…`) and secret, with the account from the row's `AccountSid` parameter or
the site setting; or an Account SID (`AC…`) and auth token.

Rules that keep failures clear:

- A partly configured site key (say, the secret without the SID) is an error
  naming the missing variables. It never falls back to row credentials,
  which would hide the mistake.
- An empty password, or a username that is neither `AC…` nor `SK…`, means
  "no credentials". This covers the placeholder case, and the message says
  which variables or fields to set.
- SIDs are checked for shape (`AC`/`SK`/`MG` + 32 hex) before any request, so
  a typo is reported as such rather than as a Twilio 401.
- An authentication failure from Twilio names where the credentials came from
  ("the site's Twilio SMS settings" or "the provider's Username and
  Password").
- No message, log line or exception includes a secret. `Credentials` and
  `ProviderRow` mask passwords in `var_dump()`/`print_r()`.

## Sending

`send()` steps, in order:

1. Normalise the recipient (digits and a leading `+`). CiviCRM passes the
   number as `$recipients`. `$header['To']` is the fallback.
2. **Test mode**: return a `TEST-…` id without calling Twilio. This comes
   before the recipient check so that flows can be tried on a locked-down
   copy of a site; the activity is still recorded.
3. **Recipient guard**: the allowed-recipients list, and the non-production
   lockdown.
4. Resolve credentials.
5. Sender: `MessagingServiceSid` if the row has one, else `From`.
6. Status callback URL, unless turned off.
7. `POST /2010-04-01/Accounts/{AccountSid}/Messages.json`.

Any failure throws `CRM_Core_Exception`. CiviCRM's senders
(`CRM_Activity_BAO_Activity::sendSMSMessage()`, the SMS trait, scheduled
reminders, SMS mailings) catch that exception and ignore return values, so
an exception is the only way a failure reaches them. On success `send()`
records the "SMS delivery" activity with the message SID as its result. If
that bookkeeping fails, the error is logged but the send does not fail: the
message has already gone, and failing would invite a duplicate retry.

### Choosing a sender

`From` may list several numbers separated by `|`. The number for a recipient
is chosen by a hash of the last 9 digits of the recipient's number
(`crc32 % count`), so a given contact always gets messages from, and replies
to, the same number, and the choice survives restarts and is the same on
every server. CiviCRM passes phones as they were stored, which may or may not
include the country code or a trunk prefix (scheduled reminders and SMS
mailings send the phone as entered, the Send SMS form its digits, other
extensions often E.164). The last 9 digits are the same in all of those
forms for North American numbers and for national numbers of 9 or more
digits. A Messaging Service leaves the choice to Twilio. `fromNumberFor()`
exposes the choice to other code.

### API parameters

`CRM_SMS_Provider::getProviderInfo()` splits each `api_params` line on every
`=`, which truncates values containing one. The provider reads the row's raw
`api_params` itself, splits each line at the first `=` only, and matches
names case-insensitively.

### HTTP

No Twilio SDK. Sending needs one endpoint, and the signature algorithm is
short. The client builds a PSR-7 request and sends it through PSR-18
`sendRequest()` on the Guzzle client that CiviCRM ships, with a 10 s connect
and 30 s total timeout. PSR-18 needs Guzzle 7 or later; core still allows
Guzzle 6, so on such a site sending fails with a message saying so (and
composer refuses the install, through a `conflict` on `guzzlehttp/guzzle <7`).
Errors become `ApiException` with Twilio's code and message ("Twilio error
21211: … (HTTP 400)"), or "Could not reach Twilio: …" for transport errors.
Anything unexpected while sending is still turned into a
`CRM_Core_Exception`, the only exception CiviCRM's senders catch.

## Webhooks

Twilio posts to CiviCRM's `civicrm/sms/callback` page, with
`provider=com.blackbricksoftware.twiliosms` (or a row's `provider_id=N`) in
the URL. CiviCRM calls the provider's `callback()` when the request has a
`status` parameter and `inbound()` otherwise; the status-callback URLs the
extension generates carry `status=1`.

### Signatures

Every request must pass `X-Twilio-Signature`. There is no unsigned mode:
with no secret configured, every request is refused (403), and a system check
reports it as an error.

Twilio's algorithm: base64 of an HMAC over the full URL followed by each POST
parameter's name and value, with the parameters sorted by name. Twilio
checks each URL with and without the default port, so the extension does too.
JSON bodies are covered by a `bodySHA256` query parameter instead.

Which secret signs a request:

- With `X-Twilio-Webhooks-Signature-Settings: key=<id>,algorithm=<HMAC_SHA1|HMAC_SHA256>`
  present, a webhook **SharedKey** signed it using the named algorithm.
  Checked against `twiliosms_webhook_shared_key`.
- Without that header, the **account auth token** signed it (HMAC-SHA1).
  Checked against `twiliosms_webhook_auth_token`, plus the password of any
  active row whose username is an Account SID (that password is the auth
  token).

SharedKeys are the recommended setup. They are created through Twilio's
Webhooks API (`POST https://webhooks.twilio.com/v1/Webhooks/SharedKeys`;
ids are `webhooks_sharedkey_…`, up to 50 per account) and applied by a
Setting plus Rules (default, prefix match or exact URL). They separate
webhook verification from account access. Rotating the auth token leaves
them working, and several can be active at once, so rotation has no gap.
Both settings accept several comma-separated secrets for the same reason.

URLs a signature may cover:

- the URL as received (Host header + request URI), under both `https` and
  `http`, because TLS often ends at a proxy in front of PHP;
- `twiliosms_webhook_base_url` + the received query string, for sites
  reached through a proxy that rewrites the URL. The setting drops any query
  or fragment it is given, and a system check warns when one was given.

Comparison uses `hash_equals()`. The signature implementation was
cross-checked against Twilio's PHP SDK `RequestValidator` across generated
URLs, parameter sets and secrets, and the unit tests include Twilio's
published example.

### Responses

| Case | Response |
|---|---|
| Accepted | 200 with an empty TwiML `<Response/>` (no auto-reply) |
| Missing or wrong signature, no secret | 403, logged (error level when the site lacks a secret, warning otherwise) |
| Inbound without `From` | 400 |
| Recording failed | 500, logged, so the failure shows in Twilio's error logs |

All responses are `Cache-Control: no-store`.

### Inbound messages

Recorded with `CRM_SMS_Provider::processInbound()` (an "Inbound SMS"
activity, matched or created contact), with the `MessageSid` as the result.
A request whose `MessageSid` already has an Inbound SMS activity is
acknowledged and not recorded again, since Twilio may retry. A status update
that arrives at the inbound URL (a `MessageStatus` and no `Body`) is handled
as a status update. Media (MMS) URLs are not stored.

### Delivery status

| Twilio `MessageStatus` | "SMS delivery" activity |
|---|---|
| `undelivered`, `failed` | Unreachable; subject "SMS undelivered (Twilio error 30003)" if it had none |
| `delivered` | Completed; the failure subject above is removed |
| `queued`, `sending`, `sent`, others | unchanged |

The activity is found by its result (the message SID). It is only written
when something changes, so repeated callbacks are cheap. CiviCRM creates the
delivery activity as Completed. The parent "SMS" activity belongs to
CiviCRM's sender and is not changed. Unknown SIDs (messages sent by something
else) are ignored.

## Configuration

Every configuration setting is `is_env_loadable` with a
`CIVICRM_TWILIOSMS_*` `global_name`. CiviCRM reads these with `getenv()`
into the settings' mandatory layer, so they take precedence over
`$civicrm_setting` and the database, and `getMandatory() !== NULL` tells the
settings form a field is environment-managed. A variable that is set but
empty still counts as set.

- **Settings form**: environment-managed fields are frozen. Secrets are
  password inputs that are never filled in or rendered; blank keeps the
  stored value, and a "clear" checkbox removes it. Environment-managed
  secrets show a fixed mask.
- **Booleans** from the environment: `0`/`false`/`no`/`off` are off. An empty
  value means the setting's default. Anything else is on, so a typo cannot
  silently turn off the lockdown or test mode.
- **Lists** (webhook secrets) split on commas and whitespace. The
  allowed-recipients list splits on commas, semicolons and line breaks only,
  because entries may contain spaces.
- **Command line**: cron (`cv core:cron`) runs outside the web server, so
  values set only in a web server or PHP-FPM environment are invisible to it.

## Non-production safety

- **Lockdown** (default on): when CiviCRM's environment setting is anything
  but `Production`, only allowed recipients are texted, and with no list,
  nobody.
- **Allowed recipients**: applies in every environment when set. Entries are
  full numbers or prefixes compared digit by digit (`+1 500-555` is the
  prefix `1500555`). A number written without `+` matches only a full entry
  ending in it, and only if it has at least 10 digits, so a short local
  number cannot match by accident.
- **Test mode**: records without sending (see Sending).

Refusals are exceptions like any other failure, so the sender sees them.
They are logged as warnings rather than errors: on a staging copy every
scheduled reminder is refused, and that is the intended outcome.

## Lifecycle

- **Install**: the managed option value adds "Twilio SMS" to
  `sms_provider_name` (`cleanup: always`, `update: unmodified`).
- Enabling and disabling are site-wide, so on a multi-domain site these
  steps cover the rows of every domain.
- **Disable**: active rows with this provider name are deactivated, since
  CiviCRM would otherwise offer providers whose class is unavailable. Their
  ids are stored in `twiliosms_suspended_provider_ids`.
- **Enable**: exactly the stored rows that still exist and are inactive are
  reactivated, then the list is cleared. Rows an administrator had turned
  off stay off.
- **Uninstall**: rows are kept (inactive), so a reinstall finds them and
  their history. The extension's `twiliosms_*` settings are deleted,
  secrets included.

The extension's container services are unavailable during these hooks
(CiviCRM calls the enable hook before the extension is active), so the
lifecycle code is constructed directly.

Renaming rows to this provider keeps their ids, so references from scheduled
reminders, mailings and activities survive. `getProviderInfo()` caches
provider names per process, so a rename takes effect in the next request.

## Logging

Channel `twiliosms` (`Civi::log('twiliosms')`). `{placeholder}`s are filled
in before the message is passed on, because CiviCRM's default file log writes
messages as given. Exceptions travel in the context, not the message.
Secrets are never logged.

## System checks

Errors (a row that cannot send, a row without a sender, no webhook secret)
are reported per row, each with its own fix. Advice that applies to many
rows at once (credentials stored on rows but unused, rows using an auth
token) is one message listing the rows, so a site with a provider per number
gets one notice rather than one per number. While test mode is on, the
lockdown notice is left out, since test mode already stops all sending.

## Build and release

The boilerplate (`twiliosms.civix.php`, the `<civix>` block and the mixins
in `info.xml`) is generated and upgraded with civix (format 26.10.3); only
`civix upgrade` should change it.

The release zip holds a single `com.blackbricksoftware.twiliosms/` folder,
the layout CiviCRM's downloader requires (`cv dl key@url` and "install from
URL" reject a zip with files at its root). It is built with
`composer install --no-dev` and leaves out the tests and CI files.

## Testing

`composer test` runs the PHPUnit suite on PHP 8.3–8.5 in CI, with
deprecations, notices and warnings from `src/` treated as failures. Fakes
replace the database, settings, log and HTTP client. Behaviour that needs a
running CiviCRM (provider loading, settings form, lifecycle hooks, activity
writes, webhooks over HTTP, migration from another provider) was verified by
hand against CiviCRM 6.20 on WordPress and standalone, installing the
release zip with `cv dl`.
