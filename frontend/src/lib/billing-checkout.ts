import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export type BillingCycle = "monthly" | "quarterly" | "yearly";

export interface BillingCycleOption {
  value: BillingCycle;
  label: string;
}

export const BILLING_CYCLE_OPTIONS: readonly BillingCycleOption[] = [
  { value: "monthly", label: "Monthly" },
  { value: "quarterly", label: "Quarterly" },
  { value: "yearly", label: "Yearly" },
];

export interface HousePlanPrice {
  id: number;
  billing_cycle: BillingCycle;
  price: string;
  discount: string;
  final_price: string;
  duration_days: number;
}

export interface HousePlanFeature {
  id: number;
  name: string;
  slug: string;
  description: string | null;
}

export interface HousePlan {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  display_order: number;
  is_popular: boolean;
  prices: HousePlanPrice[];
  features: HousePlanFeature[];
  limits: Record<string, number | null>;
}

export interface CheckoutCoupon {
  code: string;
  discount_type: "fixed" | "percentage";
  discount_value: string;
  discount: string;
}

export interface CheckoutPreview {
  plan: {
    id: number;
    name: string;
    slug: string;
    description: string | null;
  };
  billing_cycle: BillingCycle;
  duration_days: number;
  plan_price: string;
  plan_discount: string;
  subtotal: string;
  coupon: CheckoutCoupon | null;
  coupon_discount: string;
  total_discount: string;
  tax_amount: string;
  total: string;
  currency: string;
}

export interface SubscriptionOrder {
  id: number;
  order_number: string;
  status: string;
  order_type?: string;
  renewal_subscription_id?: number | null;
  house_id: string;
  plan: {
    id: number;
    name: string | null;
    slug: string | null;
    description: string | null;
  };
  billing_cycle: BillingCycle;
  duration_days: number;
  plan_price: string;
  plan_discount: string;
  subtotal: string;
  coupon_code: string | null;
  coupon_discount: string;
  total_discount: string;
  tax_amount: string;
  total: string;
  currency: string;
  status_label?: string;
  order_date?: string | null;
  expires_at: string | null;
  updated_at?: string | null;
  created_at: string | null;
}

