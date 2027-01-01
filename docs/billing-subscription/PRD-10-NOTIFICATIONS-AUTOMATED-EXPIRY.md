# PRD-10 — Notifications & Automated Expiry

Status: Implemented.

## Channels

PRD-10 uses queued Laravel notifications through:

- Database in-app notifications
- Email notifications

SMS and WhatsApp are reserved for future integrations and do not add provider dependencies.

## Duplicate prevention

`notification_deliveries` stores one row per notification and channel with a unique dedupe key. Statuses are `queued`, `sent`, and `failed`.

Sent deliveries are not dispatched again. Failed deliveries can be marked queued and retried.

## Renewal reminders

`billing:renewal-reminders` runs daily at 09:00 using `BILLING_NOTIFICATION_TIMEZONE` (default `UTC`).

Active/trialing subscriptions receive one duplicate-safe batch per:

- 7 days before expiry
- 3 days before expiry
- 1 day before expiry
- expiry date

## Expiry

`subscriptions:expire` remains the authoritative subscription expiry scheduler and runs every minute with overlap protection.

When a subscription transitions to expired, a one-time `subscription.expired` notification is sent.

## Billing events

Notifications are sent for:

- Payment submitted, approved, rejected
- Invoice generated
- Subscription activated, renewed, suspended, expired
- Plan upgrade and downgrade

## APIs

- `GET /api/house/notifications`
- `PATCH /api/house/notifications/{notification}/read`
- `POST /api/house/notifications/read-all`
