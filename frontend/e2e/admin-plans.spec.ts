import { expect, test } from "@playwright/test";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;
const apiUrl = (process.env.E2E_API_URL ?? "http://localhost:8002").replace(/\/$/, "");

test("public pricing API returns only purchasable plans with comparison data", async ({
  request,
}) => {
  const response = await request.get(`${apiUrl}/api/plans`);

  expect(response.ok()).toBeTruthy();

  const body = (await response.json()) as {
    plans: Array<{
      slug: string;
      is_active?: boolean;
      prices: Array<{ billing_cycle: string; final_price: string; version?: number }>;
      features: Array<{ slug: string }>;
      limits: Record<string, number | null>;
    }>;
  };

  expect(Array.isArray(body.plans)).toBeTruthy();

  for (const plan of body.plans) {
    expect(typeof plan.slug).toBe("string");
    expect(plan.is_active).toBeUndefined();
    expect(plan.prices.length).toBeGreaterThan(0);

    for (const price of plan.prices) {
      expect(price.final_price).toMatch(/^\d+\.\d{2}$/);
      expect(price.version).toBeUndefined();
    }

    expect(Array.isArray(plan.features)).toBeTruthy();
    expect(typeof plan.limits).toBe("object");
  }
});

test.describe("PRD-01 Plan & Pricing Management", () => {
  test.skip(
    !superAdminEmail || !superAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL and E2E_SUPER_ADMIN_PASSWORD to run the Super Admin plan flow.",
  );

  test("super admin manages billing cycles, features, limits, versions, deactivation, and archiving", async ({
    page,
    request,
  }) => {
    const stamp = Date.now();
    const featureName = `E2E Feature ${stamp}`;
    const featureSlug = `e2e-feature-${stamp}`;
    const planName = `E2E Plan ${stamp}`;
    const planSlug = `e2e-plan-${stamp}`;

    await page.goto("/login");
    await page.getByLabel("Email or phone number").fill(superAdminEmail!);
    await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
    await page.getByRole("button", { name: "Sign in" }).click();
    await expect(page).toHaveURL(/\/dashboard/);

    await page.goto("/admin/plans");
    await expect(page.getByRole("heading", { name: "Plans & pricing" })).toBeVisible();

    const featureForm = page.locator("form", { has: page.locator("#feature-name") });
    await featureForm.getByLabel("Feature name").fill(featureName);
    await featureForm.getByLabel("Slug").fill(featureSlug);
    await featureForm.getByRole("button", { name: "Add feature" }).click();
    await expect(page.getByText(`Feature “${featureName}” created.`)).toBeVisible();

    const planForm = page.locator("form", { has: page.locator("#plan-name") });
    await planForm.getByLabel("Name", { exact: true }).fill(planName);
    await planForm.getByLabel("Slug", { exact: true }).fill(planSlug);
    await planForm.getByLabel("Description", { exact: true }).fill("End-to-end verification plan");
    await planForm.getByLabel("Display order").fill("7");
    await planForm.getByRole("checkbox", { name: /Popular plan/ }).check();

    await planForm.locator("#price-monthly-price").fill("1000");
    await planForm.locator("#price-monthly-discount").fill("100");
    await planForm.locator("#price-monthly-duration").fill("30");

    await planForm.getByRole("checkbox", { name: "Yearly" }).check();
    await planForm.locator("#price-yearly-price").fill("10000");
    await planForm.locator("#price-yearly-discount").fill("500");
    await planForm.locator("#price-yearly-duration").fill("365");

    await planForm
      .locator("label", { hasText: featureName })
      .locator('input[type="checkbox"]')
      .check();

    await planForm.locator("#limit-max_employees").fill("50");
    await planForm.locator("#limit-max_users").fill("10");
    await planForm.getByRole("button", { name: "Add custom limit" }).click();
    await planForm.locator("#custom-limit-key-0").fill("max_warehouses");
    await planForm.locator("#custom-limit-value-0").fill("3");

    await planForm.getByRole("button", { name: "Create plan" }).click();
    await expect(page.getByText("Plan created.")).toBeVisible();

    const planArticle = page.locator("article", {
      has: page.getByRole("heading", { name: planName }),
    });
    await expect(planArticle).toBeVisible();
    await expect(planArticle.getByText("Active", { exact: true })).toBeVisible();
    await expect(planArticle.getByText("Popular", { exact: true })).toBeVisible();
    await expect(planArticle.getByText("900.00", { exact: true })).toBeVisible();
    await expect(planArticle.getByText("9500.00", { exact: true })).toBeVisible();
    await expect(planArticle.getByText(featureName, { exact: true })).toBeVisible();
    await expect(planArticle.getByText("max_warehouses", { exact: true })).toBeVisible();

    const publicResponse = await request.get(`${apiUrl}/api/plans`);
    expect(publicResponse.ok()).toBeTruthy();
    const publicPlans = (
      (await publicResponse.json()) as {
        plans: Array<{
          slug: string;
          prices: Array<{ billing_cycle: string; final_price: string }>;
          features: Array<{ slug: string }>;
          limits: Record<string, number | null>;
        }>;
      }
    ).plans;
    const publishedPlan = publicPlans.find((plan) => plan.slug === planSlug);

    expect(publishedPlan).toBeTruthy();
    expect(
      publishedPlan!.prices.map((price) => [price.billing_cycle, price.final_price]),
    ).toEqual([
      ["monthly", "900.00"],
      ["yearly", "9500.00"],
    ]);
    expect(publishedPlan!.features.map((feature) => feature.slug)).toContain(featureSlug);
    expect(publishedPlan!.limits.max_employees).toBe(50);
    expect(publishedPlan!.limits.max_warehouses).toBe(3);

    await planArticle.getByRole("button", { name: "Edit" }).click();
    await expect(planForm.getByLabel("Name", { exact: true })).toHaveValue(planName);
    await planForm.locator("#price-monthly-price").fill("1200");
    await planForm.locator("#price-monthly-discount").fill("200");
    await planForm.getByRole("button", { name: "Save changes" }).click();
    await expect(page.getByText("Plan updated.")).toBeVisible();
    await expect(planArticle.getByText(/30 days · v2/)).toBeVisible();
    await expect(planArticle.getByText("1000.00", { exact: true })).toBeVisible();

    const updatedResponse = await request.get(`${apiUrl}/api/plans`);
    const updatedPlans = (
      (await updatedResponse.json()) as {
        plans: Array<{
          slug: string;
          prices: Array<{ billing_cycle: string; final_price: string }>;
        }>;
      }
    ).plans;
    const updatedPlan = updatedPlans.find((plan) => plan.slug === planSlug);
    expect(updatedPlan).toBeTruthy();
    expect(
      updatedPlan!.prices.find((price) => price.billing_cycle === "monthly")?.final_price,
    ).toBe("1000.00");

    await planArticle.getByRole("button", { name: "Deactivate", exact: true }).click();
    await expect(page.getByText(`${planName} deactivated.`)).toBeVisible();
    await expect(planArticle.getByText("Inactive", { exact: true })).toBeVisible();

    const hiddenResponse = await request.get(`${apiUrl}/api/plans`);
    const hiddenPlans = ((await hiddenResponse.json()) as { plans: Array<{ slug: string }> })
      .plans;
    expect(hiddenPlans.some((plan) => plan.slug === planSlug)).toBe(false);

    await planArticle.getByRole("button", { name: "Archive", exact: true }).click();
    await planArticle.getByRole("button", { name: "Confirm archive" }).click();
    await expect(page.getByText(`${planName} archived.`)).toBeVisible();
    await expect(
      page.locator("article", { has: page.getByRole("heading", { name: planName }) }),
    ).toHaveCount(0);
  });
});