export interface CheckoutInput {
  plan_id: number;
  billing_cycle: BillingCycle;
  coupon_code?: string;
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

function parseMoney(value: unknown, message: string): string {
  if (typeof value === "string") return value;
  if (typeof value === "number" && Number.isFinite(value)) return String(value);

  throw new Error(message);
}

export function isBillingCycle(value: unknown): value is BillingCycle {
  return value === "monthly" || value === "quarterly" || value === "yearly";
}

function parseBillingCycle(value: unknown, message: string): BillingCycle {
  if (isBillingCycle(value)) {
    return value;
  }

  throw new Error(message);
}

function parseHousePlanPrice(value: unknown): HousePlanPrice {
  const message = "The billing service returned an invalid plan price.";
  const price = requireRecord(value, message);

  if (
    typeof price.id !== "number" ||
    typeof price.duration_days !== "number"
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
  };
}

function parseHousePlanFeature(value: unknown): HousePlanFeature {
  const message = "The billing service returned an invalid plan feature.";
  const feature = requireRecord(value, message);

  if (
    typeof feature.id !== "number" ||
    typeof feature.name !== "string" ||
    typeof feature.slug !== "string"
  ) {
    throw new Error(message);
  }

  return {
    id: feature.id,
    name: feature.name,
    slug: feature.slug,
    description: nullableString(feature.description, message),
  };
}

function parseLimits(value: unknown): Record<string, number | null> {
  const message = "The billing service returned invalid plan limits.";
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

function parseHousePlan(value: unknown): HousePlan {
  const message = "The billing service returned an invalid plan.";
  const plan = requireRecord(value, message);

  if (
    typeof plan.id !== "number" ||
    typeof plan.name !== "string" ||
    typeof plan.slug !== "string" ||
    typeof plan.display_order !== "number" ||
    typeof plan.is_popular !== "boolean" ||
    !Array.isArray(plan.prices) ||
    !Array.isArray(plan.features)
  ) {
    throw new Error(message);
  }

  return {
    id: plan.id,
    name: plan.name,
    slug: plan.slug,
    description: nullableString(plan.description, message),
    display_order: plan.display_order,
    is_popular: plan.is_popular,
    prices: plan.prices.map(parseHousePlanPrice),
    features: plan.features.map(parseHousePlanFeature),
    limits: parseLimits(plan.limits),
  };
}

function parseCheckoutCoupon(value: unknown): CheckoutCoupon {
  const message = "The billing service returned an invalid coupon.";
  const coupon = requireRecord(value, message);
  const discountType = coupon.discount_type;

  if (
    typeof coupon.code !== "string" ||
    (discountType !== "fixed" && discountType !== "percentage")
  ) {
    throw new Error(message);
  }

  return {
    code: coupon.code,
    discount_type: discountType,
    discount_value: parseMoney(coupon.discount_value, message),
    discount: parseMoney(coupon.discount, message),
  };
}

export function parseCheckoutPreview(value: unknown): CheckoutPreview {
  const message = "The billing service returned an invalid checkout summary.";
  const checkout = requireRecord(value, message);
  const plan = requireRecord(checkout.plan, message);

  if (typeof plan.id !== "number" || typeof plan.name !== "string" || typeof plan.slug !== "string") {
    throw new Error(message);
  }

  if (typeof checkout.duration_days !== "number" || typeof checkout.currency !== "string") {
    throw new Error(message);
  }

  return {
    plan: {
      id: plan.id,
      name: plan.name,
      slug: plan.slug,
      description: nullableString(plan.description, message),
    },
    billing_cycle: parseBillingCycle(checkout.billing_cycle, message),
    duration_days: checkout.duration_days,
    plan_price: parseMoney(checkout.plan_price, message),
    plan_discount: parseMoney(checkout.plan_discount, message),
    subtotal: parseMoney(checkout.subtotal, message),
    coupon: checkout.coupon === null ? null : parseCheckoutCoupon(checkout.coupon),
    coupon_discount: parseMoney(checkout.coupon_discount, message),
    total_discount: parseMoney(checkout.total_discount, message),
    tax_amount: parseMoney(checkout.tax_amount, message),
    total: parseMoney(checkout.total, message),
    currency: checkout.currency,
  };
}

export function parseOrder(value: unknown): SubscriptionOrder {
  const message = "The billing service returned an invalid order.";
  const order = requireRecord(value, message);
  const plan = requireRecord(order.plan, message);

  if (
    typeof order.id !== "number" ||
    typeof order.order_number !== "string" ||
    typeof order.status !== "string" ||
    typeof order.house_id !== "string" ||
    typeof order.duration_days !== "number" ||
    typeof order.currency !== "string" ||
    typeof plan.id !== "number"
  ) {
    throw new Error(message);
  }

  return {
    id: order.id,
    order_number: order.order_number,
    status: order.status,
    order_type: typeof order.order_type === "string" ? order.order_type : undefined,
    renewal_subscription_id:
      typeof order.renewal_subscription_id === "number" ? order.renewal_subscription_id : null,
    house_id: order.house_id,
    plan: {
      id: plan.id,
      name: nullableString(plan.name, message),
      slug: nullableString(plan.slug, message),
      description: nullableString(plan.description, message),
    },
    billing_cycle: parseBillingCycle(order.billing_cycle, message),
    duration_days: order.duration_days,
    plan_price: parseMoney(order.plan_price, message),
    plan_discount: parseMoney(order.plan_discount, message),
    subtotal: parseMoney(order.subtotal, message),
    coupon_code: nullableString(order.coupon_code, message),
    coupon_discount: parseMoney(order.coupon_discount, message),
    total_discount: parseMoney(order.total_discount, message),
    tax_amount: parseMoney(order.tax_amount, message),
    total: parseMoney(order.total, message),
    currency: order.currency,
    status_label:
      typeof order.status_label === "string" ? order.status_label : undefined,
    order_date: nullableString(order.order_date, message),
    expires_at: nullableString(order.expires_at, message),
    updated_at: nullableString(order.updated_at, message),
    created_at: nullableString(order.created_at, message),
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

export async function getHousePlans(): Promise<HousePlan[]> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/plans`),
    "The billing service returned an invalid plan list.",
  );

  if (!Array.isArray(body.plans)) {
    throw new Error("The billing service returned an invalid plan list.");
  }

  return body.plans.map(parseHousePlan);
}

export async function getPublicPlans(): Promise<HousePlan[]> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/plans`),
    "The billing service returned an invalid plan list.",
  );

  if (!Array.isArray(body.plans)) {
    throw new Error("The billing service returned an invalid plan list.");
  }

  return body.plans.map(parseHousePlan);
}

export async function previewCheckout(input: CheckoutInput): Promise<CheckoutPreview> {
  const body = requireRecord(
    await mutate(`${apiBaseUrl()}/api/house/checkout/preview`, input),
    "The billing service returned an invalid checkout summary.",
  );

  return parseCheckoutPreview(body.checkout);
}

export async function confirmCheckout(input: CheckoutInput): Promise<SubscriptionOrder> {
  const body = requireRecord(
    await mutate(`${apiBaseUrl()}/api/house/checkout/confirm`, input),
    "The billing service returned an invalid order.",
  );

  return parseOrder(body.order);
}

export async function getHouseOrder(orderId: number): Promise<SubscriptionOrder> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/orders/${orderId}`),
    "The billing service returned an invalid order.",
  );

  return parseOrder(body.order);
}

export async function getHouseOrders(status?: string): Promise<SubscriptionOrder[]> {
  const query = new URLSearchParams();

  if (status) {
    query.set("status", status);
  }

  const serialized = query.toString();
  const suffix = serialized ? `?${serialized}` : "";
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/orders${suffix}`),
    "The billing service returned an invalid order list.",
  );

  if (!Array.isArray(body.orders)) {
    throw new Error("The billing service returned an invalid order list.");
  }

  return body.orders.map(parseOrder);
}

