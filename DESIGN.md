# Design

How the extension works, the decisions behind it, and the CiviCRM and Twilio
behaviour it relies on.

## Layout

| Path | Role |
|---|---|
| `com_blackbricksoftware_twiliosms.php` | The `CRM_SMS_Provider` subclass. Thin: it adapts CiviCRM's provider interface to the services below. |
| `src/Service/` | Configuration, provider rows, credentials, recipient checks, sending, activity lookups, encryption of stored secrets, System Status checks, lifecycle, logging |
| `src/Webhook/` | Request parsing, signature checks, the inbound and status handlers |
| `src/Twilio/` | A minimal REST client, the signature algorithm, and the Twilio error codes the extension explains |
| `src/Subscriber/` | Settings form, navigation menu, system checks, encryption of provider passwords |
| `CRM/Twiliosms/Form/Settings.php` | The settings page |
| `CRM/Twiliosms/Upgrader.php` | Upgrade steps |
| `settings/twiliosms.setting.php` | Setting definitions (all env-loadable) |
| `managed/SmsProviderName.mgd.php` | The "Twilio SMS" option in the provider-name list |

Services are registered (autowired) in `hook_civicrm_container`, so they can
be replaced or decorated. Hooks are event subscribers, one per feature, each
on its own `addSubscriber` line. Everything in `src/` is plain PHP behind
small seams (`Config`, `ProviderRows`, `SettingsStore`, `Crypto`,
`ActivityRepository`, `Log`, PSR-18 HTTP client), which lets the unit tests
run without CiviCRM.

## The provider name and class

The extension key, `com.blackbricksoftware.twiliosms`, is also the provider
name stored in `civicrm_sms_provider.name` and used as `provider=` in webhook
URLs. The class is the provider name with dots replaced by underscores,
`com_blackbricksoftware_twiliosms`, as CiviCRM expects; it sits at the
extension root, outside the PSR-4 tree.

CiviCRM calls `$class::singleton($providerParams, $force)`, so the class
defines its own `singleton()`; instances are cached per `provider_id`.

## Credentials

The provider authenticates to Twilio only with an **API key**, and checks
webhooks only with a **SharedKey**: each can be revoked on its own.

- **Site-wide** (`twiliosms_account_sid`, `twiliosms_api_key_sid`,
  `twiliosms_api_key_secret`): when all three are set, every provider row
  uses them and the rows' Username/Password are ignored. CiviCRM's provider
  form requires Username and Password, so rows carry a placeholder.
- **Per row**, without site credentials: Username is an API key SID (`SK…`)
  and Password its secret, with the account from the row's `AccountSid`
  parameter or the site's account SID.

One API key per site: Twilio scopes a restricted key by API action, not by
phone number, and a key works only in the account it was created in. A
restricted key with the messaging "create message" permission is enough.
Rows for numbers in other accounts carry their own key.

A row whose Username is an Account SID (`AC…`) is refused, with or without
site credentials, and its Password is never used to send. The send error
names the row and says to create an API key; System Status lists such rows,
active or not. Its Password is still kept encrypted like any other of this
provider's (when saved, by the upgrade step and on key rotation), so the
value it holds is not left in plain text.

Rules that keep failures clear:

- A partly configured site key (say, the secret without the SID) is an error
  naming the missing variables. It never falls back to row credentials,
  which would hide the mistake.
- Otherwise, an empty password or a username that is not `SK…` means "no
  credentials". This covers the placeholder case, and the message says which
  variables or fields to set.
- SIDs are checked for shape (`AC`/`SK`/`MG` + 32 hex) before any request, so
  a typo is reported as such rather than as a Twilio 401.
- A secret encrypted with a key the site no longer has is reported as
  unreadable, naming the value and the fix (restore the key, or enter the
  value again), rather than as a Twilio 401.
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
5. Sender: the row's `MessagingServiceSid` if it has one (Twilio then picks
   the sender, and `From` is not used); otherwise its `From`, which must be
   a single number.
