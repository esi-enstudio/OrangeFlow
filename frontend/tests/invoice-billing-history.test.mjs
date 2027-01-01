import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("billing history frontend exposes orders, payments, invoices, and renewals", async () => {
  const client = await readFile(new URL("../src/lib/invoices.ts", import.meta.url), "utf8");

  assert.match(client, /getHouseInvoices/);
  assert.match(client, /downloadInvoicePdf/);
  assert.match(client, /getHouseBillingHistory/);
});

test("billing history page renders all required sections and PDF links", async () => {
  const page = await readFile(new URL("../src/app/billing/history/page.tsx", import.meta.url), "utf8");

  assert.match(page, /All Orders/);
  assert.match(page, /All Payments/);
  assert.match(page, /All Invoices/);
  assert.match(page, /Subscription Renewals/);
  assert.match(page, /Download PDF/);
});
