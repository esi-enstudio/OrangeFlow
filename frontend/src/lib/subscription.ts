import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";
import {
  isBillingCycle,
  parseCheckoutPreview,
  parseOrder,
  type BillingCycle,
  type CheckoutPreview,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";

export type SubscriptionStatus =
  | "pending"
  | "active"
  | "expired"
  | "cancelled"
  | "suspended"
  | "trialing";

const VALID_STATUSES: readonly string[] = [
  "pending",
  "active",
  "expired",
  "cancelled",
  "suspended",
  "trialing",
];

export interface SubscriptionFeature {
  id: number | null;
  name: string | null;
  slug: string;
  description: string | null;
}

export interface SubscriptionPlanSummary {
  id: number | null;
  name: string | null;
  slug: string | null;
  description: string | null;
}

export type RenewalMode = "extension" | "restart";

export interface RenewalInfo {
  subscription_id: number;
  mode: RenewalMode;
  current_status: SubscriptionStatus;
  current_status_label: string;
  current_start_date: string | null;
  current_end_date: string | null;
  estimated_start_date: string;
  estimated_end_date: string;
  starts_on_approval: boolean;
  remaining_days: number;
}

export interface RenewalPreview {
  checkout: CheckoutPreview;
  renewal: RenewalInfo;
}

export interface RenewalRecord {
  id: number;
  subscription_id: number;
  order_id: number;
  order_number: string | null;
  payment_id: number | null;
  transaction_id: string | null;
  renewal_type: RenewalMode;
  previous_status: SubscriptionStatus;
  previous_status_label: string;
  previous_start_date: string | null;
  previous_end_date: string | null;
  new_start_date: string;
  new_end_date: string;
  duration_days: number;
  billing_cycle: BillingCycle;
  amount: string;
  currency: string;
  plan: SubscriptionPlanSummary;
  plan_snapshot: Record<string, unknown>;
  price_snapshot: Record<string, unknown>;
  approved_by: { id: number; name: string } | null;
  approved_at: string | null;
  created_at: string | null;
}

export interface RenewalListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface HouseSubscription {
  id: number;
  house_id: string;
  order_id: number | null;
  plan: SubscriptionPlanSummary;
  billing_cycle: string;
  duration_days: number;
  status: SubscriptionStatus;
  status_label: string;
  start_date: string | null;
  end_date: string | null;
  activated_at: string | null;
  cancelled_at: string | null;
  remaining_days: number;
  is_active: boolean;
  currency: string;
  features: SubscriptionFeature[];
  plan_features: SubscriptionFeature[];
  limits: Record<string, number | null>;
  plan_snapshot: Record<string, unknown>;
  price_snapshot: Record<string, unknown>;
  created_at: string | null;
  updated_at: string | null;
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) {
    throw new Error(message);
  }

  return value;
}

function nullableString(value: unknown, message: string): string | null {
  if (value === null) return null;
  if (typeof value !== "string") {
    throw new Error(message);
  }

  return value;
}

function parseFeature(value: unknown, message: string): SubscriptionFeature {
  const feature = requireRecord(value, message);

  if (typeof feature.slug !== "string") {
    throw new Error(message);
  }

  return {
    id: typeof feature.id === "number" ? feature.id : null,
    name: nullableString(feature.name ?? null, message),
    slug: feature.slug,
    description: nullableString(feature.description ?? null, message),
  };
}

function parseLimits(value: unknown, message: string): Record<string, number | null> {
  const limits = requireRecord(value, message);
  const parsed: Record<string, number | null> = {};

  for (const [key, limit] of Object.entries(limits)) {
    if (limit !== null && (typeof limit !== "number" || !Number.isInteger(limit))) {
      throw new Error(message);
    }
    parsed[key] = limit;
  }

  return parsed;
}

