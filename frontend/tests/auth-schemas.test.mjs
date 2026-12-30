import assert from "node:assert/strict";
import test from "node:test";
import {
  loginSchema,
  profileSchema,
  profilePasswordSchema,
  resetPasswordSchema,
  resetRequestSchema,
} from "../src/lib/validation/auth-schemas.ts";

test("login schema trims the email and accepts valid credentials", () => {
  assert.deepEqual(
    loginSchema.parse({
      email: "  user@example.com  ",
      password: "secret",
      remember: true,
    }),
    {
      email: "user@example.com",
      password: "secret",
      remember: true,
    },
  );
});

test("login schema reports invalid email and missing password", () => {
  const result = loginSchema.safeParse({
    email: "not-an-email",
    password: "",
    remember: false,
  });

  assert.equal(result.success, false);
  if (!result.success) {
    const fieldErrors = result.error.flatten().fieldErrors;
    assert.equal(fieldErrors.email?.[0], "Please enter a valid email address.");
    assert.equal(fieldErrors.password?.[0], "Please enter your password.");
  }
});

test("reset request schema rejects blank email", () => {
  const result = resetRequestSchema.safeParse({ email: " " });

  assert.equal(result.success, false);
  if (!result.success) {
    assert.equal(
      result.error.flatten().fieldErrors.email?.[0],
      "Please enter your email address.",
    );
  }
});

test("reset password schema requires matching passwords of at least eight characters", () => {
  const shortPassword = resetPasswordSchema.safeParse({
    password: "short",
    password_confirmation: "short",
  });
  const mismatch = resetPasswordSchema.safeParse({
    password: "long-enough",
    password_confirmation: "different",
  });

  assert.equal(shortPassword.success, false);
  assert.equal(mismatch.success, false);
  if (!shortPassword.success) {
    assert.equal(
      shortPassword.error.flatten().fieldErrors.password?.[0],
      "Password must be at least 8 characters long.",
    );
  }
  if (!mismatch.success) {
    assert.equal(
      mismatch.error.flatten().fieldErrors.password_confirmation?.[0],
      "Passwords do not match.",
    );
  }
});

test("profile schema requires a name and a valid trimmed email", () => {
  assert.deepEqual(
    profileSchema.parse({ name: "  Ada Lovelace  ", email: " ada@example.com " }),
    { name: "Ada Lovelace", email: "ada@example.com" },
  );
  assert.equal(
    profileSchema.safeParse({ name: " ", email: "ada@example.com" }).success,
    false,
  );
});

test("profile password schema requires current password and matching new passwords", () => {
  const result = profilePasswordSchema.safeParse({
    current_password: "",
    password: "short",
    password_confirmation: "different",
  });

  assert.equal(result.success, false);
  if (!result.success) {
    const fieldErrors = result.error.flatten().fieldErrors;
    assert.equal(
      fieldErrors.current_password?.[0],
      "Please enter your current password.",
    );
    assert.equal(
      fieldErrors.password?.[0],
      "Password must be at least 8 characters long.",
    );
    assert.equal(fieldErrors.password_confirmation?.[0], "Passwords do not match.");
  }
});
