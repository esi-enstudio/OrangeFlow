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

test.describe("PRD-05 Payment verification", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the payment verification flow.",
  );

  test("Super Admin reviews, approves, and rejects manual payments with proof and audit-safe decisions", async ({
    page,
  }) => {
    const stamp = Date.now();
    const planName = `E2E Verify Plan ${stamp}`;
    const planSlug = `e2e-verify-plan-${stamp}`;
    const methodName = `E2E Verify bKash ${stamp}`;
    const approveTransactionId = `E2E-APPROVE-${stamp}`;
    const rejectTransactionId = `E2E-REJECT-${stamp}`;
    let createdPlanId: number | null = null;
    let createdMethodId: number | null = null;
    let adminApi: Awaited<ReturnType<typeof browserApiContext>> | null = null;
    let houseApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(superAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      adminApi = await browserApiContext(page);

      const authResponse = await apiRequest(adminApi, "GET", "/auth/user");
      const superAdmin = authResponse.user as { name: string };

      const planResponse = await apiRequest(adminApi, "POST", "/admin/plans", {
        name: planName,
        slug: planSlug,
        description: "Plan created for E2E payment verification coverage",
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

      houseApi = await playwrightRequest.newContext({ baseURL: apiUrl });
      await apiLogin(houseApi, houseAdminEmail!, houseAdminPassword!);

      const orderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const approveOrder = orderResponse.order as {
        id: number;
        total: string;
        order_number: string;
      };

      const submitResponse = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${approveOrder.id}/payments`,
        {
          payment_method_id: method.id,
          amount: approveOrder.total,
          sender_number: "01712345678",
          transaction_id: approveTransactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const approvePayment = submitResponse.payment as { id: number };
      const approveDetail = await apiRequest(
        adminApi,
        "GET",
        `/admin/payments/${approvePayment.id}`,
      );
      const approvePaymentDetail = approveDetail.payment as {
        house: { name: string | null; code: string | null };
      };

      await page.goto("/admin/payments");
      await expect(
        page.getByRole("heading", { name: "Payment verification", exact: true }),
      ).toBeVisible();

      const adminMain = page.getByRole("main");
      for (const label of [
        "Total payments",
        "Pending",
        "Approved",
        "Rejected",
        "Total collected",
      ]) {
        await expect(adminMain.getByText(label, { exact: true }).first()).toBeVisible();
      }

      const approveRow = adminMain.locator("tr", { hasText: approveTransactionId });
      await expect(approveRow).toBeVisible();
      await expect(approveRow).toContainText(approveOrder.order_number);
      if (approvePaymentDetail.house.name) {
        await expect(approveRow).toContainText(approvePaymentDetail.house.name);
      }
      await approveRow.getByRole("button", { name: "Review" }).click();

      await expect(
        adminMain.getByRole("heading", { name: `Review payment #${approvePayment.id}` }),
      ).toBeVisible();
      const detailsSection = adminMain.locator('section[aria-label="Payment details"]');
      const houseSection = adminMain.locator('section[aria-label="House information"]');
      const orderSection = adminMain.locator('section[aria-label="Order information"]');
      const methodSection = adminMain.locator('section[aria-label="Payment method"]');
      await expect(detailsSection.getByText(approveTransactionId)).toBeVisible();
      await expect(detailsSection.getByText("01712345678")).toBeVisible();
      await expect(orderSection.getByText(planName)).toBeVisible();
      await expect(methodSection.getByText(methodName)).toBeVisible();
      if (approvePaymentDetail.house.name) {
        await expect(houseSection.getByText(approvePaymentDetail.house.name)).toBeVisible();
      }
      if (approvePaymentDetail.house.code) {
        await expect(houseSection.getByText(approvePaymentDetail.house.code)).toBeVisible();
      }

      await adminMain.getByRole("button", { name: "View screenshot" }).click();
      await expect(
        adminMain.getByRole("img", {
          name: `Payment proof for transaction ${approveTransactionId}`,
        }),
      ).toBeVisible();
      await adminMain.getByRole("button", { name: "Hide screenshot" }).click();

      await adminMain.getByRole("button", { name: "Approve payment" }).click();
      await expect(
        adminMain.getByText(
          `Payment approved for order ${approveOrder.order_number}. The order is marked paid.`,
        ),
      ).toBeVisible();
      await expect(adminMain.getByText("Verified by")).toBeVisible();
      await expect(adminMain.getByText(superAdmin.name)).toBeVisible();
      await expect(orderSection.getByText("Paid", { exact: true })).toBeVisible();
      await expect(
        adminMain.getByText(
          "This payment is already approved. Verified payments cannot be edited or deleted.",
        ),
      ).toBeVisible();
      await expect(
        adminMain.getByRole("button", { name: "Approve payment" }),
      ).toHaveCount(0);

      const approvedDetailResponse = await apiRequest(
        adminApi,
        "GET",
        `/admin/payments/${approvePayment.id}`,
      );
      const approvedPayment = approvedDetailResponse.payment as {
        status: string;
        verified_by: { name: string } | null;
        order: { status: string } | null;
      };
      expect(approvedPayment.status).toBe("approved");
      expect(approvedPayment.verified_by?.name).toBe(superAdmin.name);
      expect(approvedPayment.order?.status).toBe("paid");

      const invoicesResponse = await apiRequest(adminApi, "GET", "/admin/invoices");
      const invoices = invoicesResponse.invoices as Array<{
        order_id: number | null;
        transaction_id: string | null;
      }>;
      expect(
        invoices.some(
          (invoice) =>
            invoice.order_id === approveOrder.id &&
            invoice.transaction_id === approveTransactionId,
        ),
      ).toBe(true);

      const duplicateApprove = await rawApiRequest(
        adminApi,
        "POST",
        `/admin/payments/${approvePayment.id}/approve`,
      );
      expect(duplicateApprove.status()).toBe(409);
      expect(((await duplicateApprove.json()) as { message: string }).message).toBe(
        "This payment has already been approved.",
      );

      const secondOrderResponse = await apiRequest(houseApi, "POST", "/house/checkout/confirm", {
        plan_id: plan.id,
        billing_cycle: "monthly",
      });
      const rejectOrder = secondOrderResponse.order as {
        id: number;
        total: string;
        order_number: string;
      };
      const secondSubmitResponse = await multipartApiRequest(
        houseApi,
        "POST",
        `/house/orders/${rejectOrder.id}/payments`,
        {
          payment_method_id: method.id,
          amount: rejectOrder.total,
          sender_number: "01712345678",
          transaction_id: rejectTransactionId,
          payment_date: new Date().toISOString().slice(0, 10),
          screenshot: {
            name: "payment-proof.png",
            mimeType: "image/png",
            buffer: proofBuffer,
          },
        },
      );
      const rejectPayment = secondSubmitResponse.payment as { id: number };

      await page.goto("/admin/payments");
      const rejectRow = page
        .getByRole("main")
        .locator("tr", { hasText: rejectTransactionId });
      await expect(rejectRow).toBeVisible();
      await rejectRow.getByRole("button", { name: "Review" }).click();

      const rejectMain = page.getByRole("main");
      await expect(
        rejectMain.getByRole("heading", { name: `Review payment #${rejectPayment.id}` }),
      ).toBeVisible();
      await rejectMain.getByRole("button", { name: "Reject payment" }).click();
      await expect(rejectMain.locator("#admin-rejection-reason-error")).toHaveText(
        "Enter a rejection reason.",
      );

      await rejectMain
        .locator("#admin-rejection-reason")
        .fill("Transaction reference is invalid");
      await rejectMain.getByRole("button", { name: "Reject payment" }).click();
      await expect(
        rejectMain.getByText(`Payment rejected for order ${rejectOrder.order_number}.`),
      ).toBeVisible();
      await expect(rejectMain.getByText("Rejection reason")).toBeVisible();
      await expect(
        rejectMain.getByRole("note").getByText("Transaction reference is invalid"),
      ).toBeVisible();
      await expect(
        rejectMain.getByText(
          "This payment is already rejected. Verified payments cannot be edited or deleted.",
        ),
      ).toBeVisible();

      const houseHistory = await apiRequest(houseApi, "GET", "/house/payments");
      const rejected = (
        houseHistory.payments as Array<{
          id: number;
          status: string;
          rejection_reason: string | null;
          order: { status: string } | null;
        }>
      ).find((payment) => payment.id === rejectPayment.id);
      expect(rejected).toBeTruthy();
      expect(rejected!.status).toBe("rejected");
      expect(rejected!.rejection_reason).toBe("Transaction reference is invalid");
      expect(rejected!.order?.status).toBe("payment_submitted");

      const duplicateReject = await rawApiRequest(
        adminApi,
        "POST",
        `/admin/payments/${rejectPayment.id}/reject`,
        { rejection_reason: "Again" },
      );
      expect(duplicateReject.status()).toBe(409);
      expect(((await duplicateReject.json()) as { message: string }).message).toBe(
        "This payment has already been rejected.",
      );
      const approveRejected = await rawApiRequest(
        adminApi,
        "POST",
        `/admin/payments/${rejectPayment.id}/approve`,
      );
      expect(approveRejected.status()).toBe(409);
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
