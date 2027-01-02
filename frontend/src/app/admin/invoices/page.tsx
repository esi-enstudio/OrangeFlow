"use client";

import { useCallback, useEffect, useState } from "react";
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
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui";
import { CheckCircleIcon } from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import { formatMoney } from "@/lib/billing-checkout";
import {
  downloadInvoicePdf,
  getAdminInvoices,
  type InvoiceListMeta,
  type InvoiceRecord,
} from "@/lib/invoices";
import { formatSubscriptionDate } from "@/lib/subscription-display";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function snapshotText(snapshot: Record<string, unknown>, key: string): string {
  const value = snapshot[key];
  return typeof value === "string" ? value : "";
}

function periodLabel(invoice: InvoiceRecord): string {
  if (!invoice.billing_period_start && !invoice.billing_period_end) return "—";
  return `${formatSubscriptionDate(invoice.billing_period_start)} – ${formatSubscriptionDate(invoice.billing_period_end)}`;
}

export default function AdminInvoicesPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [invoices, setInvoices] = useState<InvoiceRecord[]>([]);
  const [meta, setMeta] = useState<InvoiceListMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 0,
  });
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [downloadError, setDownloadError] = useState("");

  const refresh = useCallback(async (selectedPage: number) => {
    setLoading(true);
    try {
      const result = await getAdminInvoices({ page: selectedPage, perPage: 20 });
      setInvoices(result.invoices);
      setMeta(result.meta);
      setLoadError("");
    } catch (error) {
      setLoadError(getErrorMessage(error, "Unable to load invoices."));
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
        void refresh(1);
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

  const handlePageChange = (nextPage: number) => {
    setPage(nextPage);
    void refresh(nextPage);
  };

  const handleDownload = async (invoice: InvoiceRecord) => {
    setDownloadError("");
    try {
      await downloadInvoicePdf(invoice);
    } catch (error) {
      setDownloadError(getErrorMessage(error, "Unable to download the invoice PDF."));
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

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Invoices"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header>
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Invoices
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Browse every House invoice and download the immutable PDF copy.
          </p>
        </header>

        {downloadError && <Alert variant="error">{downloadError}</Alert>}

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<CheckCircleIcon className="h-4 w-4" />}
            title="All House invoices"
            description={`${meta.total} invoice${meta.total === 1 ? "" : "s"} across all Houses.`}
          />
          <div className="p-5">
            {loadError && <Alert variant="error">{loadError}</Alert>}
            {loading ? (
              <div className="space-y-3" role="status" aria-live="polite">
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
                <Skeleton className="h-10 w-full" />
              </div>
            ) : invoices.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No invoices found.
              </p>
            ) : (
              <div className="space-y-4">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Invoice</TableHead>
                      <TableHead>House</TableHead>
                      <TableHead>Plan</TableHead>
                      <TableHead>Billing period</TableHead>
                      <TableHead>Transaction</TableHead>
                      <TableHead>Total</TableHead>
                      <TableHead>Paid</TableHead>
                      <TableHead className="text-right">Action</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {invoices.map((invoice) => (
                      <TableRow key={invoice.id}>
                        <TableCell>
                          <p className="font-mono text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                            {invoice.invoice_number}
                          </p>
                          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            {formatSubscriptionDate(invoice.payment_date)}
                          </p>
                        </TableCell>
                        <TableCell>
                          <p className="font-medium text-zinc-900 dark:text-zinc-100">
                            {snapshotText(invoice.house_snapshot, "name") || "House"}
                          </p>
                          {snapshotText(invoice.house_snapshot, "code") && (
                            <p className="font-mono text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              {snapshotText(invoice.house_snapshot, "code")}
                            </p>
                          )}
                        </TableCell>
                        <TableCell className="text-[0.9231rem] text-zinc-700 dark:text-zinc-300">
                          {snapshotText(invoice.plan_snapshot, "name") || "—"}
                        </TableCell>
                        <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                          {periodLabel(invoice)}
                        </TableCell>
                        <TableCell>
                          <p className="font-mono text-[0.9231rem] text-zinc-800 dark:text-zinc-200">
                            {invoice.transaction_id}
                          </p>
                          <Badge variant="green">{invoice.status_label}</Badge>
                        </TableCell>
                        <TableCell className="whitespace-nowrap text-[0.9231rem] font-medium tabular-nums text-zinc-900 dark:text-zinc-100">
                          {formatMoney(invoice.total, invoice.currency)}
                        </TableCell>
                        <TableCell className="whitespace-nowrap text-[0.9231rem] tabular-nums text-zinc-600 dark:text-zinc-300">
                          {formatMoney(invoice.paid_amount, invoice.currency)}
                        </TableCell>
                        <TableCell className="text-right">
                          <Button
                            type="button"
                            variant="secondary"
                            size="small"
                            onClick={() => void handleDownload(invoice)}
                          >
                            Download PDF
                          </Button>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>

                {meta.last_page > 1 && (
                  <div className="flex items-center justify-between gap-3">
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Page {meta.current_page} of {meta.last_page} · {meta.total} invoices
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
