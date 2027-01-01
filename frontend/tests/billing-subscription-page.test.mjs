import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("subscription page explains the permission needed after a 403", async () => {
  const page = await readFile(
    new URL("../src/app/billing/subscription/page.tsx", import.meta.url),
    "utf8",
  );

  assert.match(page, /subscriptionPageErrorMessage/);
  const { subscriptionPageErrorMessage } = await import(
    "../src/lib/subscription-page-error.ts"
  );
  const forbidden = Object.assign(new Error("This action is unauthorized."), {
    status: 403,
  });

  assert.equal(
    subscriptionPageErrorMessage(forbidden),
    "Your House role cannot view subscriptions. Ask your House Admin to grant subscriptions.view.",
  );

  assert.equal(
    subscriptionPageErrorMessage(new Error("Billing service unavailable.")),
    "Billing service unavailable.",
  );
});
