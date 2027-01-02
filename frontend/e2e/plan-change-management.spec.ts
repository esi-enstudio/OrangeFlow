import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import { readFileSync } from "node:fs";
import path from "node:path";
import {
  apiLogin,
  apiRequest,
  apiUrl,
  multipartApiRequest,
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

test.describe("PRD-08 Upgrade and downgrade management", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the plan-change flow. The House Admin needs subscriptions.view plus checkout/payment permissions and no unresolved order.",
  );

  test("House Admin previews and pays an upgrade, schedules and cancels a downgrade, and sees immutable history", async ({
    page,
  }) => {
    const stamp = Date.now();
    const starterName = `E2E Starter ${stamp}`;
    const starterSlug = `e2e-starter-${stamp}`;
    const professionalName = `E2E Professional ${stamp}`;
    const professionalSlug = `e2e-professional-${stamp}`;
    const methodName = `E2E Plan Change bKash ${stamp}`;
    const initialTransactionId = `E2E-PC-INITIAL-${stamp}`;
    const upgradeTransactionId = `E2E-PC-UPGRADE-${stamp}`;
    const upgradeReason = "Need more capacity";
    const downgradeReason = "Downsizing next cycle";
    const cancelReason = "Changed mind";

    let starterPlanId: number | null = null;
    let professionalPlanId: number | null = null;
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

      const starterResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: starterName,
        slug: starterSlug,
        description: "Starter plan created for E2E plan-change coverage",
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
          max_employees: 5,
          max_users: 2,
        },
      });
      const starterPlan = starterResponse.plan as { id: number };
      starterPlanId = starterPlan.id;

      const professionalResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: professionalName,
        slug: professionalSlug,
        description: "Professional plan created for E2E plan-change coverage",
        display_order: 2,
        is_popular: false,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "1500.00",
            discount: "0.00",
            duration_days: 30,
          },
        ],
        feature_ids: [],
        limits: {
          max_employees: 50,
          max_users: 10,
        },
      });
      const professionalPlan = professionalResponse.plan as { id: number };
      professionalPlanId = professionalPlan.id;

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

      // Activate the Starter subscription using the existing manual payment flow.
      const initialOrderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: starterPlan.id,
        billing_cycle: "monthly",
      });
      const initialOrder = initialOrderResponse.order as {
        id: number;
        total: string;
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
        plan: { name: string };
        end_date: string;
      };
      expect(activated.status).toBe("active");
      expect(activated.plan.name).toBe(starterName);

      await page.goto("/billing/subscription");
      const subscriptionMain = page.getByRole("main");
      await expect(subscriptionMain.getByText(starterName).first()).toBeVisible();
      await expect(
        subscriptionMain.getByRole("link", { name: "Upgrade plan" }).first(),
      ).toBeVisible();
      await expect(
        subscriptionMain.getByRole("link", { name: "Downgrade plan" }).first(),
      ).toBeVisible();

      await subscriptionMain.getByRole("link", { name: "Upgrade plan" }).first().click();
      await expect(page).toHaveURL(/\/billing\/plan-change\?direction=upgrade/);
      const planChangeMain = page.getByRole("main");
      await expect(
        planChangeMain.getByRole("heading", { name: "Change plan", exact: true }),
      ).toBeVisible();

      await planChangeMain.getByLabel("Target plan").selectOption(String(professionalPlan.id));
      await planChangeMain.getByLabel("Reason (optional)").fill(upgradeReason);
      await planChangeMain.getByRole("button", { name: "Preview", exact: true }).click();

      await expect(planChangeMain.getByText("Remaining credit", { exact: true })).toBeVisible();
      await expect(planChangeMain.getByText("Additional payable", { exact: true })).toBeVisible();
      await expect(planChangeMain.getByText("৳1,000", { exact: true })).toBeVisible();
      await expect(planChangeMain.getByText("৳500", { exact: true })).toBeVisible();
      await expect(
        planChangeMain.locator("dl").getByText("Upgrade", { exact: true }),
      ).toBeVisible();
      await expect(
        planChangeMain.getByText("Live usage is not tracked; current usage cannot be compared."),
      ).toBeVisible();

      await planChangeMain.getByRole("button", { name: "Create upgrade checkout" }).click();
      await expect(planChangeMain.getByText(/Upgrade checkout SO-/)).toBeVisible();
      await expect(planChangeMain.getByText("Pending upgrade", { exact: true })).toBeVisible();
      await expect(planChangeMain.getByText(upgradeReason)).toBeVisible();

      const continueLink = planChangeMain
        .getByRole("link", { name: "Continue to payment" })
        .first();
      await expect(continueLink).toBeVisible();
      const href = await continueLink.getAttribute("href");
      const upgradeOrderId = Number(/order=(\d+)/.exec(href ?? "")?.[1]);
      expect(upgradeOrderId).toBeGreaterThan(0);

      const pendingChangesResponse = await apiRequest(
        houseApi,
        "GET",
        `/house/subscriptions/${activated.id}/plan-changes`,
      );
      const pendingChanges = pendingChangesResponse.plan_changes as Array<{
        id: number;
        status: string;
        change_type: string;
        credit_amount: string;
        charge_amount: string;
        reason: string | null;
        order_id: number;
      }>;
      expect(pendingChanges).toHaveLength(1);
      expect(pendingChanges[0].status).toBe("pending_payment");
      expect(pendingChanges[0].change_type).toBe("upgrade");
      expect(pendingChanges[0].credit_amount).toBe("1000.00");
      expect(pendingChanges[0].charge_amount).toBe("500.00");
      expect(pendingChanges[0].reason).toBe(upgradeReason);
      expect(pendingChanges[0].order_id).toBe(upgradeOrderId);

      const unchangedResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      expect((unchangedResponse.subscription as { plan: { name: string } }).plan.name).toBe(
        starterName,
      );

      const upgradeOrderResponse = await apiRequest(
        houseApi,
        "GET",
        `/house/orders/${upgradeOrderId}`,
      );
      const upgradeOrder = upgradeOrderResponse.order as {
        id: number;
        order_type: string;
        status: string;
        total: string;
      };
      expect(upgradeOrder.order_type).toBe("plan_change");
      expect(upgradeOrder.status).toBe("pending_payment");
      expect(upgradeOrder.total).toBe("500.00");

      const upgradeSubmit = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${upgradeOrder.id}/payments`,
        {
          payment_method_id: method.id,
          amount: upgradeOrder.total,
          sender_number: "01712345678",
          transaction_id: upgradeTransactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const upgradePayment = upgradeSubmit.payment as { id: number };
      await apiRequest(adminApi, "POST", `/admin/payments/${upgradePayment.id}/approve`);

      const upgradedResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      const upgraded = upgradedResponse.subscription as {
        id: number;
        status: string;
        plan: { name: string };
        end_date: string;
      };
      expect(upgraded.id).toBe(activated.id);
      expect(upgraded.status).toBe("active");
      expect(upgraded.plan.name).toBe(professionalName);

      await page.goto("/billing/plan-change");
      const upgradedMain = page.getByRole("main");
      await expect(upgradedMain.getByText("Pending upgrade", { exact: true })).toHaveCount(0);
      await expect(upgradedMain.getByText("Plan-change history", { exact: true })).toBeVisible();
      await expect(upgradedMain.getByText(`${starterName} → ${professionalName}`)).toBeVisible();
      await expect(upgradedMain.getByText(upgradeReason)).toBeVisible();
      await expect(upgradedMain.getByText("Applied", { exact: true })).toBeVisible();

      await page.goto("/billing/plan-change?direction=downgrade");
      const downgradeMain = page.getByRole("main");
      await downgradeMain.getByLabel("Target plan").selectOption(String(starterPlan.id));
      await downgradeMain.getByLabel("Reason (optional)").fill(downgradeReason);
      await downgradeMain.getByRole("button", { name: "Preview", exact: true }).click();

      await expect(
        downgradeMain.locator("dl").getByText("Downgrade", { exact: true }),
      ).toBeVisible();
      await expect(
        downgradeMain.getByText("The target plan limits max_employees below 50."),
      ).toBeVisible();
      await expect(downgradeMain.getByText("Live usage is not tracked; current usage cannot be compared.")).toBeVisible();

      await downgradeMain.getByRole("button", { name: "Schedule downgrade" }).click();
      await expect(
        downgradeMain.getByText("Downgrade scheduled for the effective date."),
      ).toBeVisible();
      await expect(
        downgradeMain.getByText("Scheduled downgrade", { exact: true }),
      ).toBeVisible();
      await expect(
        downgradeMain.getByText(`Reason: ${downgradeReason}`).first(),
      ).toBeVisible();
      await expect(
        downgradeMain.getByRole("button", { name: "Cancel scheduled downgrade" }),
      ).toBeVisible();

      const stillProfessionalResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      expect(
        (stillProfessionalResponse.subscription as { plan: { name: string } }).plan.name,
      ).toBe(professionalName);

      const scheduledChangesResponse = await apiRequest(
        houseApi,
        "GET",
        `/house/subscriptions/${activated.id}/plan-changes`,
      );
      const scheduledChanges = scheduledChangesResponse.plan_changes as Array<{
        change_type: string;
        status: string;
        effective_date: string | null;
      }>;
      const scheduled = scheduledChanges.find(
        (change) => change.change_type === "downgrade" && change.status === "scheduled",
      );
      expect(scheduled).toBeTruthy();
      expect(scheduled?.effective_date).toBeTruthy();

      await downgradeMain.getByLabel("Cancellation reason (optional)").fill(cancelReason);
      await downgradeMain.getByRole("button", { name: "Cancel scheduled downgrade" }).click();
      await expect(
        downgradeMain.getByText("Scheduled downgrade cancelled. Your current plan remains active."),
      ).toBeVisible();
      await expect(
        downgradeMain.getByRole("button", { name: "Cancel scheduled downgrade" }),
      ).toHaveCount(0);
      await expect(downgradeMain.getByText("Cancelled", { exact: true })).toBeVisible();

      const afterCancelResponse = await apiRequest(houseApi, "GET", "/house/subscription");
      expect((afterCancelResponse.subscription as { plan: { name: string } }).plan.name).toBe(
        professionalName,
      );

      const cancelledChangesResponse = await apiRequest(
        houseApi,
        "GET",
        `/house/subscriptions/${activated.id}/plan-changes`,
      );
      const cancelledChanges = cancelledChangesResponse.plan_changes as Array<{
        change_type: string;
        status: string;
      }>;
      expect(
        cancelledChanges.some(
          (change) => change.change_type === "downgrade" && change.status === "cancelled",
        ),
      ).toBe(true);

      await page.goto("/billing/history");
      const historyMain = page.getByRole("main");
      await expect(historyMain.getByText("Plan Changes", { exact: true })).toBeVisible();
      await expect(historyMain.getByRole("link", { name: "Manage plan" })).toBeVisible();
      await expect(historyMain.getByText(`${starterName} → ${professionalName}`)).toBeVisible();
      await expect(historyMain.getByText(`${professionalName} → ${starterName}`)).toBeVisible();
      await expect(historyMain.getByText(`Reason: ${upgradeReason}`)).toBeVisible();
      await expect(historyMain.getByText(`Reason: ${downgradeReason}`)).toBeVisible();
      await expect(historyMain.getByText("Applied", { exact: true })).toBeVisible();
      await expect(historyMain.getByText("Cancelled", { exact: true })).toBeVisible();
    } finally {
      if (methodId !== null && adminApi !== null) {
        await apiRequest(adminApi, "PATCH", `/admin/payment-methods/${methodId}`, {
          is_active: false,
        }).catch(() => {});
      }

      if (professionalPlanId !== null && adminApi !== null) {
        await apiRequest(adminApi, "DELETE", `/admin/plans/${professionalPlanId}`).catch(() => {});
      }

      if (starterPlanId !== null && adminApi !== null) {
        await apiRequest(adminApi, "DELETE", `/admin/plans/${starterPlanId}`).catch(() => {});
      }

      await houseApi?.dispose();
      await adminApi?.dispose();
    }
  });
});
