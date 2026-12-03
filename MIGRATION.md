# Migrating

How to move a site from another Twilio SMS provider extension, such as
`org.civicrm.sms.twilio`, to this one without losing provider settings,
scheduled reminders, SMS mailings or message history. Sites already running
v0.1 of this extension: see [From v0.1](#from-v01).

## What changes and what stays

Each SMS provider is a row in `civicrm_sms_provider`. Its `name` column says
which extension handles it. Migrating means changing that name on each row,
so the row keeps its id, title, API parameters and everything that refers to
it:

- **Stays:** provider ids and titles, scheduled reminders and SMS mailings
  that use them, Inbound SMS and SMS delivery activities, the Send SMS form.
- **Changes:** the provider name (`com.blackbricksoftware.twiliosms`), the
  webhook URL configured on each Twilio number, the credentials (an API key),
  how Twilio signs the webhooks it sends to the site (with a SharedKey), and
  a row that lists several numbers becomes one row per number.

Both extensions can be installed at the same time. The preparation (steps 1
and 2) does not interrupt the running site. The switch itself (steps 3 to 8)
leaves short gaps, named in each step, so do it in one sitting, at a quiet
time.

## Before you start

List the site's provider rows:

    cv api4 SmsProvider.get +s id,name,title,is_active,api_params

Note which rows use the other extension's name, which Twilio account (the
`AC…` Username) each belongs to, and which list several numbers in `From`.
Rows on the same account can share one set of site credentials; see "Several
accounts" below if they don't.

