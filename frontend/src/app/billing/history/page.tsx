"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Badge, Button, Card, SectionHeader, Skeleton, buttonClassName } from "@/components/ui";
import { CalendarIcon, CheckCircleIcon, TrendUpIcon } from "@/components/icons";
import { getSessionUser, peekSessionUser, type AuthUser } from "@/lib/auth";
import {
  downloadInvoicePdf,
  getHouseBillingHistory,
  type BillingHistory,
  type InvoiceRecord,
} from "@/lib/invoices";
import { formatMoney } from "@/lib/billing-checkout";
import {
  PLAN_CHANGE_STATUS_LABELS,
  type PlanChangeRecord,
  type PlanChangeStatus,
} from "@/lib/plan-change";
import { formatSubscriptionCycle, formatSubscriptionDate } from "@/lib/subscription-display";

function planChangeStatusVariant(
  status: PlanChangeStatus,
): "green" | "orange" | "violet" {
  if (status === "applied") return "green";
  if (status === "pending_payment" || status === "scheduled") return "orange";
  return "violet";
}

function planChangeSummary(change: PlanChangeRecord): string {
  const oldPlan = change.old_plan.name ?? `Plan #${change.old_plan_id}`;
  const newPlan = change.new_plan.name ?? `Plan #${change.new_plan_id}`;
  return `${oldPlan} → ${newPlan}`;
}

function formatIsoDate(value: string | null): string {
  if (!value) return "—";
  return formatSubscriptionDate(value.slice(0, 10));
}

function snapshotText(snapshot: Record<string, unknown>, key: string): string {
  const value = snapshot[key];
  return typeof value === "string" ? value : "";
}

function periodLabel(start: string | null, end: string | null): string {
  if (!start && !end) return "—";
  return `${formatSubscriptionDate(start)} – ${formatSubscriptionDate(end)}`;
}

