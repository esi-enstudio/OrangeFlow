import assert from "node:assert/strict";
import { test } from "node:test";
import {
  buildPlanInput,
  draftFromPlan,
  emptyPlanDraft,
  isValidLimitKey,
  slugify,
  validatePlanDraft,
} from "../src/lib/validation/plan-schemas.ts";

test("plan draft validation mirrors server pricing and limit rules", () => {
  const draft = emptyPlanDraft();
  draft.name = "Starter Plan";
  draft.slug = slugify(draft.name);
  draft.prices.monthly.price = "1000";
  draft.prices.monthly.discount = "1200";
  draft.prices.quarterly.enabled = true;
  draft.prices.quarterly.price = "10.999";
  draft.prices.quarterly.duration_days = "0";
  draft.builtinLimits.max_employees = "-5";
  draft.customLimits = [
    { key: "Bad-Key", value: "10" },
    { key: "max_employees", value: "10" },
  ];

  const errors = validatePlanDraft(draft);

  assert.equal(errors["prices.monthly.discount"], "Discount cannot be greater than the price.");
  assert.ok(errors["prices.quarterly.price"]);
  assert.ok(errors["prices.quarterly.duration_days"]);
  assert.ok(errors["limits.max_employees"]);
  assert.ok(errors["limits.custom_0.key"]);
  assert.equal(errors["limits.custom_1.key"], "This limit key is already in use.");
});

test("plan draft builds a normalized API payload and round-trips an existing plan", () => {
  const draft = emptyPlanDraft();
  draft.name = "  Professional Plan ";
  draft.slug = "professional-plan";
  draft.description = " For growing houses ";
  draft.display_order = "2";
  draft.is_popular = true;
  draft.prices.monthly.price = "2000";
  draft.prices.monthly.discount = "200";
  draft.prices.yearly.enabled = true;
  draft.prices.yearly.price = "20000";
  draft.prices.yearly.duration_days = "365";
  draft.featureIds = [1, 2];
  draft.builtinLimits.max_employees = "200";
  draft.builtinLimits.max_users = "";
  draft.customLimits = [{ key: "max_warehouses", value: "4" }];

  assert.equal(isValidLimitKey("max_warehouses"), true);
  assert.equal(isValidLimitKey("Max-Warehouses"), false);

  const input = buildPlanInput(draft);
  assert.equal(input.name, "Professional Plan");
  assert.equal(input.description, "For growing houses");
  assert.deepEqual(input.prices, [
    { billing_cycle: "monthly", price: "2000", discount: "200", duration_days: 30 },
    { billing_cycle: "yearly", price: "20000", discount: "0", duration_days: 365 },
  ]);
  assert.deepEqual(input.limits, {
    max_employees: 200,
    max_users: null,
    storage_limit_mb: null,
    max_warehouses: 4,
  });

  const roundTripped = draftFromPlan({
    name: "Professional Plan",
    slug: "professional-plan",
    description: "For growing houses",
    display_order: 2,
    is_popular: true,
    is_active: true,
    prices: [
      {
        billing_cycle: "monthly",
        price: "2000.00",
        discount: "200.00",
        duration_days: 30,
      },
    ],
    features: [{ id: 1 }, { id: 2 }],
    limits: { max_employees: 200, max_warehouses: 4 },
  });

  assert.deepEqual(roundTripped.featureIds, [1, 2]);
  assert.equal(roundTripped.prices.monthly.enabled, true);
  assert.equal(roundTripped.prices.monthly.price, "2000.00");
  assert.equal(roundTripped.prices.yearly.enabled, false);
  assert.deepEqual(roundTripped.customLimits, [{ key: "max_warehouses", value: "4" }]);
});
