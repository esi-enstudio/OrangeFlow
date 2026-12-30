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

test("login initializes CSRF and parses password-only authentication", async () => {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.document = { cookie: "XSRF-TOKEN=encoded%3Dcsrf" };

  const requests = [];
  globalThis.fetch = async (url, options) => {
    requests.push({ url, options });

    if (requests.length === 1) {
      return new Response(JSON.stringify({ csrf_token: "legacy-token" }), {
        status: 200,
        headers: { "Content-Type": "application/json" },
      });
    }

    return new Response(
      JSON.stringify({
        user: {
          id: 1,
          name: "Admin",
          email: "admin@example.test",
          role: "super_admin",
          login_otp_enabled: true,
        },
      }),
      {
        status: 200,
        headers: { "Content-Type": "application/json" },
      },
    );
  };

  const result = await auth.login("admin@example.test", "password", true);

  assert.deepEqual(result, {
    otpRequired: false,
    user: {
      id: 1,
      name: "Admin",
      email: "admin@example.test",
      role: "super_admin",
      avatarUrl: null,
      loginOtpEnabled: true,
    },
  });

  assert.equal(requests[0].url, "http://localhost:8002/sanctum/csrf-cookie");
  assert.equal(requests[0].options.credentials, "include");
  assert.equal(requests[1].options.credentials, "include");
  assert.equal(
    new Headers(requests[1].options.headers).get("X-XSRF-TOKEN"),
    "encoded=csrf",
  );
});

test("updating the OTP setting sends a CSRF-protected request and returns its state", async () => {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.document = { cookie: "XSRF-TOKEN=encoded%3Dcsrf" };

  const requests = [];
  globalThis.fetch = async (url, options) => {
    requests.push({ url, options });

    return new Response(
      JSON.stringify(
        requests.length === 1 ? {} : { login_otp_enabled: false },
      ),
      {
        status: 200,
        headers: { "Content-Type": "application/json" },
      },
    );
  };

  assert.equal(await auth.updateLoginOtpSetting(false), false);
  assert.equal(requests[1].url, "http://localhost:8002/api/auth/login-otp-setting");
  assert.equal(requests[1].options.method, "PATCH");
  assert.equal(requests[1].options.credentials, "include");
  assert.equal(
    new Headers(requests[1].options.headers).get("X-XSRF-TOKEN"),
    "encoded=csrf",
  );
  assert.deepEqual(JSON.parse(requests[1].options.body), { enabled: false });
});

test("login parses regular member accounts", async () => {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.document = { cookie: "XSRF-TOKEN=csrf" };

  globalThis.fetch = async () =>
    new Response(
      JSON.stringify({
        user: {
          id: 2,
          name: "Member",
          email: "member@example.test",
          role: "member",
          login_otp_enabled: true,
        },
      }),
      { status: 200, headers: { "Content-Type": "application/json" } },
    );

  assert.deepEqual(
    await auth.login("member@example.test", "password", false),
    {
      otpRequired: false,
      user: {
        id: 2,
        name: "Member",
        email: "member@example.test",
        role: "member",
        avatarUrl: null,
        loginOtpEnabled: true,
      },
    },
  );
});

test("blocked account list parses the admin API response", async () => {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.fetch = async () =>
    new Response(
      JSON.stringify({
        users: [
          {
            id: 2,
            name: "Member",
            email: "member@example.test",
            blocked_at: "2026-12-30T12:00:00+00:00",
          },
        ],
      }),
      { status: 200, headers: { "Content-Type": "application/json" } },
    );

  assert.deepEqual(await auth.getBlockedAccounts(), [
    {
      id: 2,
      name: "Member",
      email: "member@example.test",
      blockedAt: "2026-12-30T12:00:00+00:00",
    },
  ]);
});

test("unblocking an account sends a CSRF-protected admin request", async () => {
  process.env.NEXT_PUBLIC_API_URL = "http://localhost:8002";
  globalThis.document = { cookie: "XSRF-TOKEN=csrf-token" };

  const requests = [];
  globalThis.fetch = async (url, options) => {
    requests.push({ url, options });

    return new Response(JSON.stringify(requests.length === 1 ? {} : { message: "Account unblocked." }), {
      status: 200,
      headers: { "Content-Type": "application/json" },
    });
  };

  await auth.unblockAccount(2);

  assert.equal(requests[1].url, "http://localhost:8002/api/admin/users/2/unblock");
  assert.equal(requests[1].options.method, "POST");
  assert.equal(
    new Headers(requests[1].options.headers).get("X-XSRF-TOKEN"),
    "csrf-token",
  );
});
