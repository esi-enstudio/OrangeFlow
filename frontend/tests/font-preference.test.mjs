import assert from "node:assert/strict";
import { test } from "node:test";
import { normalizeFontPreference } from "../src/lib/font-preference.ts";

test("known font preferences are accepted", () => {
  assert.equal(normalizeFontPreference("system"), "system");
  assert.equal(normalizeFontPreference("arial"), "arial");
  assert.equal(normalizeFontPreference("georgia"), "georgia");
});

test("unknown or missing font preferences fall back to Geist", () => {
  assert.equal(normalizeFontPreference("unknown"), "geist");
  assert.equal(normalizeFontPreference(null), "geist");
});
