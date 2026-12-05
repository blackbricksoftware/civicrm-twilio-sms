# TODO

Not scheduled. Notes for a later release.

## Delivery failures that arrive before the SMS delivery activity exists (found 2026-12-04, v0.2.0)

A failure that Twilio reports very fast (seen with error 30005, unknown handset, about 2 seconds
after the send) can reach `/civicrm/sms/callback?provider=com.blackbricksoftware.twiliosms&status=1`
before the sending request has saved its "SMS delivery" activity. `WebhookHandler::applyStatus()`
then finds no activity for the MessageSid, logs `no SMS delivery activity records that message` at
debug level and answers 200, so the failure is lost and the message keeps showing as sent (in
sms_chat too). A later failure on a slower send was applied correctly.

Twilio's own retries (`#rc=…&rp=…` URL overrides) don't help on WordPress sites where the front end
turns the handler's 5xx into a 200.

Possible fix: when the delivery activity isn't found, keep the status (for example in a Civi cache
keyed by MessageSid, about a day) and apply it when the SMS delivery activity with that result is
written (a hook on its creation), or re-check briefly in the callback before giving up. Test with a
send to an invalid number.