6. Status callback URL, unless turned off.
7. `POST /2010-04-01/Accounts/{AccountSid}/Messages.json`.

Any failure throws `CRM_Core_Exception`. CiviCRM's senders
(`CRM_Activity_BAO_Activity::sendSMS()`, the SMS trait, scheduled
reminders, SMS mailings) catch that exception and ignore return values, so
an exception is the only way a failure reaches them. On success `send()`
records the "SMS delivery" activity with the message SID as its result. If
that bookkeeping fails, the error is logged but the send does not fail: the
message has already gone, and failing would invite a duplicate retry.

### One number per provider

Each provider row sends from one number (`From`), or through a Messaging
Service (`MessagingServiceSid`), which leaves the choice of sender to Twilio.
CiviCRM chooses a provider row for every message (on the Send SMS form, in a
scheduled reminder, in an SMS mailing), so with one number per row the
sending number is the one chosen there, the same for every recipient. A site
with several numbers has a row per number.

On a row without a Messaging Service, a `From` that lists several numbers
separated by `|` is refused with an error naming the row, and System Status
lists such rows in one message. Empty entries are not numbers: a stray `|`,
as in `From=+15005550006|`, is ignored. A Messaging Service row does not use `From`,
so whatever it holds there is ignored. `fromNumberFor()` returns the row's
`From` (`NULL` with a Messaging Service); `fromNumbers()` returns it as a
list of at most one.

### API parameters

`CRM_SMS_BAO_SmsProvider::getProviderInfo()` splits each `api_params` line
on every `=`, which truncates values containing one. The provider reads the row's raw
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

Every request must carry an `X-Twilio-Signature` made with a webhook
**SharedKey**. There is no unsigned mode and no other kind of secret: with no
SharedKey secret configured, every request is refused (403), and a system
check reports it as an error.

Twilio's algorithm: base64 of an HMAC over the full URL followed by each POST
parameter's name and value, with the parameters sorted by name. Twilio's
helper libraries check each URL with and without the default port, so the
extension does too. JSON bodies are covered by a `bodySHA256` query
parameter instead.

A SharedKey-signed request also carries
`X-Twilio-Webhooks-Signature-Settings: key=<id>,algorithm=<HMAC_SHA1|HMAC_SHA256>`.

- With that header, the signature is checked with the named algorithm against
  each secret in `twiliosms_webhook_shared_key`. The key id is not used to
  pick a secret, so the site needs only the secrets. Any other algorithm is
  refused like a wrong signature: the header is the request's, and Twilio
  signs only with those two.
- Without it, the request was not signed with a SharedKey and is refused,
  with a log line saying that webhooks to the URL must be signed with a
  SharedKey through a webhook Rule (an exact-match Rule for the URL, or the
  DEFAULT Rule).

Twilio behaviour this relies on:

- SharedKeys, Settings and Rules are resources of Twilio's Webhooks API,
  `https://webhooks.twilio.com/v1/Webhooks` (`/SharedKeys`, `/Settings`,
  `/Rules`), and are set up through it. Each belongs to one account.
- A SharedKey's id is `webhooks_sharedkey_…`, and its secret is returned only
  in the response that creates it. An account holds up to 50.
- A Setting names a SharedKey and an algorithm (`HMAC_SHA1` or
  `HMAC_SHA256`, fixed once the Setting is created). A Setting applies only
  through a Rule.
- A Rule applies a Setting by URL: exact match, prefix match, or `DEFAULT`,
  which covers every webhook of the account that no other Rule matches.
  Exact matches are tried first, then the longest prefix, then the DEFAULT
  Rule. An account has at most one DEFAULT Rule.
- Twilio drops the query string (and any user info) of a webhook URL before
  matching it. Incoming messages and status callbacks go to the same
  callback path, so one exact-match Rule for that path covers both. An
  exact-match value must not end with `/`, and a prefix must.
