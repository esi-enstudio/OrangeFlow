import assert from "node:assert/strict";
import { afterEach, test } from "node:test";
import { login } from "../src/lib/auth.ts";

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

test("login initializes Sanctum CSRF and sends the decoded XSRF cookie", async () => {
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
        },
      }),
      {
        status: 200,
        headers: { "Content-Type": "application/json" },
      },
    );
  };

  await login("admin@example.test", "password", true);

  assert.equal(requests[0].url, "http://localhost:8002/sanctum/csrf-cookie");
  assert.equal(requests[0].options.credentials, "include");
  assert.equal(requests[1].options.credentials, "include");
  assert.equal(
    new Headers(requests[1].options.headers).get("X-XSRF-TOKEN"),
    "encoded=csrf",
  );
});
