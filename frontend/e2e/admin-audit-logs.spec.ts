import { expect, test } from "@playwright/test";

test("audit log route is an application route, not a Next.js 404 route", async ({
  page,
}) => {
  await page.goto("/admin/audit-logs");
  await expect(page).not.toHaveURL(/404/);
  await expect(page.locator("body")).not.toContainText("This page could not be found");
});
