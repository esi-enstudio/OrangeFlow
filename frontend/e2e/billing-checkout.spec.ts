import {
  expect,
  request as playwrightRequest,
  test,
  type APIRequestContext,
} from "@playwright/test";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const houseAdminEmail = process.env.E2E_HOUSE_ADMIN_EMAIL;
const houseAdminPassword = process.env.E2E_HOUSE_ADMIN_PASSWORD;
const apiUrl = (process.env.E2E_API_URL ?? "http://localhost:8002").replace(/\/$/, "");
const frontendOrigin = (process.env.E2E_BASE_URL ?? "http://localhost:3000").replace(
  /\/$/,
  "",
);

async function csrfHeaders(api: APIRequestContext): Promise<Record<string, string>> {
  const csrfResponse = await api.get("/sanctum/csrf-cookie", {
    headers: { Origin: frontendOrigin },
  });
  expect(csrfResponse.ok()).toBeTruthy();

  const state = await api.storageState();
  const cookie = state.cookies.find((entry) => entry.name === "XSRF-TOKEN");
  expect(cookie).toBeTruthy();

  return {
    Accept: "application/json",
    Origin: frontendOrigin,
    Referer: `${frontendOrigin}/`,
    "X-XSRF-TOKEN": decodeURIComponent(cookie!.value),
  };
}

async function adminRequest(
  api: APIRequestContext,
  method: "GET" | "POST" | "PATCH" | "PUT" | "DELETE",
  path: string,
  data?: unknown,
): Promise<Record<string, unknown>> {
  const response = await api.fetch(`/api${path}`, {
    method,
    headers: await csrfHeaders(api),
    ...(data === undefined ? {} : { data }),
  });

  if (!response.ok()) {
    throw new Error(
      `${method} /api${path} failed with ${response.status()}: ${await response.text()}`,
    );
  }

  return response.status() === 204
    ? {}
    : ((await response.json()) as Record<string, unknown>);
}

