import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import { readFileSync } from "node:fs";
import path from "node:path";
import { apiLogin, apiRequest, apiUrl, frontendOrigin, multipartApiRequest } from "./support/api";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const houseAdminEmail = process.env.E2E_HOUSE_ADMIN_EMAIL;
const houseAdminPassword = process.env.E2E_HOUSE_ADMIN_PASSWORD;
const fixturePath = path.resolve("e2e/fixtures/payment-proof.png");
const proofBuffer = readFileSync(fixturePath);

async function browserApiContext(page: Page) {
  return playwrightRequest.newContext({
    baseURL: apiUrl,
    storageState: {
      cookies: await page.context().cookies(),
      origins: [],
    },
  });
}

test.describe("PRD-09 Invoice and billing history", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the invoice flow.",
  );

  test("Verified payment creates a reconciling invoice with PDF and billing history, and Super Admin sees all invoices", async ({
    page,
  }) => {
    const stamp = Date.now();
    const planName = `E2E Invoice Plan ${stamp}`;
    const planSlug = `e2e-invoice-plan-${stamp}`;
    const methodName = `E2E Invoice bKash ${stamp}`;
    const transactionId = `E2E-INV-TXN-${stamp}`;
    let planId: number | null = null;
    let methodId: number | null = null;
    let adminApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;
    let houseApi: Awaited<ReturnType<typeof browserApiContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(houseAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(houseAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      houseApi = await browserApiContext(page);
      adminApi = await playwrightRequest.newContext({ baseURL: apiUrl });
      await apiLogin(adminApi, superAdminEmail!, superAdminPassword!);

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan with a plan discount for invoice coverage",
        display_order: 1,
        is_popular: false,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "1000.00",
            discount: "100.00",
            duration_days: 30,
          },
        ],
        feature_ids: [],
        limits: {
          max_employees: 10,
          max_users: 2,
        },
      });
      const plan = planResponse.plan as { id: number };
      planId = plan.id;

      const methodResponse = await apiRequest(adminApi, "POST", "/admin/payment-methods", {
        name: methodName,
        payment_type: "bkash",
        account_number: "01712345678",
        account_type: "Personal",
        instructions: "Send money and submit the transaction ID.",
        is_active: true,
      });
      const method = methodResponse.payment_method as { id: number };
      methodId = method.id;

      const orderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const order = orderResponse.order as { id: number; total: string; order_number: string };
      expect(order.total).toBe("900.00");

      const submitResponse = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${order.id}/payments`,
        {
          payment_method_id: method.id,
          amount: order.total,
          sender_number: "01712345678",
          transaction_id: transactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const payment = submitResponse.payment as { id: number };
      await apiRequest(adminApi, "POST", `/admin/payments/${payment.id}/approve`);

      const invoicesResponse = await apiRequest(houseApi, "GET", "/house/invoices");
      const invoices = invoicesResponse.invoices as Array<{
        id: number;
        invoice_number: string;
        transaction_id: string;
        subtotal: string;
        discount: string;
        tax: string;
        total: string;
        paid_amount: string;
        billing_period_start: string | null;
        billing_period_end: string | null;
        pdf_url: string;
      }>;
      const invoice = invoices.find((entry) => entry.transaction_id === transactionId);
      expect(invoice).toBeTruthy();
      expect(invoice!.subtotal).toBe("1000.00");
      expect(invoice!.discount).toBe("100.00");
      expect(invoice!.tax).toBe("0.00");
      expect(invoice!.total).toBe("900.00");
      expect(invoice!.paid_amount).toBe("900.00");
      expect(invoice!.billing_period_start).toBeTruthy();
      expect(invoice!.billing_period_end).toBeTruthy();

      const pdfResponse = await houseApi.get(`/api/house/invoices/${invoice!.id}/pdf`, {
        headers: {
          Accept: "application/json",
          Origin: frontendOrigin,
          Referer: `${frontendOrigin}/`,
        },
      });
      expect(pdfResponse.ok()).toBeTruthy();
      expect(pdfResponse.headers()["content-type"]).toContain("application/pdf");
      expect((await pdfResponse.body()).subarray(0, 5).toString()).toBe("%PDF-");

      await page.goto("/billing/history");
      const historyMain = page.getByRole("main");
      await expect(historyMain.getByText("All Orders", { exact: true })).toBeVisible();
      await expect(historyMain.getByText(order.order_number, { exact: true }).first()).toBeVisible();
      await expect(historyMain.getByText("All Payments", { exact: true })).toBeVisible();
      await expect(historyMain.getByText(transactionId, { exact: true }).first()).toBeVisible();
      await expect(historyMain.getByText("All Invoices", { exact: true })).toBeVisible();
      await expect(historyMain.getByText(invoice!.invoice_number, { exact: true })).toBeVisible();
      await expect(historyMain.getByText(`${planName}`, { exact: false }).first()).toBeVisible();
      await expect(
        historyMain.getByText(/Subtotal ৳1,000 · Discount ৳100 · Tax ৳0 · Paid ৳900/).first(),
      ).toBeVisible();
      await expect(historyMain.getByText("Subscription Renewals", { exact: true })).toBeVisible();
      await expect(historyMain.getByText("Plan Changes", { exact: true })).toBeVisible();

      const downloadPromise = page.waitForEvent("download");
      await historyMain.getByRole("button", { name: "Download PDF" }).first().click();
      const download = await downloadPromise;
      expect(download.suggestedFilename()).toBe(`${invoice!.invoice_number}.pdf`);

      await page.context().clearCookies();
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(superAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      await page.goto("/admin/invoices");
      const adminMain = page.getByRole("main");
      await expect(
        adminMain.getByRole("heading", { name: "Invoices", exact: true }),
      ).toBeVisible();
      const invoiceRow = adminMain.locator("tr", { hasText: invoice!.invoice_number });
      await expect(invoiceRow).toBeVisible();
      await expect(invoiceRow.getByText(transactionId)).toBeVisible();
      await expect(invoiceRow.getByText("৳900").first()).toBeVisible();

      const adminDownloadPromise = page.waitForEvent("download");
      await invoiceRow.getByRole("button", { name: "Download PDF" }).click();
      const adminDownload = await adminDownloadPromise;
      expect(adminDownload.suggestedFilename()).toBe(`${invoice!.invoice_number}.pdf`);
    } finally {
      if (methodId !== null && adminApi !== null) {
        await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${methodId}`, {
          is_active: false,
        }).catch(() => {});
      }

      if (planId !== null && adminApi !== null) {
        await apiRequest(adminApi, "DELETE", `/admin/plans/${planId}`).catch(() => {});
      }

      await houseApi?.dispose();
      await adminApi?.dispose();
    }
  });
});
