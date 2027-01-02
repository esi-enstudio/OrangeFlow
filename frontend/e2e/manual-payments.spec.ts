import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import path from "node:path";
import { apiRequest, apiUrl, rawApiRequest } from "./support/api";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const houseAdminEmail = process.env.E2E_HOUSE_ADMIN_EMAIL;
const houseAdminPassword = process.env.E2E_HOUSE_ADMIN_PASSWORD;
const fixturePath = path.resolve("e2e/fixtures/payment-proof.png");

async function browserApiContext(page: Page) {
  return playwrightRequest.newContext({
    baseURL: apiUrl,
    storageState: {
      cookies: await page.context().cookies(),
      origins: [],
    },
  });
}

test.describe("PRD-04 Manual payment system", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the manual payment flow.",
  );

  test("Super Admin configures a payment method and House Admin submits a secure manual payment", async ({
    page,
  }) => {
    const stamp = Date.now();
    const methodName = `E2E bKash ${stamp}`;
    const planName = `E2E Payment Plan ${stamp}`;
    const planSlug = `e2e-payment-plan-${stamp}`;
    const transactionId = `E2E-TXN-${stamp}`;
    let createdPlanId: number | null = null;
    let createdMethodId: number | null = null;
    let createdOrderId: number | null = null;
    let adminApi: Awaited<ReturnType<typeof browserApiContext>> | null = null;
    let houseApi: Awaited<ReturnType<typeof browserApiContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(superAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      adminApi = await browserApiContext(page);

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan created for E2E manual payment coverage",
        display_order: 1,
        is_popular: false,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "1000.00",
            discount: "0.00",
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
      createdPlanId = plan.id;

      await page.goto("/admin/payment-methods");
      await expect(
        page.getByRole("heading", { name: "Payment methods", exact: true }),
      ).toBeVisible();

      await page.locator("#payment-method-name").fill(methodName);
      await page.locator("#payment-method-type").selectOption("bkash");
      await page.locator("#payment-method-account-number").fill("01712345678");
      await page.locator("#payment-method-account-type").fill("Personal");
      await page
        .locator("#payment-method-instructions")
        .fill("Send money and submit the transaction ID.");
      await page.locator("#payment-method-logo").setInputFiles(fixturePath);
      await page.getByRole("button", { name: "Create payment method" }).click();
      await expect(page.getByText("Payment method created.")).toBeVisible();

      const methodRow = page.locator("tr", { hasText: methodName });
      await expect(methodRow).toBeVisible();
      await expect(methodRow.getByText("Active", { exact: true })).toBeVisible();
      await expect(methodRow.getByText("bKash", { exact: true })).toBeVisible();

      const methodsResponse = await apiRequest(adminApi, "GET", "/admin/payment-methods");
      const methods = methodsResponse.payment_methods as Array<{
        id: number;
        name: string;
        logo_url: string | null;
      }>;
      const createdMethod = methods.find((method) => method.name === methodName);
      expect(createdMethod).toBeTruthy();
      createdMethodId = createdMethod!.id;
      expect(createdMethod!.logo_url).toContain("/storage/payment-methods/");
      expect(createdMethod!.logo_url).toMatch(/\.webp$/);

      await methodRow.getByRole("button", { name: "Deactivate" }).click();
      await expect(page.getByText(`${methodName} deactivated.`)).toBeVisible();
      await expect(methodRow.getByText("Inactive", { exact: true })).toBeVisible();

      await methodRow.getByRole("button", { name: "Activate" }).click();
      await expect(page.getByText(`${methodName} activated.`)).toBeVisible();
      await expect(methodRow.getByText("Active", { exact: true })).toBeVisible();

      await page.context().clearCookies();
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(houseAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(houseAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      houseApi = await browserApiContext(page);

      const orderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const order = orderResponse.order as { id: number; total: string; order_number: string };
      createdOrderId = order.id;

      await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${createdMethodId}`, {
        is_active: false,
      });
      const inactiveMethods = await apiRequest(houseApi, "GET", "/house/payment-methods");
      expect(
        (inactiveMethods.payment_methods as Array<{ id: number }>).some(
          (method) => method.id === createdMethodId,
        ),
      ).toBe(false);

      await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${createdMethodId}`, {
        is_active: true,
      });
      const activeMethods = await apiRequest(houseApi, "GET", "/house/payment-methods");
      expect(
        (activeMethods.payment_methods as Array<{ id: number }>).some(
          (method) => method.id === createdMethodId,
        ),
      ).toBe(true);

      await page.goto("/billing/payments");
      await expect(page.getByRole("heading", { name: "Payments", exact: true })).toBeVisible();
      const paymentsMain = page.getByRole("main");
      const orderRow = paymentsMain.locator("tr", { hasText: order.order_number });
      await expect(orderRow).toBeVisible();
      await orderRow.getByRole("link", { name: "Submit payment" }).click();
      await expect(page).toHaveURL(new RegExp(`/billing/payments/submit\\?order=${order.id}`));

      const submitMain = page.getByRole("main");
      await expect(
        submitMain.getByRole("heading", { name: "Submit manual payment" }),
      ).toBeVisible();

      const methodLabel = submitMain.locator("label", { hasText: methodName });
      await expect(methodLabel).toBeVisible();
      await expect(methodLabel).toContainText("01712345678");
      await expect(methodLabel).toContainText("Send money and submit the transaction ID.");
      await methodLabel.locator('input[type="radio"]').check();

      await expect(submitMain.locator("#sender-number")).toBeVisible();
      await submitMain.locator("#payment-amount").fill("1.00");
      await submitMain.locator("#sender-number").fill("01712345678");
      await submitMain.locator("#transaction-id").fill(transactionId);
      await submitMain.locator("#payment-screenshot").setInputFiles(fixturePath);
      await submitMain.getByRole("button", { name: "Submit payment" }).click();
      await expect(submitMain.locator("#payment-amount-error")).toHaveText(
        "The payment amount must match the order total.",
      );

      await submitMain.locator("#payment-amount").fill(order.total);
      await submitMain.locator("#payment-note").fill("Submitted from E2E coverage.");
      await submitMain.getByRole("button", { name: "Submit payment" }).click();
      await expect(
        submitMain.getByRole("heading", { name: "Payment submitted" }),
      ).toBeVisible();
      await expect(submitMain.getByText(transactionId)).toBeVisible();
      await expect(submitMain.getByText("Pending verification")).toBeVisible();

      await page.goto("/billing/payments");
      await expect(page.getByRole("heading", { name: "Payments", exact: true })).toBeVisible();
      const historyMain = page.getByRole("main");
      const paymentRow = historyMain.locator("tr", { hasText: transactionId });
      await expect(paymentRow).toBeVisible();
      await expect(paymentRow.getByText("Pending verification")).toBeVisible();
      await paymentRow.getByRole("button", { name: "View proof" }).click();
      await expect(
        paymentRow.getByRole("img", { name: `Payment proof for ${transactionId}` }),
      ).toBeVisible();
      await expect(paymentRow.getByRole("button", { name: "Hide proof" })).toBeVisible();

      const historyResponse = await apiRequest(houseApi, "GET", "/house/payments");
      const payments = historyResponse.payments as Array<{
        id: number;
        transaction_id: string;
        status: string;
        order: { status: string } | null;
        payment_method: { name: string | null };
      }>;
      const submitted = payments.find((payment) => payment.transaction_id === transactionId);
      expect(submitted).toBeTruthy();
      expect(submitted!.status).toBe("pending_verification");
      expect(submitted!.order?.status).toBe("payment_submitted");
      expect(submitted!.payment_method.name).toBe(methodName);

      const approveResponse = await rawApiRequest(
        houseApi,
        "POST",
        `/house/payments/${submitted!.id}/approve`,
      );
      expect(approveResponse.status()).toBe(404);

      const subscriptionResponse = await rawApiRequest(houseApi, "GET", "/house/subscription");
      if (subscriptionResponse.ok()) {
        const body = (await subscriptionResponse.json()) as { subscription: unknown };
        expect(body.subscription).toBeNull();
      } else {
        expect(subscriptionResponse.status()).toBe(403);
      }
    } finally {
      if (createdOrderId !== null && houseApi !== null) {
        await apiRequest(houseApi, "POST", `/house/orders/${createdOrderId}/cancel`).catch(
          () => {},
        );
      }

      if (createdMethodId !== null && adminApi !== null) {
        await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${createdMethodId}`, {
          is_active: false,
        }).catch(() => {});
      }

      if (createdPlanId !== null && adminApi !== null) {
        await apiRequest(adminApi, "DELETE", `/admin/plans/${createdPlanId}`).catch(() => {});
      }

      await houseApi?.dispose();
      await adminApi?.dispose();
    }
  });
});
