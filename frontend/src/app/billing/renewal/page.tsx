"use client";

import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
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
  Input,
  Label,
  SectionHeader,
  Skeleton,
  Spinner,
  buttonClassName,
} from "@/components/ui";
import {
  ArrowLeftIcon,
  ArrowRightIcon,
  CalendarIcon,
  CheckCircleIcon,
  TrendUpIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  billingCycleLabel,
  formatMoney,
  getHousePlans,
  type BillingCycle,
  type HousePlan,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";
import {
  confirmSubscriptionRenewal,
  getHouseSubscription,
  previewSubscriptionRenewal,
  type HouseSubscription,
  type RenewalPreview,
} from "@/lib/subscription";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function formatDate(value: string | null): string {
  if (!value) return "—";

  const date = new Date(`${value}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleDateString("en-US", { year: "numeric", month: "short", day: "numeric" });
}

function formatCycle(cycle: string): string {
  return cycle.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
}

function isRenewableStatus(status: HouseSubscription["status"]): boolean {
  return status === "active" || status === "trialing" || status === "expired";
}

function statusVariant(status: HouseSubscription["status"]): "green" | "orange" | "violet" {
  if (status === "active" || status === "trialing") return "green";
  if (status === "expired" || status === "cancelled") return "violet";
  return "orange";
}

export default function BillingRenewalPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [subscription, setSubscription] = useState<HouseSubscription | null>(null);
  const [plans, setPlans] = useState<HousePlan[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [selectedCycle, setSelectedCycle] = useState<BillingCycle>("monthly");
  const [preview, setPreview] = useState<RenewalPreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [previewError, setPreviewError] = useState("");
  const [couponInput, setCouponInput] = useState("");
  const [couponError, setCouponError] = useState("");
  const [confirming, setConfirming] = useState(false);
  const [confirmError, setConfirmError] = useState("");
  const [createdOrder, setCreatedOrder] = useState<SubscriptionOrder | null>(null);

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const [subscriptionResult, planList] = await Promise.all([
        getHouseSubscription(),
        getHousePlans(),
      ]);
      setSubscription(subscriptionResult);
      setPlans(planList);
      setLoadError("");

      if (subscriptionResult && isRenewableStatus(subscriptionResult.status)) {
        const plan = planList.find(
          (entry) =>
            entry.id === subscriptionResult.plan.id ||
            entry.slug === subscriptionResult.plan.slug,
        );
        const preferred = plan?.prices.find(
          (price) => price.billing_cycle === subscriptionResult.billing_cycle,
        )?.billing_cycle ?? plan?.prices[0]?.billing_cycle;

        if (preferred) {
          setSelectedCycle(preferred);
        }
      }
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setLoadError(getErrorMessage(error, "Unable to load renewal details."));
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
        void loadData();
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
  const availablePrices = useMemo(() => currentPlan?.prices ?? [], [currentPlan]);

  const loadPreview = useCallback(
    async (cycle: BillingCycle, couponCode: string | null) => {
      if (!subscription) return;

      setPreviewLoading(true);
      setCouponError("");
      setPreviewError("");

      try {
        const result = await previewSubscriptionRenewal(subscription.id, {
          billing_cycle: cycle,
          ...(couponCode ? { coupon_code: couponCode } : {}),
        });
        setPreview(result);
        if (couponCode) {
          setCouponInput(result.checkout.coupon?.code ?? couponCode.trim().toUpperCase());
        }
      } catch (error) {
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        if (couponCode && error instanceof AuthError) {
          setCouponError(
            error.fieldErrors.coupon_code?.[0] ??
              error.fieldErrors.billing_cycle?.[0] ??
              error.fieldErrors.plan_id?.[0] ??
              error.message,
          );
          return;
        }
        setPreviewError(getErrorMessage(error, "Unable to calculate renewal totals."));
      } finally {
        setPreviewLoading(false);
      }
    },
    [router, subscription],
  );

  const canPreview =
    currentPlan !== null &&
    availablePrices.some((price) => price.billing_cycle === selectedCycle);

  useEffect(() => {
    if (authState !== "ready" || loading || !subscription) return;
    if (!isRenewableStatus(subscription.status)) return;
    if (!canPreview) return;

    let active = true;

    previewSubscriptionRenewal(subscription.id, { billing_cycle: selectedCycle })
      .then((result) => {
        if (!active) return;
        setPreview(result);
        setPreviewError("");
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setPreviewError(getErrorMessage(error, "Unable to calculate renewal totals."));
      });

    return () => {
      active = false;
    };
  }, [authState, canPreview, loading, router, selectedCycle, subscription]);

  const handleCycleChange = (cycle: BillingCycle) => {
    setSelectedCycle(cycle);
    setPreview(null);
    setPreviewError("");
    setCouponInput("");
    setCouponError("");
    setConfirmError("");
  };

  const handleApplyCoupon = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const code = couponInput.trim();

    if (code.length === 0) {
      setCouponError("Enter a coupon code.");
      return;
    }

    void loadPreview(selectedCycle, code);
  };

  const handleRemoveCoupon = () => {
    setCouponInput("");
    setCouponError("");
    void loadPreview(selectedCycle, null);
  };

  const handleConfirm = async () => {
    if (!subscription || !preview || confirming) return;

    setConfirming(true);
    setConfirmError("");

    try {
      const order = await confirmSubscriptionRenewal(subscription.id, {
        billing_cycle: selectedCycle,
        ...(preview.checkout.coupon ? { coupon_code: preview.checkout.coupon.code } : {}),
      });
      setCreatedOrder(order);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError && (error.status === 409 || error.status === 422)) {
        setConfirmError(
          error.fieldErrors.billing_cycle?.[0] ??
            error.fieldErrors.coupon_code?.[0] ??
            error.fieldErrors.plan_id?.[0] ??
            error.message,
        );
        return;
      }
      setConfirmError(getErrorMessage(error, "Unable to create renewal order."));
    } finally {
      setConfirming(false);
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
      activeNav="Subscription"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1080px] space-y-5">
        <header>
          <Link
            href="/billing/subscription"
            className="inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-orange-600 transition-colors hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
          >
            <ArrowLeftIcon className="h-4 w-4" />
            Back to subscription
          </Link>
          <h1 className="mt-2 text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Renew subscription
          </h1>
          <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
            Choose a billing cycle, create a renewal order, and pay with the existing manual
            payment workflow. Your subscription extends only after the payment is approved.
          </p>
        </header>

        {loadError && <Alert variant="error">{loadError}</Alert>}

        {loading ? (
          <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_360px]" role="status" aria-live="polite">
            <Card className="space-y-4 p-5">
              <Skeleton className="h-5 w-40" />
              <Skeleton className="h-9 w-56" />
              <Skeleton className="h-24 w-full" />
            </Card>
            <Card className="space-y-4 p-5">
              <Skeleton className="h-5 w-32" />
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-10 w-full" />
            </Card>
          </div>
        ) : subscription === null ? (
          <Card className="p-6 text-center sm:p-8">
            <h2 className="text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              No subscription to renew
            </h2>
            <p className="mx-auto mt-1 max-w-[480px] text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Choose a plan first. Your first subscription activates after manual payment approval.
            </p>
            <Link href="/billing/plans" className={`${buttonClassName()} mt-5`}>
              Choose a plan
              <ArrowRightIcon className="h-4 w-4" />
            </Link>
          </Card>
        ) : !isRenewableStatus(subscription.status) ? (
          <Card className="p-6">
            <Alert variant="error">
              Renewal is available for active or expired subscriptions only. Current status:{" "}
              {subscription.status_label}.
            </Alert>
            <Link
              href="/billing/subscription"
              className={buttonClassName({ variant: "secondary", className: "mt-4" })}
            >
              Back to subscription
            </Link>
          </Card>
        ) : createdOrder ? (
          <Card className="p-6 text-center sm:p-8">
            <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
              <CheckCircleIcon className="h-6 w-6" />
            </span>
            <h2 className="mt-4 text-balance text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Renewal order created
            </h2>
            <p className="mx-auto mt-1 max-w-[520px] text-pretty text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Submit your manual payment for this order. The subscription period extends only after
              the Super Admin approves the payment.
            </p>
            <div className="mt-5 inline-flex flex-col items-center rounded-xl border border-orange-200 bg-orange-50/70 px-6 py-3 dark:border-orange-900/60 dark:bg-orange-500/10">
              <span className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-orange-600 dark:text-orange-400">
                Renewal order number
              </span>
              <span className="mt-1 font-mono text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                {createdOrder.order_number}
              </span>
            </div>
            <div className="mt-4 flex flex-wrap items-center justify-center gap-2 text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
              <Badge variant="blue">{createdOrder.plan.name ?? "Current plan"}</Badge>
              <Badge variant="violet">{billingCycleLabel(createdOrder.billing_cycle)}</Badge>
              <Badge variant="orange">Renewal order</Badge>
            </div>
            <div className="mt-6 flex flex-wrap items-center justify-center gap-2">
              <Link
                href={`/billing/payments/submit?order=${createdOrder.id}`}
                className={buttonClassName()}
              >
                Continue to payment
                <ArrowRightIcon className="h-4 w-4" />
              </Link>
              <Link
                href="/billing/subscription"
                className={buttonClassName({ variant: "secondary" })}
              >
                Back to subscription
              </Link>
            </div>
          </Card>
        ) : currentPlan === null || availablePrices.length === 0 ? (
          <Card className="p-6">
            <Alert variant="error">
              This plan is not available for renewal online right now. Ask a Super Admin to make
              the plan active with a priced billing cycle, or choose another plan.
            </Alert>
            <Link
              href="/billing/plans"
              className={buttonClassName({ variant: "secondary", className: "mt-4" })}
            >
              View plans
            </Link>
          </Card>
        ) : (
          <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
            <div className="space-y-5">
              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<CalendarIcon className="h-4 w-4" />}
                  title={`Current plan · ${subscription.plan.name ?? "Subscription"}`}
                  description={`${formatCycle(subscription.billing_cycle)} · ${subscription.duration_days} days per period`}
                  action={
                    <Badge variant={statusVariant(subscription.status)}>
                      {subscription.status_label}
                    </Badge>
                  }
                />
                <div className="grid gap-3 p-5 sm:grid-cols-2">
                  <div className="rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    <p className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                      Current start date
                    </p>
                    <p className="mt-1 font-semibold text-zinc-900 dark:text-zinc-100">
                      {formatDate(subscription.start_date)}
                    </p>
                  </div>
                  <div className="rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    <p className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                      Current expiry date
                    </p>
                    <p className="mt-1 font-semibold text-zinc-900 dark:text-zinc-100">
                      {formatDate(subscription.end_date)}
                    </p>
                  </div>
                </div>
              </Card>

              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<TrendUpIcon className="h-4 w-4" />}
                  title="Billing cycle"
                  description="Current plan prices are recalculated by the server for the selected cycle."
                />
                <div className="space-y-4 p-5">
                  <div
                    role="group"
                    aria-label="Renewal billing cycle"
                    className="grid gap-2 sm:grid-cols-3"
                  >
                    {availablePrices.map((price) => {
                      const active = selectedCycle === price.billing_cycle;

                      return (
                        <button
                          key={price.billing_cycle}
                          type="button"
                          aria-pressed={active}
                          onClick={() => handleCycleChange(price.billing_cycle)}
                          className={`rounded-xl border px-3 py-3 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                            active
                              ? "border-orange-500 bg-orange-50/70 dark:border-orange-500/60 dark:bg-orange-500/10"
                              : "border-zinc-200 hover:border-zinc-300 dark:border-zinc-800 dark:hover:border-zinc-700"
                          }`}
                        >
                          <span className="block text-[0.9231rem] font-semibold text-zinc-900 dark:text-zinc-100">
                            {billingCycleLabel(price.billing_cycle)}
                          </span>
                          <span className="mt-0.5 block text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            {price.duration_days} days · {formatMoney(price.final_price)}
                          </span>
                        </button>
                      );
                    })}
                  </div>

                  <form onSubmit={handleApplyCoupon} className="space-y-2" noValidate>
                    <Label htmlFor="renewal-coupon-code">Coupon code (optional)</Label>
                    <div className="flex flex-wrap items-start gap-2">
                      <div className="min-w-[180px] flex-1">
                        <Input
                          id="renewal-coupon-code"
                          value={couponInput}
                          maxLength={64}
                          autoComplete="off"
                          spellCheck={false}
                          invalid={Boolean(couponError)}
                          aria-describedby={couponError ? "renewal-coupon-error" : undefined}
                          onChange={(event) => setCouponInput(event.target.value)}
                          placeholder="SAVE10"
                        />
                      </div>
                      <Button type="submit" variant="secondary" disabled={previewLoading}>
                        {previewLoading && <Spinner className="h-4 w-4" />}
                        Apply
                      </Button>
                      {preview?.checkout.coupon && (
                        <Button
                          type="button"
                          variant="ghost"
                          disabled={previewLoading}
                          onClick={handleRemoveCoupon}
                        >
                          Remove
                        </Button>
                      )}
                    </div>
                    {couponError && (
                      <p
                        id="renewal-coupon-error"
                        role="alert"
                        className="text-[0.8462rem] text-red-600 dark:text-red-400"
                      >
                        {couponError}
                      </p>
                    )}
                  </form>
                </div>
              </Card>

              {preview && (
                <Card className="min-w-0 overflow-hidden">
                  <SectionHeader
                    icon={<CalendarIcon className="h-4 w-4" />}
                    title={
                      preview.renewal.mode === "extension"
                        ? "Extends your current subscription"
                        : "Starts a new period on approval date"
                    }
                    description={
                      preview.renewal.mode === "extension"
                        ? "The new period begins the day after your current end date. Existing access continues without interruption."
                        : "Your new period begins on the payment approval date. Access returns after approval."
                    }
                  />
                  <div className="space-y-3 p-5">
                    <dl className="grid gap-3 sm:grid-cols-3">
                      <div className="rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <dt className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                          New period start
                        </dt>
                        <dd className="mt-1 font-semibold text-zinc-900 dark:text-zinc-100">
                          {formatDate(preview.renewal.estimated_start_date)}
                        </dd>
                      </div>
                      <div className="rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <dt className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                          New period end
                        </dt>
                        <dd className="mt-1 font-semibold text-zinc-900 dark:text-zinc-100">
                          {formatDate(preview.renewal.estimated_end_date)}
                        </dd>
                      </div>
                      <div className="rounded-xl border border-zinc-200 px-4 py-3 dark:border-zinc-800">
                        <dt className="text-[0.8462rem] font-medium uppercase tracking-[0.06em] text-zinc-500 dark:text-zinc-400">
                          Duration
                        </dt>
                        <dd className="mt-1 font-semibold text-zinc-900 dark:text-zinc-100">
                          {preview.checkout.duration_days} days
                        </dd>
                      </div>
                    </dl>
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      {preview.renewal.starts_on_approval
                        ? "Estimated dates use today. The actual start date is the payment approval date."
                        : "The new period starts the day after your current expiry date."}
                    </p>
                  </div>
                </Card>
              )}
            </div>

            <Card className="min-w-0 overflow-hidden lg:sticky lg:top-24">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Renewal summary"
                description={`${billingCycleLabel(selectedCycle)} billing · ${availablePrices.find((price) => price.billing_cycle === selectedCycle)?.duration_days ?? 0} days`}
              />
              <div className="space-y-5 p-5">
                {previewError && !preview && (
                  <div className="space-y-2">
                    <Alert variant="error">{previewError}</Alert>
                    <Button
                      type="button"
                      variant="secondary"
                      onClick={() => void loadPreview(selectedCycle, couponInput.trim() || null)}
                    >
                      Retry
                    </Button>
                  </div>
                )}

                {!preview && !previewError && canPreview ? (
                  <div className="space-y-3" role="status" aria-live="polite">
                    <Skeleton className="h-6 w-full" />
                    <Skeleton className="h-6 w-3/4" />
                    <Skeleton className="h-10 w-full" />
                  </div>
                ) : preview ? (
                  <>
                    {previewError && <Alert variant="error">{previewError}</Alert>}
                    <dl className="space-y-3 text-[1rem]">
                      <div className="flex items-center justify-between gap-4">
                        <dt className="text-zinc-500 dark:text-zinc-400">Plan price</dt>
                        <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                          {formatMoney(preview.checkout.plan_price, preview.checkout.currency)}
                        </dd>
                      </div>
                      <div className="flex items-center justify-between gap-4">
                        <dt className="text-zinc-500 dark:text-zinc-400">Discount</dt>
                        <dd className="font-medium text-emerald-700 dark:text-emerald-400">
                          {formatMoney(preview.checkout.total_discount, preview.checkout.currency)}
                        </dd>
                      </div>
                      <div className="flex items-center justify-between gap-4">
                        <dt className="text-zinc-500 dark:text-zinc-400">Tax</dt>
                        <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                          {formatMoney(preview.checkout.tax_amount, preview.checkout.currency)}
                        </dd>
                      </div>
                      <div className="flex items-center justify-between gap-4 border-t border-zinc-200 pt-3 dark:border-zinc-800">
                        <dt className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                          Total
                        </dt>
                        <dd className="text-[1.3846rem] font-semibold tracking-tight text-orange-600 dark:text-orange-400">
                          {formatMoney(preview.checkout.total, preview.checkout.currency)}
                        </dd>
                      </div>
                    </dl>

                    <Alert variant="info">
                      Your subscription is not extended until the Super Admin approves your manual
                      payment.
                    </Alert>

                    {confirmError && <Alert variant="error">{confirmError}</Alert>}

                    <Button
                      type="button"
                      onClick={() => void handleConfirm()}
                      disabled={confirming || previewLoading}
                      className="w-full"
                    >
                      {confirming && <Spinner className="h-4 w-4" />}
                      Create renewal order
                    </Button>
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      After creating the order, you will submit the manual payment on the next
                      screen using your House payment method.
                    </p>
                  </>
                ) : (
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    Select a billing cycle to calculate renewal totals.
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
