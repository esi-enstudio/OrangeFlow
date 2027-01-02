import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import { readFileSync } from "node:fs";
import path from "node:path";
import {
  apiLogin,
  apiRequest,
  apiUrl,
  multipartApiRequest,
  rawApiRequest,
} from "./support/api";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const houseAdminEmail = process.env.E2E_HOUSE_ADMIN_EMAIL;
const houseAdminPassword = process.env.E2E_HOUSE_ADMIN_PASSWORD;
const fixturePath = path.resolve("e2e/fixtures/payment-proof.png");
const proofBuffer = readFileSync(fixturePath);

function addDays(date: string, days: number): string {
  const value = new Date(`${date}T00:00:00Z`);
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
}

async function browserApiContext(page: Page) {
  return playwrightRequest.newContext({
    baseURL: apiUrl,
    storageState: {
      cookies: await page.context().cookies(),
      origins: [],
    },
  });
}

test.describe("PRD-07 Renewal management", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the renewal flow. The House Admin must have the subscriptions.view permission.",
  );

  test("House Admin renews the active subscription through manual payment and sees preserved renewal history", async ({
    page,
  }) => {
    const stamp = Date.now();
    const featureName = `E2E Renewal Feature ${stamp}`;
    const featureSlug = `e2e-renewal-feature-${stamp}`;
    const planName = `E2E Renewal Plan ${stamp}`;
    const planSlug = `e2e-renewal-plan-${stamp}`;
    const methodName = `E2E Renewal bKash ${stamp}`;
    const initialTransactionId = `E2E-INITIAL-${stamp}`;
    const renewalTransactionId = `E2E-RENEW-${stamp}`;
    let createdPlanId: number | null = null;
    let createdMethodId: number | null = null;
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

      const authResponse = await apiRequest(adminApi, "GET", "/auth/user");
      const superAdmin = authResponse.user as { name: string };

      const featureResponse = await apiRequest(adminApi, "POST", "/admin/features", {
        name: featureName,
        slug: featureSlug,
        description: "Feature created for E2E renewal coverage",
        sort_order: 1,
        is_active: true,
      });
      const feature = featureResponse.feature as { id: number };

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan created for E2E renewal coverage",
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
          {
            billing_cycle: "quarterly",
            price: "2500.00",
            discount: "0.00",
            duration_days: 90,
          },
        ],
        feature_ids: [feature.id],
        limits: {
          max_employees: 10,
          max_users: 2,
        },
      });
      const plan = planResponse.plan as { id: number };
      createdPlanId = plan.id;

      const methodResponse = await apiRequest(adminApi, "POST", "/admin/payment-methods", {
        name: methodName,
        payment_type: "bkash",
        account_number: "01712345678",
        account_type: "Personal",
        instructions: "Send money and submit the transaction ID.",
        is_active: true,
      });
      const method = methodResponse.payment_method as { id: number };
      createdMethodId = method.id;

      // Activate the initial subscription through the existing manual payment flow.
      const initialOrderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const initialOrder = initialOrderResponse.order as {
        id: number;
        total: string;
        order_number: string;
      };
      const initialSubmit = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${initialOrder.id}/payments`,
        {
          payment_method_id: method.id,
          amount: initialOrder.total,
          sender_number: "01712345678",
          transaction_id: initialTransactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const initialPayment = initialSubmit.payment as { id: number };
      await apiRequest(adminApi, "POST", `/admin/payments/${initialPayment.id}/approve`);

      const activatedResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      const activated = activatedResponse.subscription as {
        id: number;
        status: string;
        start_date: string;
        end_date: string;
        features: Array<{ slug: string }>;
      };
      expect(activated.status).toBe("active");
      expect(activated.features.map((entry) => entry.slug)).toContain(featureSlug);

      await page.goto("/billing/subscription");
      const main = page.getByRole("main");
      await expect(main.getByText(planName).first()).toBeVisible();
      await expect(main.getByRole("link", { name: "Renew subscription" }).first()).toBeVisible();
      await expect(main.getByText("Renewal history", { exact: true })).toBeVisible();
      await expect(main.getByText(/No approved renewals yet/)).toBeVisible();

      await main.getByRole("link", { name: "Renew subscription" }).first().click();
      await expect(page).toHaveURL(/\/billing\/renewal/);
      await expect(
        page.getByRole("heading", { name: "Renew subscription", exact: true }),
      ).toBeVisible();
      await expect(page.getByText(`Current plan · ${planName}`)).toBeVisible();
      await expect(page.getByText("Extends your current subscription")).toBeVisible();
      await expect(page.getByText("New period start", { exact: true })).toBeVisible();
      await expect(page.getByText("New period end", { exact: true })).toBeVisible();
      await expect(page.getByText("Renewal summary", { exact: true })).toBeVisible();
      await expect(
        page.getByRole("button", { name: "Create renewal order" }),
      ).toBeVisible();

      // Server preview calculates quarterly totals and extension dates from the current end date.
      const quarterlyPreview = await apiRequest(
        houseApi,
        "POST",
        `/house/subscriptions/${activated.id}/renewal/preview`,
        { billing_cycle: "quarterly" },
      );
      const previewCheckout = quarterlyPreview.checkout as {
        billing_cycle: string;
        duration_days: number;
        total: string;
      };
      const previewRenewal = quarterlyPreview.renewal as {
        mode: string;
        current_end_date: string;
        estimated_start_date: string;
        estimated_end_date: string;
        starts_on_approval: boolean;
      };
      expect(previewCheckout.billing_cycle).toBe("quarterly");
      expect(previewCheckout.duration_days).toBe(90);
      expect(previewCheckout.total).toBe("2500.00");
      expect(previewRenewal.mode).toBe("extension");
      expect(previewRenewal.current_end_date).toBe(activated.end_date);
      expect(previewRenewal.estimated_start_date).toBe(addDays(activated.end_date, 1));
      expect(previewRenewal.estimated_end_date).toBe(addDays(activated.end_date, 90));
      expect(previewRenewal.starts_on_approval).toBe(false);

      const cycleGroup = page.getByRole("group", { name: "Renewal billing cycle" });
      await cycleGroup.getByRole("button", { name: /Quarterly/ }).click();
      await expect(page.getByText("Quarterly billing · 90 days")).toBeVisible();
      await expect(page.getByText("Duration", { exact: true })).toBeVisible();
      await expect(page.getByText("90 days", { exact: true }).first()).toBeVisible();

      await cycleGroup.getByRole("button", { name: /Monthly/ }).click();
      await expect(page.getByText("Monthly billing · 30 days")).toBeVisible();
      await expect(page.getByText("30 days", { exact: true }).first()).toBeVisible();

      await page.getByRole("button", { name: "Create renewal order" }).click();
      await expect(
        page.getByRole("heading", { name: "Renewal order created", exact: true }),
      ).toBeVisible();
      const continueLink = page.getByRole("link", { name: "Continue to payment" });
      await expect(continueLink).toBeVisible();
      const href = await continueLink.getAttribute("href");
      const renewalOrderId = Number(/order=(\d+)/.exec(href ?? "")?.[1]);
      expect(renewalOrderId).toBeGreaterThan(0);

      const renewalOrderResponse = await apiRequest(
        houseApi,
        "GET",
        `/house/orders/${renewalOrderId}`,
      );
      const renewalOrder = renewalOrderResponse.order as {
        id: number;
        order_number: string;
        order_type: string;
        status: string;
        renewal_subscription_id: number;
        total: string;
      };
      expect(renewalOrder.order_type).toBe("renewal");
      expect(renewalOrder.status).toBe("pending_payment");
      expect(renewalOrder.renewal_subscription_id).toBe(activated.id);

      // Pending renewal must not extend the period, block access, or allow duplicate renewal orders.
      const gracefulBeforePayment = await apiRequest(houseApi, "GET", "/house/subscription");
      const beforePayment = gracefulBeforePayment.subscription as {
        id: number;
        status: string;
        start_date: string;
        end_date: string;
      };
      expect(beforePayment.id).toBe(activated.id);
      expect(beforePayment.status).toBe("active");
      expect(beforePayment.end_date).toBe(activated.end_date);

      const duplicateRenewal = await rawApiRequest(
        houseApi,
        "POST",
        `/house/subscriptions/${activated.id}/renewal/confirm`,
        { billing_cycle: "monthly" },
      );
      expect(duplicateRenewal.status()).toBe(409);
      expect(((await duplicateRenewal.json()) as { message: string }).message).toBe(
        "A renewal order is already pending for this subscription.",
      );

      const featureWhilePending = await apiRequest(houseApi, "GET", "/house/features");
      expect(
        (featureWhilePending.features as Array<{ slug: string }>).map((entry) => entry.slug),
      ).toContain(featureSlug);

      const renewSubmit = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${renewalOrderId}/payments`,
        {
          payment_method_id: method.id,
          amount: renewalOrder.total,
          sender_number: "01712345678",
          transaction_id: renewalTransactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const renewalPayment = renewSubmit.payment as { id: number };

      const stillNotExtended = await apiRequest(houseApi, "GET", "/house/subscription");
      expect(
        (stillNotExtended.subscription as { end_date: string }).end_date,
      ).toBe(activated.end_date);

      await apiRequest(adminApi, "POST", `/admin/payments/${renewalPayment.id}/approve`);

      const expectedNewStart = addDays(activated.end_date, 1);
      const expectedNewEnd = addDays(activated.end_date, 30);

      const extendedResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      const extended = extendedResponse.subscription as {
        id: number;
        status: string;
        start_date: string;
        end_date: string;
        remaining_days: number;
      };
      expect(extended.id).toBe(activated.id);
      expect(extended.status).toBe("active");
      expect(extended.start_date).toBe(activated.start_date);
      expect(extended.end_date).toBe(expectedNewEnd);
      expect(extended.remaining_days).toBeGreaterThan(30);

      const historyResponse = await apiRequest(houseApi, "GET", "/house/renewals");
      const renewals = historyResponse.renewals as Array<{
        renewal_type: string;
        previous_status: string;
        previous_start_date: string;
        previous_end_date: string;
        new_start_date: string;
        new_end_date: string;
        order_id: number;
        order_number: string;
        transaction_id: string;
        amount: string;
        plan: { name: string };
        approved_by: { name: string } | null;
      }>;
      const meta = historyResponse.meta as { total: number };
      expect(meta.total).toBe(1);
      expect(renewals).toHaveLength(1);
      expect(renewals[0].renewal_type).toBe("extension");
      expect(renewals[0].previous_status).toBe("active");
      expect(renewals[0].previous_start_date).toBe(activated.start_date);
      expect(renewals[0].previous_end_date).toBe(activated.end_date);
      expect(renewals[0].new_start_date).toBe(expectedNewStart);
      expect(renewals[0].new_end_date).toBe(expectedNewEnd);
      expect(renewals[0].order_id).toBe(renewalOrderId);
      expect(renewals[0].order_number).toBe(renewalOrder.order_number);
      expect(renewals[0].transaction_id).toBe(renewalTransactionId);
      expect(renewals[0].amount).toBe("1000.00");
      expect(renewals[0].plan.name).toBe(planName);
      expect(renewals[0].approved_by?.name).toBe(superAdmin.name);

      const featureAfterRenewal = await rawApiRequest(
        houseApi,
        "GET",
        `/house/features/${featureSlug}`,
      );
      expect(featureAfterRenewal.status()).toBe(200);

      await page.goto("/billing/subscription");
      const subscriptionMain = page.getByRole("main");
      await expect(subscriptionMain.getByText(planName).first()).toBeVisible();
      const historyRow = subscriptionMain.locator("tr", { hasText: renewalOrder.order_number });
      await expect(historyRow).toBeVisible();
      await expect(historyRow).toContainText("Extension");
      await expect(historyRow).toContainText(superAdmin.name);
      await expect(subscriptionMain.getByText("Renewal history", { exact: true })).toBeVisible();
      await expect(
        subscriptionMain.getByRole("link", { name: "Renew subscription" }).first(),
      ).toBeVisible();
    } finally {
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
