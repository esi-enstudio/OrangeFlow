"use client";

import { useCallback, useEffect, useState } from "react";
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
  buttonClassName,
} from "@/components/ui";
import {
  ArrowRightIcon,
  CalendarIcon,
  CheckCircleIcon,
  CheckSquareIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  formatLimitLabel,
  formatLimitValue,
  formatMoney,
} from "@/lib/billing-checkout";
import { subscriptionPageErrorMessage } from "@/lib/subscription-page-error";
import {
  formatSubscriptionCycle as formatCycle,
  formatSubscriptionDate as formatDate,
  subscriptionStatusVariant as statusVariant,
} from "@/lib/subscription-display";
import {
  getHouseRenewals,
  getHouseSubscription,
  type HouseSubscription,
  type RenewalRecord,
  type SubscriptionStatus,
} from "@/lib/subscription";
import {
  disableSubscriptionAutoRenewal,
  enableSubscriptionAutoRenewal,
  getSubscriptionAutoRenewal,
  type AutoRenewalState,
} from "@/lib/gateways";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function formatDateTime(value: string | null): string {
  if (!value) return "—";

  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function renewalTypeLabel(type: RenewalRecord["renewal_type"]): string {
  return type === "extension" ? "Extension" : "Restart";
}

function inactiveMessage(status: SubscriptionStatus): string {
  switch (status) {
    case "expired":
      return "Your subscription has expired. Paid features are blocked until you renew your plan.";
    case "cancelled":
      return "This subscription was cancelled. Choose a plan to activate a new subscription.";
    case "suspended":
      return "This subscription is suspended. Contact support or renew your plan to restore access.";
    case "pending":
      return "Your subscription is pending activation.";
    default:
      return "Your subscription is not active. Choose a plan to unlock paid features.";
  }
}

function DetailRow({ label, value }: { label: string; value: string }) {
  return (
    <div className="min-w-0 rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
      <dt className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
        {label}
      </dt>
      <dd className="mt-1 truncate text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
        {value}
      </dd>
    </div>
  );
}

export default function BillingSubscriptionPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [subscription, setSubscription] = useState<HouseSubscription | null>(null);
  const [renewals, setRenewals] = useState<RenewalRecord[]>([]);
  const [renewalTotal, setRenewalTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [autoRenewal, setAutoRenewal] = useState<AutoRenewalState | null>(null);
  const [autoRenewalError, setAutoRenewalError] = useState("");
  const [autoRenewalSuccess, setAutoRenewalSuccess] = useState("");
  const [autoRenewalBusy, setAutoRenewalBusy] = useState(false);
  const [selectedGatewayId, setSelectedGatewayId] = useState<number | null>(null);

  const loadSubscription = useCallback(async () => {
    setLoading(true);
    try {
      const [subscriptionResult, renewalResult] = await Promise.all([
        getHouseSubscription(),
        getHouseRenewals(1, 20),
      ]);
      setSubscription(subscriptionResult);
      setRenewals(renewalResult.renewals);
      setRenewalTotal(renewalResult.meta.total);
      setLoadError("");

      if (subscriptionResult === null) {
        setAutoRenewal(null);
      } else {
        try {
          const autoRenewalState = await getSubscriptionAutoRenewal(subscriptionResult.id);
          setAutoRenewal(autoRenewalState);
          setSelectedGatewayId(
            autoRenewalState.auto_renewal?.gateway?.id ??
              autoRenewalState.gateways.find((gateway) => gateway.has_saved_token)?.id ??
              autoRenewalState.gateways[0]?.id ??
              null,
          );
          setAutoRenewalError("");
        } catch (autoRenewalLoadError) {
          setAutoRenewal(null);
          setAutoRenewalError(
            getErrorMessage(autoRenewalLoadError, "Unable to load automatic renewal settings."),
          );
        }
      }
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setLoadError(subscriptionPageErrorMessage(error));
    } finally {
      setLoading(false);
    }
  }, [router]);

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role === "super_admin") {
          router.replace("/admin/plans");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
        void loadSubscription();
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
  }, [loadSubscription, router]);

  const handleEnableAutoRenewal = async () => {
    if (subscription === null || selectedGatewayId === null || autoRenewalBusy) return;

    setAutoRenewalBusy(true);
    setAutoRenewalError("");
    setAutoRenewalSuccess("");
    try {
      const schedule = await enableSubscriptionAutoRenewal(
        subscription.id,
        selectedGatewayId,
      );
      setAutoRenewal((current) =>
        current === null ? current : { ...current, auto_renewal: schedule },
      );
      setAutoRenewalSuccess("Automatic renewal enabled.");
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setAutoRenewalError(getErrorMessage(error, "Unable to enable automatic renewal."));
    } finally {
      setAutoRenewalBusy(false);
    }
  };

  const handleDisableAutoRenewal = async () => {
    if (subscription === null || autoRenewalBusy) return;

    setAutoRenewalBusy(true);
    setAutoRenewalError("");
    setAutoRenewalSuccess("");
    try {
      const schedule = await disableSubscriptionAutoRenewal(subscription.id);
      setAutoRenewal((current) =>
        current === null ? current : { ...current, auto_renewal: schedule },
      );
      setAutoRenewalSuccess("Automatic renewal disabled.");
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setAutoRenewalError(getErrorMessage(error, "Unable to disable automatic renewal."));
    } finally {
      setAutoRenewalBusy(false);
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

  const priceTotal =
    subscription && typeof subscription.price_snapshot.total === "string"
      ? subscription.price_snapshot.total
      : subscription && typeof subscription.price_snapshot.paid_amount === "string"
        ? subscription.price_snapshot.paid_amount
        : null;
  const limitEntries = subscription ? Object.entries(subscription.limits) : [];
  const isRenewable =
    subscription !== null &&
    (subscription.status === "active" ||
      subscription.status === "trialing" ||
      subscription.status === "expired");
  const canChangePlan =
    subscription !== null &&
    (subscription.status === "active" || subscription.status === "trialing");

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Subscription"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1080px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Subscription
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              View your current plan, subscription status, expiry date, and available features.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {isRenewable && (
              <>
                <Link
                  href="/billing/renewal"
                  className={buttonClassName({ size: "small" })}
                >
                  Renew subscription
                  <ArrowRightIcon className="h-4 w-4" />
                </Link>
                {canChangePlan && (
                  <>
                    <Link
                      href="/billing/plan-change?direction=upgrade"
                      className={buttonClassName({ size: "small", variant: "secondary" })}
                    >
                      Upgrade plan
                      <ArrowRightIcon className="h-4 w-4" />
                    </Link>
                    <Link
                      href="/billing/plan-change?direction=downgrade"
                      className={buttonClassName({ size: "small", variant: "secondary" })}
                    >
                      Downgrade plan
                      <ArrowRightIcon className="h-4 w-4" />
                    </Link>
                  </>
                )}
                {!canChangePlan && (
                  <Link
                    href="/billing/plan-change"
                    className={buttonClassName({ size: "small", variant: "secondary" })}
                  >
                    Change plan
                    <ArrowRightIcon className="h-4 w-4" />
                  </Link>
                )}
              </>
            )}
            <Link
              href="/billing/plans"
              className={buttonClassName({ variant: "secondary", size: "small" })}
            >
              View plans
            </Link>
          </div>
        </header>

        {loadError && <Alert variant="error">{loadError}</Alert>}

        {loading ? (
          <Card className="p-5" role="status" aria-live="polite">
            <Skeleton className="h-6 w-48" />
            <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <Skeleton className="h-20 w-full" />
              <Skeleton className="h-20 w-full" />
              <Skeleton className="h-20 w-full" />
              <Skeleton className="h-20 w-full" />
            </div>
          </Card>
        ) : subscription === null ? (
          <Card className="p-6 text-center sm:p-8">
            <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
              <CalendarIcon className="h-6 w-6" />
            </span>
            <h2 className="mt-4 text-balance text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              No subscription yet
            </h2>
            <p className="mx-auto mt-1 max-w-[480px] text-pretty text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Your House subscription activates automatically after your manual payment is approved.
            </p>
            <Link href="/billing/plans" className={`${buttonClassName()} mt-5`}>
              Choose a plan
              <ArrowRightIcon className="h-4 w-4" />
            </Link>
          </Card>
        ) : (
          <>
            {!subscription.is_active && (
              <Alert variant="error">{inactiveMessage(subscription.status)}</Alert>
            )}

            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<CheckCircleIcon className="h-4 w-4" />}
                title={subscription.plan.name ?? "Subscription plan"}
                description={`Current plan · ${formatCycle(subscription.billing_cycle)} · ${subscription.duration_days} days`}
                action={
                  <Badge variant={statusVariant(subscription.status)}>
                    {subscription.status_label}
                  </Badge>
                }
              />
              <div className="space-y-4 p-5">
                <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                  <DetailRow label="Subscription status" value={subscription.status_label} />
                  <DetailRow label="Start date" value={formatDate(subscription.start_date)} />
                  <DetailRow label="Expiry date" value={formatDate(subscription.end_date)} />
                  <DetailRow
                    label="Remaining days"
                    value={
                      subscription.is_active
                        ? `${subscription.remaining_days} day${subscription.remaining_days === 1 ? "" : "s"}`
                        : "0 days"
                    }
                  />
                </dl>

                <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                  <DetailRow label="Billing cycle" value={formatCycle(subscription.billing_cycle)} />
                  <DetailRow
                    label="Activated at"
                    value={formatDateTime(subscription.activated_at)}
                  />
                  <DetailRow
                    label="Price paid"
                    value={
                      priceTotal
                        ? formatMoney(priceTotal, subscription.currency)
                        : "—"
                    }
                  />
                  {subscription.plan.slug && (
                    <DetailRow label="Plan code" value={subscription.plan.slug} />
                  )}
                </dl>

                <div className="flex flex-wrap items-center gap-2">
                  {isRenewable && (
                    <>
                      <Link
                        href="/billing/renewal"
                        className={buttonClassName({ size: "small" })}
                      >
                        Renew subscription
                        <ArrowRightIcon className="h-4 w-4" />
                      </Link>
                      {canChangePlan && (
                        <>
                          <Link
                            href="/billing/plan-change?direction=upgrade"
                            className={buttonClassName({ size: "small", variant: "secondary" })}
                          >
                            Upgrade plan
                            <ArrowRightIcon className="h-4 w-4" />
                          </Link>
                          <Link
                            href="/billing/plan-change?direction=downgrade"
                            className={buttonClassName({ size: "small", variant: "secondary" })}
                          >
                            Downgrade plan
                            <ArrowRightIcon className="h-4 w-4" />
                          </Link>
                        </>
                      )}
                      {!canChangePlan && (
                        <Link
                          href="/billing/plan-change"
                          className={buttonClassName({ size: "small", variant: "secondary" })}
                        >
                          Change plan
                          <ArrowRightIcon className="h-4 w-4" />
                        </Link>
                      )}
                    </>
                  )}
                  <Link
                    href="/billing/plans"
                    className={buttonClassName({ variant: "secondary", size: "small" })}
                  >
                    View available plans
                  </Link>
                  <Link
                    href="/billing/payments"
                    className={buttonClassName({ variant: "secondary", size: "small" })}
                  >
                    View payments
                  </Link>
                </div>
              </div>
            </Card>

            {autoRenewal !== null && (
              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<CalendarIcon className="h-4 w-4" />}
                  title="Automatic renewal"
                  description="Charge the saved gateway token before the subscription expires. Failed payments follow the grace policy and retry schedule."
                  action={
                    autoRenewal.auto_renewal?.is_enabled ? (
                      <Badge variant="green">Enabled</Badge>
                    ) : (
                      <Badge variant="violet">Disabled</Badge>
                    )
                  }
                />
                <div className="space-y-4 p-5" aria-live="polite">
                  {autoRenewalError && <Alert variant="error">{autoRenewalError}</Alert>}
                  {autoRenewalSuccess && <Alert variant="success">{autoRenewalSuccess}</Alert>}

                  {autoRenewal.auto_renewal?.is_enabled ? (
                    <div className="space-y-4">
                      <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <DetailRow
                          label="Next charge date"
                          value={formatDate(autoRenewal.auto_renewal.next_charge_at)}
                        />
                        <DetailRow
                          label="Gateway"
                          value={autoRenewal.auto_renewal.gateway?.name ?? "—"}
                        />
                        <DetailRow
                          label="Saved token"
                          value={autoRenewal.auto_renewal.token?.label ?? "Saved token"}
                        />
                      </dl>
                      {autoRenewal.auto_renewal.last_failure_reason && (
                        <p className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-[0.8462rem] text-red-700 dark:border-red-900/60 dark:bg-red-500/10 dark:text-red-300">
                          Last failure: {autoRenewal.auto_renewal.last_failure_reason}
                          {" "}(attempt {autoRenewal.auto_renewal.attempt_count})
                        </p>
                      )}
                      <div>
                        <Button
                          type="button"
                          variant="secondary"
                          size="small"
                          disabled={autoRenewalBusy}
                          onClick={() => void handleDisableAutoRenewal()}
                        >
                          {autoRenewalBusy && <Spinner className="h-4 w-4" />}
                          Disable automatic renewal
                        </Button>
                      </div>
                    </div>
                  ) : (
                    <div className="space-y-3">
                      {!canChangePlan ? (
                        <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                          Automatic renewal can be enabled when the subscription is active.
                        </p>
                      ) : autoRenewal.gateways.length === 0 ? (
                        <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                          No active gateway supports recurring payments. Pay online with a recurring-capable gateway to save a token.
                        </p>
                      ) : (
                        <>
                          <div className="flex flex-wrap items-end gap-3">
                            <div className="min-w-[220px] flex-1">
                              <Label htmlFor="auto-renewal-gateway">Payment gateway</Label>
                              <select
                                id="auto-renewal-gateway"
                                value={selectedGatewayId ?? ""}
                                onChange={(event) =>
                                  setSelectedGatewayId(
                                    event.target.value === "" ? null : Number(event.target.value),
                                  )
                                }
                                className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"
                              >
                                {autoRenewal.gateways.map((gateway) => (
                                  <option key={gateway.id} value={gateway.id}>
                                    {gateway.name}
                                    {gateway.has_saved_token ? "" : " (no saved token)"}
                                  </option>
                                ))}
                              </select>
                            </div>
                            <Button
                              type="button"
                              size="small"
                              disabled={
                                autoRenewalBusy ||
                                selectedGatewayId === null ||
                                !autoRenewal.gateways.some(
                                  (gateway) =>
                                    gateway.id === selectedGatewayId && gateway.has_saved_token,
                                )
                              }
                              onClick={() => void handleEnableAutoRenewal()}
                            >
                              {autoRenewalBusy && <Spinner className="h-4 w-4" />}
                              Enable automatic renewal
                            </Button>
                          </div>
                          {!autoRenewal.gateways.some((gateway) => gateway.has_saved_token) && (
                            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              No saved recurring token is available yet. Pay an order online with this gateway to save one.
                            </p>
                          )}
                        </>
                      )}
                    </div>
                  )}
                </div>
              </Card>
            )}

            <div className="grid gap-5 lg:grid-cols-2">
              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<CheckSquareIcon className="h-4 w-4" />}
                  title="Available features"
                  description={
                    subscription.is_active
                      ? "Features included in your current plan snapshot."
                      : "Renew your plan to unlock paid features."
                  }
                />
                <div className="p-5">
                  {subscription.features.length === 0 ? (
                    <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                      {subscription.is_active
                        ? "Your current plan does not include any features."
                        : "No paid features are available while your subscription is inactive."}
                    </p>
                  ) : (
                    <ul className="grid gap-2 sm:grid-cols-2">
                      {subscription.features.map((feature) => (
                        <li
                          key={feature.slug}
                          className="flex items-start gap-2.5 rounded-lg border border-zinc-200 px-3 py-2.5 dark:border-zinc-800"
                        >
                          <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                          <span className="min-w-0">
                            <span className="block truncate text-[0.9231rem] font-medium text-zinc-800 dark:text-zinc-200">
                              {feature.name ?? feature.slug}
                            </span>
                            <span className="block truncate text-[0.7692rem] text-zinc-400 dark:text-zinc-500">
                              {feature.slug}
                            </span>
                          </span>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              </Card>

              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<CalendarIcon className="h-4 w-4" />}
                  title="Plan limits"
                  description="Limits captured from the plan snapshot at activation time."
                />
                <div className="p-5">
                  {limitEntries.length === 0 ? (
                    <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                      This plan has no configured limits.
                    </p>
                  ) : (
                    <dl className="space-y-2.5 text-[0.9231rem]">
                      {limitEntries.map(([key, value]) => (
                        <div key={key} className="flex items-center justify-between gap-4">
                          <dt className="text-zinc-500 dark:text-zinc-400">
                            {formatLimitLabel(key)}
                          </dt>
                          <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                            {formatLimitValue(value)}
                          </dd>
                        </div>
                      ))}
                    </dl>
                  )}
                </div>
              </Card>
            </div>

            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<CalendarIcon className="h-4 w-4" />}
                title="Renewal history"
                description={
                  renewalTotal > 0
                    ? `${renewalTotal} approved renewal record${renewalTotal === 1 ? "" : "s"} preserved for this House.`
                    : "Approved renewal records are preserved permanently for this House."
                }
              />
              <div className="p-5">
                {renewals.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No approved renewals yet. Create a renewal order to extend or restart your
                    subscription after payment approval.
                  </p>
                ) : (
                  <div className="w-full overflow-x-auto">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>Approved</TableHead>
                          <TableHead>Type</TableHead>
                          <TableHead>Previous period</TableHead>
                          <TableHead>New period</TableHead>
                          <TableHead>Amount</TableHead>
                          <TableHead>Order</TableHead>
                          <TableHead>Approved by</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {renewals.map((renewal) => (
                          <TableRow key={renewal.id}>
                            <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                              {formatDateTime(renewal.approved_at)}
                            </TableCell>
                            <TableCell>
                              <Badge variant={renewal.renewal_type === "extension" ? "green" : "orange"}>
                                {renewalTypeLabel(renewal.renewal_type)}
                              </Badge>
                            </TableCell>
                            <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                              {formatDate(renewal.previous_start_date)} → {formatDate(renewal.previous_end_date)}
                            </TableCell>
                            <TableCell className="whitespace-nowrap text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                              {formatDate(renewal.new_start_date)} → {formatDate(renewal.new_end_date)}
                            </TableCell>
                            <TableCell className="whitespace-nowrap tabular-nums text-zinc-900 dark:text-zinc-100">
                              {formatMoney(renewal.amount, renewal.currency)}
                            </TableCell>
                            <TableCell>
                              <span className="font-mono text-[0.8462rem] text-zinc-700 dark:text-zinc-300">
                                {renewal.order_number ?? `#${renewal.order_id}`}
                              </span>
                              <span className="mt-0.5 block text-[0.7692rem] text-zinc-400 dark:text-zinc-500">
                                {renewal.plan.name ?? "Plan"} · {formatCycle(renewal.billing_cycle)}
                              </span>
                            </TableCell>
                            <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                              {renewal.approved_by?.name ?? "System"}
                            </TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  </div>
                )}
              </div>
            </Card>
          </>
        )}
      </div>
    </WorkspaceLayout>
  );
}