export function billingCycleLabel(cycle: BillingCycle): string {
  return BILLING_CYCLE_OPTIONS.find((option) => option.value === cycle)?.label ?? cycle;
}

export function orderStatusLabel(status: string, fallbackLabel?: string): string {
  const labels: Record<string, string> = {
    pending_payment: "Payment awaiting",
    payment_submitted: "Payment submitted",
    paid: "Paid",
    cancelled: "Cancelled",
    expired: "Expired",
  };

  return labels[status] ?? fallbackLabel ?? status.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
}

export function formatLimitValue(value: number | null | undefined): string {
  if (value === null) return "Unlimited";
  if (value === undefined) return "—";

  return value.toLocaleString("en-US");
}

export function formatLimitLabel(key: string): string {
  const label = key.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());

  return key === "storage_limit_mb" ? "Storage limit (MB)" : label;
}

export function formatMoney(amount: string, currency = "BDT"): string {
  const normalized = amount.trim();
  const negative = normalized.startsWith("-");
  const unsigned = negative ? normalized.slice(1) : normalized;
  const [wholePart = "0", fractionPart = ""] = unsigned.split(".");
  const groupedWhole = wholePart.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  const fraction = fractionPart.padEnd(2, "0").slice(0, 2);
  const number = fraction === "00" ? groupedWhole : `${groupedWhole}.${fraction}`;
  const prefix = currency === "BDT" ? "৳" : `${currency} `;

  return `${negative ? "-" : ""}${prefix}${number}`;
}
