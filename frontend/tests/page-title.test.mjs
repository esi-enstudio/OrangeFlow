import assert from "node:assert/strict";
import { test } from "node:test";
import { getPageTitle } from "../src/lib/page-title.ts";

test("page title follows the route and keeps the OrangeFlow brand", () => {
  assert.equal(getPageTitle("/dashboard"), "Dashboard · OrangeFlow");
});

test("unknown routes use the OrangeFlow brand title", () => {
  assert.equal(getPageTitle("/unknown"), "OrangeFlow");
});
