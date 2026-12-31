import assert from "node:assert/strict";
import { test } from "node:test";
import {
  formatResendCountdown,
  secondsUntilResend,
} from "../src/lib/otp-resend-timer.ts";

test("resend countdown rounds up partial seconds and never goes below zero", () => {
  assert.equal(secondsUntilResend(61_001, 1_000), 61);
  assert.equal(secondsUntilResend(61_000, 1_001), 60);
  assert.equal(secondsUntilResend(61_000, 61_000), 0);
  assert.equal(secondsUntilResend(61_000, 62_000), 0);
});

test("resend countdown formats minutes and seconds", () => {
  assert.equal(formatResendCountdown(60), "01:00");
  assert.equal(formatResendCountdown(9), "00:09");
  assert.equal(formatResendCountdown(0), "00:00");
});
