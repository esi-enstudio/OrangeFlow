import {
  apiBaseUrl,
  csrfToken,
  isRecord,
  request,
} from "@/lib/auth";
import type { BillingCycle } from "@/lib/billing-checkout";

export type PlanChangeType = "upgrade" | "downgrade";
export type PlanChangeStatus =
  | "pending_payment"
  | "scheduled"
  | "applied"
  | "cancelled"
  | "rejected";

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
  payment_id: number | null;
  change_type: PlanChangeType;
  status: PlanChangeStatus;
  old_plan_id: number;
  new_plan_id: number;
  old_billing_cycle: string;
  new_billing_cycle: string;
  old_duration_days: number;
  new_duration_days: number;
  effective_date: string | null;
  credit_amount: string;
  charge_amount: string;
  currency: string;
  reason: string | null;
  created_at: string | null;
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
  input: { plan_id: number; billing_cycle: BillingCycle; coupon_code?: string },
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

  return preview as unknown as PlanChangePreview;
}

export async function confirmPlanUpgrade(
  subscriptionId: number,
  input: { plan_id: number; billing_cycle: BillingCycle; coupon_code?: string },
): Promise<{ plan_change: PlanChangeRecord; order: unknown; preview: PlanChangePreview }> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/upgrade/confirm`,
    input,
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid upgrade.");
  }
  return response as unknown as {
    plan_change: PlanChangeRecord;
    order: unknown;
    preview: PlanChangePreview;
  };
}

export async function confirmPlanDowngrade(
  subscriptionId: number,
  input: { plan_id: number; billing_cycle: BillingCycle; coupon_code?: string },
): Promise<PlanChangeRecord> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/downgrade/confirm`,
    input,
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid downgrade.");
  }
  return response.plan_change as unknown as PlanChangeRecord;
}

export async function cancelPlanChange(changeId: number): Promise<PlanChangeRecord> {
  const response = await mutate(
    `${apiBaseUrl()}/api/house/plan-changes/${changeId}/cancel`,
    {},
  );
  if (!isRecord(response) || !isRecord(response.plan_change)) {
    throw new Error("The plan-change service returned an invalid cancellation.");
  }
  return response.plan_change as unknown as PlanChangeRecord;
}

export async function getPlanChanges(
  subscriptionId: number,
  page = 1,
  perPage = 20,
): Promise<{ plan_changes: PlanChangeRecord[]; meta: Record<string, number> }> {
  const query = new URLSearchParams({ page: String(page), per_page: String(perPage) });
  const response = await request(
    `${apiBaseUrl()}/api/house/subscriptions/${subscriptionId}/plan-changes?${query.toString()}`,
  );
  if (!isRecord(response) || !Array.isArray(response.plan_changes) || !isRecord(response.meta)) {
    throw new Error("The plan-change service returned invalid history.");
  }
  return response as unknown as {
    plan_changes: PlanChangeRecord[];
    meta: Record<string, number>;
  };
}
