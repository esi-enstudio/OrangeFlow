import type { BillingCycle, PlanInput, PlanPriceInput } from "@/lib/plan-management";

export const BILLING_CYCLES: ReadonlyArray<{
  value: BillingCycle;
  label: string;
  defaultDurationDays: number;
}> = [
  { value: "monthly", label: "Monthly", defaultDurationDays: 30 },
  { value: "quarterly", label: "Quarterly", defaultDurationDays: 90 },
  { value: "yearly", label: "Yearly", defaultDurationDays: 365 },
];

export const BUILTIN_LIMIT_KEYS = [
  "max_employees",
  "max_users",
  "storage_limit_mb",
] as const;

export type PriceDraft = {
  enabled: boolean;
  price: string;
  discount: string;
  duration_days: string;
};

export type PriceDrafts = Record<BillingCycle, PriceDraft>;

export type LimitDraft = {
  key: string;
  value: string;
};

export type PlanFormDraft = {
  name: string;
  slug: string;
  description: string;
  display_order: string;
  is_popular: boolean;
  is_active: boolean;
  prices: PriceDrafts;
  featureIds: number[];
  builtinLimits: Record<(typeof BUILTIN_LIMIT_KEYS)[number], string>;
  customLimits: LimitDraft[];
};

export function emptyPriceDrafts(): PriceDrafts {
  return {
    monthly: { enabled: true, price: "", discount: "0", duration_days: "30" },
    quarterly: { enabled: false, price: "", discount: "0", duration_days: "90" },
    yearly: { enabled: false, price: "", discount: "0", duration_days: "365" },
  };
}

export function emptyPlanDraft(): PlanFormDraft {
  return {
    name: "",
    slug: "",
    description: "",
    display_order: "0",
    is_popular: false,
    is_active: true,
    prices: emptyPriceDrafts(),
    featureIds: [],
    builtinLimits: {
      max_employees: "",
      max_users: "",
      storage_limit_mb: "",
    },
    customLimits: [],
  };
}

export function slugify(value: string): string {
  return value
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .slice(0, 255);
}

const MONEY_PATTERN = /^\d+(?:\.\d{1,2})?$/;
const SLUG_PATTERN = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
const LIMIT_KEY_PATTERN = /^[a-z][a-z0-9_]{0,99}$/;

export function isValidLimitKey(value: string): boolean {
  return LIMIT_KEY_PATTERN.test(value);
}

function isIntegerInRange(value: string, min: number, max: number): boolean {
  if (!/^-?\d+$/.test(value)) return false;
  const parsed = Number(value);
  return Number.isInteger(parsed) && parsed >= min && parsed <= max;
}

function toCents(value: string): number {
  return Math.round(Number(value) * 100);
}

export function validatePlanDraft(draft: PlanFormDraft): Record<string, string> {
  const errors: Record<string, string> = {};

  if (draft.name.trim().length === 0) {
    errors.name = "Enter a plan name.";
  } else if (draft.name.trim().length > 255) {
    errors.name = "Plan name must be 255 characters or fewer.";
  }

  const slug = draft.slug.trim();
  if (slug.length === 0) {
    errors.slug = "Enter a slug.";
  } else if (slug.length > 255) {
    errors.slug = "Slug must be 255 characters or fewer.";
  } else if (!SLUG_PATTERN.test(slug)) {
    errors.slug = "Use lowercase letters, numbers, and single hyphens.";
  }

  if (draft.description.trim().length > 5000) {
    errors.description = "Description must be 5000 characters or fewer.";
  }

  const displayOrder = draft.display_order.trim();
  if (!isIntegerInRange(displayOrder, 0, 65535)) {
    errors.display_order = "Display order must be a whole number between 0 and 65535.";
  }

  for (const cycle of BILLING_CYCLES) {
    const row = draft.prices[cycle.value];
    if (!row.enabled) continue;

    const price = row.price.trim();
    const discount = row.discount.trim() === "" ? "0" : row.discount.trim();

    if (price.length === 0) {
      errors[`prices.${cycle.value}.price`] = "Enter a price.";
    } else if (!MONEY_PATTERN.test(price) || toCents(price) > 999999999999) {
      errors[`prices.${cycle.value}.price`] =
        "Enter a non-negative amount with up to 2 decimal places.";
    }

    if (discount.length === 0) {
      errors[`prices.${cycle.value}.discount`] = "Enter a discount or 0.";
    } else if (!MONEY_PATTERN.test(discount)) {
      errors[`prices.${cycle.value}.discount`] =
        "Enter a non-negative discount with up to 2 decimal places.";
    } else if (
      errors[`prices.${cycle.value}.price`] === undefined &&
      toCents(discount) > toCents(price)
    ) {
      errors[`prices.${cycle.value}.discount`] =
        "Discount cannot be greater than the price.";
    }

    const duration = row.duration_days.trim();
    if (!isIntegerInRange(duration, 1, 3650)) {
      errors[`prices.${cycle.value}.duration_days`] =
        "Duration must be a whole number of days between 1 and 3650.";
    }
  }

  for (const key of BUILTIN_LIMIT_KEYS) {
    const value = draft.builtinLimits[key].trim();
    if (value.length > 0 && !isIntegerInRange(value, 0, 999999999999)) {
      errors[`limits.${key}`] = "Enter a whole number of 0 or more, or leave blank.";
    }
  }

  const seenCustomKeys = new Set<string>();

  draft.customLimits.forEach((limit, index) => {
    const key = limit.key.trim();
    const value = limit.value.trim();

    if (key.length === 0) {
      errors[`limits.custom_${index}.key`] = "Enter a limit key.";
      return;
    }

    if (!isValidLimitKey(key)) {
      errors[`limits.custom_${index}.key`] =
        "Use lowercase letters, numbers, and underscores, starting with a letter.";
      return;
    }

    if (
      (BUILTIN_LIMIT_KEYS as readonly string[]).includes(key) ||
      seenCustomKeys.has(key)
    ) {
      errors[`limits.custom_${index}.key`] = "This limit key is already in use.";
      return;
    }

    seenCustomKeys.add(key);

    if (value.length > 0 && !isIntegerInRange(value, 0, 999999999999)) {
      errors[`limits.custom_${index}.value`] = "Enter a whole number of 0 or more, or leave blank.";
    }
  });

  return errors;
}

