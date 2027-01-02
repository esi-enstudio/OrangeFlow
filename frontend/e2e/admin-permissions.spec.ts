import { expect, test } from "@playwright/test";

test("permission catalog routes are application routes, not Next.js 404 routes", async ({
  page,
}) => {
  for (const path of [
    "/admin/permissions",
    "/admin/permissions/create",
    "/admin/permissions/example",
    "/admin/permissions/example/edit",
  ]) {
    await page.goto(path);
    await expect(page).not.toHaveURL(/404/);
    await expect(page.locator("body")).not.toContainText("This page could not be found");
  }
});