function parseSubscription(value: unknown): HouseSubscription {
  const message = "The subscription service returned an invalid subscription.";
  const subscription = requireRecord(value, message);
  const plan = requireRecord(subscription.plan, message);
  const status = subscription.status;

  if (
    typeof subscription.id !== "number" ||
    typeof subscription.house_id !== "string" ||
    typeof subscription.billing_cycle !== "string" ||
    typeof subscription.duration_days !== "number" ||
    typeof status !== "string" ||
    !VALID_STATUSES.includes(status) ||
    typeof subscription.remaining_days !== "number" ||
    typeof subscription.is_active !== "boolean" ||
    typeof subscription.currency !== "string" ||
    !Array.isArray(subscription.features) ||
    !Array.isArray(subscription.plan_features)
  ) {
    throw new Error(message);
  }

  return {
    id: subscription.id,
    house_id: subscription.house_id,
    order_id: typeof subscription.order_id === "number" ? subscription.order_id : null,
    plan: {
      id: typeof plan.id === "number" ? plan.id : null,
      name: nullableString(plan.name ?? null, message),
      slug: nullableString(plan.slug ?? null, message),
      description: nullableString(plan.description ?? null, message),
    },
    billing_cycle: subscription.billing_cycle,
    duration_days: subscription.duration_days,
    status: status as SubscriptionStatus,
    status_label:
      typeof subscription.status_label === "string"
        ? subscription.status_label
        : status.replaceAll("_", " "),
    start_date: nullableString(subscription.start_date ?? null, message),
    end_date: nullableString(subscription.end_date ?? null, message),
    activated_at: nullableString(subscription.activated_at ?? null, message),
    cancelled_at: nullableString(subscription.cancelled_at ?? null, message),
    remaining_days: subscription.remaining_days,
    is_active: subscription.is_active,
    currency: subscription.currency,
    features: subscription.features.map((feature) => parseFeature(feature, message)),
    plan_features: subscription.plan_features.map((feature) => parseFeature(feature, message)),
    limits: parseLimits(subscription.limits ?? {}, message),
    plan_snapshot: requireRecord(subscription.plan_snapshot ?? {}, message),
    price_snapshot: requireRecord(subscription.price_snapshot ?? {}, message),
    created_at: nullableString(subscription.created_at ?? null, message),
    updated_at: nullableString(subscription.updated_at ?? null, message),
  };
}

function parseRenewalInfo(value: unknown): RenewalInfo {
  const message = "The renewal service returned invalid renewal details.";
  const info = requireRecord(value, message);
  const mode = info.mode;
  const status = info.current_status;

  if (
    typeof info.subscription_id !== "number" ||
    (mode !== "extension" && mode !== "restart") ||
    typeof status !== "string" ||
    !VALID_STATUSES.includes(status) ||
    typeof info.estimated_start_date !== "string" ||
    typeof info.estimated_end_date !== "string" ||
    typeof info.starts_on_approval !== "boolean" ||
    typeof info.remaining_days !== "number"
  ) {
    throw new Error(message);
  }

  return {
    subscription_id: info.subscription_id,
    mode,
    current_status: status as SubscriptionStatus,
    current_status_label:
      typeof info.current_status_label === "string"
        ? info.current_status_label
        : status.replaceAll("_", " "),
    current_start_date: nullableString(info.current_start_date ?? null, message),
    current_end_date: nullableString(info.current_end_date ?? null, message),
    estimated_start_date: info.estimated_start_date,
    estimated_end_date: info.estimated_end_date,
    starts_on_approval: info.starts_on_approval,
    remaining_days: info.remaining_days,
  };
}

function moneyString(value: unknown, message: string): string {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);

  throw new Error(message);
}

