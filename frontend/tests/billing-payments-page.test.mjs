import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("payments page keeps permitted data when the other section is forbidden", async () => {
  const page = await readFile(
    new URL("../src/app/billing/payments/page.tsx", import.meta.url),
    "utf8",
  );

  assert.match(page, /loadBillingPaymentsPageData/);
  assert.match(page, /orders\.view/);
  assert.match(page, /payments\.view/);
  assert.match(page, /ordersError \?/);
  assert.match(page, /paymentsError \?/);

  const { loadBillingPaymentsPageData } = await import(
    "../src/lib/billing-payments-page.ts"
  );
  const paymentResult = {
    payments: [],
    meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 },
  };
  const orderError = new Error("forbidden");

  const result = await loadBillingPaymentsPageData(
    () => Promise.reject(orderError),
    () => Promise.resolve(paymentResult),
  );

  assert.deepEqual(result.orders, { status: "error", error: orderError });
  assert.deepEqual(result.payments, { status: "success", data: paymentResult });
});

test("payments page keeps pending orders when payment history is forbidden", async () => {
  const { loadBillingPaymentsPageData } = await import(
    "../src/lib/billing-payments-page.ts"
  );
  const orders = [{ id: 1 }];
  const paymentError = new Error("forbidden");

  const result = await loadBillingPaymentsPageData(
    () => Promise.resolve(orders),
    () => Promise.reject(paymentError),
  );

  assert.deepEqual(result.orders, { status: "success", data: orders });
  assert.deepEqual(result.payments, { status: "error", error: paymentError });
});
