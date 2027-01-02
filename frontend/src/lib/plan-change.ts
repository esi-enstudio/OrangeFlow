import {
  apiBaseUrl,
  csrfToken,
  isRecord,
  request,
} from "@/lib/auth";
import {
  parseOrder,
  type BillingCycle,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";

export type PlanChangeType = "upgrade" | "downgrade";
export type PlanChangeStatus =
  | "pending_payment"
  | "scheduled"
  | "applied"
  | "cancelled"
  | "rejected";

export const PLAN_CHANGE_STATUS_LABELS: Record<PlanChangeStatus, string> = {
  pending_payment: "Pending payment",
  scheduled: "Scheduled",
  applied: "Applied",
  cancelled: "Cancelled",
  rejected: "Rejected",
};

export interface PlanLimitWarning {
  key: string;
  current_limit: number;
  target_limit: number;
  message: string;
}

export interface PlanChangePreview {
  change_type: PlanChangeType;
  effective_date: string | null;
  credit_amount: string;
  charge_amount: string;
  usage_comparison_available: boolean;
  limit_warnings: PlanLimitWarning[];
  target: {
    plan: { id: number; name: string; slug: string; description: string | null };
    billing_cycle: BillingCycle;
    duration_days: number;
    plan_price: string;
    plan_discount: string;
    subtotal: string;
    coupon: unknown;
    coupon_discount: string;
    total_discount: string;
    tax_amount: string;
    total: string;
    currency: string;
  };
}

export interface PlanChangeRecord {
  id: number;
  subscription_id: number;
  order_id: number | null;
  order_number: string | null;
  order_status: string | null;
  payment_id: number | null;
  change_type: PlanChangeType;
  status: PlanChangeStatus;
  old_plan_id: number;
  new_plan_id: number;
  old_plan: { id: number; name: string | null; slug: string | null };
  new_plan: { id: number; name: string | null; slug: string | null };
  old_billing_cycle: string;
  new_billing_cycle: string;
  old_duration_days: number;
  new_duration_days: number;
  effective_date: string | null;
  credit_amount: string;
  charge_amount: string;
  currency: string;
  reason: string | null;
  limit_warnings: PlanLimitWarning[];
  usage_comparison_available: boolean;
  approved_at: string | null;
  cancelled_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PlanChangeListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PlanChangePreviewInput {
  plan_id: number;
  billing_cycle: BillingCycle;
  coupon_code?: string;
}

export interface PlanChangeConfirmInput extends PlanChangePreviewInput {
  reason?: string;
}

const VALID_STATUSES: readonly string[] = [
  "pending_payment",
  "scheduled",
  "applied",
  "cancelled",
  "rejected",
];

function nullableString(value: unknown): string | null {
  return typeof value === "string" ? value : null;
}

function parseLimitWarning(value: unknown, message: string): PlanLimitWarning {
  if (!isRecord(value)) throw new Error(message);

  if (
    typeof value.key !== "string" ||
    typeof value.current_limit !== "number" ||
    typeof value.target_limit !== "number" ||
    typeof value.message !== "string"
  ) {
    throw new Error(message);
  }

  return {
    key: value.key,
    current_limit: value.current_limit,
    target_limit: value.target_limit,
    message: value.message,
  };
}

function parsePlanSummary(
  value: unknown,
  fallbackId: number,
): { id: number; name: string | null; slug: string | null } {
  if (!isRecord(value)) {
    return { id: fallbackId, name: null, slug: null };
  }

  return {
    id: typeof value.id === "number" ? value.id : fallbackId,
    name: nullableString(value.name),
    slug: nullableString(value.slug),
  };
}

export function parsePlanChangeRecord(value: unknown): PlanChangeRecord {
  const message = "The plan-change service returned an invalid plan-change record.";
  if (!isRecord(value)) throw new Error(message);

  const changeType = value.change_type;
  const status = value.status;

  if (
    typeof value.id !== "number" ||
    typeof value.subscription_id !== "number" ||
    (changeType !== "upgrade" && changeType !== "downgrade") ||
    typeof status !== "string" ||
    !VALID_STATUSES.includes(status) ||
    typeof value.old_plan_id !== "number" ||
    typeof value.new_plan_id !== "number" ||
    typeof value.credit_amount !== "string" ||
    typeof value.charge_amount !== "string" ||
    typeof value.currency !== "string"
  ) {
    throw new Error(message);
  }

  return {
    id: value.id,
    subscription_id: value.subscription_id,
    order_id: typeof value.order_id === "number" ? value.order_id : null,
    order_number: nullableString(value.order_number),
    order_status: nullableString(value.order_status),
    payment_id: typeof value.payment_id === "number" ? value.payment_id : null,
    change_type: changeType,
    status: status as PlanChangeStatus,
    old_plan_id: value.old_plan_id,
    new_plan_id: value.new_plan_id,
    old_plan: parsePlanSummary(value.old_plan, value.old_plan_id),
    new_plan: parsePlanSummary(value.new_plan, value.new_plan_id),
    old_billing_cycle: typeof value.old_billing_cycle === "string" ? value.old_billing_cycle : "monthly",
    new_billing_cycle: typeof value.new_billing_cycle === "string" ? value.new_billing_cycle : "monthly",
    old_duration_days: typeof value.old_duration_days === "number" ? value.old_duration_days : 0,
    new_duration_days: typeof value.new_duration_days === "number" ? value.new_duration_days : 0,
    effective_date: nullableString(value.effective_date),
    credit_amount: value.credit_amount,
    charge_amount: value.charge_amount,
    currency: value.currency,
    reason: nullableString(value.reason),
    limit_warnings: Array.isArray(value.limit_warnings)
      ? value.limit_warnings.map((warning) => parseLimitWarning(warning, message))
      : [],
    usage_comparison_available: value.usage_comparison_available === true,
    approved_at: nullableString(value.approved_at),
    cancelled_at: nullableString(value.cancelled_at),
    created_at: nullableString(value.created_at),
    updated_at: nullableString(value.updated_at),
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

export async function previewPlanChange(
  subscriptionId: number,
  input: PlanChangePreviewInput,
): Promise<PlanChangePreview> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/plan-change/preview`,
    input,
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid preview.");
  }

  const preview = response.plan_change;
  if (
    (preview.change_type !== "upgrade" && preview.change_type !== "downgrade") ||
    typeof preview.credit_amount !== "string" ||
    typeof preview.charge_amount !== "string" ||
    typeof preview.usage_comparison_available !== "boolean" ||
    !Array.isArray(preview.limit_warnings) ||
    !isRecord(preview.target)
  ) {
    throw new Error("The plan-change service returned an invalid preview.");
  }

  return {
    ...(preview as unknown as PlanChangePreview),
    limit_warnings: preview.limit_warnings.map((warning) =>
      parseLimitWarning(warning, "The plan-change service returned an invalid limit warning."),
    ),
  };
}

export async function confirmPlanUpgrade(
  subscriptionId: number,
  input: PlanChangeConfirmInput,
): Promise<{ plan_change: PlanChangeRecord; order: SubscriptionOrder; preview: PlanChangePreview }> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/upgrade/confirm`,
    input,
  );
  if (
    !isRecord(response) ||
    !isRecord(response.plan_change) ||
    !isRecord(response.order)
  ) {
    throw new Error("The plan-change service returned an invalid upgrade.");
  }

  return {
    plan_change: parsePlanChangeRecord(response.plan_change),
    order: parseOrder(response.order),
    preview: response.preview as PlanChangePreview,
  };
}

export async function confirmPlanDowngrade(
  subscriptionId: number,
  input: PlanChangeConfirmInput,
): Promise<PlanChangeRecord> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/downgrade/confirm`,
    input,
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid downgrade.");
  }
  return parsePlanChangeRecord(response.plan_change);
}

export async function cancelPlanChange(
  changeId: number,
  reason?: string,
): Promise<PlanChangeRecord> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/plan-changes/${changeId}/cancel`,
    reason ? { reason } : {},
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid cancellation.");
  }
  return parsePlanChangeRecord(response.plan_change);
}

export async function getPlanChanges(
  subscriptionId: number,
  page = 1,
  perPage = 20,
): Promise<{ plan_changes: PlanChangeRecord[]; meta: PlanChangeListMeta }> {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  const response = await request(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/plan-changes?${query.toString()}`,
  );
  if (!isRecord(response) || !Array.isArray(response.plan_changes) || !isRecord(response.meta)) {
    throw new Error("The plan-change service returned invalid history.");
  }

  const meta = response.meta;
  if (
    typeof meta.current_page !== "number" ||
    typeof meta.last_page !== "number" ||
    typeof meta.per_page !== "number" ||
    typeof meta.total !== "number"
  ) {
    throw new Error("The plan-change service returned invalid history pagination.");
  }

  return {
    plan_changes: response.plan_changes.map((record) => parsePlanChangeRecord(record)),
    meta: {
      current_page: meta.current_page,
      last_page: meta.last_page,
      per_page: meta.per_page,
      total: meta.total,
    },
  };
}