export function buildPlanInput(draft: PlanFormDraft): PlanInput {
  const prices: PlanPriceInput[] = [];

  for (const cycle of BILLING_CYCLES) {
    const row = draft.prices[cycle.value];
    if (!row.enabled) continue;

    const discount = row.discount.trim();
    prices.push({
      billing_cycle: cycle.value,
      price: row.price.trim(),
      ...(discount === "" ? {} : { discount }),
      duration_days: Number(row.duration_days.trim()),
    });
  }

  const limits: Record<string, number | null> = {};

  for (const key of BUILTIN_LIMIT_KEYS) {
    const value = draft.builtinLimits[key].trim();
    limits[key] = value === "" ? null : Number(value);
  }

  for (const limit of draft.customLimits) {
    const key = limit.key.trim();
    if (key.length === 0) continue;
    const value = limit.value.trim();
    limits[key] = value === "" ? null : Number(value);
  }

  const description = draft.description.trim();

  return {
    name: draft.name.trim(),
    slug: draft.slug.trim(),
    description: description === "" ? null : description,
    display_order: Number(draft.display_order.trim()),
    is_popular: draft.is_popular,
    is_active: draft.is_active,
    prices,
    feature_ids: draft.featureIds,
    limits,
  };
}

export function draftFromPlan(plan: {
  name: string;
  slug: string;
  description: string | null;
  display_order: number;
  is_popular: boolean;
  is_active: boolean;
  prices: Array<{
    billing_cycle: BillingCycle;
    price: string;
    discount: string;
    duration_days: number;
  }>;
  features: Array<{ id: number }>;
  limits: Record<string, number | null>;
}): PlanFormDraft {
  const draft = emptyPlanDraft();

  draft.name = plan.name;
  draft.slug = plan.slug;
  draft.description = plan.description ?? "";
  draft.display_order = String(plan.display_order);
  draft.is_popular = plan.is_popular;
  draft.is_active = plan.is_active;
  draft.featureIds = plan.features.map((feature) => feature.id);

  for (const cycle of BILLING_CYCLES) {
    draft.prices[cycle.value] = {
      enabled: false,
      price: "",
      discount: "0",
      duration_days: String(cycle.defaultDurationDays),
    };
  }

  for (const price of plan.prices) {
    draft.prices[price.billing_cycle] = {
      enabled: true,
      price: price.price,
      discount: price.discount,
      duration_days: String(price.duration_days),
    };
  }

  for (const key of BUILTIN_LIMIT_KEYS) {
    const value = plan.limits[key];
    draft.builtinLimits[key] = value === null || value === undefined ? "" : String(value);
  }

  draft.customLimits = Object.entries(plan.limits)
    .filter(([key]) => !(BUILTIN_LIMIT_KEYS as readonly string[]).includes(key))
    .map(([key, value]) => ({
      key,
      value: value === null ? "" : String(value),
    }));

  return draft;
}
