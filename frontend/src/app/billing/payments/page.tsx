"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import Image from "next/image";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  SectionHeader,
  Skeleton,
  Spinner,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  buttonClassName,
} from "@/components/ui";
import {
  ArrowRightIcon,
  CheckCircleIcon,
  TrendUpIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import { loadBillingPaymentsPageData } from "@/lib/billing-payments-page";
import {
  formatMoney,
  getHouseOrders,
  orderStatusLabel,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";
import {
  fetchPaymentProofUrl,
  getHousePayments,
  paymentStatusLabel,
  type PaymentListMeta,
  type PaymentSubmission,
} from "@/lib/payments";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function getSectionErrorMessage(
  error: unknown,
  section: string,
  permission: string,
): string {
  if (error instanceof AuthError && error.status === 403) {
    return `You do not have permission to view ${section}. Ask your House Admin to grant ${permission}.`;
  }

  return getErrorMessage(error, `Unable to load ${section}.`);
}

function statusVariant(status: PaymentSubmission["status"]): "orange" | "green" | "violet" {
  if (status === "approved") return "green";
  if (status === "rejected") return "violet";
  return "orange";
}

function ProofViewer({ payment }: { payment: PaymentSubmission }) {
  const [url, setUrl] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const urlRef = useRef<string | null>(null);

  useEffect(() => {
    return () => {
      if (urlRef.current) {
        URL.revokeObjectURL(urlRef.current);
      }
    };
  }, []);

  if (!payment.proof_available) {
    return <span className="text-[0.8462rem] text-zinc-400">No proof</span>;
  }

  const loadProof = async () => {
    if (loading) return;
    if (url) {
      setUrl(null);
      return;
    }

    setLoading(true);
    setError("");
    try {
      const objectUrl = await fetchPaymentProofUrl(payment.id);
      urlRef.current = objectUrl;
      setUrl(objectUrl);
    } catch (proofError) {
      setError(getErrorMessage(proofError, "Unable to load payment proof."));
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="space-y-2">
      <Button
        type="button"
        variant="secondary"
        size="compact"
        disabled={loading}
        onClick={() => void loadProof()}
      >
        {loading && <Spinner className="h-3.5 w-3.5" />}
        {url ? "Hide proof" : "View proof"}
      </Button>
      {error && (
        <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
          {error}
        </p>
      )}
      {url && (
        <div className="overflow-hidden rounded-lg border border-zinc-200 bg-zinc-50 p-2 dark:border-zinc-700 dark:bg-zinc-950">
          <Image
            src={url}
            alt={`Payment proof for ${payment.transaction_id}`}
            width={480}
            height={360}
            unoptimized
            className="h-auto max-h-64 w-auto max-w-full rounded-md object-contain"
          />
          <a
            href={url}
            target="_blank"
            rel="noreferrer"
            className="mt-2 inline-flex text-[0.8462rem] font-medium text-orange-600 hover:text-orange-700 dark:text-orange-400"
          >
            Open proof in new tab
          </a>
        </div>
      )}
    </div>
  );
}

type GatewayOutcome = {
  outcome: "success" | "failed" | "cancelled" | "pending" | "error";
  order: string | null;
  reason: string | null;
};

const GATEWAY_REASON_LABELS: Record<string, string> = {
  verification_unavailable: "The gateway could not verify the payment yet. Check again in a moment.",
  reference_mismatch: "The gateway transaction did not match this order.",
  amount_mismatch: "The paid amount or currency did not match this order.",
  payment_not_applied: "The payment could not be applied to this order.",
  unknown_reference: "The payment reference was not found.",
};

function parseGatewayOutcome(search: string): GatewayOutcome | null {
  const params = new URLSearchParams(search);
  const outcome = params.get("gateway");

  if (
    outcome !== "success" &&
    outcome !== "failed" &&
    outcome !== "cancelled" &&
    outcome !== "pending" &&
    outcome !== "error"
  ) {
    return null;
  }

  const order = params.get("order");
  const reason = params.get("reason");

  return {
    outcome,
    order: order !== null && /^[A-Za-z0-9-]{1,50}$/.test(order) ? order : null,
    reason: reason !== null && Object.hasOwn(GATEWAY_REASON_LABELS, reason) ? reason : null,
  };
}

export default function BillingPaymentsPage() {
  const router = useRouter();
  const [gatewayOutcome] = useState<GatewayOutcome | null>(() =>
    typeof window === "undefined" ? null : parseGatewayOutcome(window.location.search),
  );
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [orders, setOrders] = useState<SubscriptionOrder[]>([]);
  const [payments, setPayments] = useState<PaymentSubmission[]>([]);
  const [meta, setMeta] = useState<PaymentListMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 0,
  });
  const [statusFilter, setStatusFilter] = useState("");
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [ordersError, setOrdersError] = useState("");
  const [paymentsError, setPaymentsError] = useState("");

  const refresh = useCallback(
    async (selectedStatus: string, selectedPage: number) => {
      setLoading(true);
      const result = await loadBillingPaymentsPageData(
        () => getHouseOrders("pending_payment"),
        () =>
          getHousePayments({
            status: selectedStatus || undefined,
            page: selectedPage,
            perPage: 20,
          }),
      );

      if (result.orders.status === "success") {
        setOrders(result.orders.data);
        setOrdersError("");
      } else {
        setOrders([]);
        setOrdersError(
          getSectionErrorMessage(
            result.orders.error,
            "pending orders",
            "orders.view",
          ),
        );
      }

      if (result.payments.status === "success") {
        setPayments(result.payments.data.payments);
        setMeta(result.payments.data.meta);
        setPaymentsError("");
      } else {
        setPayments([]);
        setMeta({ current_page: 1, last_page: 1, per_page: 20, total: 0 });
        setPaymentsError(
          getSectionErrorMessage(
            result.payments.error,
            "payment history",
            "payments.view",
          ),
        );
      }

      if (
        (result.orders.status === "error" &&
          result.orders.error instanceof AuthError &&
          result.orders.error.status === 401) ||
        (result.payments.status === "error" &&
          result.payments.error instanceof AuthError &&
          result.payments.error.status === 401)
      ) {
        router.replace("/login");
      }

      setLoading(false);
    },
    [router],
  );

  useEffect(() => {
    if (gatewayOutcome === null) return;

    const url = new URL(window.location.href);
    url.search = "";
    window.history.replaceState({}, "", url.toString());
  }, [gatewayOutcome]);

  useEffect(() => {
    let active = true;
    const cached = peekSessionUser();

    if (cached?.role === "super_admin") {
      router.replace("/admin/payment-methods");
      return;
    }

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role === "super_admin") {
          router.replace("/admin/payment-methods");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
        void refresh("", 1);
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setAuthError(getErrorMessage(error, "Unable to verify your session."));
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [refresh, router]);

  const handleStatusChange = (value: string) => {
    setStatusFilter(value);
    setPage(1);
    void refresh(value, 1);
  };

  const handlePageChange = (nextPage: number) => {
    setPage(nextPage);
    void refresh(statusFilter, nextPage);
  };

  if (authState === "checking") return <SessionCheckingScreen />;

  if (authState === "error" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
          <Logo />
          <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
            {authError || "Unable to verify your session."}
          </p>
          <Button
            variant="secondary"
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4"
          >
            Try again
          </Button>
        </Card>
      </main>
    );
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Payments"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Payments
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Complete payment for awaiting orders and track every manual payment submission.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Link
              href="/billing/history"
              className={buttonClassName({ variant: "secondary", size: "small" })}
            >
              Billing history
            </Link>
            <Link
              href="/billing/plans"
              className={buttonClassName({ variant: "secondary", size: "small" })}
            >
              <ArrowRightIcon className="h-4 w-4" />
              View plans
            </Link>
          </div>
        </header>

        {gatewayOutcome !== null && (
          <Alert
            variant={
              gatewayOutcome.outcome === "success"
                ? "success"
                : gatewayOutcome.outcome === "pending"
                  ? "info"
                  : "error"
            }
          >
            {gatewayOutcome.outcome === "success" &&
              (gatewayOutcome.order
                ? `Payment verified for order ${gatewayOutcome.order}. Your subscription is updated.`
                : "Payment verified. Your subscription is updated.")}
            {gatewayOutcome.outcome === "failed" &&
              "The online payment failed. You can try again from an awaiting order."}
            {gatewayOutcome.outcome === "cancelled" &&
              "The online payment was cancelled. No subscription changes were made."}
            {gatewayOutcome.outcome === "pending" &&
              "The gateway payment is still pending verification. Refresh this page in a moment."}
            {gatewayOutcome.outcome === "error" &&
              "The online payment reference was not found. No subscription changes were made."}
            {gatewayOutcome.reason && ` ${GATEWAY_REASON_LABELS[gatewayOutcome.reason]}`}
          </Alert>
        )}

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<CheckCircleIcon className="h-4 w-4" />}
            title="Orders awaiting payment"
            description="Pending orders stay active until their payment expiry window closes."
          />
          <div className="p-5">
            {ordersError ? (
              <Alert variant="error">{ordersError}</Alert>
            ) : loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : orders.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No orders are waiting for payment. Choose a plan to create a new order.
              </p>
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Order</TableHead>
                    <TableHead>Plan</TableHead>
                    <TableHead>Total</TableHead>
                    <TableHead>Expires</TableHead>
                    <TableHead className="text-right">Action</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {orders.map((order) => (
                    <TableRow key={order.id}>
                      <TableCell>
                        <p className="font-mono text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                          {order.order_number}
                        </p>
                        <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                          {orderStatusLabel(order.status, order.status_label)}
                        </p>
                      </TableCell>
                      <TableCell>{order.plan.name ?? "Selected plan"}</TableCell>
                      <TableCell className="font-medium tabular-nums text-zinc-900 dark:text-zinc-100">
                        {formatMoney(order.total, order.currency)}
                      </TableCell>
                      <TableCell className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                        {order.expires_at
                          ? new Date(order.expires_at).toLocaleString()
                          : "—"}
                      </TableCell>
                      <TableCell className="text-right">
                        <Link
                          href={`/billing/payments/submit?order=${order.id}`}
                          className={buttonClassName({ size: "compact" })}
                        >
                          Submit payment
                        </Link>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
          </div>
        </Card>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<TrendUpIcon className="h-4 w-4" />}
            title="Payment submission history"
            description="Submitted payment proofs are permanent records and only visible to this House."
            action={
              <div className="flex items-center gap-2">
                <label htmlFor="payment-status-filter" className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  Status
                </label>
                <select
                  id="payment-status-filter"
                  value={statusFilter}
                  onChange={(event) => handleStatusChange(event.target.value)}
                  disabled={Boolean(paymentsError)}
                  className="rounded-lg border border-zinc-300 bg-white px-2.5 py-1.5 text-[0.9231rem] text-zinc-800 outline-none focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200"
                >
                  <option value="">All statuses</option>
                  <option value="pending_verification">Pending verification</option>
                  <option value="approved">Approved</option>
                  <option value="rejected">Rejected</option>
                </select>
              </div>
            }
          />
          <div className="p-5">
            {paymentsError ? (
              <Alert variant="error">{paymentsError}</Alert>
            ) : loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : payments.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No payment submissions found.
              </p>
            ) : (
              <div className="space-y-4">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Order</TableHead>
                      <TableHead>Method</TableHead>
                      <TableHead>Amount</TableHead>
                      <TableHead>Transaction</TableHead>
                      <TableHead>Payment date</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead>Proof</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {payments.map((payment) => (
                      <TableRow key={payment.id} className="align-top">
                        <TableCell>
                          <p className="font-mono text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                            {payment.order?.order_number ?? `#${payment.order_id}`}
                          </p>
                          {payment.order && (
                            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              {orderStatusLabel(
                                payment.order.status,
                                payment.order.status_label ?? undefined,
                              )}
                            </p>
                          )}
                        </TableCell>
                        <TableCell>
                          <p className="font-medium text-zinc-900 dark:text-zinc-100">
                            {payment.payment_method.name ?? "Payment method"}
                          </p>
                          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            {payment.payment_method.payment_type_label}
                            {payment.payment_method.account_number
                              ? ` · ${payment.payment_method.account_number}`
                              : ""}
                          </p>
                        </TableCell>
                        <TableCell className="font-medium tabular-nums text-zinc-900 dark:text-zinc-100">
                          {formatMoney(payment.amount, payment.currency)}
                        </TableCell>
                        <TableCell>
                          <p className="font-mono text-[0.9231rem] text-zinc-800 dark:text-zinc-200">
                            {payment.transaction_id}
                          </p>
                          {payment.sender_number && (
                            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              Sender: {payment.sender_number}
                            </p>
                          )}
                        </TableCell>
                        <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                          {payment.payment_date ?? "—"}
                        </TableCell>
                        <TableCell>
                          <Badge variant={statusVariant(payment.status)}>
                            {paymentStatusLabel(payment.status)}
                          </Badge>
                          {payment.status === "rejected" && payment.rejection_reason && (
                            <p className="mt-1 max-w-[220px] text-pretty text-[0.8462rem] text-red-600 dark:text-red-400">
                              Reason: {payment.rejection_reason}
                            </p>
                          )}
                          {payment.status === "approved" && payment.verified_by && (
                            <p className="mt-1 max-w-[220px] text-pretty text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              Verified by {payment.verified_by.name}
                            </p>
                          )}
                          {payment.note && (
                            <p className="mt-1 max-w-[220px] text-pretty text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              {payment.note}
                            </p>
                          )}
                        </TableCell>
                        <TableCell>
                          <ProofViewer payment={payment} />
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>

                {meta.last_page > 1 && (
                  <div className="flex items-center justify-between gap-3">
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Page {meta.current_page} of {meta.last_page} · {meta.total} submissions
                    </p>
                    <div className="flex gap-2">
                      <Button
                        type="button"
                        variant="secondary"
                        size="compact"
                        disabled={page <= 1 || loading}
                        onClick={() => handlePageChange(page - 1)}
                      >
                        Previous
                      </Button>
                      <Button
                        type="button"
                        variant="secondary"
                        size="compact"
                        disabled={page >= meta.last_page || loading}
                        onClick={() => handlePageChange(page + 1)}
                      >
                        Next
                      </Button>
                    </div>
                  </div>
                )}
              </div>
            )}
          </div>
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
