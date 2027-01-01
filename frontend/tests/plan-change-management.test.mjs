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