function parseRenewalRecord(value: unknown): RenewalRecord {
  const message = "The renewal service returned an invalid renewal record.";
  const record = requireRecord(value, message);
  const plan = requireRecord(record.plan ?? {}, message);
  const status = record.previous_status;
  const renewalType = record.renewal_type;
  const cycle = record.billing_cycle;

  if (
    typeof record.id !== "number" ||
    typeof record.subscription_id !== "number" ||
    typeof record.order_id !== "number" ||
    (renewalType !== "extension" && renewalType !== "restart") ||
    typeof status !== "string" ||
    !VALID_STATUSES.includes(status) ||
    typeof record.new_start_date !== "string" ||
    typeof record.new_end_date !== "string" ||
    typeof record.duration_days !== "number" ||
    !isBillingCycle(cycle) ||
    typeof record.currency !== "string"
  ) {
    throw new Error(message);
  }

  const approvedByValue = record.approved_by;
  let approvedBy: { id: number; name: string } | null = null;

  if (approvedByValue !== null && approvedByValue !== undefined) {
    const approver = requireRecord(approvedByValue, message);

    if (typeof approver.id !== "number" || typeof approver.name !== "string") {
      throw new Error(message);
    }

    approvedBy = { id: approver.id, name: approver.name };
  }

  return {
    id: record.id,
    subscription_id: record.subscription_id,
    order_id: record.order_id,
    order_number: nullableString(record.order_number ?? null, message),
    payment_id: typeof record.payment_id === "number" ? record.payment_id : null,
    transaction_id: nullableString(record.transaction_id ?? null, message),
    renewal_type: renewalType,
    previous_status: status as SubscriptionStatus,
    previous_status_label:
      typeof record.previous_status_label === "string"
        ? record.previous_status_label
        : status.replaceAll("_", " "),
    previous_start_date: nullableString(record.previous_start_date ?? null, message),
    previous_end_date: nullableString(record.previous_end_date ?? null, message),
    new_start_date: record.new_start_date,
    new_end_date: record.new_end_date,
    duration_days: record.duration_days,
    billing_cycle: cycle,
    amount: moneyString(record.amount, message),
    currency: record.currency,
    plan: {
      id: typeof plan.id === "number" ? plan.id : null,
      name: nullableString(plan.name ?? null, message),
      slug: nullableString(plan.slug ?? null, message),
      description: null,
    },
    plan_snapshot: requireRecord(record.plan_snapshot ?? {}, message),
    price_snapshot: requireRecord(record.price_snapshot ?? {}, message),
    approved_by: approvedBy,
    approved_at: nullableString(record.approved_at ?? null, message),
    created_at: nullableString(record.created_at ?? null, message),
  };
}

async function mutate(url: string, input: unknown): Promise<unknown> {
  const token = await csrfToken();

  return request(url, {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });
}

export async function getHouseSubscription(): Promise<HouseSubscription | null> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/subscription`),
    "The subscription service returned an invalid subscription response.",
  );

  if (body.subscription === null || body.subscription === undefined) {
    return null;
  }

  return parseSubscription(body.subscription);
}

export async function previewSubscriptionRenewal(
  subscriptionId: number,
  input: { billing_cycle: BillingCycle; coupon_code?: string },
): Promise<RenewalPreview> {
  const body = requireRecord(
    await mutate(
      `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/renewal/preview`,
      input,
    ),
    "The renewal service returned an invalid renewal preview.",
  );

  return {
    checkout: parseCheckoutPreview(body.checkout),
    renewal: parseRenewalInfo(body.renewal),
  };
}

export async function confirmSubscriptionRenewal(
  subscriptionId: number,
  input: { billing_cycle: BillingCycle; coupon_code?: string },
): Promise<SubscriptionOrder> {
  const body = requireRecord(
    await mutate(
      `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/renewal/confirm`,
      input,
    ),
    "The renewal service returned an invalid order.",
  );

  return parseOrder(body.order);
}

export async function getHouseRenewals(
  page = 1,
  perPage = 20,
): Promise<{ renewals: RenewalRecord[]; meta: RenewalListMeta }> {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/renewals?${query.toString()}`),
    "The renewal service returned an invalid renewal history.",
  );

  if (!Array.isArray(body.renewals)) {
    throw new Error("The renewal service returned an invalid renewal history.");
  }

  const meta = requireRecord(body.meta, "The renewal service returned invalid pagination.");

  if (
    typeof meta.current_page !== "number" ||
    typeof meta.last_page !== "number" ||
    typeof meta.per_page !== "number" ||
    typeof meta.total !== "number"
  ) {
    throw new Error("The renewal service returned invalid pagination.");
  }

  return {
    renewals: body.renewals.map(parseRenewalRecord),
    meta: {
      current_page: meta.current_page,
      last_page: meta.last_page,
      per_page: meta.per_page,
      total: meta.total,
    },
  };
}
