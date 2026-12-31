import assert from "node:assert/strict";
import { test } from "node:test";
import { getPageTitle } from "../src/lib/page-title.ts";

test("page title follows the route and keeps the OrangeFlow brand", () => {
  assert.equal(getPageTitle("/dashboard"), "Dashboard · OrangeFlow");
  assert.equal(getPageTitle("/settings"), "Settings · OrangeFlow");
});

test("unmapped routes use only the last path segment as the page title", () => {
  assert.equal(getPageTitle("/admin/houses"), "Houses · OrangeFlow");
  assert.equal(getPageTitle("/admin/houses/"), "Houses · OrangeFlow");
});

test("hyphenated route segments become separate title words", () => {
  assert.equal(
    getPageTitle("/admin/team-members"),
    "Team Members · OrangeFlow",
  );
});

test("the root route keeps the OrangeFlow brand title", () => {
  assert.equal(getPageTitle("/"), "OrangeFlow");
});
