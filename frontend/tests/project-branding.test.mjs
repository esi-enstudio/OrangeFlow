import assert from "node:assert/strict";
import test from "node:test";
import {
  isProjectLogoSizeAllowed,
  parseProjectBranding,
} from "../src/lib/project-branding-data.ts";

test("project branding parses the configured logo URL", () => {
  assert.deepEqual(parseProjectBranding({ logo_url: "https://api.example.test/logo.webp" }), {
    logoUrl: "https://api.example.test/logo.webp",
  });
});

test("project branding preserves the built-in mark when no logo is configured", () => {
  assert.deepEqual(parseProjectBranding({ logo_url: null }), { logoUrl: null });
});

test("project branding rejects malformed responses and enforces the upload-size boundary", () => {
  assert.throws(() => parseProjectBranding({}), /invalid response/i);
  assert.throws(() => parseProjectBranding({ logo_url: "" }), /invalid response/i);
  assert.equal(isProjectLogoSizeAllowed(500 * 1024), true);
  assert.equal(isProjectLogoSizeAllowed(500 * 1024 + 1), false);
});
