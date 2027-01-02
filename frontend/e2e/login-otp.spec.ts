import { expect, test, type Page } from "@playwright/test";
import { apiUrl, frontendOrigin } from "./support/api";

type VerificationRequest = {
  challenge_id: string;
  code: string;
};

const corsHeaders = {
  "Access-Control-Allow-Origin": frontendOrigin,
  "Access-Control-Allow-Credentials": "true",
  "Access-Control-Allow-Methods": "GET, POST, OPTIONS",
  "Access-Control-Allow-Headers": "Accept, Content-Type, X-XSRF-TOKEN",
};

async function enterOtpStep(
  page: Page,
  verificationRequests: VerificationRequest[],
): Promise<void> {
  await page.addInitScript(() => {
    document.cookie = "XSRF-TOKEN=test-token; Path=/; SameSite=Lax";
  });

  await page.route(`${apiUrl}/sanctum/csrf-cookie`, async (route) => {
    await route.fulfill({ status: 204, headers: corsHeaders });
  });
  await page.route(`${apiUrl}/api/auth/session`, async (route) => {
    await route.fulfill({
      status: 401,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({ message: "Unauthenticated." }),
    });
  });
  await page.route(`${apiUrl}/api/auth/login`, async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }

    await route.fulfill({
      status: 200,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({
        otp_required: true,
        challenge_id: "challenge-test",
        email: "member@example.test",
      }),
    });
  });
  await page.route(`${apiUrl}/api/auth/login/verify`, async (route) => {
    if (route.request().method() === "OPTIONS") {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }

    const body = route.request().postDataJSON();
    verificationRequests.push({
      challenge_id: body.challenge_id,
      code: body.code,
    });
    await route.fulfill({
      status: 200,
      headers: corsHeaders,
      contentType: "application/json",
      body: JSON.stringify({
        user: {
          id: 1,
          name: "Test Member",
          email: "member@example.test",
          role: "member",
          roles: ["member"],
          avatar_url: null,
          login_otp_enabled: true,
        },
      }),
    });
  });

  await page.goto("/login");
  await page.getByLabel("Email or phone number").fill("member@example.test");
  await page.getByLabel("Password", { exact: true }).fill("Test-Password-123");
  await page.getByRole("button", { name: "Sign in" }).click();
  await expect(page.getByRole("heading", { name: "Check your email" })).toBeVisible();
}

test("automatically submits after all six OTP digits are typed", async ({ page }) => {
  const verificationRequests: VerificationRequest[] = [];
  await enterOtpStep(page, verificationRequests);

  for (const [index, digit] of "483271".split("").entries()) {
    await page.getByLabel(`Digit ${index + 1} of 6`).fill(digit);
  }

  await expect(page).toHaveURL(/\/dashboard$/);
  expect(verificationRequests).toEqual([
    { challenge_id: "challenge-test", code: "483271" },
  ]);
});

test("automatically submits a pasted OTP even when pasted into another digit", async ({
  page,
}) => {
  const verificationRequests: VerificationRequest[] = [];
  await enterOtpStep(page, verificationRequests);

  await page.getByLabel("Digit 4 of 6").fill("483271");

  await expect(page).toHaveURL(/\/dashboard$/);
  expect(verificationRequests).toEqual([
    { challenge_id: "challenge-test", code: "483271" },
  ]);
});

test("does not submit an incomplete OTP", async ({ page }) => {
  const verificationRequests: VerificationRequest[] = [];
  await enterOtpStep(page, verificationRequests);

  for (const [index, digit] of "48327".split("").entries()) {
    await page.getByLabel(`Digit ${index + 1} of 6`).fill(digit);
  }

  expect(verificationRequests).toHaveLength(0);
  await expect(page.getByRole("heading", { name: "Check your email" })).toBeVisible();
});
