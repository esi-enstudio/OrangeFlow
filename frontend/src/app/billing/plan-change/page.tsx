"use client";

import {
  Suspense,
  useCallback,
  useEffect,
  useMemo,
  useState,
  type FormEvent,
} from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Label,
  SectionHeader,
  Spinner,
  buttonClassName,
} from "@/components/ui";
import { ArrowLeftIcon, ArrowRightIcon, TrendUpIcon } from "@/components/icons";
import { AuthError, getSessionUser, peekSessionUser, type AuthUser } from "@/lib/auth";
import {
  billingCycleLabel,
  formatMoney,
  getHousePlans,
  type BillingCycle,
  type HousePlan,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";
import {
  PLAN_CHANGE_STATUS_LABELS,
  cancelPlanChange,
  confirmPlanDowngrade,
  confirmPlanUpgrade,
  getPlanChanges,
  previewPlanChange,
  type PlanChangePreview,
  type PlanChangeRecord,
  type PlanChangeStatus,
} from "@/lib/plan-change";
import { getHouseSubscription, type HouseSubscription } from "@/lib/subscription";
import {
  formatSubscriptionCycle as formatCycle,
  formatSubscriptionDate as formatDate,
} from "@/lib/subscription-display";

type DirectionFilter = "all" | "upgrade" | "downgrade";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function statusVariant(status: PlanChangeStatus): "green" | "orange" | "violet" {
  if (status === "applied") return "green";
  if (status === "pending_payment" || status === "scheduled") return "orange";
  return "violet";
}

function planSummary(change: PlanChangeRecord): string {
  const oldPlan = change.old_plan.name ?? `Plan #${change.old_plan_id}`;
  const newPlan = change.new_plan.name ?? `Plan #${change.new_plan_id}`;
  return `${oldPlan} → ${newPlan}`;
}

function PlanChangeContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const directionParam = searchParams.get("direction");
  const requestedDirection: DirectionFilter =
    directionParam === "upgrade" || directionParam === "downgrade"
      ? directionParam
      : "all";

  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [subscription, setSubscription] = useState<HouseSubscription | null>(null);
  const [plans, setPlans] = useState<HousePlan[]>([]);
  const [planChanges, setPlanChanges] = useState<PlanChangeRecord[]>([]);
  const [directionState, setDirectionState] = useState<{
    source: DirectionFilter;
    value: DirectionFilter;
  }>(() => ({ source: requestedDirection, value: requestedDirection }));
  const [selectedPlanId, setSelectedPlanId] = useState("");
  const [selectedCycle, setSelectedCycle] = useState<BillingCycle>("monthly");
  const [couponCode, setCouponCode] = useState("");
  const [reason, setReason] = useState("");
  const [cancelReason, setCancelReason] = useState("");
  const [preview, setPreview] = useState<PlanChangePreview | null>(null);
  const [createdOrder, setCreatedOrder] = useState<SubscriptionOrder | null>(null);
  const [loading, setLoading] = useState(true);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [cancellingId, setCancellingId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  if (directionState.source !== requestedDirection) {
    setDirectionState({ source: requestedDirection, value: requestedDirection });
    setSelectedPlanId("");
    setPreview(null);
  }

  const directionFilter = directionState.value;

  const loadHistory = useCallback(async (subscriptionId: number) => {
    const history = await getPlanChanges(subscriptionId, 1, 100);
    setPlanChanges(history.plan_changes);
  }, []);

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const current = await getHouseSubscription();
      const available = await getHousePlans();
      setSubscription(current);
      setPlans(available);
      if (current) {
        await loadHistory(current.id);
      } else {
        setPlanChanges([]);
      }
      setError("");
    } catch (loadError) {
      setError(getErrorMessage(loadError, "Unable to load plan-change details."));
    } finally {
      setLoading(false);
    }
  }, [loadHistory]);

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
        void loadData();
      })
      .catch((authError) => {
        if (!active) return;
        if (authError instanceof AuthError && authError.status === 401) {
          router.replace("/login");
          return;
        }
        setError(getErrorMessage(authError, "Unable to verify your session."));
        setAuthState("error");
      });
    return () => {
      active = false;
    };
  }, [loadData, router]);

  const currentPlan = useMemo(
    () =>
      subscription === null
        ? null
        : plans.find(
            (plan) =>
              plan.id === subscription.plan.id || plan.slug === subscription.plan.slug,
          ) ?? null,
    [plans, subscription],
  );

  const filteredPlans = useMemo(() => {
    const others = plans.filter((plan) => plan.id !== subscription?.plan.id);
    const filtered = others.filter((plan) => {
      if (directionFilter === "all" || !currentPlan) return true;
      return directionFilter === "upgrade"
        ? plan.display_order > currentPlan.display_order
        : plan.display_order < currentPlan.display_order;
    });

    return [...filtered].sort((first, second) => first.display_order - second.display_order);
  }, [currentPlan, directionFilter, plans, subscription]);

  const targetPlan = useMemo(
    () => filteredPlans.find((plan) => String(plan.id) === selectedPlanId) ?? null,
    [filteredPlans, selectedPlanId],
  );

  const scheduledDowngrade = useMemo(
    () =>
      planChanges.find(
        (change) => change.change_type === "downgrade" && change.status === "scheduled",
      ) ?? null,
    [planChanges],
  );

  const pendingUpgrade = useMemo(
    () =>
      planChanges.find(
        (change) => change.change_type === "upgrade" && change.status === "pending_payment",
      ) ?? null,
    [planChanges],
  );

  const hasUnresolvedChange = scheduledDowngrade !== null || pendingUpgrade !== null;

  function resetPreview() {
    setPreview(null);
  }

  async function loadPreview() {
    if (!subscription || !targetPlan) return;
    setPreviewLoading(true);
    setError("");
    setSuccess("");
    setCreatedOrder(null);
    try {
      const trimmedCoupon = couponCode.trim();
      const result = await previewPlanChange(subscription.id, {
        plan_id: targetPlan.id,
        billing_cycle: selectedCycle,
        ...(trimmedCoupon ? { coupon_code: trimmedCoupon } : {}),
      });
      setPreview(result);
    } catch (previewError) {
      setPreview(null);
      setError(getErrorMessage(previewError, "Unable to preview this plan change."));
    } finally {
      setPreviewLoading(false);
    }
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!subscription || !targetPlan || !preview) return;
    setSubmitting(true);
    setError("");
    setSuccess("");
    try {
      const trimmedCoupon = couponCode.trim();
      const trimmedReason = reason.trim();
      const input = {
        plan_id: targetPlan.id,
        billing_cycle: selectedCycle,
        ...(trimmedCoupon ? { coupon_code: trimmedCoupon } : {}),
        ...(trimmedReason ? { reason: trimmedReason } : {}),
      };

      if (preview.change_type === "upgrade") {
        const result = await confirmPlanUpgrade(subscription.id, input);
        setCreatedOrder(result.order);
        setSuccess(
          `Upgrade checkout ${result.order.order_number} created. Submit the existing manual payment to activate it.`,
        );
      } else {
        await confirmPlanDowngrade(subscription.id, input);
        setSuccess("Downgrade scheduled for the effective date.");
        setPreview(null);
      }

      setReason("");
      await loadHistory(subscription.id);
    } catch (confirmError) {
      setError(getErrorMessage(confirmError, "Unable to confirm this plan change."));
    } finally {
      setSubmitting(false);
    }
  }

  async function cancelScheduled(changeId: number) {
    setCancellingId(changeId);
    setError("");
    setSuccess("");
    try {
      const trimmedReason = cancelReason.trim();
      await cancelPlanChange(changeId, trimmedReason || undefined);
      setCancelReason("");
      setSuccess("Scheduled downgrade cancelled. Your current plan remains active.");
      if (subscription) {
        await loadHistory(subscription.id);
      }
    } catch (cancelError) {
      setError(getErrorMessage(cancelError, "Unable to cancel the scheduled downgrade."));
    } finally {
      setCancellingId(null);
    }
  }

  if (authState === "checking") return <SessionCheckingScreen />;
  if (authState === "error" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center">
        <Card className="p-6">
          <Logo />
          <p className="mt-4 text-red-600">{error}</p>
        </Card>
      </main>
    );
  }

  return (
    <WorkspaceLayout user={user} activeNav="Billing" onActiveNavChange={() => router.push("/dashboard")}>
      <div className="mx-auto w-full max-w-[960px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Change plan
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Upgrade with remaining-cycle credit or schedule a downgrade for the next billing period.
            </p>
          </div>
          <Link
            href="/billing/subscription"
            className={buttonClassName({ variant: "secondary", size: "small" })}
          >
            <ArrowLeftIcon className="h-4 w-4" />
            Back to subscription
          </Link>
        </header>

        {error && <Alert variant="error">{error}</Alert>}
        {success && <Alert variant="success">{success}</Alert>}
        {createdOrder && (
          <Card className="p-4">
            <p className="text-[1rem] font-medium text-zinc-900 dark:text-zinc-100">
              Order {createdOrder.order_number}
            </p>
            <p className="mt-1 text-[0.9231rem] text-zinc-500">
              Amount payable: {formatMoney(createdOrder.total, createdOrder.currency)}
            </p>
            <Link
              href={`/billing/payments/submit?order=${createdOrder.id}`}
              className={`${buttonClassName({ size: "small" })} mt-3`}
            >
              Continue to payment
              <ArrowRightIcon className="h-4 w-4" />
            </Link>
          </Card>
        )}

        {loading ? (
          <Card className="flex items-center justify-center p-10">
            <Spinner />
          </Card>
        ) : (
          <>
            {scheduledDowngrade && (
              <Card className="p-5">
                <SectionHeader
                  icon={<TrendUpIcon className="h-4 w-4" />}
                  title="Scheduled downgrade"
                  description={`${planSummary(scheduledDowngrade)} · effective ${formatDate(scheduledDowngrade.effective_date)}`}
                  action={<Badge variant="orange">Scheduled</Badge>}
                />
                <div className="mt-4 grid gap-3 text-[0.9231rem] text-zinc-600 dark:text-zinc-300 sm:grid-cols-2">
                  <p>
                    Current cycle: {formatCycle(scheduledDowngrade.old_billing_cycle)} ·{" "}
                    {scheduledDowngrade.old_duration_days} days
                  </p>
                  <p>
                    Next cycle: {formatCycle(scheduledDowngrade.new_billing_cycle)} ·{" "}
                    {scheduledDowngrade.new_duration_days} days
                  </p>
                  {scheduledDowngrade.reason && <p>Reason: {scheduledDowngrade.reason}</p>}
                </div>
                {scheduledDowngrade.limit_warnings.length > 0 && (
                  <div className="mt-4 rounded-xl border border-orange-200 bg-orange-50 p-3 text-[0.9231rem] text-orange-800 dark:border-orange-800 dark:bg-orange-500/10 dark:text-orange-200">
                    <p className="font-medium">Target plan limit warnings</p>
                    <ul className="mt-1 list-disc space-y-1 pl-5">
                      {scheduledDowngrade.limit_warnings.map((warning) => (
                        <li key={warning.key}>{warning.message}</li>
                      ))}
                    </ul>
                  </div>
                )}
                <div className="mt-4 space-y-2">
                  <Label htmlFor="cancel-reason">Cancellation reason (optional)</Label>
                  <Input
                    id="cancel-reason"
                    value={cancelReason}
                    onChange={(event) => setCancelReason(event.target.value)}
                    maxLength={255}
                    placeholder="Why are you cancelling this downgrade?"
                  />
                  <Button
                    type="button"
                    variant="secondary"
                    size="small"
                    disabled={cancellingId === scheduledDowngrade.id}
                    onClick={() => void cancelScheduled(scheduledDowngrade.id)}
                  >
                    {cancellingId === scheduledDowngrade.id
                      ? "Cancelling..."
                      : "Cancel scheduled downgrade"}
                  </Button>
                </div>
              </Card>
            )}

            {pendingUpgrade && (
              <Card className="p-5">
                <SectionHeader
                  icon={<TrendUpIcon className="h-4 w-4" />}
                  title="Pending upgrade"
                  description={`${planSummary(pendingUpgrade)} · awaiting payment approval`}
                  action={<Badge variant="orange">Pending payment</Badge>}
                />
                <p className="mt-3 text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                  Payable: {formatMoney(pendingUpgrade.charge_amount, pendingUpgrade.currency)}
                  {pendingUpgrade.order_number ? ` · Order ${pendingUpgrade.order_number}` : ""}
                </p>
                {pendingUpgrade.order_id && (
                  <Link
                    href={`/billing/payments/submit?order=${pendingUpgrade.order_id}`}
                    className={`${buttonClassName({ size: "small" })} mt-3`}
                  >
                    Continue to payment
                    <ArrowRightIcon className="h-4 w-4" />
                  </Link>
                )}
              </Card>
            )}

            <Card className="p-5">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Preview and confirm"
                description="All pricing is calculated on the server from your current subscription and the selected target plan."
              />
              {subscription === null ? (
                <div className="mt-4 space-y-3 text-[0.9231rem] text-zinc-500">
                  <p>No active subscription was found for this House.</p>
                  <Link href="/billing/plans" className={buttonClassName({ size: "small" })}>
                    View plans
                  </Link>
                </div>
              ) : (
                <form onSubmit={submit} className="mt-4 space-y-5">
                  <div>
                    <Label>Plan change direction</Label>
                    <div role="group" aria-label="Plan change direction" className="mt-1 flex flex-wrap gap-2">
                      {(["all", "upgrade", "downgrade"] as const).map((direction) => (
                        <Button
                          key={direction}
                          type="button"
                          size="small"
                          variant={directionFilter === direction ? "primary" : "secondary"}
                          onClick={() => {
                            setDirectionState((current) => ({ ...current, value: direction }));
                            setSelectedPlanId("");
                            resetPreview();
                          }}
                        >
                          {direction === "all"
                            ? "Show all"
                            : direction === "upgrade"
                              ? "Upgrade"
                              : "Downgrade"}
                        </Button>
                      ))}
                    </div>
                  </div>

                  <div className="grid gap-4 sm:grid-cols-2">
                    <div>
                      <Label htmlFor="target-plan">Target plan</Label>
                      <select
                        id="target-plan"
                        className="mt-1 h-10 w-full rounded-lg border border-zinc-200 bg-white px-3 dark:border-zinc-700 dark:bg-zinc-900"
                        value={selectedPlanId}
                        onChange={(event) => {
                          setSelectedPlanId(event.target.value);
                          resetPreview();
                        }}
                        disabled={hasUnresolvedChange}
                      >
                        <option value="">Select a plan</option>
                        {filteredPlans.map((plan) => (
                          <option key={plan.id} value={plan.id}>
                            {plan.name}
                          </option>
                        ))}
                      </select>
                    </div>
                    <div>
                      <Label htmlFor="billing-cycle">Billing cycle</Label>
                      <select
                        id="billing-cycle"
                        className="mt-1 h-10 w-full rounded-lg border border-zinc-200 bg-white px-3 dark:border-zinc-700 dark:bg-zinc-900"
                        value={selectedCycle}
                        onChange={(event) => {
                          setSelectedCycle(event.target.value as BillingCycle);
                          resetPreview();
                        }}
                        disabled={hasUnresolvedChange}
                      >
                        <option value="monthly">{billingCycleLabel("monthly")}</option>
                        <option value="quarterly">{billingCycleLabel("quarterly")}</option>
                        <option value="yearly">{billingCycleLabel("yearly")}</option>
                      </select>
                    </div>
                    <div>
                      <Label htmlFor="coupon-code">Coupon code (optional)</Label>
                      <Input
                        id="coupon-code"
                        value={couponCode}
                        onChange={(event) => {
                          setCouponCode(event.target.value);
                          resetPreview();
                        }}
                        maxLength={64}
                        disabled={hasUnresolvedChange}
                      />
                    </div>
                    <div>
                      <Label htmlFor="change-reason">Reason (optional)</Label>
                      <Input
                        id="change-reason"
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                        maxLength={255}
                        disabled={hasUnresolvedChange}
                      />
                    </div>
                  </div>

                  {hasUnresolvedChange && (
                    <Alert variant="info">
                      Resolve the pending or scheduled plan change above before creating another one.
                    </Alert>
                  )}

                  <div className="flex flex-wrap items-center gap-2">
                    <Button
                      type="button"
                      variant="secondary"
                      onClick={() => void loadPreview()}
                      disabled={!targetPlan || previewLoading || hasUnresolvedChange}
                    >
                      {previewLoading ? "Calculating..." : "Preview"}
                    </Button>
                    <Button type="submit" disabled={!preview || submitting || hasUnresolvedChange}>
                      {submitting
                        ? "Submitting..."
                        : preview?.change_type === "upgrade"
                          ? "Create upgrade checkout"
                          : "Schedule downgrade"}
                    </Button>
                  </div>

                  {preview && (
                    <dl className="grid gap-3 rounded-xl border border-zinc-200 p-4 text-[0.9231rem] dark:border-zinc-800 sm:grid-cols-2">
                      <div>
                        <dt className="text-zinc-500">Change type</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {preview.change_type === "upgrade" ? "Upgrade" : "Downgrade"}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-zinc-500">Target plan</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {preview.target.plan.name} · {formatCycle(preview.target.billing_cycle)}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-zinc-500">Remaining credit</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {formatMoney(preview.credit_amount, preview.target.currency)}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-zinc-500">Additional payable</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {formatMoney(preview.charge_amount, preview.target.currency)}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-zinc-500">Target total</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {formatMoney(preview.target.total, preview.target.currency)}
                        </dd>
                      </div>
                      <div>
                        <dt className="text-zinc-500">Effective date</dt>
                        <dd className="mt-1 font-medium text-zinc-900 dark:text-zinc-100">
                          {preview.effective_date
                            ? formatDate(preview.effective_date)
                            : "Immediately after approval"}
                        </dd>
                      </div>
                      <div className="sm:col-span-2">
                        <dt className="text-zinc-500">Limit warnings</dt>
                        <dd className="mt-1 text-zinc-900 dark:text-zinc-100">
                          {preview.limit_warnings.length
                            ? preview.limit_warnings
                                .map((warning) => warning.message)
                                .join("; ")
                            : "None"}
                        </dd>
                      </div>
                      {!preview.usage_comparison_available && (
                        <div className="sm:col-span-2">
                          <dt className="text-zinc-500">Usage</dt>
                          <dd className="mt-1 text-zinc-600 dark:text-zinc-300">
                            Live usage is not tracked; current usage cannot be compared.
                          </dd>
                        </div>
                      )}
                    </dl>
                  )}
                </form>
              )}
            </Card>

            <Card className="p-5">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Plan-change history"
                description={`${planChanges.length} preserved plan-change record${planChanges.length === 1 ? "" : "s"}.`}
              />
              <div className="mt-4 space-y-2">
                {planChanges.length === 0 ? (
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No plan changes yet.
                  </p>
                ) : (
                  planChanges.map((change) => (
                    <div
                      key={change.id}
                      className="rounded-xl border border-zinc-200 p-3 dark:border-zinc-800"
                    >
                      <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0">
                          <div className="flex flex-wrap items-center gap-2">
                            <p className="font-medium text-zinc-900 dark:text-zinc-100">
                              {planSummary(change)}
                            </p>
                            <Badge variant={statusVariant(change.status)}>
                              {PLAN_CHANGE_STATUS_LABELS[change.status]}
                            </Badge>
                          </div>
                          <p className="mt-1 text-[0.8462rem] text-zinc-500">
                            {formatCycle(change.old_billing_cycle)} →{" "}
                            {formatCycle(change.new_billing_cycle)} ·{" "}
                            {change.effective_date
                              ? `Effective ${formatDate(change.effective_date)}`
                              : `Created ${formatDate(change.created_at?.slice(0, 10) ?? null)}`}
                            {change.order_number ? ` · Order ${change.order_number}` : ""}
                          </p>
                          {change.reason && (
                            <p className="mt-1 text-[0.8462rem] text-zinc-500">
                              Reason: {change.reason}
                            </p>
                          )}
                        </div>
                        {change.change_type === "upgrade" && (
                          <div className="text-right text-[0.8462rem] text-zinc-500">
                            <p>Credit: {formatMoney(change.credit_amount, change.currency)}</p>
                            <p>Payable: {formatMoney(change.charge_amount, change.currency)}</p>
                          </div>
                        )}
                      </div>
                    </div>
                  ))
                )}
              </div>
            </Card>
          </>
        )}
      </div>
    </WorkspaceLayout>
  );
}

export default function PlanChangePage() {
  return (
    <Suspense fallback={<SessionCheckingScreen />}>
      <PlanChangeContent />
    </Suspense>
  );
}
