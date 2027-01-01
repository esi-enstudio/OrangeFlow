"use client";

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  Label,
  SectionHeader,
  Skeleton,
  Spinner,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui";
import { CheckCircleIcon, TrendUpIcon, XIcon } from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import { formatMoney, orderStatusLabel } from "@/lib/billing-checkout";
import {
  approveAdminPayment,
  fetchAdminPaymentProofUrl,
  getAdminPayment,
  getAdminPaymentSummary,
  getAdminPayments,
  paymentStatusLabel,
  rejectAdminPayment,
  type AdminPaymentSubmission,
  type PaymentListMeta,
  type PaymentSummary,
} from "@/lib/payments";

const textareaClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

const INITIAL_STATUS_FILTER = "pending_verification";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function statusVariant(status: AdminPaymentSubmission["status"]): "orange" | "green" | "violet" {
  if (status === "approved") return "green";
  if (status === "rejected") return "violet";
  return "orange";
}

function formatDateTime(value: string | null): string {
  if (!value) return "—";

  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function formatCycle(cycle: string | null): string {
  if (!cycle) return "—";

  return cycle.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
}

function DetailRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4">
      <dt className="text-zinc-500 dark:text-zinc-400">{label}</dt>
      <dd className="text-right font-medium text-zinc-900 dark:text-zinc-100">{children}</dd>
    </div>
  );
}

function AdminProofViewer({ payment }: { payment: AdminPaymentSubmission }) {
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
    return <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">No screenshot was uploaded.</p>;
  }

  const toggleProof = async () => {
    if (loading) return;

    if (url) {
      URL.revokeObjectURL(url);
      urlRef.current = null;
      setUrl(null);
      return;
    }

    setLoading(true);
    setError("");
    try {
      const objectUrl = await fetchAdminPaymentProofUrl(payment.id);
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
        size="small"
        disabled={loading}
        onClick={() => void toggleProof()}
      >
        {loading && <Spinner className="h-4 w-4" />}
        {url ? "Hide screenshot" : "View screenshot"}
      </Button>
      {error && (
        <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
          {error}
        </p>
      )}
      {url && (
        <div className="overflow-hidden rounded-xl border border-zinc-200 bg-zinc-50 p-2 dark:border-zinc-700 dark:bg-zinc-950">
          <Image
            src={url}
            alt={`Payment proof for transaction ${payment.transaction_id}`}
            width={720}
            height={540}
            unoptimized
            className="h-auto max-h-[420px] w-auto max-w-full rounded-lg object-contain"
          />
          <a
            href={url}
            target="_blank"
            rel="noreferrer"
            className="mt-2 inline-flex text-[0.8462rem] font-medium text-orange-600 hover:text-orange-700 dark:text-orange-400"
          >
            Open screenshot in new tab
          </a>
        </div>
      )}
    </div>
  );
}

