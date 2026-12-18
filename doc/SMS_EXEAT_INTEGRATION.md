# SMS Exeat Notifications

Exeat notifications are written to a Firestore outbox after the exeat is saved. The web request does not wait for BMS Africa, so an SMS timeout cannot interrupt the create form or prompt users to resubmit a vacation.

## Configuration

Set these environment variables:

```text
BMS_ENABLED=true
BMS_API_KEY=<your BMS Africa API key>
BMS_SENDER_ID=BMS Africa
```

Keep the API key in local environment configuration only. SMS notifications must also be enabled in Admin Dashboard → Settings → Advanced.

## Background worker

The worker processes one pending SMS per run. Use the scheduler for your hosting platform:

### Render

The root `render.yaml` defines a Docker Cron Job that runs every minute. Sync it as a
Blueprint in Render. Configure the prompted Firebase project ID, service-account
credentials (base64), BMS API key, and sender ID to match the web service. The web
service also needs `BMS_ENABLED=true` and the same BMS API key so it can enqueue
notifications. Render Cron Jobs incur a separate service charge.

### App Engine

Deploy the cron schedule after deploying the application:

```text
gcloud app deploy cron.yaml
```

The HTTP endpoint accepts requests only when App Engine supplies the
`X-Appengine-Cron: true` header.

### Local

For deliberate local testing, run:

```text
php scripts/process_sms_outbox.php
```

That command sends one real queued SMS, if one is pending.

## Delivery state and duplicate protection

- Creating an exeat stores a queued notification and returns without contacting BMS Africa.
- Exeat form submissions carry an idempotency token. Reposting the same form does not create another exeat.
- Outbox entries use a stable event key, so processing or enqueueing the same exeat event again does not create a second SMS job.
- The worker records `accepted`, `failed`, or `unknown` on the outbox entry and updates the related exeat. `accepted` means BMS Africa accepted the request; it does not confirm delivery to the phone.
- A request is retried once only when cURL confirms that no SMS payload bytes were uploaded. An ambiguous result is not automatically retried.
- If a worker stops while an entry is `processing`, it is intentionally not retried automatically. Check BMS Africa before manually changing that entry back to `pending`.

## Message content

- **Internal exeat:** student name, date, and sender role
- **External exeat:** student name, dates, destination/reason when provided, and sender role
- **Vacation:** student name, vacation dates, and sender role

Messages are checked against the configured SMS character limit before they are queued.

## Troubleshooting

1. Confirm `BMS_ENABLED=true`, a valid enabled API key, and the approved sender ID.
2. Confirm SMS notifications are enabled in Admin Settings and the student has a valid guardian phone number.
3. Check the `sms_outbox` document for the exeat event. `lastError`, `httpCode`, and `providerCode` contain the provider outcome.
4. For `accepted`, use the campaign ID in the BMS Africa delivery report. Provider acceptance alone does not mean the phone received the message.
5. Do not resubmit the vacation to retry SMS. Check the outbox and provider report first.