- A Rule change takes 30 to 90 seconds to take effect. Until then Twilio may
  still deliver with the previous configuration: for a webhook no Rule
  covered before, signed with the account auth token and without the
  settings header.
- When a Rule applies a Setting, the Setting is the whole configuration:
  Twilio ignores anything the webhook URL carries, credentials and
  connection overrides included. A webhook no Rule matches is delivered as
  before, signed with the account auth token. The DEFAULT Rule therefore
  changes every application that receives webhooks from the account, which
  is why the README also describes an exact-match Rule for the site's URL.
- SharedKeys and Setting signatures cannot be edited, so rotating means a new
  SharedKey and Setting and moving the Rule onto them. The setting accepts
  several comma-separated secrets, so the old and new key are both accepted
  during the move.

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
| Missing or wrong signature, not signed with a SharedKey, an unsupported algorithm | 403, logged as a warning |
| No SharedKey secret, a stored secret that cannot be decrypted | 403, logged as an error |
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
| `undelivered`, `failed` with an opt-out `ErrorCode` | Unreachable; a subject explaining the opt-out if it had none (see [Opt-outs](#opt-outs)) |
| `delivered` | Completed; the failure subjects above are removed |
| `queued`, `sending`, `sent`, others | unchanged |

The activity is found by its result (the message SID). It is only written
when something changes, so repeated callbacks are cheap. CiviCRM creates the
delivery activity as Completed. The parent "SMS" activity belongs to
CiviCRM's sender and is not changed. Unknown SIDs (messages sent by something
else) are ignored.

## Opt-outs

Twilio keeps the opt-out list: a recipient who texts STOP, or another
opt-out keyword, to a sender gets no more messages from it until they text
START, and the automatic replies are not the site's. The extension stores
no opt-out state, checks no list before sending, never changes
`do_not_sms`, and does not read keywords in incoming messages, which are
recorded like any other. It explains Twilio's refusal to whoever tried to
send, wherever Twilio reports it:

- **When the message is created**: an error response with code 21610,
  matched by code whatever the HTTP status (Twilio's test credentials return
  it for the To number `+15005550004`). `MessageSender`
  throws `SendFailure::optedOut()`, whose message names the provider row,
  the recipient and the sender (the row's `From`, or "this Messaging
  Service"), says that texting START lifts the block, and ends with the
  Twilio code. The provider logs it as a warning: it is the recipient's
  choice, not a fault. `isRefusal()` still means only the site's own rules;
  `isExpected()` covers both, and decides the log level.
- **In a later status**: a `failed` or `undelivered` callback whose
  `ErrorCode` is the code. Twilio documents that a message sent through a
  Messaging Service can be accepted first and fail with 21610 afterwards,
  so a refusal may only show here. The "SMS delivery" activity's
  subject says the recipient opted out and can text START. It is cut to 255
  characters (`civicrm_activity.subject`) should a translation be longer, and
  is recognised by exact comparison, so a later `delivered` clears it while
  a subject someone wrote is kept.

Only codes whose sole meaning is an opt-out are mapped: 21610 and 30630,
both "Attempt to send to unsubscribed recipient", with the same meaning.
30004 ("Message blocked") is not: an opt-out is one of
its causes, with carrier filtering, landlines and unreachable handsets, so
it keeps the plain wording.

The wording follows Twilio's scope. A STOP to a long code or toll-free
number blocks messages from that number only (toll-free opt-outs are kept
by the carrier network). A STOP to a number in a Messaging Service also
blocks messages sent through the service with `MessagingServiceSid`, so a
Messaging Service row's message names the service rather than a number.
START opts back in on long code and toll-free numbers (YES works only on
long codes), so both texts name START.

## Configuration

Every configuration setting is `is_env_loadable` with a
`CIVICRM_TWILIOSMS_*` `global_name`. CiviCRM reads these with `getenv()`
into the settings' mandatory layer, so they take precedence over
`$civicrm_setting` and the database, and `getMandatory() !== NULL` tells the
settings form a field is environment-managed. A variable that is set but
empty still counts as set.

- **Settings form**: environment-managed fields are frozen. Secrets are
  password inputs that are never filled in or rendered; blank keeps the
  stored value, and a "clear" checkbox removes it. A secret saved on the form
  is stored encrypted. Environment-managed secrets show a fixed mask, and
  the form never writes them.
- **Booleans** from the environment: `0`/`false`/`no`/`off` are off. An empty
  value means the setting's default. Anything else is on, so a typo cannot
  silently turn off the lockdown or test mode.
- **Lists** (webhook secrets) split on commas and whitespace. The
  allowed-recipients list splits on commas, semicolons and line breaks only,
  because entries may contain spaces.
- **Command line**: cron (`cv core:cron`) runs outside the web server, so
  values set only in a web server or PHP-FPM environment are invisible to it.

## Stored secrets

Secrets the extension keeps in the database are encrypted with CiviCRM's
credential key, the `CRED` keys of `CIVICRM_CRED_KEYS`, through the
`crypto.token` service, as CiviCRM stores the SMTP password:

- `twiliosms_api_key_secret` and `twiliosms_webhook_shared_key`, however
  they are written. Each has a `post_change` callback, which CiviCRM's
  `SettingsBag` runs after any save that changes the value (the settings
  form, the Setting API, `Civi::settings()->set()`): a plain-text value is
  stored again, encrypted. Storing the token runs the callback once more,
  with nothing left to do. The settings form also encrypts before saving;
- the Password of this provider's `civicrm_sms_provider` rows, encrypted in
  `hook_civicrm_pre` when an `SmsProvider` is created or edited with a
  plain-text password. The row is recognised by the `name` being saved, or,
  when the name is not among the values, by looking up the row's id. Rows of
  other providers are never read or changed.

An encrypted value is a token that starts with a control character
(`chr(2)`); anything else is plain text and is read unchanged, so values from
the environment and values stored before encryption keep working. Values are
decrypted when read. A site without a `CRED` key stores plain text.

CiviCRM's SMS provider form shows the stored Password as the field's default,
and core runs form defaults through HTMLPurifier, which would strip the
token's control character. The extension therefore sets the decrypted
Password itself in `hook_civicrm_buildForm` on `CRM_SMS_Form_Provider`, so
that saving the form unchanged keeps the secret. If it cannot be decrypted,
the field is left empty with an error message, rather than filled with the
token. This happens only when the form is shown with its Password field:
not on the delete confirmation, which has none, and not when the form is
built again to process a submission, which keeps the values sent.

**Rotation.** `hook_civicrm_cryptoRotateKey` (tag `CRED`, run by
`System.rotateKey`) re-encrypts the stored secret settings and provider
passwords, in every domain, with the current key, plain text included when
there is a key. It logs what it updated, and warns about values it cannot
decrypt and about encrypted values supplied by the environment, which it
cannot change. This follows core's handling of the SMTP password. Core's
`CryptoToken::rekey()` leaves a token whose key is no longer configured
unchanged without an error, so a token it leaves alone is decrypted to find
out whether it can still be read. The hook reaches the extension only while
it is enabled, so the README says to keep the old key until it has run.

**Upgrade.** Upgrade step 0200 deletes the stored values of a setting earlier
versions had (in every domain), then encrypts the secrets still stored in
plain text, including a value stored underneath one the environment
supplies. It reads and writes only the database and leaves encrypted values
alone, so running it again changes nothing. A new install starts at
the latest revision and runs no upgrade steps.

System Status lists secrets stored in plain text by name, never by value,
with advice that depends on whether the site has a `CRED` key.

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
- **Upgrade**: `CRM_Twiliosms_Upgrader` (named in `info.xml`'s
  `<upgrader>`) runs each `upgrade_NNNN()` newer than the installed revision.
  The README says to clear CiviCRM's caches right after deploying a release,
  before anything else (see below).
- **Uninstall**: rows are kept (inactive), so a reinstall finds them and
  their history. The extension's `twiliosms_*` settings are deleted,
  secrets included.

The extension's container services are unavailable during these hooks
(CiviCRM calls the enable hook before the extension is active, and the
container may not have a new version's services until caches are rebuilt
after an upgrade), so the lifecycle and upgrade code is constructed directly.

CiviCRM compiles the service container and caches it in
`[civicrm.compile]/CachedCiviContainer.<id>.php`, where the id covers the
runtime and the active modules but not extension versions. With
`CIVICRM_CONTAINER_CACHE=auto` (the default) the cache is rebuilt only when
one of the resources registered with it has changed, and with `always`
never. A container compiled by an earlier release still passes that
release's constructor arguments. When a release changes the constructor of
a service or subscriber the container builds, such a container can make
every request fail until caches are cleared (`cv flush`, which empties the
compile directory). `hook_civicrm_container` registers `twiliosms.php` as a
resource, as core recommends, so a site in `auto` mode also rebuilds the
container when that file changes; clearing caches after a deploy covers
the rest.

Renaming rows to this provider keeps their ids, so references from scheduled
reminders, mailings and activities survive. `getProviderInfo()` caches
provider names per process, so a rename takes effect in the next request.

## Logging

Channel `twiliosms` (`Civi::log('twiliosms')`). `{placeholder}`s are filled
in before the message is passed on, because CiviCRM's default file log writes
messages as given. Exceptions travel in the context, not the message.
Secrets are never logged.

## System checks

Errors are reported per row where each has its own fix (a row that cannot
send, a row without a sender). Advice that applies to many rows at once is
one message listing them, so a site with a provider per number gets one
message rather than one per number. Titles are escaped and appear only in
the message body.

Always checked, for active and inactive rows alike:

| Check | Level |
|---|---|
| Rows whose Username is an Account SID (`AC…`) | Error, one message |
| Secrets stored in plain text: secret settings (any domain) and the Password of rows with an API key SID as Username | Notice, one message |
| An environment variable of a setting earlier versions had is still set (its presence is checked, its value never read) | Warning |

Checked while at least one Twilio SMS provider is active:

| Check | Level |
|---|---|
| A row that cannot send (missing, partial or malformed credentials, an unreadable Password) | Error, per row |
| A row with no sender | Error, per row |
| Rows without a Messaging Service whose `From` lists several numbers | Error, one message |
| Rows with credentials that site credentials make unused | Warning, one message |
| No webhook SharedKey secret, or one that cannot be decrypted | Error |
| A webhook base URL with a query string | Warning |
| Test mode on | Warning |
| Lockdown in force (left out while test mode is on, which already stops all sending) | Notice |

## Build and release

The boilerplate (`twiliosms.civix.php`, the `<civix>` block and the mixins
in `info.xml`) is generated and upgraded with civix (format 26.10.3); only
`civix upgrade` should change it. The upgrader extends
`CRM_Extension_Upgrader_Base` directly, since the extension has no schema of
its own.

The release zip holds a single `com.blackbricksoftware.twiliosms/` folder,
the layout CiviCRM's downloader requires (`cv dl key@url` and "install from
URL" reject a zip with files at its root). It is built with
`composer install --no-dev` and leaves out the tests and CI files; composer
installs leave them out too (`export-ignore`).

## Testing

`composer test` runs the PHPUnit suite on PHP 8.3–8.5 in CI, with
deprecations, notices and warnings from `src/` treated as failures. Fakes
replace the database, settings, log and HTTP client. The extension's
`Crypto` class runs unchanged on stand-ins for core's `crypto.token` and
`crypto.registry` services that follow their token format and key rules,
and the encryption hooks are tested with events shaped as core dispatches
them. The provider class's handling of a failed send (the exception and
its log level) runs on a stand-in for `Civi::service()`. Behaviour that needs a running CiviCRM (provider loading, the settings
and SMS provider forms themselves, lifecycle hooks, the upgrade step,
settings callbacks, activity writes, webhooks over HTTP) is outside the
unit tests.
