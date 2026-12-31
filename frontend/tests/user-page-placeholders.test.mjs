import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

const usersPage = await readFile(new URL("../src/app/admin/users/page.tsx", import.meta.url), "utf8");

test("all user page text-entry fields have placeholders", () => {
  const fields = [...usersPage.matchAll(/<Input\b[\s\S]*?\/>/g)].map(([field]) => field);

  assert.equal(fields.length, 6);
  for (const field of fields) {
    assert.match(field, /placeholder=(?:"[^"]+"|\{[^}]+\})/);
  }
});