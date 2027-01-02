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

async function browserApiContext(page: Page) {
  return playwrightRequest.newContext({
    baseURL: apiUrl,
    storageState: {
      cookies: await page.context().cookies(),
      origins: [],
    },
  });
}

test.describe("PRD-06 Subscription activation and access control", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the subscription activation flow. The House Admin must have the subscriptions.view permission.",
  );

  test("House subscription activates only after payment approval and enforces plan feature access", async ({
    page,
  }) => {
    const stamp = Date.now();
    const featureName = `E2E Feature ${stamp}`;
    const featureSlug = `e2e-feature-${stamp}`;
    const missingFeatureSlug = "e2e-feature-not-in-plan";
    const planName = `E2E Activation Plan ${stamp}`;
    const planSlug = `e2e-activation-plan-${stamp}`;
    const methodName = `E2E Activation bKash ${stamp}`;
    const transactionId = `E2E-ACTIVATE-${stamp}`;
    let createdPlanId: number | null = null;
    let createdMethodId: number | null = null;
    let featureId: number | null = null;
    let adminApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;
    let houseApi: Awaited<ReturnType<typeof browserApiContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(houseAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(houseAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      houseApi = await browserApiContext(page);

      await page.goto("/billing/subscription");
      await expect(
        page.getByRole("heading", { name: "No subscription yet", exact: true }),
      ).toBeVisible();
      await expect(page.getByRole("link", { name: "Choose a plan" })).toBeVisible();

      const inactiveSubscription = await apiRequest(houseApi, "GET", "/house/subscription");
      expect(inactiveSubscription.subscription).toBeNull();

      const inactiveFeatures = await rawApiRequest(houseApi, "GET", "/house/features");
      expect(inactiveFeatures.status()).toBe(403);
      expect(((await inactiveFeatures.json()) as { code: string }).code).toBe(
        "subscription_inactive",
      );

      await page.goto("/billing/plans");
      await expect(page).toHaveURL(/\/billing\/plans/);
      await expect(page.getByRole("heading", { level: 1 })).toBeVisible();

      adminApi = await playwrightRequest.newContext({ baseURL: apiUrl });
      await apiLogin(adminApi, superAdminEmail!, superAdminPassword!);

      const featureResponse = await apiRequest(adminApi, "POST", "/admin/features", {
        name: featureName,
        slug: featureSlug,
        description: "Feature created for E2E subscription activation coverage",
        sort_order: 1,
        is_active: true,
      });
      const feature = featureResponse.feature as { id: number };
      featureId = feature.id;

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan created for E2E subscription activation coverage",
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
        feature_ids: [featureId],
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

      const orderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const order = orderResponse.order as {
        id: number;
        total: string;
        order_number: string;
      };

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

      // Submitted payment is not enough: subscription stays inactive until approval.
      const stillInactive = await apiRequest(houseApi, "GET", "/house/subscription");
      expect(stillInactive.subscription).toBeNull();
      const stillBlocked = await rawApiRequest(houseApi, "GET", "/house/features");
      expect(stillBlocked.status()).toBe(403);

      await apiRequest(adminApi, "POST", `/admin/payments/${payment.id}/approve`);

      const activeResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      const subscription = activeResponse.subscription as {
        is_active: boolean;
        status: string;
        status_label: string;
        start_date: string | null;
        end_date: string | null;
        remaining_days: number;
        billing_cycle: string;
        duration_days: number;
        plan: { id: number; name: string; slug: string };
        price_snapshot: Record<string, unknown>;
        features: Array<{ name: string; slug: string }>;
        limits: Record<string, unknown>;
      };
      expect(subscription).not.toBeNull();
      expect(subscription.status).toBe("active");
      expect(subscription.is_active).toBe(true);
      expect(subscription.status_label).toBe("Active");
      expect(subscription.plan.name).toBe(planName);
      expect(subscription.plan.id).toBe(plan.id);
      expect(subscription.start_date).toBeTruthy();
      expect(subscription.end_date).toBeTruthy();
      expect(subscription.remaining_days).toBeGreaterThanOrEqual(1);
      expect(subscription.remaining_days).toBeLessThanOrEqual(30);
      expect(subscription.billing_cycle).toBe("monthly");
      expect(subscription.duration_days).toBe(30);
      expect(subscription.price_snapshot.paid_amount).toBe("1000.00");
      expect(subscription.features.map((entry) => entry.slug)).toContain(featureSlug);
      expect(subscription.limits.max_employees).toBe(10);
      expect(subscription.limits.max_users).toBe(2);

      const start = new Date(`${subscription.start_date}T00:00:00Z`);
      const end = new Date(`${subscription.end_date}T00:00:00Z`);
      // The end date is inclusive: 30 days starting on start_date ends 29 days later.
      expect(Math.round((end.getTime() - start.getTime()) / 86_400_000)).toBe(29);

      await page.goto("/billing/subscription");
      const main = page.getByRole("main");
      await expect(main.getByRole("heading", { name: "Subscription", exact: true })).toBeVisible();
      await expect(main.getByText(planName).first()).toBeVisible();
      await expect(main.getByText("Current plan · Monthly · 30 days")).toBeVisible();
      await expect(main.getByText("Subscription status", { exact: true })).toBeVisible();
      await expect(main.getByText("Active", { exact: true }).first()).toBeVisible();
      await expect(main.getByText("Start date", { exact: true })).toBeVisible();
      await expect(main.getByText("Expiry date", { exact: true })).toBeVisible();
      await expect(main.getByText("Remaining days", { exact: true })).toBeVisible();
      await expect(main.getByText(/^\d+ days$/).first()).toBeVisible();
      await expect(main.getByText("Available features", { exact: true })).toBeVisible();
      await expect(main.getByText(featureName)).toBeVisible();
      await expect(main.getByText(featureSlug)).toBeVisible();
      await expect(main.getByText("Plan limits", { exact: true })).toBeVisible();
      await expect(main.getByText("Max employees", { exact: true })).toBeVisible();
      await expect(main.getByText("10", { exact: true })).toBeVisible();

      const featuresResponse = await apiRequest(houseApi, "GET", "/house/features");
      expect(
        (featuresResponse.features as Array<{ slug: string }>).map((entry) => entry.slug),
      ).toContain(featureSlug);

      const allowedFeature = await apiRequest(
        houseApi,
        "GET",
        `/house/features/${featureSlug}`,
      );
      const allowed = allowedFeature.feature as { slug: string; allowed: boolean };
      expect(allowed.slug).toBe(featureSlug);
      expect(allowed.allowed).toBe(true);
      expect(
        (allowedFeature.subscription as { status: string; plan: { name: string } }).status,
      ).toBe("active");
      expect(
        (allowedFeature.subscription as { plan: { name: string } }).plan.name,
      ).toBe(planName);

      const deniedFeature = await rawApiRequest(
        houseApi,
        "GET",
        `/house/features/${missingFeatureSlug}`,
      );
      expect(deniedFeature.status()).toBe(403);
      expect(((await deniedFeature.json()) as { code: string }).code).toBe(
        "feature_unavailable",
      );

      await page.goto("/billing/payments");
      await expect(page).toHaveURL(/\/billing\/payments/);
      await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
    } finally {
      if (createdMethodId !== null && adminApi !== null) {
        await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${createdMethodId}`, {
          is_active: false,
        }).catch(() => {});
      }

      if (createdPlanId !== null && adminApi !== null) {
        await apiRequest(adminApi, "DELETE", `/admin/plans/${createdPlanId}`).catch(() => {});
      }

      if (featureId !== null && adminApi !== null) {
        // Feature has no delete endpoint; cleanup script removes temporary E2E features.
        await apiRequest(adminApi, "GET", "/admin/features").catch(() => {});
      }

      await houseApi?.dispose();
      await adminApi?.dispose();
    }
  });
});
