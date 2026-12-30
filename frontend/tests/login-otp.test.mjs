import assert from "node:assert/strict";
import { afterEach, test } from "node:test";
import * as auth from "../src/lib/auth.ts";

const originalFetch = globalThis.fetch;
const originalDocument = globalThis.document;
const originalApiUrl = process.env.NEXT_PUBLIC_API_URL;

afterEach(() => {
  globalThis.fetch = originalFetch;

  if (originalDocument === undefined) {
    delete globalThis.document;
  } else {
    globalThis.document = originalDocument;
  }

  if (originalApiUrl === undefined) {
    delete process.env.NEXT_PUBLIC_API_URL;
  } else {
    process.env.NEXT_PUBLIC_API_URL = originalApiUrl;
  }
});

function mockBrowser(responses) {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.document = { cookie: "XSRF-TOKEN=csrf-token" };
  const requests = [];
  globalThis.fetch = async (url, options) => {
    requests.push({ url, options });
    const response = responses.shift();

    return new Response(JSON.stringify(response.body), {
      status: response.status,
      headers: { "Content-Type": "application/json" },
    });
  };

  return requests;
}

const userResponse = {
  user: {
    id: 1,
    name: "Admin",
    email: "admin@example.test",
    role: "super_admin",
    login_otp_enabled: true,
  },
};

test("login parses an OTP challenge without treating it as authenticated", async () => {
  const requests = mockBrowser([
    { status: 200, body: {} },
    { status: 202, body: { otp_required: true, challenge_id: "challenge-1" } },
  ]);

  assert.deepEqual(
    await auth.login("admin@example.test", "password", true),
    { otpRequired: true, challengeId: "challenge-1" },
  );
  assert.equal(requests[1].options.credentials, "include");
  assert.equal(requests[1].url, "http://localhost:8002/api/auth/login");
});

test("verification and resend send credentialed CSRF-protected requests", async () => {
  const requests = mockBrowser([
    { status: 200, body: {} },
    { status: 200, body: userResponse },
    { status: 200, body: {} },
    { status: 200, body: { message: "A new sign-in code was sent." } },
  ]);

  assert.equal((await auth.verifyLoginOtp("challenge-1", "123456")).email, "admin@example.test");
  await auth.resendLoginOtp("challenge-1");

  for (const index of [1, 3]) {
    const { options } = requests[index];
    assert.equal(options.credentials, "include");
    assert.equal(new Headers(options.headers).get("X-XSRF-TOKEN"), "csrf-token");
  }
  assert.equal(requests[1].url, "http://localhost:8002/api/auth/login/verify");
  assert.equal(requests[3].url, "http://localhost:8002/api/auth/login/resend");
  assert.deepEqual(JSON.parse(requests[1].options.body), {
    challenge_id: "challenge-1",
    code: "123456",
  });
  assert.deepEqual(JSON.parse(requests[3].options.body), {
    challenge_id: "challenge-1",
  });
});

test("OTP helpers reject malformed responses and preserve API errors", async () => {
  mockBrowser([
    { status: 200, body: {} },
    { status: 202, body: { otp_required: true, challenge_id: 7 } },
  ]);

  await assert.rejects(
    auth.login("admin@example.test", "password", false),
    /invalid.*challenge/i,
  );

  mockBrowser([
    { status: 200, body: {} },
    { status: 422, body: { message: "The sign-in code is incorrect." } },
  ]);

  await assert.rejects(
    auth.verifyLoginOtp("challenge-1", "000000"),
    (error) =>
      error instanceof auth.AuthError &&
      error.status === 422 &&
      error.message === "The sign-in code is incorrect.",
  );
});
