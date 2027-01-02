import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import { readFileSync } from "node:fs";
import path from "node:path";
import { apiRequest, apiUrl, frontendOrigin, multipartApiRequest } from "./support/api";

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

test.describe("PRD-12 Auto payment gateway", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E Super Admin and House Admin credentials to run the gateway flow.",
  );

  test("Super Admin configures a gateway, House starts online checkout, and manages auto-renewal", async ({
    page,
  }) => {
    const stamp = Date.now();
    const gatewayName = `E2E SSLCommerz ${stamp}`;
    const planName = `E2E Gateway Plan ${stamp}`;
    const planSlug = `e2e-gateway-plan-${stamp}`;
    const methodName = `E2E Gateway Manual ${stamp}`;
    let gatewayId: number | null = null;
    let planId: number | null = null;
    let methodId: number | null = null;
    let adminApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;
    let houseApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(superAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      adminApi = await browserApiContext(page);

      await page.goto("/admin/payment-gateways");
      const adminMain = page.getByRole("main");
      await expect(
        adminMain.getByRole("heading", { name: "Payment gateways", exact: true }),
      ).toBeVisible();

      await page.getByLabel("Gateway name").fill(gatewayName);
      await page.getByLabel("Merchant ID (optional)").fill(`MERCHANT-${stamp}`);
      await page.getByLabel("Store Id").fill(`store-${stamp}`);
      await page.getByLabel("Store Password").fill(`secret-${stamp}`);
      await page.getByRole("checkbox").check();
      await page.getByRole("button", { name: "Create payment gateway" }).click();

      await expect(adminMain.getByText(`${gatewayName} created.`)).toBeVisible();
      const gatewayRow = adminMain.locator("tr", { hasText: gatewayName });
      await expect(gatewayRow).toBeVisible();
      await expect(gatewayRow.getByText("Active", { exact: true })).toBeVisible();
      await expect(gatewayRow.getByText("Configured", { exact: true })).toBeVisible();

      const gatewaysResponse = await apiRequest(adminApi, "GET", "/admin/payment-gateways");
      const gateways = gatewaysResponse.payment_gateways as Array<{
        id: number;
        name: string;
        slug: string;
        is_active: boolean;
      }>;
      const gateway = gateways.find((entry) => entry.name === gatewayName);
      expect(gateway).toBeTruthy();
      gatewayId = gateway!.id;
      expect(gateway!.is_active).toBe(true);

      await gatewayRow.getByRole("button", { name: "Deactivate" }).click();
      await expect(adminMain.getByText(`${gatewayName} deactivated.`)).toBeVisible();
      await gatewayRow.getByRole("button", { name: "Activate" }).click();
      await expect(adminMain.getByText(`${gatewayName} activated.`)).toBeVisible();

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan for PRD-12 gateway coverage",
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
        limits: { max_employees: 10, max_users: 2 },
      });
      planId = (planResponse.plan as { id: number }).id;

      const methodResponse = await apiRequest(adminApi, "POST", "/admin/payment-methods", {
        name: methodName,
        payment_type: "bkash",
        account_number: "01712345678",
        account_type: "Personal",
        instructions: "Send money and submit the transaction ID.",
        is_active: true,
      });
      methodId = (methodResponse.payment_method as { id: number }).id;

      await page.context().clearCookies();
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(houseAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(houseAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      houseApi = await browserApiContext(page);

      const orderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: planId,
        billing_cycle: "monthly",
      });
      const order = orderResponse.order as { id: number; order_number: string; total: string };

      await page.route(`**/api/house/orders/${order.id}/gateway-checkout`, async (route) => {
        await route.fulfill({
          status: 201,
          contentType: "application/json",
          body: JSON.stringify({
            checkout: {
              id: 1,
              reference: `GWC-E2E-${stamp}`,
              order_id: order.id,
              amount: order.total,
              currency: "BDT",
              status: "pending",
              status_label: "Pending",
              attempt_number: 1,
              gateway: {
                id: gatewayId,
                name: gatewayName,
                slug: gateway!.slug,
              },
              initiated_at: new Date().toISOString(),
            },
            redirect_url: `${frontendOrigin}/billing/payments?gateway=success&order=${order.order_number}`,
          }),
        });
      });

      await page.goto(`/billing/payments/submit?order=${order.id}`);
      const submitMain = page.getByRole("main");
      await expect(
        submitMain.getByRole("heading", { name: "Submit manual payment", exact: true }),
      ).toBeVisible();
      await expect(submitMain.getByRole("heading", { name: "Pay online", exact: true })).toBeVisible();
      await expect(
        submitMain.getByRole("heading", { name: "Manual payment details", exact: true }),
      ).toBeVisible();

      await submitMain.getByRole("button", { name: `Pay with ${gatewayName}` }).click();
      await expect(page).toHaveURL(/\/billing\/payments(?:\?|$)/);
      const paymentsMain = page.getByRole("main");
      await expect(
        paymentsMain.getByText(`Payment verified for order ${order.order_number}. Your subscription is updated.`),
      ).toBeVisible();
      await expect(page).not.toHaveURL(/gateway=success/);

      const submitPaymentResponse = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${order.id}/payments`,
        {
          payment_method_id: methodId,
          amount: order.total,
          sender_number: "01712345678",
          transaction_id: `E2E-GW-MANUAL-${stamp}`,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const payment = submitPaymentResponse.payment as { id: number };
      await apiRequest(adminApi, "POST", `/admin/payments/${payment.id}/approve`);

      const subscriptionResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      const subscription = subscriptionResponse.subscription as {
        id: number;
        end_date: string | null;
      };
      expect(subscription).toBeTruthy();

      let autoRenewalEnabled = false;
      const schedule = (enabled: boolean) => ({
        id: 1,
        subscription_id: subscription.id,
        is_enabled: enabled,
        next_charge_at: enabled ? subscription.end_date : null,
        attempt_count: 0,
        last_attempt_at: null,
        last_failure_reason: null,
        supports_recurring: true,
        gateway: {
          id: gatewayId,
          name: gatewayName,
          slug: gateway!.slug,
          supports_recurring: true,
        },
        token: enabled
          ? {
              id: 1,
              label: `${gatewayName} saved token`,
              created_at: new Date().toISOString(),
            }
          : null,
        updated_at: new Date().toISOString(),
      });

      await page.route(
        `**/api/house/subscriptions/${subscription.id}/auto-renewal`,
        async (route) => {
          const method = route.request().method();

          if (method === "PUT") {
            autoRenewalEnabled = true;
            await route.fulfill({
              status: 200,
              contentType: "application/json",
              body: JSON.stringify({ auto_renewal: schedule(true) }),
            });
            return;
          }

          if (method === "DELETE") {
            autoRenewalEnabled = false;
            await route.fulfill({
              status: 200,
              contentType: "application/json",
              body: JSON.stringify({ auto_renewal: schedule(false) }),
            });
            return;
          }

          await route.fulfill({
            status: 200,
            contentType: "application/json",
            body: JSON.stringify({
              auto_renewal: autoRenewalEnabled ? schedule(true) : null,
              gateways: [
                {
                  id: gatewayId,
                  name: gatewayName,
                  slug: gateway!.slug,
                  supports_recurring: true,
                  has_saved_token: true,
                },
              ],
            }),
          });
        },
      );

      await page.goto("/billing/subscription");
      const subscriptionMain = page.getByRole("main");
      await expect(
        subscriptionMain.getByRole("heading", { name: "Subscription", exact: true }),
      ).toBeVisible();
      const autoRenewalHeading = subscriptionMain.getByRole("heading", {
        name: "Automatic renewal",
        exact: true,
      });
      await expect(autoRenewalHeading).toBeVisible();

      await subscriptionMain
        .getByRole("button", { name: "Enable automatic renewal" })
        .click();
      await expect(subscriptionMain.getByText("Automatic renewal enabled.")).toBeVisible();
      await expect(subscriptionMain.getByText("Enabled", { exact: true })).toBeVisible();
      await expect(
        subscriptionMain.getByRole("button", { name: "Disable automatic renewal" }),
      ).toBeVisible();

      await subscriptionMain
        .getByRole("button", { name: "Disable automatic renewal" })
        .click();
      await expect(subscriptionMain.getByText("Automatic renewal disabled.")).toBeVisible();
      await expect(
        subscriptionMain.getByRole("button", { name: "Enable automatic renewal" }),
      ).toBeVisible();
    } finally {
      if (gatewayId !== null && adminApi !== null) {
        await apiRequest(adminApi, "PATCH", `/admin/payment-gateways/${gatewayId}`, {
          is_active: false,
        }).catch(() => {});
      }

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
