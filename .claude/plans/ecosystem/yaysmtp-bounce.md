# YaySMTP: email bounced (template 8)

For the YaySMTP team. YayMatik's scaffold (`dev/ecosystem/yaysmtp/`) declares the trigger and the template; YaySMTP's real adapter fires the event.

## What YaySMTP sends

Once per log row, per bounced recipient, only when the provider reports a bounce (a send failure is `yaysmtp_email_failed`):

```php
do_action( 'yaymatik_fire', 'yaysmtp_email_bounced', [
    'email'    => $recipient,          // one address
    'type'     => 'hard',              // or 'soft'
    'event_id' => 'yaysmtp_bounce_' . $log_id,
] );
```

- No names or other personal data in the payload.
- `email` is a payload key of Extension API 1.1. Register the trigger and the template only when `version_compare( $registrar->api_version(), '1.1', '>=' )`, as the scaffold does; keep the module at `requires_api` `1.0`, so a YayMatik 1.0 site keeps `yaysmtp_email_failed` and its alert.
- Fire only when YayMatik registered the trigger (the scaffold's fake adapter keeps that flag).

## The template

"Email bounced → tag the customer": Email bounced → Condition `trigger.type` is `hard` → Add customer tag `email-bounced` ("Email bounced"). Other workflows exclude the tag with a condition `customer.tags` matches none of Email bounced; the Unsubscribe step joins it with consent (plan 9b).