export default function AdminPaymentsPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [summary, setSummary] = useState<PaymentSummary | null>(null);
  const [payments, setPayments] = useState<AdminPaymentSubmission[]>([]);
  const [meta, setMeta] = useState<PaymentListMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 0,
  });
  const [statusFilter, setStatusFilter] = useState(INITIAL_STATUS_FILTER);
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [selected, setSelected] = useState<AdminPaymentSubmission | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailError, setDetailError] = useState("");
  const [busyAction, setBusyAction] = useState<"approve" | "reject" | null>(null);
  const [rejectionReason, setRejectionReason] = useState("");
  const [rejectError, setRejectError] = useState("");
  const detailRef = useRef<HTMLDivElement>(null);

  const refresh = useCallback(async (selectedStatus: string, selectedPage: number) => {
    setLoading(true);
    try {
      const [summaryResult, listResult] = await Promise.all([
        getAdminPaymentSummary(),
        getAdminPayments({
          status: selectedStatus || undefined,
          page: selectedPage,
          perPage: 20,
        }),
      ]);
      setSummary(summaryResult);
      setPayments(listResult.payments);
      setMeta(listResult.meta);
      setLoadError("");
    } catch (error) {
      setLoadError(getErrorMessage(error, "Unable to load payment verification data."));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role !== "super_admin") {
          router.replace("/dashboard");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
        void refresh(INITIAL_STATUS_FILTER, 1);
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
    setPageError("");
    setPageSuccess("");
    void refresh(value, 1);
  };

  const handlePageChange = (nextPage: number) => {
    setPage(nextPage);
    void refresh(statusFilter, nextPage);
  };

  const openDetail = async (paymentId: number) => {
    if (detailLoading) return;

    setPageError("");
    setPageSuccess("");
    setDetailError("");
    setRejectError("");
    setRejectionReason("");
    setDetailLoading(true);
    try {
      const payment = await getAdminPayment(paymentId);
      setSelected(payment);
      requestAnimationFrame(() => {
        detailRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
      });
    } catch (error) {
      setDetailError(getErrorMessage(error, "Unable to load payment details."));
    } finally {
      setDetailLoading(false);
    }
  };

  const closeDetail = () => {
    if (busyAction) return;
    setSelected(null);
    setDetailError("");
    setRejectError("");
    setRejectionReason("");
  };

  const handleApprove = async () => {
    if (!selected || busyAction) return;

    setBusyAction("approve");
    setPageError("");
    setPageSuccess("");
    setRejectError("");
    try {
      const updated = await approveAdminPayment(selected.id);
      setSelected(updated);
      setRejectionReason("");
      setPageSuccess(
        `Payment approved for order ${updated.order?.order_number ?? `#${updated.order_id}`}. The order is marked paid.`,
      );
      await refresh(statusFilter, page);
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to approve the payment."));
    } finally {
      setBusyAction(null);
    }
  };

  const handleReject = async () => {
    if (!selected || busyAction) return;

    const reason = rejectionReason.trim();
    if (reason.length === 0) {
      setRejectError("Enter a rejection reason.");
      return;
    }

    setBusyAction("reject");
    setPageError("");
    setPageSuccess("");
    setRejectError("");
    try {
      const updated = await rejectAdminPayment(selected.id, reason);
      setSelected(updated);
      setRejectionReason("");
      setPageSuccess(
        `Payment rejected for order ${updated.order?.order_number ?? `#${updated.order_id}`}.`,
      );
      await refresh(statusFilter, page);
    } catch (error) {
      if (error instanceof AuthError && error.fieldErrors.rejection_reason?.[0]) {
        setRejectError(error.fieldErrors.rejection_reason[0]);
      }
      setPageError(getErrorMessage(error, "Unable to reject the payment."));
    } finally {
      setBusyAction(null);
    }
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

  const summaryCards: ReadonlyArray<{ label: string; value: string }> = summary
    ? [
        { label: "Total payments", value: summary.total_payments.toLocaleString("en-US") },
        { label: "Pending", value: summary.pending_payments.toLocaleString("en-US") },
        { label: "Approved", value: summary.approved_payments.toLocaleString("en-US") },
        { label: "Rejected", value: summary.rejected_payments.toLocaleString("en-US") },
        {
          label: "Total collected",
          value: formatMoney(summary.total_collected_amount, summary.currency),
        },
      ]
    : [];

  const orderNumber = selected
    ? selected.order?.order_number ?? `#${selected.order_id}`
    : "";
  const houseName = selected ? selected.house?.name ?? "House" : "";

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Payment Verification"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Payment verification
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Review manual payment submissions, verify amounts and transaction IDs, then approve or reject.
            </p>
          </div>
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
        </div>

        <section aria-label="Payment summary" className="grid grid-cols-2 gap-3 lg:grid-cols-5">
          {loading && !summary
            ? Array.from({ length: 5 }).map((_, index) => (
                <Card key={index} className="p-4">
                  <Skeleton className="h-4 w-24" />
                  <Skeleton className="mt-2 h-7 w-20" />
                </Card>
              ))
            : summaryCards.map((card) => (
                <Card key={card.label} className="min-w-0 p-4">
                  <p className="truncate text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                    {card.label}
                  </p>
                  <p className="mt-1 truncate text-[1.4615rem] font-semibold tabular-nums tracking-tight text-zinc-900 dark:text-zinc-100">
                    {card.value}
                  </p>
                </Card>
              ))}
        </section>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<TrendUpIcon className="h-4 w-4" />}
            title="Manual payment queue"
            description="Every submission keeps its payment method snapshot, proof, and audit trail."
            action={
              <div className="flex items-center gap-2">
                <label
                  htmlFor="admin-payment-status-filter"
                  className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                >
                  Status
                </label>
                <select
                  id="admin-payment-status-filter"
                  value={statusFilter}
                  onChange={(event) => handleStatusChange(event.target.value)}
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
            {loadError && <Alert variant="error">{loadError}</Alert>}
            {loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : payments.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                {statusFilter === "pending_verification"
                  ? "No payments are waiting for verification."
                  : "No payment submissions found."}
              </p>
            ) : (
              <div className="space-y-4">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Submitted</TableHead>
                      <TableHead>House</TableHead>
                      <TableHead>Order</TableHead>
                      <TableHead>Transaction</TableHead>
                      <TableHead>Amount</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead className="text-right">Action</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {payments.map((payment) => (
                      <TableRow
                        key={payment.id}
                        className={selected?.id === payment.id ? "bg-orange-50/50 dark:bg-orange-500/5" : undefined}
                      >
                        <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                          {formatDateTime(payment.created_at)}
                        </TableCell>
                        <TableCell>
                          <p className="font-medium text-zinc-900 dark:text-zinc-100">
                            {payment.house?.name ?? "House"}
                          </p>
                          {payment.house?.code && (
                            <p className="font-mono text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              {payment.house.code}
                            </p>
                          )}
                        </TableCell>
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
                          <p className="font-mono text-[0.9231rem] text-zinc-800 dark:text-zinc-200">
                            {payment.transaction_id}
                          </p>
                          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            {payment.payment_method.name ?? "Payment method"}
                            {payment.sender_number ? ` · ${payment.sender_number}` : ""}
                          </p>
                        </TableCell>
                        <TableCell className="whitespace-nowrap font-medium tabular-nums text-zinc-900 dark:text-zinc-100">
                          {formatMoney(payment.amount, payment.currency)}
                        </TableCell>
                        <TableCell>
                          <Badge variant={statusVariant(payment.status)}>
                            {paymentStatusLabel(payment.status)}
                          </Badge>
                        </TableCell>
                        <TableCell className="text-right">
                          <Button
                            type="button"
                            variant="secondary"
                            size="compact"
                            disabled={detailLoading}
                            onClick={() => void openDetail(payment.id)}
                          >
                            Review
                          </Button>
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

        {detailError && <Alert variant="error">{detailError}</Alert>}

        {detailLoading && !selected && (
          <Card className="p-5" role="status" aria-live="polite">
            <Skeleton className="h-6 w-48" />
            <Skeleton className="mt-3 h-24 w-full" />
          </Card>
        )}

        {selected && (
          <div ref={detailRef} className="scroll-mt-24">
            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<CheckCircleIcon className="h-4 w-4" />}
                title={`Review payment #${selected.id}`}
                description={`${orderNumber} · ${houseName}`}
                action={
                  <Button
                    type="button"
                    variant="secondary"
                    size="small"
                    disabled={busyAction !== null}
                    onClick={closeDetail}
                  >
                    <XIcon className="h-4 w-4" />
                    Close
                  </Button>
                }
              />
              <div className="space-y-6 p-5">
                <div className="flex flex-wrap items-center gap-2">
                  <Badge variant={statusVariant(selected.status)}>
                    {paymentStatusLabel(selected.status)}
                  </Badge>
                  {selected.verified_by && (
                    <span className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                      Verified by{" "}
                      <span className="font-medium text-zinc-800 dark:text-zinc-200">
                        {selected.verified_by.name}
                      </span>
                      {selected.verified_at ? ` · ${formatDateTime(selected.verified_at)}` : ""}
                    </span>
                  )}
                </div>

                {selected.status === "rejected" && selected.rejection_reason && (
                  <div
                    role="note"
                    className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-300"
                  >
                    <p className="font-semibold">Rejection reason</p>
                    <p className="mt-1 whitespace-pre-wrap">{selected.rejection_reason}</p>
                  </div>
                )}

                <div className="grid gap-6 md:grid-cols-2">
                  <section aria-label="Payment details">
                    <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      Payment details
                    </h3>
                    <dl className="mt-3 space-y-2.5 text-[0.9231rem]">
                      <DetailRow label="Amount">
                        <span className="tabular-nums">
                          {formatMoney(selected.amount, selected.currency)}
                        </span>
                      </DetailRow>
                      <DetailRow label="Sender number">
                        {selected.sender_number ?? "—"}
                      </DetailRow>
                      <DetailRow label="Transaction ID">
                        <span className="font-mono">{selected.transaction_id}</span>
                      </DetailRow>
                      <DetailRow label="Payment date">{selected.payment_date ?? "—"}</DetailRow>
                      <DetailRow label="Note">
                        <span className="whitespace-pre-wrap">{selected.note ?? "—"}</span>
                      </DetailRow>
                      <DetailRow label="Submitted by">
                        {selected.submitted_by?.name ?? "—"}
                      </DetailRow>
                      <DetailRow label="Submitted at">
                        {formatDateTime(selected.created_at)}
                      </DetailRow>
                    </dl>
                  </section>

                  <section aria-label="House information">
                    <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      House information
                    </h3>
                    <dl className="mt-3 space-y-2.5 text-[0.9231rem]">
                      <DetailRow label="Name">{selected.house?.name ?? "—"}</DetailRow>
                      <DetailRow label="Code">
                        <span className="font-mono">{selected.house?.code ?? "—"}</span>
                      </DetailRow>
                      <DetailRow label="Email">{selected.house?.email ?? "—"}</DetailRow>
                      <DetailRow label="District">{selected.house?.district ?? "—"}</DetailRow>
                      <DetailRow label="Region">{selected.house?.region ?? "—"}</DetailRow>
                      <DetailRow label="Address">
                        <span className="whitespace-pre-wrap">{selected.house?.address ?? "—"}</span>
                      </DetailRow>
                      <DetailRow label="Status">
                        {selected.house ? (
                          <Badge variant={selected.house.is_active ? "green" : "violet"}>
                            {selected.house.is_active ? "Active" : "Inactive"}
                          </Badge>
                        ) : (
                          "—"
                        )}
                      </DetailRow>
                    </dl>
                  </section>

                  <section aria-label="Order information">
                    <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      Order information
                    </h3>
                    <dl className="mt-3 space-y-2.5 text-[0.9231rem]">
                      <DetailRow label="Order number">
                        <span className="font-mono">{selected.order?.order_number ?? "—"}</span>
                      </DetailRow>
                      <DetailRow label="Order status">
                        {selected.order
                          ? orderStatusLabel(selected.order.status, selected.order.status_label ?? undefined)
                          : "—"}
                      </DetailRow>
                      <DetailRow label="Plan">{selected.order?.plan?.name ?? "—"}</DetailRow>
                      <DetailRow label="Billing cycle">
                        {formatCycle(selected.order?.billing_cycle ?? null)}
                      </DetailRow>
                      <DetailRow label="Duration">
                        {selected.order?.duration_days != null
                          ? `${selected.order.duration_days} days`
                          : "—"}
                      </DetailRow>
                      <DetailRow label="Order total">
                        <span className="tabular-nums">
                          {selected.order
                            ? formatMoney(selected.order.total, selected.order.currency)
                            : "—"}
                        </span>
                      </DetailRow>
                      <DetailRow label="Order created">
                        {formatDateTime(selected.order?.created_at ?? null)}
                      </DetailRow>
                      <DetailRow label="Expires">
                        {formatDateTime(selected.order?.expires_at ?? null)}
                      </DetailRow>
                    </dl>
                  </section>

                  <section aria-label="Payment method">
                    <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      Payment method
                    </h3>
                    <dl className="mt-3 space-y-2.5 text-[0.9231rem]">
                      <DetailRow label="Name">
                        {selected.payment_method.name ?? "—"}
                      </DetailRow>
                      <DetailRow label="Type">
                        {selected.payment_method.payment_type_label ?? "—"}
                      </DetailRow>
                      <DetailRow label="Account number">
                        {selected.payment_method.account_number ?? "—"}
                      </DetailRow>
                      <DetailRow label="Account type">
                        {selected.payment_method.account_type ?? "—"}
                      </DetailRow>
                      <DetailRow label="Instructions">
                        <span className="whitespace-pre-wrap">
                          {selected.payment_method.instructions ?? "—"}
                        </span>
                      </DetailRow>
                    </dl>
                  </section>
                </div>

                <section aria-label="Payment screenshot">
                  <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                    Screenshot
                  </h3>
                  <div className="mt-3">
                    <AdminProofViewer key={selected.id} payment={selected} />
                  </div>
                </section>

                {selected.status === "pending_verification" ? (
                  <section
                    aria-label="Verification actions"
                    className="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800"
                  >
                    <h3 className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      Verification decision
                    </h3>
                    <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Approving marks the payment approved and the order paid. A decision cannot be changed later.
                    </p>
                    <div className="mt-4 flex flex-wrap items-center gap-2">
                      <Button
                        type="button"
                        disabled={busyAction !== null}
                        onClick={() => void handleApprove()}
                      >
                        {busyAction === "approve" && <Spinner className="h-4 w-4" />}
                        Approve payment
                      </Button>
                    </div>
                    <div className="mt-4">
                      <Label htmlFor="admin-rejection-reason">Rejection reason</Label>
                      <textarea
                        id="admin-rejection-reason"
                        rows={3}
                        maxLength={1000}
                        value={rejectionReason}
                        aria-invalid={Boolean(rejectError) || undefined}
                        aria-describedby={rejectError ? "admin-rejection-reason-error" : undefined}
                        onChange={(event) => {
                          setRejectionReason(event.target.value);
                          if (rejectError) setRejectError("");
                        }}
                        className={`mt-1.5 ${textareaClassName}`}
                        placeholder="Explain why this payment is rejected."
                      />
                      {rejectError && (
                        <p
                          id="admin-rejection-reason-error"
                          role="alert"
                          className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400"
                        >
                          {rejectError}
                        </p>
                      )}
                      <Button
                        type="button"
                        variant="danger"
                        className="mt-3"
                        disabled={busyAction !== null}
                        onClick={() => void handleReject()}
                      >
                        {busyAction === "reject" && <Spinner className="h-4 w-4" />}
                        Reject payment
                      </Button>
                    </div>
                  </section>
                ) : (
                  <p className="rounded-xl border border-zinc-200 px-4 py-3 text-[0.9231rem] text-zinc-500 dark:border-zinc-800 dark:text-zinc-400">
                    This payment is already {paymentStatusLabel(selected.status).toLowerCase()}.
                    Verified payments cannot be edited or deleted.
                  </p>
                )}
              </div>
            </Card>
          </div>
        )}
      </div>
    </WorkspaceLayout>
  );
}
