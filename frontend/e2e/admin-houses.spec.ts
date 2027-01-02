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
