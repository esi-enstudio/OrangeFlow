import type { SubscriptionOrder } from "@/lib/billing-checkout";
import type { PaymentListResult } from "@/lib/payments";

export type PaymentPageRequestResult<T> =
  | { status: "success"; data: T }
  | { status: "error"; error: unknown };

export async function loadBillingPaymentsPageData(
  loadOrders: () => Promise<SubscriptionOrder[]>,
  loadPayments: () => Promise<PaymentListResult>,
): Promise<{
  orders: PaymentPageRequestResult<SubscriptionOrder[]>;
  payments: PaymentPageRequestResult<PaymentListResult>;
}> {
  const [orders, payments] = await Promise.allSettled([
    loadOrders(),
    loadPayments(),
  ]);

  return {
    orders:
      orders.status === "fulfilled"
        ? { status: "success", data: orders.value }
        : { status: "error", error: orders.reason },
    payments:
      payments.status === "fulfilled"
        ? { status: "success", data: payments.value }
        : { status: "error", error: payments.reason },
  };
}
