import assert from "node:assert/strict";
import { test } from "node:test";
import { createUserSchema } from "../src/lib/validation/user-schemas.ts";

test("new user schema accepts an eight-character password", () => {
  const result = createUserSchema.safeParse({
    name: "New User",
    email: "new-user@example.test",
    password: "Abcdefg1",
    password_confirmation: "Abcdefg1",
  });

  assert.equal(result.success, true);
});

test("new user schema rejects a seven-character password", () => {
  const result = createUserSchema.safeParse({
    name: "New User",
    email: "new-user@example.test",
    password: "Abcdef1",
    password_confirmation: "Abcdef1",
  });

  assert.equal(result.success, false);
  assert.equal(
    result.error.issues.find((issue) => issue.path[0] === "password")?.message,
    "Password must be at least 8 characters long.",
  );
});