On composer-managed sites, add this extension's package
(`blackbricksoftware/civicrm-twilio-sms`; see
[Installation](README.md#installation)) and deploy it **alongside** the
existing one. Remove the other package only after its extension has been
uninstalled in CiviCRM (step 9): an extension whose code disappears while it
is still installed cannot be uninstalled cleanly.

If Twilio reaches the site through a webhook URL with credentials in it
(`https://user:pass@…`, for a site behind HTTP authentication), exempt
`/civicrm/sms/callback` from the HTTP authentication and remove the
credentials from the numbers' webhook URLs before step 5. Once a Rule covers
a webhook, Twilio no longer sends credentials from its URL (see
[What a Rule changes](README.md#what-a-rule-changes)), and every request to
the callback is signature-checked anyway.

To rehearse the switch without texting anyone, run it on a staging copy of
the site with test mode on (`CIVICRM_TWILIOSMS_TEST_MODE=1`): messages are
recorded with a `TEST-…` result and not sent. Rehearse only the CiviCRM
steps there: SharedKeys, Rules and the numbers' webhook URLs belong to the
Twilio account, which the copy shares with the live site. Do not turn test
mode on for the live site: a message sent in test mode, scheduled reminders
and SMS mailings included, is recorded as sent but never delivered, and is
not sent again later.

## Steps

### 1. Install and configure this extension

    cv en com.blackbricksoftware.twiliosms

Then follow [README.md](README.md#setting-it-up):

- an API key for the site (`CIVICRM_TWILIOSMS_ACCOUNT_SID`, `_API_KEY_SID`,
  `_API_KEY_SECRET`), or one per row (step 4);
- a webhook SharedKey: create it and its Setting
  ([README.md](README.md#3-webhooks), steps 1 to 3) and put the secret on the
  site (`CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY`). The Rule comes later, in
  step 5;
- a credential key in `CIVICRM_CRED_KEYS`, so that stored secrets are
  encrypted;
- make sure cron sees the same settings as the web server;
- on production, the CiviCRM environment must be `Production`, otherwise the
  non-production lockdown stops all sending.

Nothing uses this extension yet: every row still carries the other
extension's name.

### 2. One number per provider

Each row's API Parameters need `From=` followed by one number, or
`MessagingServiceSid=MG…`. Values may contain `=`. Parameters this extension
does not use are ignored and can stay.

A row whose `From` lists several numbers (`From=+15005550006|+15005550007`)
does not send through this extension. Split it into one provider per number
now, before the switch: a row with a single `From` number keeps sending
through the other extension.

1. Choose the number the existing row keeps. Scheduled reminders and SMS
   mailings that use the row keep using it, so they will send from that
   number.
2. Edit the row and set `From=` to that number alone.
3. For each other number, add a provider (Administer › System Settings › SMS
   Providers › Add SMS Provider): name **Twilio SMS**, a title that tells
   staff which number it is, API Parameters `From=` followed by the number,
   and as Username and Password a placeholder such as `-` if site
   credentials are set, otherwise an API key's SID (`SK…`) and secret (with
   `AccountSid=AC…` in the API Parameters). These new rows send through this
   extension straight away; nothing uses them yet.
4. Point any reminders or mailings that should use another number at that
   number's provider.

Incoming messages to every number are still recorded. A row with a Messaging
Service does not use `From` (the service chooses the sender), so it needs no
splitting; `From` can be removed from it.

### 3. Pause sending

The switch starts here: do steps 3 to 8 one after another.

Under Administer › System Settings › Scheduled Jobs, disable "Send Scheduled
Reminders" and "Send Scheduled SMS", and schedule no SMS mailing for the
time of the switch. Reminders that come due meanwhile (email reminders too)
are sent once the jobs run again. Without the pause, a reminder sent through
a row that has been renamed but not yet given its new credentials (step 4)
fails, and CiviCRM records it as processed, so it is not sent again.

### 4. Rename the provider rows and give them API key credentials

This extension sends only with an API key, so the rows' Account SID and auth
token must go when they are renamed. A row that still has an Account SID as
its Username does not send, and System Status lists it.

With site credentials set, one command renames every row and replaces both
with a placeholder, so the rows can send at once:

    cv api4 SmsProvider.update +w name=org.civicrm.sms.twilio +v name=com.blackbricksoftware.twiliosms +v username=- +v password=-

Without site credentials, each row needs its own API key. Rename one row at
a time:

    cv api4 SmsProvider.update +w id=5 +v name=com.blackbricksoftware.twiliosms

then straight away edit it under Administer › System Settings › SMS
Providers: an API key's SID (`SK…`) as the Username, its secret as the
Password, and `AccountSid=AC…` in the API Parameters. A Password saved there
is stored encrypted.

Run each command on its own. CiviCRM caches provider names for the length of
a request, so a process that was already running keeps using the old name;
new requests and cron runs pick up the change. Check the result:

    cv api4 SmsProvider.get +s id,name,title,is_active,username

From now on these rows send through this extension. A webhook URL that
names a row by id (`…/civicrm/sms/callback?provider_id=5`) reaches this
extension too, and is refused until step 5 has taken effect, because it is
not yet signed with the SharedKey: messages arriving at such a number in
between are not recorded. Go on to step 5 straight away.

### 5. Sign the site's webhooks with the SharedKey

Create the Rule ([README.md](README.md#3-webhooks), step 4: an exact-match
Rule for the callback URL, or the DEFAULT Rule) and wait until its operation
is `COMPLETED`, 30 to 90 seconds (step 5).

From then on, the webhooks the Rule covers are signed with the SharedKey,
whichever extension receives them. CiviCRM's SMS callback URL is usually the
same for every provider extension, only its query string differs, so an
exact-match Rule covers numbers still pointed at the other extension as
well. Until step 6, messages to those numbers reach the other extension
signed with the SharedKey, which it may not accept, so they may not be
recorded. Go on to step 6 straight away.

### 6. Point Twilio's webhooks at this extension

For each number, in the Twilio Console (Phone Numbers › Manage › Active
numbers › the number › Messaging), set "A message comes in" to HTTP POST:

    https://example.org/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms

The settings page (Administer › System Settings › Twilio SMS) shows the
exact URL for your site. Numbers in a Messaging Service take the incoming
URL from the service instead.

A URL that names the row by id (`…/civicrm/sms/callback?provider_id=5`)
already reaches this extension after step 4 and can stay as it is.

Delivery status needs no setup: each message tells Twilio where to report.

### 7. Check

- System Status shows no Twilio SMS errors.
- Send a message from Contacts › (contact) › Actions › Send SMS: it arrives.
- Text one of the numbers: an Inbound SMS activity appears on the sender's
  contact. If it does not, the CiviCRM log (channel `twiliosms`) says why the
  request was refused.

### 8. Resume sending

Enable the scheduled jobs disabled in step 3 again.

### 9. Uninstall the other extension

    cv dis org.civicrm.sms.twilio
    cv ext:uninstall org.civicrm.sms.twilio

**Its uninstall deletes every provider row still named
`org.civicrm.sms.twilio`**, so only do this after step 4. Check that the rows
are all still there:

    cv api4 SmsProvider.get +s id,name,title,is_active

Then remove its package from composer-managed sites.

## Several accounts

Site credentials belong to one Twilio account and are used for every row.
A Twilio API key only works for the account it was created in: a parent
account's key cannot send from a subaccount's numbers.

If the site's numbers are spread over several accounts or subaccounts,
either move the numbers into one account, or leave the site credentials
unset and give each row an API key created inside the account that owns its
number: the key's SID and secret as Username/Password, and `AccountSid=AC…`
in the API Parameters.

SharedKeys, Settings and Rules also belong to one account. Create a
SharedKey, a Setting and a Rule in each account, and list every SharedKey
secret, comma-separated, in `CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY`.

## Going back

Until step 9, going back is the reverse of step 4 and step 6: rename the rows
to the other extension's name and point the webhooks back at it.

    cv api4 SmsProvider.update +w name=com.blackbricksoftware.twiliosms +v name=org.civicrm.sms.twilio

The rows' Username and Password now hold this extension's credentials, with
the Password stored encrypted: enter the credentials the other extension
needs. Rows added in step 2 can be deleted. To have Twilio sign the webhooks
as it did before step 5, delete the Rule
(`DELETE https://webhooks.twilio.com/v1/Webhooks/Rules/{RULE_ID}`); this also
takes 30 to 90 seconds.

## From v0.1

v0.2 sends only with API keys, accepts only webhooks signed with a SharedKey,
sends from one number per provider and encrypts the secrets it stores.
Support for account auth tokens has been removed, along with the
`twiliosms_webhook_auth_token` setting (`CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN`).

Before upgrading, while v0.1 is still running, in this order. v0.1 accepts
webhooks signed either way, so none of these steps interrupts anything:

1. If Twilio reaches the site through a webhook URL with credentials in it,
   exempt `/civicrm/sms/callback` from the HTTP authentication, then remove
   the credentials from the numbers' webhook URLs and from
   `CIVICRM_TWILIOSMS_WEBHOOK_BASE_URL` (unset it, unless a proxy rewrites
   the URL). Once the Rule of step 2 covers a webhook, Twilio no longer sends
   the URL's credentials.
2. Set up a SharedKey and its Rule ([README.md](README.md#3-webhooks)): put
   the secret in `CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY` or on the settings
   page, create the Setting and the Rule, and wait until the Rule's
   operation is `COMPLETED`. Then text one of the numbers to check that
   incoming messages are still recorded.
3. Only then replace any row with an Account SID (`AC…`) and its auth token
   as Username/Password with an API key, as in step 4 above (a placeholder
   with site credentials, otherwise an API key per row). Until the Rule has
   taken effect, v0.1 checks incoming webhooks against the auth tokens of
   those rows.
4. Split any row without a Messaging Service whose `From` lists several
   numbers into one provider per number, as in step 2.

Then:

5. Deploy v0.2 and straight away clear CiviCRM's caches: `cv flush`, or, if
   that cannot run, delete the `CachedCiviContainer.*.php` files in
   CiviCRM's compile directory (`templates_c`). Until then CiviCRM may keep
   using the services it compiled for v0.1, which do not fit v0.2's code,
   and every page and cron run then fails with an error. Then run the
   extension's pending upgrade (`cv updb`, or System Status shows
   "Extension Upgrades Pending" with a "Run upgrades" action). It encrypts
   the secrets stored in plain text (the secret settings, including a value
   stored underneath one the environment supplies, and provider Passwords)
   and deletes the stored `twiliosms_webhook_auth_token` values. Only the
   database is changed: values the environment supplies are not touched.
6. Remove `CIVICRM_TWILIOSMS_WEBHOOK_AUTH_TOKEN` from the environment, and any
   `twiliosms_webhook_auth_token` line from `civicrm.settings.php`. Neither is
   read any more; System Status shows a warning while the variable is set.
7. Check System Status. If it still lists secrets stored unencrypted because
   the site has no credential key, configure `CIVICRM_CRED_KEYS` and run
   `cv api4 System.rotateKey tag=CRED`.

### Going back to v0.1

Once the upgrade of step 5 has run, the secrets stored in the database are
encrypted, and v0.1 cannot read them: with an API key secret or Password
stored there, sending fails (Twilio answers 401), and with the SharedKey
secret stored there, every webhook is refused. After deploying v0.1 again,
clear CiviCRM's caches as in step 5, then enter each secret stored in the
database again (the API key secret and the SharedKey secret on the settings
page, each provider's Password on its edit form), or supply the site's
secrets through the environment. v0.1 stores them in plain text. The
SharedKey, its Setting and its Rule can stay: v0.1 accepts webhooks signed
with a SharedKey.

Upgrading to v0.2 again later does not run its upgrade step a second time:
System Status lists the secrets stored in plain text, and
`cv api4 System.rotateKey tag=CRED` encrypts them.

## Other code that refers to the provider

Extensions or custom code that recognise the provider by name or class should
accept `com.blackbricksoftware.twiliosms` and
`com_blackbricksoftware_twiliosms`. The provider class also offers
`fromNumbers()` and `fromNumberFor($to)` for code that needs to know which
number a message was sent from: both give the row's single `From` (none with
a Messaging Service).