export default function BillingHistoryPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [history, setHistory] = useState<BillingHistory | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [downloadError, setDownloadError] = useState("");

  useEffect(() => {
    let active = true;
    getSessionUser()
      .then((sessionUser) => {
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role === "super_admin") {
          router.replace("/admin/invoices");
          return;
        }
        setUser(sessionUser);
        return getHouseBillingHistory();
      })
      .then((result) => {
        if (active && result) {
          setHistory(result);
        }
      })
      .catch((loadError: unknown) => {
        if (active) {
          setError(loadError instanceof Error ? loadError.message : "Unable to load billing history.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [router]);

  if (!user) {
    return <main className="p-6">Checking your session...</main>;
  }

  const handleDownload = async (invoice: InvoiceRecord) => {
    setDownloadError("");
    try {
      await downloadInvoicePdf(invoice);
    } catch (downloadException) {
      setDownloadError(
        downloadException instanceof Error
          ? downloadException.message
          : "Unable to download invoice PDF.",
      );
    }
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Billing"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1080px] space-y-5">
        <header>
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900">
            Billing history
          </h1>
          <p className="mt-1 text-zinc-500">
            Orders, payments, invoices, subscription renewals, and plan changes for this House.
          </p>
        </header>

        {error && <Alert variant="error">{error}</Alert>}
        {downloadError && <Alert variant="error">{downloadError}</Alert>}

        {loading ? (
          <Card className="p-5"><Skeleton className="h-32 w-full" /></Card>
        ) : history ? (
          <>
            <Card className="overflow-hidden">
              <SectionHeader
                icon={<CalendarIcon className="h-4 w-4" />}
                title="All Orders"
                description={`${history.orders.length} stored subscription order${history.orders.length === 1 ? "" : "s"}.`}
              />
              <div className="space-y-2 p-5">
                {history.orders.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500">No orders yet.</p>
                ) : history.orders.map((order) => (
                  <div
                    key={order.id}
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3"
                  >
                    <div className="min-w-0">
                      <p className="font-mono text-[0.9231rem] font-medium text-zinc-900">
                        {order.order_number}
                      </p>
                      <p className="text-[0.8462rem] text-zinc-500">
                        {order.plan_name ?? "Plan"}
                        {order.billing_cycle ? ` · ${formatSubscriptionCycle(order.billing_cycle)}` : ""}
                        {" · "}
                        {formatIsoDate(order.created_at)}
                      </p>
                    </div>
                    <div className="flex items-center gap-3">
                      <span className="text-[0.9231rem] font-medium tabular-nums">
                        {formatMoney(order.total, order.currency)}
                      </span>
                      <Badge variant="violet">{order.status_label || order.status}</Badge>
                    </div>
                  </div>
                ))}
              </div>
            </Card>

            <Card className="overflow-hidden">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="All Payments"
                description={`${history.payments.length} stored payment record${history.payments.length === 1 ? "" : "s"}.`}
              />
              <div className="space-y-2 p-5">
                {history.payments.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500">No payments yet.</p>
                ) : history.payments.map((payment) => (
                  <div
                    key={payment.id}
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3"
                  >
                    <div className="min-w-0">
                      <p className="font-mono text-[0.9231rem] font-medium text-zinc-900">
                        {payment.transaction_id}
                      </p>
                      <p className="text-[0.8462rem] text-zinc-500">
                        {payment.method_name ?? (payment.channel === "gateway" ? "Online gateway" : "Manual payment")}
                        {payment.order_number ? ` · ${payment.order_number}` : ""}
                        {" · "}
                        {formatSubscriptionDate(payment.payment_date)}
                      </p>
                    </div>
                    <div className="flex items-center gap-3">
                      <span className="text-[0.9231rem] font-medium tabular-nums">
                        {formatMoney(payment.amount, payment.currency)}
                      </span>
                      <Badge variant={payment.status === "approved" ? "green" : payment.status === "rejected" ? "violet" : "orange"}>
                        {payment.status_label || payment.status}
                      </Badge>
                    </div>
                  </div>
                ))}
              </div>
            </Card>

            <Card className="overflow-hidden">
              <SectionHeader
                icon={<CheckCircleIcon className="h-4 w-4" />}
                title="All Invoices"
                description="Immutable invoices generated after payment approval."
              />
              <div className="space-y-2 p-5">
                {history.invoices.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500">No invoices yet.</p>
                ) : history.invoices.map((invoice) => (
                  <div
                    key={invoice.id}
                    className="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3"
                  >
                    <div className="min-w-0 space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="font-mono font-medium text-zinc-900">{invoice.invoice_number}</p>
                        <Badge variant="green">{invoice.status_label}</Badge>
                      </div>
                      <p className="text-[0.8462rem] text-zinc-500">
                        {snapshotText(invoice.plan_snapshot, "name") || "Plan"}
                        {" · "}
                        {periodLabel(invoice.billing_period_start, invoice.billing_period_end)}
                      </p>
                      <p className="text-[0.8462rem] text-zinc-500">
                        {snapshotText(invoice.payment_method_snapshot, "name") || "Manual payment"}
                        {" · "}
                        {invoice.transaction_id}
                        {" · "}
                        {formatSubscriptionDate(invoice.payment_date)}
                      </p>
                      <p className="text-[0.8462rem] text-zinc-500">
                        Subtotal {formatMoney(invoice.subtotal, invoice.currency)}
                        {" · "}Discount {formatMoney(invoice.discount, invoice.currency)}
                        {" · "}Tax {formatMoney(invoice.tax, invoice.currency)}
                        {" · "}Paid {formatMoney(invoice.paid_amount, invoice.currency)}
                      </p>
                    </div>
                    <div className="flex items-center gap-3">
                      <span className="text-[0.9231rem] font-semibold tabular-nums">
                        {formatMoney(invoice.total, invoice.currency)}
                      </span>
                      <Button
                        type="button"
                        variant="secondary"
                        size="small"
                        onClick={() => void handleDownload(invoice)}
                      >
                        Download PDF
                      </Button>
                    </div>
                  </div>
                ))}
              </div>
            </Card>

            <Card className="overflow-hidden">
              <SectionHeader
                icon={<CalendarIcon className="h-4 w-4" />}
                title="Subscription Renewals"
                description={`${history.renewals.length} stored renewal record${history.renewals.length === 1 ? "" : "s"}.`}
              />
              <div className="space-y-2 p-5">
                {history.renewals.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500">No renewals yet.</p>
                ) : history.renewals.map((renewal) => (
                  <div
                    key={renewal.id}
                    className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-zinc-200 p-3"
                  >
                    <div className="min-w-0">
                      <p className="font-medium text-zinc-900">
                        {renewal.plan_name ?? "Plan"}
                        {renewal.billing_cycle ? ` · ${formatSubscriptionCycle(renewal.billing_cycle)}` : ""}
                      </p>
                      <p className="text-[0.8462rem] text-zinc-500">
                        {formatSubscriptionDate(renewal.new_start_date)} –{" "}
                        {formatSubscriptionDate(renewal.new_end_date)}
                        {renewal.transaction_id ? ` · ${renewal.transaction_id}` : ""}
                        {" · "}
                        {formatIsoDate(renewal.approved_at)}
                      </p>
                    </div>
                    <span className="text-[0.9231rem] font-medium tabular-nums">
                      {formatMoney(renewal.amount, renewal.currency)}
                    </span>
                  </div>
                ))}
              </div>
            </Card>

            <Card className="overflow-hidden">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Plan Changes"
                description={`${history.plan_changes.length} immutable plan-change record${history.plan_changes.length === 1 ? "" : "s"}.`}
                action={
                  <Link
                    href="/billing/plan-change"
                    className={buttonClassName({ variant: "secondary", size: "small" })}
                  >
                    Manage plan
                  </Link>
                }
              />
              <div className="space-y-2 p-5">
                {history.plan_changes.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500">No plan changes yet.</p>
                ) : (
                  history.plan_changes.map((change) => (
                    <div
                      key={change.id}
                      className="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800"
                    >
                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          <p className="font-medium text-zinc-900 dark:text-zinc-100">
                            {planChangeSummary(change)}
                          </p>
                          <Badge variant={planChangeStatusVariant(change.status)}>
                            {PLAN_CHANGE_STATUS_LABELS[change.status]}
                          </Badge>
                          <Badge variant="blue">
                            {change.change_type === "upgrade" ? "Upgrade" : "Downgrade"}
                          </Badge>
                        </div>
                        <p className="mt-1 text-[0.8462rem] text-zinc-500">
                          {formatSubscriptionCycle(change.old_billing_cycle)} →{" "}
                          {formatSubscriptionCycle(change.new_billing_cycle)} ·{" "}
                          {change.effective_date
                            ? `Effective ${formatSubscriptionDate(change.effective_date)}`
                            : `Created ${formatSubscriptionDate(change.created_at?.slice(0, 10) ?? null)}`}
                          {change.order_number ? ` · Order ${change.order_number}` : ""}
                        </p>
                        {change.reason && (
                          <p className="mt-1 text-[0.8462rem] text-zinc-500">
                            Reason: {change.reason}
                          </p>
                        )}
                      </div>
                      <div className="text-right text-[0.8462rem] text-zinc-500">
                        {change.change_type === "upgrade" && (
                          <>
                            <p>Credit: {formatMoney(change.credit_amount, change.currency)}</p>
                            <p>Payable: {formatMoney(change.charge_amount, change.currency)}</p>
                          </>
                        )}
                      </div>
                    </div>
                  ))
                )}
              </div>
            </Card>
          </>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}
