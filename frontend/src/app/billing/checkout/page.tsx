"use client";

import {
  Suspense,
  useCallback,
  useEffect,
  useRef,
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
  Skeleton,
  Spinner,
  buttonClassName,
} from "@/components/ui";
import {
  ArrowLeftIcon,
  ArrowRightIcon,
  CheckCircleIcon,
  CheckSquareIcon,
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
  confirmCheckout,
  formatMoney,
  isBillingCycle,
  orderStatusLabel,
  previewCheckout,
  type BillingCycle,
  type CheckoutPreview,
  type SubscriptionOrder,
} from "@/lib/billing-checkout";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function discountBreakdown(preview: CheckoutPreview): string | null {
  const hasPlanDiscount = preview.plan_discount !== "0.00";
  const hasCouponDiscount = preview.coupon_discount !== "0.00";

  if (hasPlanDiscount && hasCouponDiscount && preview.coupon) {
    return `Plan ${formatMoney(preview.plan_discount, preview.currency)} + coupon ${preview.coupon.code}`;
  }
  if (hasCouponDiscount && preview.coupon) {
    return `Coupon ${preview.coupon.code}`;
  }
  if (hasPlanDiscount) {
    return "Plan discount";
  }

  return null;
}

function CheckoutPageContent() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const planParam = searchParams.get("plan");
  const cycleParam = searchParams.get("cycle");
  const planId = planParam !== null && /^\d+$/.test(planParam) ? Number(planParam) : null;
  const cycle: BillingCycle | null = isBillingCycle(cycleParam) ? cycleParam : null;
  const invalidLink = planId === null || cycle === null;

  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [authError, setAuthError] = useState("");
  const [preview, setPreview] = useState<CheckoutPreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(true);
  const [previewError, setPreviewError] = useState("");
  const [couponInput, setCouponInput] = useState("");
  const [couponError, setCouponError] = useState("");
  const [confirming, setConfirming] = useState(false);
  const [confirmError, setConfirmError] = useState("");
  const [order, setOrder] = useState<SubscriptionOrder | null>(null);
  const requestSequence = useRef(0);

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
  }, [router]);

  const loadPreview = useCallback(
    async (couponCode: string | null, mode: "initial" | "coupon") => {
      if (planId === null || cycle === null) return;

      const sequence = ++requestSequence.current;
      setPreviewLoading(true);
      setCouponError("");
      if (mode === "initial") {
        setPreviewError("");
      }

      try {
        const result = await previewCheckout({
          plan_id: planId,
          billing_cycle: cycle,
          ...(couponCode ? { coupon_code: couponCode } : {}),
        });
        if (sequence !== requestSequence.current) return;

        setPreview(result);
        setPreviewError("");
        if (mode === "coupon") {
          setCouponInput(result.coupon?.code ?? couponCode?.trim().toUpperCase() ?? "");
        }
      } catch (error) {
        if (sequence !== requestSequence.current) return;

        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }

        if (mode === "coupon" && error instanceof AuthError) {
          setCouponError(
            error.fieldErrors.coupon_code?.[0] ??
              error.fieldErrors.plan_id?.[0] ??
              error.fieldErrors.billing_cycle?.[0] ??
              error.message,
          );
          return;
        }

        setPreviewError(getErrorMessage(error, "Unable to calculate checkout totals."));
      } finally {
        if (sequence === requestSequence.current) {
          setPreviewLoading(false);
        }
      }
    },
    [cycle, planId, router],
  );

  useEffect(() => {
    if (authState !== "ready" || invalidLink || planId === null || cycle === null) return;

    let active = true;
    const sequence = ++requestSequence.current;

    previewCheckout({ plan_id: planId, billing_cycle: cycle })
      .then((result) => {
        if (!active || sequence !== requestSequence.current) return;
        setPreview(result);
        setPreviewError("");
      })
      .catch((error: unknown) => {
        if (!active || sequence !== requestSequence.current) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setPreviewError(getErrorMessage(error, "Unable to calculate checkout totals."));
      })
      .finally(() => {
        if (active && sequence === requestSequence.current) {
          setPreviewLoading(false);
        }
      });

    return () => {
      active = false;
    };
  }, [authState, cycle, invalidLink, planId, router]);

  const handleApplyCoupon = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const code = couponInput.trim();
    if (code.length === 0) {
      setCouponError("Enter a coupon code.");
      return;
    }
    void loadPreview(code, "coupon");
  };

  const handleRemoveCoupon = () => {
    setCouponInput("");
    setCouponError("");
    void loadPreview(null, "initial");
  };

  const handleConfirm = async () => {
    if (planId === null || cycle === null || !preview || confirming) return;

    setConfirming(true);
    setConfirmError("");
    try {
      const created = await confirmCheckout({
        plan_id: planId,
        billing_cycle: cycle,
        ...(preview.coupon ? { coupon_code: preview.coupon.code } : {}),
      });
      setOrder(created);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError && error.status === 409) {
        setConfirmError(error.message);
        return;
      }
      if (error instanceof AuthError && error.status === 422) {
        setConfirmError(
          error.fieldErrors.plan_id?.[0] ??
            error.fieldErrors.billing_cycle?.[0] ??
            error.fieldErrors.coupon_code?.[0] ??
            error.message,
        );
        void loadPreview(preview.coupon?.code ?? null, "initial");
        return;
      }
      setConfirmError(getErrorMessage(error, "Unable to confirm checkout."));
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

  if (order) {
    return (
      <WorkspaceLayout
        user={user}
        activeNav="Billing"
        onActiveNavChange={() => router.push("/dashboard")}
      >
        <div className="mx-auto w-full max-w-[880px] space-y-5">
          <Card className="p-6 text-center sm:p-8">
            <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
              <CheckCircleIcon className="h-6 w-6" />
            </span>
            <h1 className="mt-4 text-balance text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Checkout confirmed
            </h1>
            <p className="mx-auto mt-1 max-w-[520px] text-pretty text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Your subscription order has been created. Keep the order number below for the next payment step.
            </p>

            <div className="mt-5 inline-flex flex-col items-center rounded-xl border border-orange-200 bg-orange-50/70 px-6 py-3 dark:border-orange-900/60 dark:bg-orange-500/10">
              <span className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-orange-600 dark:text-orange-400">
                Order number
              </span>
              <span className="mt-1 font-mono text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                {order.order_number}
              </span>
            </div>

            <div className="mt-4 flex flex-wrap items-center justify-center gap-2 text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
              <Badge variant="blue">{order.plan.name ?? "Selected plan"}</Badge>
              <Badge variant="violet">
                {billingCycleLabel(order.billing_cycle)}
              </Badge>
              <Badge variant="orange">
                {orderStatusLabel(order.status, order.status_label)}
              </Badge>
            </div>

            <div className="mt-6 flex flex-wrap items-center justify-center gap-2">
              <Link
                href={`/billing/payments/submit?order=${order.id}`}
                className={buttonClassName()}
              >
                Continue to payment
                <ArrowRightIcon className="h-4 w-4" />
              </Link>
              <Link
                href="/billing/plans"
                className={buttonClassName({ variant: "secondary" })}
              >
                <ArrowLeftIcon className="h-4 w-4" />
                Back to plans
              </Link>
            </div>
          </Card>

          <Card className="min-w-0 overflow-hidden">
            <SectionHeader
              icon={<TrendUpIcon className="h-4 w-4" />}
              title="Order summary"
              description={`Order ${order.order_number} · ${order.duration_days} days`}
            />
            <div className="p-5">
              <dl className="space-y-3 text-[1rem]">
                <div className="flex items-center justify-between gap-4">
                  <dt className="text-zinc-500 dark:text-zinc-400">Plan price</dt>
                  <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                    {formatMoney(order.plan_price, order.currency)}
                  </dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                  <dt className="text-zinc-500 dark:text-zinc-400">Discount</dt>
                  <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                    {formatMoney(order.total_discount, order.currency)}
                  </dd>
                </div>
                <div className="flex items-center justify-between gap-4">
                  <dt className="text-zinc-500 dark:text-zinc-400">Tax</dt>
                  <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                    {formatMoney(order.tax_amount, order.currency)}
                  </dd>
                </div>
                <div className="flex items-center justify-between gap-4 border-t border-zinc-200 pt-3 dark:border-zinc-800">
                  <dt className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                    Total
                  </dt>
                  <dd className="text-[1.3846rem] font-semibold tracking-tight text-orange-600 dark:text-orange-400">
                    {formatMoney(order.total, order.currency)}
                  </dd>
                </div>
              </dl>
            </div>
          </Card>
        </div>
      </WorkspaceLayout>
    );
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Billing"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1040px] space-y-5">
        <header>
          <Link
            href="/billing/plans"
            className="inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-orange-600 transition-colors hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
          >
            <ArrowLeftIcon className="h-4 w-4" />
            Back to plans
          </Link>
          <h1 className="mt-2 text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Checkout summary
          </h1>
          <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
            Review your plan and applied discounts before creating your subscription order.
          </p>
        </header>

        {invalidLink ? (
          <Card className="p-6">
            <Alert variant="error">
              Choose a plan and billing cycle before continuing to checkout.
            </Alert>
            <Link
              href="/billing/plans"
              className={buttonClassName({ className: "mt-4" })}
            >
              Choose a plan
            </Link>
          </Card>
        ) : previewError && !preview ? (
          <Card className="p-6">
            <Alert variant="error">{previewError}</Alert>
            <div className="mt-4 flex flex-wrap gap-2">
              <Button
                type="button"
                variant="secondary"
                onClick={() => void loadPreview(null, "initial")}
              >
                Retry
              </Button>
              <Link
                href="/billing/plans"
                className={buttonClassName({ variant: "secondary" })}
              >
                Back to plans
              </Link>
            </div>
          </Card>
        ) : previewLoading && !preview ? (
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
        ) : preview ? (
          <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]">
            <div className="space-y-5">
              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<CheckSquareIcon className="h-4 w-4" />}
                  title="Selected plan"
                  description="Only the plan, cycle, and coupon code are sent to the server."
                />
                <div className="space-y-4 p-5">
                  <div>
                    <h2 className="text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                      {preview.plan.name}
                    </h2>
                    {preview.plan.description && (
                      <p className="mt-1 text-pretty text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                        {preview.plan.description}
                      </p>
                    )}
                  </div>
                  <div className="flex flex-wrap items-center gap-2">
                    <Badge variant="blue">
                      {billingCycleLabel(preview.billing_cycle)}
                    </Badge>
                    <Badge variant="green">{preview.duration_days} days</Badge>
                  </div>
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    Need a different plan or billing cycle?{" "}
                    <Link
                      href="/billing/plans"
                      className="font-medium text-orange-600 hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
                    >
                      Change selection
                    </Link>
                    .
                  </p>
                </div>
              </Card>

              <Card className="min-w-0 overflow-hidden">
                <SectionHeader
                  icon={<TrendUpIcon className="h-4 w-4" />}
                  title="Coupon code"
                  description="Apply a valid code to reduce the payable amount."
                />
                <div className="space-y-4 p-5">
                  <form onSubmit={handleApplyCoupon} className="space-y-2" noValidate>
                    <Label htmlFor="coupon-code">Coupon code</Label>
                    <div className="flex flex-wrap items-start gap-2">
                      <div className="min-w-[180px] flex-1">
                        <Input
                          id="coupon-code"
                          value={couponInput}
                          maxLength={64}
                          autoComplete="off"
                          spellCheck={false}
                          invalid={Boolean(couponError)}
                          aria-describedby={couponError ? "coupon-code-error" : undefined}
                          onChange={(event) => setCouponInput(event.target.value)}
                          placeholder="SAVE10"
                        />
                      </div>
                      <Button
                        type="submit"
                        variant="secondary"
                        disabled={previewLoading}
                      >
                        {previewLoading && <Spinner className="h-4 w-4" />}
                        Apply
                      </Button>
                      {preview.coupon && (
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
                        id="coupon-code-error"
                        role="alert"
                        className="text-[0.8462rem] text-red-600 dark:text-red-400"
                      >
                        {couponError}
                      </p>
                    )}
                  </form>

                  {preview.coupon && (
                    <div className="flex flex-wrap items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2.5 text-[0.9231rem] text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-500/10 dark:text-emerald-300">
                      <CheckCircleIcon className="h-4 w-4 shrink-0" />
                      <span>
                        Coupon <strong>{preview.coupon.code}</strong> applied — save{" "}
                        {formatMoney(preview.coupon.discount, preview.currency)}.
                      </span>
                    </div>
                  )}
                </div>
              </Card>
            </div>

            <Card className="min-w-0 overflow-hidden lg:sticky lg:top-24">
              <SectionHeader
                icon={<TrendUpIcon className="h-4 w-4" />}
                title="Order summary"
                description={`${billingCycleLabel(preview.billing_cycle)} billing · ${preview.duration_days} days`}
              />
              <div className="space-y-5 p-5">
                {previewError && <Alert variant="error">{previewError}</Alert>}

                <dl className="space-y-3 text-[1rem]">
                  <div className="flex items-center justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">Plan Price</dt>
                    <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                      {formatMoney(preview.plan_price, preview.currency)}
                    </dd>
                  </div>
                  <div className="flex items-start justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">
                      Discount
                      {discountBreakdown(preview) && (
                        <span className="mt-0.5 block text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                          {discountBreakdown(preview)}
                        </span>
                      )}
                    </dt>
                    <dd className="text-right font-medium text-emerald-700 dark:text-emerald-400">
                      {formatMoney(preview.total_discount, preview.currency)}
                    </dd>
                  </div>
                  <div className="flex items-center justify-between gap-4">
                    <dt className="text-zinc-500 dark:text-zinc-400">Tax</dt>
                    <dd className="font-medium text-zinc-900 dark:text-zinc-100">
                      {formatMoney(preview.tax_amount, preview.currency)}
                    </dd>
                  </div>
                  <div className="flex items-center justify-between gap-4 border-t border-zinc-200 pt-3 dark:border-zinc-800">
                    <dt className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                      Total
                    </dt>
                    <dd className="text-[1.3846rem] font-semibold tracking-tight text-orange-600 dark:text-orange-400">
                      {formatMoney(preview.total, preview.currency)}
                    </dd>
                  </div>
                </dl>

                {confirmError && <Alert variant="error">{confirmError}</Alert>}

                <div className="space-y-2">
                  <Button
                    type="button"
                    className="w-full"
                    disabled={previewLoading || confirming}
                    onClick={() => void handleConfirm()}
                  >
                    {confirming ? (
                      <>
                        <Spinner className="h-4 w-4" />
                        Creating order…
                      </>
                    ) : (
                      "Confirm checkout"
                    )}
                  </Button>
                  <p className="text-center text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    The payable amount is recalculated securely on the server before your order is created.
                  </p>
                </div>
              </div>
            </Card>
          </div>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}

export default function BillingCheckoutPage() {
  return (
    <Suspense fallback={<SessionCheckingScreen />}>
      <CheckoutPageContent />
    </Suspense>
  );
}
