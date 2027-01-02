# PRD-10 — Notifications & Automated Expiry

Status: Implemented.

## Channels

PRD-10 uses queued Laravel notifications through:

- Database in-app notifications
- Email notifications

SMS and WhatsApp are reserved for future integrations and do not add provider dependencies.

## Duplicate prevention

`notification_deliveries` stores one row per notification, recipient, and channel with a unique dedupe key. Statuses are `queued`, `sent`, and `failed`.

- House events dedupe per member (`...:user:{id}`) so every active member receives one delivery.
- Insert-ignore protects against two workers queuing the same delivery at the same time.
- Sent deliveries are not dispatched again.

## Retry and failure logging

`AutomatedBillingNotification` is queued with `tries = 3` and backoff `[60, 300, 900]` seconds. A failed attempt marks the delivery `failed` and stores the error text (up to 5000 characters). A later successful retry marks it `sent`. Failed deliveries can also be marked `queued` and retried through `NotificationService::sendOnce`.

## Renewal reminders

`billing:renewal-reminders` runs daily at 09:00 using `BILLING_NOTIFICATION_TIMEZONE` (default `UTC`). The subscription end date is parsed in the configured timezone, so negative UTC offsets never shift the date.

Active/trialing subscriptions receive one duplicate-safe batch per active House member at:

- 7 days before expiry
- 3 days before expiry
- 1 day before expiry
- expiry date

## Expiry

`subscriptions:expire` remains the authoritative subscription expiry scheduler and runs every minute with overlap protection.

When a subscription transitions to expired, a one-time `subscription.expired` notification is sent.

## Billing events

Notifications are sent for:

- Payment submitted, approved, rejected (includes rejection reason)
- Invoice generated
- Subscription activated, renewed, suspended, expired
- Plan upgrade and downgrade

## APIs

- `GET /api/house/notifications`
- `PATCH /api/house/notifications/{notification}/read`
- `POST /api/house/notifications/read-all`
