import { expect, test } from "@playwright/test";
import { apiUrl, frontendOrigin } from "./support/api";

test("password reset forms submit the email and token to the API", async ({
  page,
}) => {
  const resetRequests: Array<{
    endpoint: string;
    body: Record<string, string>;
    hasCsrf: boolean;
  }> = [];
  const corsHeaders = {
    "Access-Control-Allow-Origin": frontendOrigin,
    "Access-Control-Allow-Credentials": "true",
    "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
    "Access-Control-Allow-Headers": "Accept, Content-Type, X-XSRF-TOKEN",
  };

  await page.route(`${apiUrl}/api/auth/forgot-password`, async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }

    resetRequests.push({
      endpoint: "forgot-password",
      body: route.request().postDataJSON(),
      hasCsrf: Boolean(route.request().headers()["x-xsrf-token"]),
    });
    await route.fulfill({
      status: 200,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({
        message:
          "If an account exists for that email, a password reset link will be sent.",
      }),
    });
  });
  await page.route(`${apiUrl}/api/auth/reset-password`, async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }

    resetRequests.push({
      endpoint: "reset-password",
      body: route.request().postDataJSON(),
      hasCsrf: Boolean(route.request().headers()["x-xsrf-token"]),
    });
    await route.fulfill({
      status: 200,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({ message: "Password updated." }),
    });
  });

  await page.goto("/password-reset");
  await page.getByLabel("Email address").fill("member@example.test");
  await page.getByRole("button", { name: "Send reset link" }).click();
  await expect(
    page.getByRole("heading", { name: "Check your email" }),
  ).toBeVisible();

  await page.goto(
    "/password-reset?token=reset-token-123&email=member%40example.test",
  );
  await page.getByLabel("New password").fill("New-Password-456");
  await page.getByLabel("Confirm password").fill("New-Password-456");
  await page.getByRole("button", { name: "Save new password" }).click();
  await expect(
    page.getByRole("heading", { name: "Password updated" }),
  ).toBeVisible();

  expect(resetRequests).toEqual([
    {
      endpoint: "forgot-password",
      body: { email: "member@example.test" },
      hasCsrf: true,
    },
    {
      endpoint: "reset-password",
      body: {
        email: "member@example.test",
        token: "reset-token-123",
        password: "New-Password-456",
        password_confirmation: "New-Password-456",
      },
      hasCsrf: true,
    },
  ]);
});

test("password reset request displays API failures", async ({ page }) => {
  const corsHeaders = {
    "Access-Control-Allow-Origin": frontendOrigin,
    "Access-Control-Allow-Credentials": "true",
  };

  await page.route(`${apiUrl}/api/auth/forgot-password`, async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({
        status: 204,
        headers: {
          ...corsHeaders,
          "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
          "Access-Control-Allow-Headers": "Accept, Content-Type, X-XSRF-TOKEN",
        },
      });
      return;
    }

    await route.fulfill({
      status: 503,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({ message: "Reset email delivery is unavailable." }),
    });
  });

  await page.goto("/password-reset");
  await page.getByLabel("Email address").fill("member@example.test");
  await page.getByRole("button", { name: "Send reset link" }).click();

  await expect(page.locator('p[role="alert"]')).toHaveText(
    "Reset email delivery is unavailable.",
  );
  await expect(
    page.getByRole("heading", { name: "Forgot your password?" }),
  ).toBeVisible();
});