test.describe("PRD-02 Plan selection and checkout", () => {
  test.skip(
    !superAdminEmail ||
      !superAdminPassword ||
      !houseAdminEmail ||
      !houseAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL, E2E_SUPER_ADMIN_PASSWORD, E2E_HOUSE_ADMIN_EMAIL, and E2E_HOUSE_ADMIN_PASSWORD to run the House Admin checkout flow.",
  );

  test("House Admin compares plans, applies coupons, confirms checkout, and handles validation and duplicate errors", async ({
    page,
  }) => {
    const stamp = Date.now();
    const featureName = `E2E Checkout Feature ${stamp}`;
    const featureSlug = `e2e-checkout-feature-${stamp}`;
    const starterPlanName = `E2E Starter ${stamp}`;
    const starterPlanSlug = `e2e-starter-${stamp}`;
    const professionalPlanName = `E2E Professional ${stamp}`;
    const professionalPlanSlug = `e2e-professional-${stamp}`;
    const couponCode = `E2E${stamp}`;
    const createdPlanIds: number[] = [];
    const createdCouponIds: number[] = [];

    const api = await playwrightRequest.newContext({ baseURL: apiUrl });

    try {
      await adminRequest(api, "POST", "/auth/login", {
        email: superAdminEmail,
        password: superAdminPassword,
      });

      const featureResponse = await adminRequest(api, "POST", "/admin/features", {
        name: featureName,
        slug: featureSlug,
        sort_order: 1,
      });
      const feature = featureResponse.feature as { id: number };

      const starterPlanResponse = await adminRequest(api, "POST", "/admin/plans", {
        name: starterPlanName,
        slug: starterPlanSlug,
        description: "Entry level plan created for E2E checkout coverage",
        display_order: 1,
        is_popular: false,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "500.00",
            discount: "0.00",
            duration_days: 30,
          },
          {
            billing_cycle: "yearly",
            price: "5000.00",
            discount: "500.00",
            duration_days: 365,
          },
        ],
        feature_ids: [],
        limits: {
          max_employees: 10,
          max_users: 2,
        },
      });
      const starterPlan = starterPlanResponse.plan as { id: number };
      createdPlanIds.push(starterPlan.id);

      const professionalPlanResponse = await adminRequest(api, "POST", "/admin/plans", {
        name: professionalPlanName,
        slug: professionalPlanSlug,
        description: "Growing house plan created for E2E checkout coverage",
        display_order: 2,
        is_popular: true,
        is_active: true,
        prices: [
          {
            billing_cycle: "monthly",
            price: "1000.00",
            discount: "100.00",
            duration_days: 30,
          },
          {
            billing_cycle: "yearly",
            price: "10000.00",
            discount: "1000.00",
            duration_days: 365,
          },
        ],
        feature_ids: [feature.id],
        limits: {
          max_employees: 100,
          max_users: 20,
          max_warehouses: 5,
        },
      });
      const professionalPlan = professionalPlanResponse.plan as { id: number };
      createdPlanIds.push(professionalPlan.id);

      const couponResponse = await adminRequest(api, "POST", "/admin/coupons", {
        code: couponCode,
        description: "E2E fixed checkout coupon",
        discount_type: "fixed",
        discount_value: "100",
        is_active: true,
      });
      const coupon = couponResponse.coupon as { id: number };
      createdCouponIds.push(coupon.id);

      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(houseAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(houseAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      await page.goto("/billing/plans");
      await expect(page.getByRole("heading", { name: "Plans & billing" })).toBeVisible();
      const plansMain = page.getByRole("main");

      const cycleGroup = plansMain.getByRole("group", { name: "Billing cycle" });
      const starterCard = plansMain.locator("article", {
        has: page.getByRole("heading", { name: starterPlanName }),
      });
      const professionalCard = plansMain.locator("article", {
        has: page.getByRole("heading", { name: professionalPlanName }),
      });
      const comparisonTable = plansMain.getByRole("table");

      await expect(starterCard).toBeVisible();
      await expect(professionalCard).toBeVisible();
      await expect(comparisonTable).toBeVisible();
      await expect(comparisonTable).toContainText(starterPlanName);
      await expect(comparisonTable).toContainText(professionalPlanName);
      await expect(comparisonTable).toContainText(featureName);
      await expect(comparisonTable).toContainText("Max warehouses");
      await expect(comparisonTable).toContainText("Save ৳100");

      await expect(cycleGroup.getByRole("button", { name: "Monthly" })).toHaveAttribute(
        "aria-pressed",
        "true",
      );
      await expect(professionalCard.getByText("৳900", { exact: true })).toBeVisible();
      await expect(professionalCard.getByText("৳1,000", { exact: true })).toBeVisible();
      await expect(starterCard).toContainText("Discount: None");

      await cycleGroup.getByRole("button", { name: "Yearly" }).click();
      await expect(cycleGroup.getByRole("button", { name: "Yearly" })).toHaveAttribute(
        "aria-pressed",
        "true",
      );
      await expect(professionalCard.getByText("৳9,000", { exact: true })).toBeVisible();
      await expect(professionalCard.getByText("৳10,000", { exact: true })).toBeVisible();
      await expect(comparisonTable).toContainText("Save ৳1,000");

      await cycleGroup.getByRole("button", { name: "Monthly" }).click();
      await expect(professionalCard.getByText("৳900", { exact: true })).toBeVisible();

      await professionalCard.getByRole("link", { name: "Select plan" }).click();
      await expect(page).toHaveURL(
        new RegExp(`/billing/checkout\\?plan=${professionalPlan.id}&cycle=monthly`),
      );
      const checkoutMain = page.getByRole("main");
      await expect(
        checkoutMain.getByRole("heading", { name: "Checkout summary" }),
      ).toBeVisible();
      await expect(
        checkoutMain.getByRole("heading", { name: professionalPlanName, level: 2 }),
      ).toBeVisible();
      await expect(checkoutMain.getByText("৳1,000", { exact: true })).toBeVisible();
      await expect(checkoutMain.getByText("৳100", { exact: true })).toBeVisible();
      await expect(checkoutMain.getByText("৳900", { exact: true })).toBeVisible();

      const couponInput = checkoutMain.getByLabel("Coupon code");
      await couponInput.fill("NOTACOUPON");
      await checkoutMain.getByRole("button", { name: "Apply" }).click();
      await expect(
        checkoutMain.getByText("The coupon code is invalid."),
      ).toBeVisible();
      await expect(checkoutMain.getByText("৳900", { exact: true })).toBeVisible();

      await couponInput.fill(couponCode.toLowerCase());
      await checkoutMain.getByRole("button", { name: "Apply" }).click();
      await expect(couponInput).toHaveValue(couponCode);
      await expect(
        checkoutMain.getByText(new RegExp(`Coupon ${couponCode} applied`)),
      ).toBeVisible();
      await expect(
        checkoutMain.getByText(`Plan ৳100 + coupon ${couponCode}`),
      ).toBeVisible();
      await expect(checkoutMain.getByText("৳800", { exact: true })).toBeVisible();

      const confirmPath = "**/api/house/checkout/confirm";
      await page.route(confirmPath, async (route) => {
        if (route.request().method() === "POST") {
          await route.fulfill({
            status: 422,
            contentType: "application/json",
            body: JSON.stringify({
              message: "The coupon code has expired.",
              errors: {
                coupon_code: ["The coupon code has expired."],
              },
            }),
          });
          return;
        }

        await route.continue();
      });

      await checkoutMain.getByRole("button", { name: "Confirm checkout" }).click();
      await expect(
        checkoutMain.getByText("The coupon code has expired."),
      ).toBeVisible();
      await expect(
        checkoutMain.getByText(new RegExp(`Coupon ${couponCode} applied`)),
      ).toHaveCount(0);
      await expect(couponInput).toHaveValue("");
      await expect(checkoutMain.getByText("৳900", { exact: true })).toBeVisible();
      await expect(
        checkoutMain.getByRole("button", { name: "Confirm checkout" }),
      ).toBeEnabled();
      await page.unroute(confirmPath);

      await couponInput.fill(couponCode);
      await checkoutMain.getByRole("button", { name: "Apply" }).click();
      await expect(
        checkoutMain.getByText(new RegExp(`Coupon ${couponCode} applied`)),
      ).toBeVisible();
      await expect(checkoutMain.getByText("৳800", { exact: true })).toBeVisible();

      await checkoutMain.getByRole("button", { name: "Confirm checkout" }).click();
      const confirmationMain = page.getByRole("main");
      await expect(
        confirmationMain.getByRole("heading", { name: "Checkout confirmed" }),
      ).toBeVisible();
      await expect(
        confirmationMain.getByText(/^SO-\d{8}-[A-Z0-9]{8}$/),
      ).toBeVisible();
      await expect(confirmationMain.getByText("Payment awaiting")).toBeVisible();
      await expect(confirmationMain.getByText("৳800", { exact: true })).toBeVisible();
      await expect(
        confirmationMain.getByRole("link", { name: /Continue to payment/ }),
      ).toBeVisible();

      await page.goto(
        `/billing/checkout?plan=${professionalPlan.id}&cycle=monthly`,
      );
      const duplicateMain = page.getByRole("main");
      await expect(
        duplicateMain.getByRole("heading", { name: "Checkout summary" }),
      ).toBeVisible();
      await expect(
        duplicateMain.getByRole("button", { name: "Confirm checkout" }),
      ).toBeEnabled();
      await duplicateMain.getByRole("button", { name: "Confirm checkout" }).click();
      await expect(
        duplicateMain.getByText("A pending checkout already exists for this House."),
      ).toBeVisible();
      await expect(
        duplicateMain.getByRole("heading", { name: "Checkout confirmed" }),
      ).toHaveCount(0);

      await page.goto("/billing/checkout");
      const invalidLinkMain = page.getByRole("main");
      await expect(
        invalidLinkMain.getByText(
          "Choose a plan and billing cycle before continuing to checkout.",
        ),
      ).toBeVisible();
      await expect(
        invalidLinkMain.getByRole("link", { name: "Choose a plan" }),
      ).toBeVisible();
    } finally {
      for (const planId of createdPlanIds) {
        await adminRequest(api, "DELETE", `/admin/plans/${planId}`).catch(() => {});
      }

      for (const couponId of createdCouponIds) {
        await adminRequest(api, "PATCH", `/admin/coupons/${couponId}`, {
          is_active: false,
        }).catch(() => {});
      }

      await api.dispose();
    }
  });
});
