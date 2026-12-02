# Migrating from another Twilio provider

How to move a site from another Twilio SMS provider extension, such as
`org.civicrm.sms.twilio`, to this one without losing provider settings,
scheduled reminders, SMS mailings or message history.

## What changes and what stays

Each SMS provider is a row in `civicrm_sms_provider`. Its `name` column says
which extension handles it. Migrating means changing that name on each row,
so the row keeps its id, title, API parameters and everything that refers to
it:

- **Stays:** provider ids and titles, scheduled reminders and SMS mailings
  that use them, Inbound SMS and SMS delivery activities, the Send SMS form.
- **Changes:** the provider name (`com.blackbricksoftware.twiliosms`), the
  webhook URL configured on each Twilio number, and (optionally) where the
  credentials live.

Both extensions can be installed at the same time, so the switch can be made
one step at a time and checked along the way.

## Before you start

List the site's provider rows:

    cv api4 SmsProvider.get +s id,name,title,is_active,api_params

Note which rows use the other extension's name and which Twilio account (the
`AC…` Username) each belongs to. Rows on the same account can share one set
of site credentials; see "Several accounts" below if they don't.

On composer-managed sites, add this extension's package
(`blackbricksoftware/civicrm-twilio-sms`, installed to
`ext/com.blackbricksoftware.twiliosms/`) and deploy it **alongside** the
existing one. Remove the other package only after its extension has been
uninstalled in CiviCRM (step 7): an extension whose code disappears while it
is still installed cannot be uninstalled cleanly.

## Steps

### 1. Install and configure this extension

    cv en com.blackbricksoftware.twiliosms

Then follow [README.md](README.md#setting-it-up):

- site credentials (`CIVICRM_TWILIOSMS_ACCOUNT_SID`, `_API_KEY_SID`,
  `_API_KEY_SECRET`), or keep the credentials on the rows for now;
- a webhook secret (`CIVICRM_TWILIOSMS_WEBHOOK_SHARED_KEY` or
  `_WEBHOOK_AUTH_TOKEN`);
- make sure cron sees the same settings as the web server;
- on production, the CiviCRM environment must be `Production`, otherwise the
  non-production lockdown stops all sending.

To try the switch without texting anyone, turn on test mode
(`CIVICRM_TWILIOSMS_TEST_MODE=1`) until step 6.

Nothing uses this extension yet: every row still carries the other
extension's name.

### 2. Rename the provider rows

    cv api4 SmsProvider.update +w name=org.civicrm.sms.twilio +v name=com.blackbricksoftware.twiliosms

Run this as its own command. CiviCRM caches provider names for the length of
a request, so a process that was already running keeps using the old name;
new requests and cron runs pick up the change.

Check the result:

    cv api4 SmsProvider.get +s id,name,title,is_active

From now on these rows send through this extension.

### 3. Review each row

Under Administer › System Settings › SMS Providers:

- **API Parameters** need `From=+1…` (the number) or
  `MessagingServiceSid=MG…`. Several numbers may share one row
  (`From=+15005550006|+15005550007`); see [README.md](README.md#2-providers).
  Values may contain `=`. Parameters this extension does not use are
  ignored and can stay.
- **Username/Password**: with site credentials set, replace them with a
  placeholder such as `-`. Otherwise leave them: an Account SID and auth
  token, or an API key SID and secret, keep working.

Administer › Administration Console › System Status lists rows that cannot
send, rows without a sender and credentials that are no longer used.

### 4. Point Twilio's webhooks at this extension

For each number, in the Twilio Console (Phone Numbers › Manage › Active
numbers › the number › Messaging), set "A message comes in" to HTTP POST:

    https://example.org/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms

The settings page (Administer › System Settings › Twilio SMS) shows the
exact URL for your site. Numbers in a Messaging Service take the incoming
URL from the service instead.

A URL that names the row by id (`…/civicrm/sms/callback?provider_id=5`)
already reaches this extension after step 2 and can stay as it is.

Delivery status needs no setup: each message tells Twilio where to report.

If the webhooks are signed with a SharedKey, create the key and put its
secret on the site (step 1) **before** creating the Twilio Setting and Rule
that apply it; requests signed with a key the site does not know are refused.

### 5. Check

- System Status shows no Twilio SMS errors.
- Send a message from Contacts › (contact) › Actions › Send SMS. In test mode
  it is recorded with a `TEST-…` result; otherwise it arrives.
- Text one of the numbers: an Inbound SMS activity appears on the sender's
  contact. If it does not, the CiviCRM log (channel `twiliosms`) says why the
  request was refused.

### 6. Go live

Turn test mode off, if it was on.

### 7. Uninstall the other extension

    cv dis org.civicrm.sms.twilio
    cv ext:uninstall org.civicrm.sms.twilio

**Its uninstall deletes every provider row still named
`org.civicrm.sms.twilio`**, so only do this after step 2. Check that the rows
are all still there:

    cv api4 SmsProvider.get +s id,name,title,is_active

Then remove its package from composer-managed sites.

## Several accounts

Site credentials belong to one Twilio account and are used for every row.
A Twilio API key only works for the account it was created in: a parent
account's key cannot send from a subaccount's numbers.

If the site's numbers are spread over several accounts or subaccounts,
either move the numbers into one account, or leave the site credentials
unset and give each row credentials for the account that owns its number:

- an API key created inside that (sub)account: its SID and secret as
  Username/Password, and `AccountSid=AC…` in the API Parameters; or
- that account's SID and auth token as Username/Password.

Twilio signs each webhook with the secret of the account that owns the
number, and SharedKeys and their Rules are set up per account. List every
account's auth token, or every account's SharedKey secret, comma-separated
in the webhook settings.

## Going back

Until step 7, going back is the reverse of step 2 and step 4: rename the rows
to the other extension's name and point the webhooks back at it.

    cv api4 SmsProvider.update +w name=com.blackbricksoftware.twiliosms +v name=org.civicrm.sms.twilio

## Other code that refers to the provider

Extensions or custom code that recognise the provider by name or class should
accept `com.blackbricksoftware.twiliosms` and
`com_blackbricksoftware_twiliosms`. The provider class also offers
`fromNumbers()` and `fromNumberFor($to)` for code that needs to know which
number a message was sent from.
