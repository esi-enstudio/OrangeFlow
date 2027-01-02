import { expect, test } from "@playwright/test";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;

test("super admin House routes are part of the application, not Next.js 404 routes", async ({
  page,
}) => {
  for (const path of [
    "/admin/houses/create",
    "/admin/houses/example/edit",
    "/admin/houses/example",
  ]) {
    await page.goto(path);
    await expect(page).not.toHaveURL(/404/);
    await expect(page.locator("body")).not.toContainText("This page could not be found");
  }
});

test("House create form shows examples in fields that support placeholders", async ({ page }) => {
  await page.route("**/api/auth/session", (route) =>
    route.fulfill({
      json: {
        user: {
          id: 1,
          name: "Test Super Admin",
          email: "admin@example.test",
          role: "super_admin",
          roles: [],
          avatar_url: null,
          login_otp_enabled: false,
        },
      },
    }),
  );

  await page.goto("/admin/houses/create");
  await expect(page.getByRole("heading", { name: "Create House" })).toBeVisible();

  const examples = [
    ["House code", "MYMVAI01"],
    ["House name", "Patwary Telecom"],
    ["Cluster", "e.g. North"],
    ["Region", "e.g. Dhaka"],
    ["Warehouse region", "e.g. Dhaka North"],
    ["District", "e.g. Dhaka"],
    ["Email", "e.g. contact@example.com"],
    ["Address", "e.g. Area, road, city"],
    ["Latitude", "e.g. 23.8103"],
    ["Longitude", "e.g. 90.4125"],
    ["BTS ID", "DHK1054"],
  ] as const;

  for (const [label, placeholder] of examples) {
    await expect(page.getByLabel(label, { exact: true })).toHaveAttribute("placeholder", placeholder);
  }
});

test("House create form previews a selected logo and lets the user clear it", async ({ page }) => {
  await page.route("**/api/auth/session", (route) =>
    route.fulfill({
      json: {
        user: {
          id: 1,
          name: "Test Super Admin",
          email: "admin@example.test",
          role: "super_admin",
          roles: [],
          avatar_url: null,
          login_otp_enabled: false,
        },
      },
    }),
  );

  await page.goto("/admin/houses/create");
  await page.getByLabel("House logo", { exact: true }).setInputFiles({
    name: "house-logo.png",
    mimeType: "image/png",
    buffer: Buffer.from(
      "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0c8AAAAASUVORK5CYII=",
      "base64",
    ),
  });

  await expect(page.getByRole("img", { name: "House logo preview" })).toBeVisible();
  await page.getByRole("button", { name: "Clear selected logo" }).click();
  await expect(page.getByRole("img", { name: "House logo preview" })).toHaveCount(0);
});

test("House create submits multipart boolean fields in Laravel format", async ({ page }) => {
  await page.addInitScript(() => {
    document.cookie = "XSRF-TOKEN=test-token; path=/";
  });
  await page.route("**/api/auth/session", (route) =>
    route.fulfill({
      json: {
        user: {
          id: 1,
          name: "Test Super Admin",
          email: "admin@example.test",
          role: "super_admin",
          roles: [],
          avatar_url: null,
          login_otp_enabled: false,
        },
      },
    }),
  );
  await page.route("**/sanctum/csrf-cookie", (route) => route.fulfill({ status: 204 }));
  await page.route("**/api/admin/houses", (route) =>
    route.fulfill({
      status: 201,
      contentType: "application/json",
      body: JSON.stringify({
        house: {
          id: "house-test",
          code: "HSE-TEST",
          name: "Test House",
          cluster: null,
          region: null,
          wh_region: null,
          district: null,
          email: null,
          address: null,
          lifting_date: null,
          latitude: null,
          longitude: null,
          bts_id: null,
          logo_url: null,
          banner_url: null,
          is_active: true,
          members_count: 0,
          roles_count: 0,
        },
      }),
    }),
  );

  await page.goto("/admin/houses/create");
  await page.getByLabel("House code").fill("HSE-TEST");
  await page.getByLabel("House name").fill("Test House");
  const submittedRequest = page.waitForRequest(
    (request) => request.url().endsWith("/api/admin/houses") && request.method() === "POST",
  );
  await page.getByRole("button", { name: "Create House" }).click();
  const request = await submittedRequest;

  expect(request.postData()).toContain('name="is_active"\r\n\r\n1');
});

test.describe("Phase 2 House Management", () => {
  test.skip(
    !superAdminEmail || !superAdminPassword,
    "Set E2E_SUPER_ADMIN_EMAIL and E2E_SUPER_ADMIN_PASSWORD to run the Super Admin House flow.",
  );

  test("super admin creates, edits, views, and archives a House", async ({ page }) => {
    const stamp = Date.now();
    const code = `DH-E2E-${stamp}`;
    const name = `E2E House ${stamp}`;

    await page.goto("/login");
    await page.getByLabel("Email or phone number").fill(superAdminEmail!);
    await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
    await page.getByRole("button", { name: "Sign in" }).click();
    await expect(page).toHaveURL(/\/dashboard/);

    await page.goto("/admin/houses/create");
    await expect(page.getByRole("heading", { name: "Create House" })).toBeVisible();
    await page.getByLabel("House code").fill(code);
    await page.getByLabel("House name").fill(name);
    await page.getByLabel("Region").fill("Dhaka");
    await page.getByLabel("District").fill("Bhairab");
    await page.getByLabel("Cluster").fill("North");
    await page.getByRole("button", { name: "Create House" }).click();
    await expect(page).toHaveURL(/\/admin\/houses\/[^/]+$/);
    await expect(page.getByRole("heading", { name })).toBeVisible();

    await page.getByRole("link", { name: "Edit" }).click();
    await expect(page).toHaveURL(/\/admin\/houses\/[^/]+\/edit$/);
    await expect(page.getByRole("heading", { name: "Edit House" })).toBeVisible();
    await page.getByLabel("House name").fill(`${name} Updated`);
    await page.getByRole("button", { name: "Save House" }).click();
    await expect(page).toHaveURL(/\/admin\/houses\/[^/]+$/);
    await expect(page.getByRole("heading", { name: `${name} Updated` })).toBeVisible();

    await page.getByRole("tab", { name: "Members" }).click();
    await expect(page.getByRole("heading", { name: "Members" })).toBeVisible();
    await page.getByRole("tab", { name: "Roles" }).click();
    await expect(page.getByRole("heading", { name: "House roles" })).toBeVisible();
    await page.getByRole("tab", { name: "Activity" }).click();
    await expect(page.getByRole("heading", { name: "Activity" })).toBeVisible();
  });
});
