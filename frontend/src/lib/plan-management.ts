import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export type BillingCycle = "monthly" | "quarterly" | "yearly";

export interface PlanPrice {
  id: number;
  billing_cycle: BillingCycle;
  price: string;
  discount: string;
  final_price: string;
  duration_days: number;
  version: number;
}

export interface PlanFeature {
  id: number;
  name: string;
  slug: string;
  description: string | null;
}

export interface Feature extends PlanFeature {
  sort_order: number;
  is_active: boolean;
}

export interface Plan {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  display_order: number;
  is_popular: boolean;
  is_active: boolean;
  prices: PlanPrice[];
  features: Feature[];
  limits: Record<string, number | null>;
  created_at: string | null;
  updated_at: string | null;
}

export interface PlanPriceInput {
  billing_cycle: BillingCycle;
  price: string;
  discount?: string;
  duration_days: number;
}

export interface PlanInput {
  name: string;
  slug: string;
  description?: string | null;
  display_order?: number;
  is_popular?: boolean;
  is_active?: boolean;
  prices?: PlanPriceInput[];
  feature_ids?: number[];
  limits?: Record<string, number | null>;
}

export interface FeatureInput {
  name: string;
  slug: string;
  description?: string | null;
  sort_order?: number;
  is_active?: boolean;
}

function adminUrl(path: string): string {
  return `${apiBaseUrl()}/api/admin/${path}`;
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) {
    throw new Error(message);
  }

  return value;
}

function nullableString(
  record: Record<string, unknown>,
  field: string,
  message: string,
): string | null {
  const value = record[field];
  if (value !== null && typeof value !== "string") {
    throw new Error(message);
  }

  return value;
}

function parseBillingCycle(value: unknown, message: string): BillingCycle {
  if (value === "monthly" || value === "quarterly" || value === "yearly") {
    return value;
  }

  throw new Error(message);
}

function parseMoney(value: unknown, message: string): string {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);

  throw new Error(message);
}

function parseFeature(value: unknown): Feature {
  const feature = requireRecord(value, "The plan service returned an invalid feature.");
  const message = "The plan service returned an invalid feature.";

  if (
    typeof feature.id !== "number" ||
    typeof feature.name !== "string" ||
    typeof feature.slug !== "string" ||
    typeof feature.sort_order !== "number" ||
    typeof feature.is_active !== "boolean"
  ) {
    throw new Error(message);
  }

  return {
    id: feature.id,
    name: feature.name,
    slug: feature.slug,
    description: nullableString(feature, "description", message),
    sort_order: feature.sort_order,
    is_active: feature.is_active,
  };
}

function parsePlanPrice(value: unknown): PlanPrice {
  const price = requireRecord(value, "The plan service returned an invalid price.");
  const message = "The plan service returned an invalid price.";

  if (
    typeof price.id !== "number" ||
    typeof price.duration_days !== "number" ||
    typeof price.version !== "number"
  ) {
    throw new Error(message);
  }

  return {
    id: price.id,
    billing_cycle: parseBillingCycle(price.billing_cycle, message),
    price: parseMoney(price.price, message),
    discount: parseMoney(price.discount, message),
    final_price: parseMoney(price.final_price, message),
    duration_days: price.duration_days,
    version: price.version,
  };
}

function parseLimits(value: unknown): Record<string, number | null> {
  if (!isRecord(value)) {
    throw new Error("The plan service returned invalid limits.");
  }

  const limits: Record<string, number | null> = {};

  for (const [key, limit] of Object.entries(value)) {
    if (limit !== null && (typeof limit !== "number" || !Number.isInteger(limit))) {
      throw new Error("The plan service returned invalid limits.");
    }
    limits[key] = limit;
  }

  return limits;
}

function parsePlan(value: unknown): Plan {
  const plan = requireRecord(value, "The plan service returned an invalid plan.");
  const message = "The plan service returned an invalid plan.";

  if (
    typeof plan.id !== "number" ||
    typeof plan.name !== "string" ||
    typeof plan.slug !== "string" ||
    typeof plan.display_order !== "number" ||
    typeof plan.is_popular !== "boolean" ||
    typeof plan.is_active !== "boolean" ||
    !Array.isArray(plan.prices) ||
    !Array.isArray(plan.features)
  ) {
    throw new Error(message);
  }

  return {
    id: plan.id,
    name: plan.name,
    slug: plan.slug,
    description: nullableString(plan, "description", message),
    display_order: plan.display_order,
    is_popular: plan.is_popular,
    is_active: plan.is_active,
    prices: plan.prices.map(parsePlanPrice),
    features: plan.features.map(parseFeature),
    limits: parseLimits(plan.limits),
    created_at: nullableString(plan, "created_at", message),
    updated_at: nullableString(plan, "updated_at", message),
  };
}

async function mutate(url: string, method: string, input: unknown): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method,
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });
}

export async function getAdminPlans(): Promise<Plan[]> {
  const body = requireRecord(
    await request(adminUrl("plans")),
    "The plan service returned an invalid plan list.",
  );
  if (!Array.isArray(body.plans)) {
    throw new Error("The plan service returned an invalid plan list.");
  }

  return body.plans.map(parsePlan);
}

export async function savePlan(
  input: PlanInput | Partial<PlanInput>,
  planId?: number,
): Promise<Plan> {
  const body = requireRecord(
    await mutate(
      adminUrl(planId === undefined ? "plans" : `plans/${planId}`),
      planId === undefined ? "POST" : "PATCH",
      input,
    ),
    "The plan service returned an invalid plan.",
  );

  return parsePlan(body.plan);
}

export async function archivePlan(planId: number): Promise<void> {
  const token = await csrfToken();
  await request(adminUrl(`plans/${planId}`), {
    method: "DELETE",
    headers: {
      "X-XSRF-TOKEN": token,
    },
  });
}

export async function getAdminFeatures(): Promise<Feature[]> {
  const body = requireRecord(
    await request(adminUrl("features")),
    "The plan service returned an invalid feature list.",
  );
  if (!Array.isArray(body.features)) {
    throw new Error("The plan service returned an invalid feature list.");
  }

  return body.features.map(parseFeature);
}

export async function createFeature(input: FeatureInput): Promise<Feature> {
  const body = requireRecord(
    await mutate(adminUrl("features"), "POST", input),
    "The plan service returned an invalid feature.",
  );

  return parseFeature(body.feature);
}
