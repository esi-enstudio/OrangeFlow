import { expect, request as playwrightRequest, test, type Page } from "@playwright/test";
import { apiRequest, apiUrl } from "./support/api";

const superAdminEmail = process.env.E2E_SUPER_ADMIN_EMAIL;
const superAdminPassword = process.env.E2E_SUPER_ADMIN_PASSWORD;

async function browserApiContext(page: Page) {
  return playwrightRequest.newContext({
    baseURL: apiUrl,
    storageState: {
      cookies: await page.context().cookies(),
      origins: [],
    },
  });
}

test.describe("Admin users create modal", () => {
  test.skip(
    !superAdminEmail || !superAdminPassword,
    "Set E2E super admin credentials to run the user modal flow.",
  );

  test("Create and edit user forms open in a modal and create a user", async ({ page }) => {
    const stamp = Date.now();
    const name = `E2E Modal User ${stamp}`;
    const updatedName = `${name} Updated`;
    const email = `e2e-modal-${stamp}@example.test`;
    const password = "E2eTestPass!234";
    let adminApi: Awaited<ReturnType<typeof playwrightRequest.newContext>> | null = null;

    try {
      await page.goto("/login");
      await page.getByLabel("Email or phone number").fill(superAdminEmail!);
      await page.getByLabel("Password", { exact: true }).fill(superAdminPassword!);
      await page.getByRole("button", { name: "Sign in" }).click();
      await expect(page).toHaveURL(/\/dashboard/);

      adminApi = await browserApiContext(page);

      await page.goto("/admin/users");
      const main = page.getByRole("main");
      await expect(main.getByRole("heading", { name: "Users", exact: true, level: 1 })).toBeVisible();
      await expect(main.getByRole("dialog")).toHaveCount(0);

      await main.getByRole("button", { name: "Create user" }).click();
      const createDialog = main.getByRole("dialog", { name: "Create user" });
      await expect(createDialog).toBeVisible();
      await expect(createDialog.getByLabel("Name")).toBeFocused();

      await page.keyboard.press("Escape");
      await expect(createDialog).toHaveCount(0);

      await main.getByRole("button", { name: "Create user" }).click();
      await expect(createDialog).toBeVisible();

      await createDialog.getByLabel("Name").fill(name);
      await createDialog.getByLabel("Email").fill(email);
      await createDialog.getByLabel("Phone").fill("01712345678");
      await createDialog.locator("#new-user-password").fill(password);
      await createDialog.locator("#new-user-password-confirmation").fill(password);

      const houseSelect = createDialog.getByLabel("House", { exact: true });
      await expect(houseSelect.locator("option", { hasText: "Patwary Telecom" })).toHaveCount(1);
      await houseSelect.selectOption({ label: "Patwary Telecom" });
      const roleSelect = createDialog.getByLabel("Role", { exact: true });
      await expect(roleSelect.locator("option", { hasText: "member" })).toHaveCount(1);
      await roleSelect.selectOption({ label: "member" });

      await createDialog.getByRole("button", { name: "Create user" }).click();

      await expect(createDialog).toHaveCount(0);
      await expect(main.getByText(`${name} was created.`)).toBeVisible();
      const row = main.locator("tr", { hasText: email });
      await expect(row).toBeVisible();
      await expect(row.getByText(name)).toBeVisible();
      await expect(row.getByText("Patwary Telecom", { exact: true })).toBeVisible();

      await row.getByRole("button", { name: "Edit" }).click();
      const editDialog = main.getByRole("dialog", { name: `Edit ${name}` });
      await expect(editDialog).toBeVisible();
      await expect(editDialog.getByLabel("Name")).toHaveValue(name);

      await editDialog.getByLabel("Name").fill(updatedName);
      await editDialog.getByRole("button", { name: "Save changes" }).click();
      await expect(editDialog).toHaveCount(0);
      await expect(main.getByText(`${updatedName} was updated.`)).toBeVisible();
      await expect(main.locator("tr", { hasText: email }).getByText(updatedName)).toBeVisible();
    } finally {
      if (adminApi !== null) {
        const usersResponse = await apiRequest(adminApi, "GET", "/admin/users").catch(() => null);
        const users = Array.isArray(usersResponse?.users)
          ? (usersResponse!.users as Array<{ id: number; email: string }>)
          : [];
        const created = users.find((entry) => entry.email === email);

        if (created) {
          await apiRequest(adminApi, "DELETE", `/admin/users/${created.id}`).catch(() => {});
        }
      }

      await adminApi?.dispose();
    }
  });
});

test("shows user creation failures inside the dialog", async ({ page }) => {
  await page.context().addCookies([
    {
      name: "XSRF-TOKEN",
      value: "e2e-csrf-token",
      url: "http://localhost:3000",
      sameSite: "Lax",
    },
  ]);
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
  await page.route("**/api/admin/users", (route) =>
    route.fulfill({
      json: route.request().method() === "GET"
        ? { users: [] }
        : { message: "Unable to create this user." },
      status: route.request().method() === "GET" ? 200 : 500,
    }),
  );
  await page.route("**/api/admin/houses/options", (route) =>
    route.fulfill({ json: { houses: [] } }),
  );
  await page.route("**/sanctum/csrf-cookie", (route) =>
    route.fulfill({ status: 204 }),
  );

  await page.goto("/admin/users");

  const main = page.getByRole("main");
  await expect(main.getByRole("heading", { name: "Users", exact: true, level: 1 })).toBeVisible();
  await main.getByRole("button", { name: "Create user" }).first().click();

  const dialog = main.getByRole("dialog", { name: "Create user" });
  await dialog.getByLabel("Name").fill("Failed User");
  await dialog.getByLabel("Email").fill("failed-user@example.test");
  await dialog.locator("#new-user-password").fill("TestPass123");
  await dialog.locator("#new-user-password-confirmation").fill("TestPass123");
  await dialog.getByRole("button", { name: "Create user" }).click();

  await expect(dialog.getByRole("alert")).toHaveText("Unable to create this user.");
  await expect(dialog).toBeVisible();
});
