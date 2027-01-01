# PRD-10 Notifications & Automated Expiry Design

## Intent

Automate subscription expiry and renewal reminders while delivering payment, invoice, subscription, renewal, and plan-change notifications through database and email channels.

## Goals

- Queue database and email delivery.
- Prevent duplicate notification delivery.
- Log delivery failures and support retry.
- Send 7-day, 3-day, 1-day, expiry-date, and post-expiry notices.
- Keep Laravel scheduler expiry and reminder processing idempotent.
- Preserve configurable notification timezone.

## Non-goals

- SMS or WhatsApp provider integrations.
- Push notification providers.
- User-configurable notification preferences in this phase.

## Approaches

1. **Queued Laravel notifications plus a delivery ledger (selected).** It uses existing database notifications and mail configuration with explicit dedupe/retry state.
2. **Direct mail/database sends only.** It would break queue requirements and retry behavior.
3. **Raw scheduler database writes.** It would bypass Laravel notification channels and be harder to retry.

## Data model

Create `notification_deliveries` with unique `dedupe_key`, House/user references, notification type, entity type/id, channel, status, attempts, sent/failed timestamps, and error text. Status values are `queued`, `sent`, `failed`.

`notifications` remains the Laravel database in-app notification store.

## Delivery

`NotificationService::sendOnce()` creates/renews delivery rows and dispatches a queued notification with database and mail channels. Notification sent/failed events update delivery rows. Failed rows can be retried by the retry command or next scheduler run.

## Reminder schedule

Daily at a configured timezone:

- 7 days before
- 3 days before
- 1 day before
- on expiry date
- expired transition

The command uses each subscription's end date and a House timezone/configurable timezone. Dedupe keys include subscription ID, end date, and event offset.

## Expiry

Existing `subscriptions:expire` remains authoritative. When a subscription transitions to expired, `NotificationService::subscriptionExpired()` sends once. The scheduler remains every minute/with overlap protection.

## Notification events

- payment submitted, approved, rejected
- invoice generated
- subscription activated, renewed, suspended, expired
- plan upgrade/downgrade
- renewal reminder 7/3/1/day-zero

## APIs

- `GET /api/house/notifications`
- `PATCH /api/house/notifications/{notification}/read`
- `POST /api/house/notifications/read-all`

All are authenticated, active-House-aware, and scoped to the current user.

## Future channels

SMS/WhatsApp provider names may be added to channel configuration later, but no provider or secret dependency is introduced in PRD-10.
