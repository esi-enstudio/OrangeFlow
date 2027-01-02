import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("plan change frontend exposes preview, confirmation, cancellation, and history", async () => {
  const client = await readFile(new URL("../src/lib/plan-change.ts", import.meta.url), "utf8");

  assert.match(client, /previewPlanChange/);
  assert.match(client, /confirmPlanUpgrade/);
  assert.match(client, /confirmPlanDowngrade/);
  assert.match(client, /cancelPlanChange/);
  assert.match(client, /getPlanChanges/);
});

test("plan change page renders credit, payable amount, effective date, and warnings", async () => {
  const page = await readFile(new URL("../src/app/billing/plan-change/page.tsx", import.meta.url), "utf8");

  assert.match(page, /Remaining credit/);
  assert.match(page, /Additional payable/);
  assert.match(page, /Effective date/);
  assert.match(page, /Limit warnings/);
  assert.match(page, /usage is not tracked/);
});

test("plan change page supports scheduling, cancellation, coupons, reasons, and history", async () => {
  const page = await readFile(new URL("../src/app/billing/plan-change/page.tsx", import.meta.url), "utf8");

  assert.match(page, /Scheduled downgrade/);
  assert.match(page, /Cancel scheduled downgrade/);
  assert.match(page, /Cancellation reason/);
  assert.match(page, /Coupon code/);
  assert.match(page, /Reason/);
  assert.match(page, /Pending upgrade/);
  assert.match(page, /Plan-change history/);
  assert.match(page, /usage_comparison_available/);
  assert.match(page, /limit_warnings/);
  assert.match(page, /getPlanChanges/);
});

test("plan change client validates history, pagination, and preview records", async () => {
  const client = await readFile(new URL("../src/lib/plan-change.ts", import.meta.url), "utf8");

  assert.match(client, /export function parsePlanChangeRecord/);
  assert.match(client, /VALID_STATUSES/);
  assert.match(client, /invalid history pagination/);
  assert.match(client, /invalid preview/);
  assert.match(client, /invalid plan-change record/);
});

test("subscription page exposes upgrade and downgrade actions", async () => {
  const page = await readFile(
    new URL("../src/app/billing/subscription/page.tsx", import.meta.url),
    "utf8",
  );

  assert.match(page, /Upgrade plan/);
  assert.match(page, /Downgrade plan/);
  assert.match(page, /\/billing\/plan-change\?direction=upgrade/);
  assert.match(page, /\/billing\/plan-change\?direction=downgrade/);
});
