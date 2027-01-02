import { expect, test } from "@playwright/test";

test("member management routes are application routes, not Next.js 404 routes", async ({
  page,
}) => {
  for (const path of [
    "/admin/members",
    "/admin/members/example",
    "/admin/houses/example/members/assign",
    "/admin/houses/example/members/example/access",
  ]) {
    await page.goto(path);
    await expect(page).not.toHaveURL(/404/);
    await expect(page.locator("body")).not.toContainText("This page could not be found");
  }
});
