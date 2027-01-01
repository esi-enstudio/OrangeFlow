"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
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
  cardClassName,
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
import {
  BILLING_CYCLE_OPTIONS,
  billingCycleLabel,
  formatLimitLabel,
  formatLimitValue,
  formatMoney,
  getHousePlans,
  getPublicPlans,
  type BillingCycle,
  type HousePlan,
} from "@/lib/billing-checkout";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function firstAvailableCycle(plans: HousePlan[], preferred: BillingCycle): BillingCycle {
  const preferredExists = plans.some((plan) =>
    plan.prices.some((price) => price.billing_cycle === preferred),
  );

  if (preferredExists) return preferred;

  for (const option of BILLING_CYCLE_OPTIONS) {
    if (plans.some((plan) => plan.prices.some((price) => price.billing_cycle === option.value))) {
      return option.value;
    }
  }

  return preferred;
}

export default function BillingPlansPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [plans, setPlans] = useState<HousePlan[]>([]);
  const [selectedCycle, setSelectedCycle] = useState<BillingCycle>("monthly");
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [authError, setAuthError] = useState("");
  const [readOnly, setReadOnly] = useState(false);

  const loadPlans = useCallback(async () => {
    setLoading(true);
    try {
      const planList = await getHousePlans();
      setPlans(planList);
      setReadOnly(false);
      setLoadError("");
      setSelectedCycle((current) => firstAvailableCycle(planList, current));
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }

      if (error instanceof AuthError && error.status === 403) {
        try {
          const planList = await getPublicPlans();
          setPlans(planList);
          setReadOnly(true);
          setLoadError("");
          setSelectedCycle((current) => firstAvailableCycle(planList, current));
          return;
        } catch (fallbackError) {
          setLoadError(getErrorMessage(fallbackError, "Unable to load billing plans."));
          return;
        }
      }

      setLoadError(getErrorMessage(error, "Unable to load billing plans."));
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
        void loadPlans();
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
  }, [loadPlans, router]);

  const features = useMemo(() => {
    const featureMap = new Map<string, string>();

    for (const plan of plans) {
      for (const feature of plan.features) {
        featureMap.set(feature.slug, feature.name);
      }
    }

    return [...featureMap.entries()].sort((a, b) => a[1].localeCompare(b[1]));
  }, [plans]);

  const limitKeys = useMemo(() => {
    const keys = new Set<string>();

    for (const plan of plans) {
      for (const key of Object.keys(plan.limits)) {
        keys.add(key);
      }
    }

    return [...keys].sort();
  }, [plans]);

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
      activeNav="Billing"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Plans &amp; billing
          </h1>
          <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
            Compare plans for your House, choose a billing cycle, and continue to secure checkout.
          </p>
        </header>

        {loadError && (
          <Alert
            variant="error"
            className="justify-between"
          >
            <span>{loadError}</span>
            <Button
              type="button"
              variant="secondary"
              size="compact"
              onClick={() => void loadPlans()}
            >
              Retry
            </Button>
          </Alert>
        )}

        {readOnly && (
          <Alert variant="info">
            You can view plans, but checkout requires the plans.view permission. Ask your House Admin for access.
          </Alert>
        )}

        <Card className="p-4 sm:p-5">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="min-w-0">
              <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                Billing cycle
              </h2>
              <p className="mt-0.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Prices update for the selected cycle across every plan.
              </p>
            </div>
            <div
              role="group"
              aria-label="Billing cycle"
              className="inline-flex rounded-lg border border-zinc-200 bg-zinc-50 p-1 dark:border-zinc-700 dark:bg-zinc-800/60"
            >
              {BILLING_CYCLE_OPTIONS.map((option) => {
                const active = selectedCycle === option.value;

                return (
                  <button
                    key={option.value}
                    type="button"
                    aria-pressed={active}
                    onClick={() => setSelectedCycle(option.value)}
                    className={`rounded-md px-3.5 py-2 text-[0.9231rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                      active
                        ? "bg-white text-orange-700 shadow-sm dark:bg-zinc-900 dark:text-orange-300"
                        : "text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                    }`}
                  >
                    {option.label}
                  </button>
                );
              })}
            </div>
          </div>
        </Card>

        <section aria-labelledby="available-plans-heading" className="space-y-3">
          <div className="flex flex-wrap items-end justify-between gap-2">
            <div>
              <h2
                id="available-plans-heading"
                className="text-[1.2308rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
              >
                Available plans
              </h2>
              <p className="mt-0.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Showing {billingCycleLabel(selectedCycle).toLowerCase()} pricing. All amounts are calculated on the server.
              </p>
            </div>
          </div>

          {loading && plans.length === 0 ? (
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" role="status" aria-live="polite">
              {[0, 1, 2].map((index) => (
                <Card key={index} className="space-y-4 p-5">
                  <Skeleton className="h-5 w-36" />
                  <Skeleton className="h-10 w-28" />
                  <Skeleton className="h-24 w-full" />
                  <Skeleton className="h-10 w-full" />
                </Card>
              ))}
            </div>
          ) : plans.length === 0 ? (
            <Card className="p-6">
              <p className="text-[1rem] text-zinc-600 dark:text-zinc-300">
                No plans are available for this House right now.
              </p>
              <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Ask a Super Admin to make a priced plan active.
              </p>
            </Card>
          ) : (
            <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
              {plans.map((plan) => {
                const price = plan.prices.find(
                  (entry) => entry.billing_cycle === selectedCycle,
                );
                const hasDiscount =
                  price !== undefined &&
                  price.discount !== "0.00" &&
                  price.discount !== "0";
                const checkoutHref = `/billing/checkout?plan=${plan.id}&cycle=${selectedCycle}`;
                const availableCycles = plan.prices
                  .map((entry) => billingCycleLabel(entry.billing_cycle).toLowerCase())
                  .join(", ");

                return (
                  <article
                    key={plan.id}
                    className={`${cardClassName} flex min-w-0 flex-col ${
                      plan.is_popular ? "ring-1 ring-orange-300 dark:ring-orange-500/50" : ""
                    }`}
                  >
                    <div className="flex flex-1 flex-col p-5">
                      <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                          <h3 className="text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                            {plan.name}
                          </h3>
                          {plan.description && (
                            <p className="mt-1 text-pretty text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                              {plan.description}
                            </p>
                          )}
                        </div>
                        {plan.is_popular && <Badge variant="orange">Popular</Badge>}
                      </div>

                      <div className="mt-4 rounded-lg border border-zinc-100 bg-zinc-50/80 p-4 dark:border-zinc-800 dark:bg-zinc-800/40">
                        {price ? (
                          <>
                            <p className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                              Plan price
                            </p>
                            <div className="mt-1 flex flex-wrap items-end gap-2">
                              <p className="text-[1.8462rem] font-semibold leading-none tracking-tight text-zinc-900 dark:text-zinc-100">
                                {formatMoney(price.final_price)}
                              </p>
                              {hasDiscount && (
                                <span className="pb-0.5 text-[0.9231rem] text-zinc-400 line-through dark:text-zinc-500">
                                  {formatMoney(price.price)}
                                </span>
                              )}
                            </div>
                            <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
                              <Badge variant="blue">
                                {billingCycleLabel(price.billing_cycle)}
                              </Badge>
                              <span className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                {price.duration_days} days
                              </span>
                            </div>
                            <p className="mt-2 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              Discount:{" "}
                              <span className={hasDiscount ? "font-medium text-emerald-600 dark:text-emerald-400" : ""}>
                                {hasDiscount ? formatMoney(price.discount) : "None"}
                              </span>
                            </p>
                          </>
                        ) : (
                          <>
                            <p className="text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-200">
                              Not available for {billingCycleLabel(selectedCycle).toLowerCase()} billing.
                            </p>
                            <p className="mt-1 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              Available cycles: {availableCycles || "none"}.
                            </p>
                          </>
                        )}
                      </div>

                      <div className="mt-4 space-y-4">
                        <div>
                          <h4 className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                            Features
                          </h4>
                          {plan.features.length === 0 ? (
                            <p className="mt-1.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                              No features listed.
                            </p>
                          ) : (
                            <ul className="mt-2 space-y-1.5">
                              {plan.features.map((feature) => (
                                <li
                                  key={feature.id}
                                  className="flex items-start gap-2 text-[0.9231rem] text-zinc-700 dark:text-zinc-300"
                                >
                                  <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                  <span>{feature.name}</span>
                                </li>
                              ))}
                            </ul>
                          )}
                        </div>

                        <div>
                          <h4 className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                            Limits
                          </h4>
                          {Object.keys(plan.limits).length === 0 ? (
                            <p className="mt-1.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                              No limits configured.
                            </p>
                          ) : (
                            <dl className="mt-2 space-y-1.5">
                              {Object.entries(plan.limits)
                                .sort(([a], [b]) => a.localeCompare(b))
                                .map(([key, value]) => (
                                  <div
                                    key={key}
                                    className="flex items-center justify-between gap-3 text-[0.9231rem]"
                                  >
                                    <dt className="text-zinc-500 dark:text-zinc-400">
                                      {formatLimitLabel(key)}
                                    </dt>
                                    <dd className="font-medium text-zinc-800 dark:text-zinc-200">
                                      {formatLimitValue(value)}
                                    </dd>
                                  </div>
                                ))}
                            </dl>
                          )}
                        </div>
                      </div>

                      <div className="mt-5 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                        {price ? (
                          readOnly ? (
                            <p className="text-center text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                              Checkout requires plans.view permission.
                            </p>
                          ) : (
                          <Link
                            href={checkoutHref}
                            className={buttonClassName({ className: "w-full" })}
                          >
                            Select plan
                            <ArrowRightIcon className="h-4 w-4" />
                          </Link>
                          )
                        ) : (
                          <Button type="button" variant="secondary" disabled className="w-full">
                            Unavailable
                          </Button>
                        )}
                      </div>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </section>

        {plans.length >= 2 && (
          <Card className="min-w-0 overflow-hidden">
            <SectionHeader
              icon={<TrendUpIcon className="h-4 w-4" />}
              title="Compare plans"
              description={`Side-by-side features, limits, and ${billingCycleLabel(selectedCycle).toLowerCase()} pricing.`}
            />
            <div className="p-5">
              <div className="w-full overflow-x-auto">
                <table className="w-full min-w-[640px] border-collapse text-left text-[0.9231rem]">
                  <caption className="sr-only">
                    Comparison of available subscription plans
                  </caption>
                  <thead>
                    <tr className="border-b border-zinc-200 dark:border-zinc-800">
                      <th
                        scope="col"
                        className="sticky left-0 bg-white px-4 py-3 text-[0.8462rem] font-semibold text-zinc-500 dark:bg-zinc-900 dark:text-zinc-400"
                      >
                        Plan details
                      </th>
                      {plans.map((plan) => {
                        const price = plan.prices.find(
                          (entry) => entry.billing_cycle === selectedCycle,
                        );

                        return (
                          <th
                            key={plan.id}
                            scope="col"
                            className="min-w-[160px] px-4 py-3 align-top"
                          >
                            <span className="block text-[1rem] font-semibold text-zinc-900 dark:text-zinc-100">
                              {plan.name}
                            </span>
                            <span className="mt-0.5 block text-[0.9231rem] font-medium text-orange-600 dark:text-orange-400">
                              {price ? formatMoney(price.final_price) : "Not available"}
                            </span>
                            {price && price.discount !== "0.00" && (
                              <span className="mt-0.5 block text-[0.8462rem] font-normal text-zinc-400 dark:text-zinc-500">
                                Save {formatMoney(price.discount)}
                              </span>
                            )}
                          </th>
                        );
                      })}
                    </tr>
                  </thead>
                  <tbody>
                    <tr className="border-b border-zinc-100 dark:border-zinc-800">
                      <th
                        scope="row"
                        className="sticky left-0 bg-white px-4 py-3 text-[0.9231rem] font-medium text-zinc-700 dark:bg-zinc-900 dark:text-zinc-300"
                      >
                        {billingCycleLabel(selectedCycle)} price
                      </th>
                      {plans.map((plan) => {
                        const price = plan.prices.find(
                          (entry) => entry.billing_cycle === selectedCycle,
                        );

                        return (
                          <td
                            key={`price-${plan.id}`}
                            className="px-4 py-3 text-zinc-700 dark:text-zinc-300"
                          >
                            {price ? (
                              <div>
                                <p className="font-semibold text-zinc-900 dark:text-zinc-100">
                                  {formatMoney(price.final_price)}
                                </p>
                                <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                  {formatMoney(price.price)} − {formatMoney(price.discount)}
                                </p>
                              </div>
                            ) : (
                              <span className="text-zinc-400 dark:text-zinc-500">—</span>
                            )}
                          </td>
                        );
                      })}
                    </tr>

                    {features.map(([slug, name]) => (
                      <tr
                        key={`feature-${slug}`}
                        className="border-b border-zinc-100 dark:border-zinc-800"
                      >
                        <th
                          scope="row"
                          className="sticky left-0 bg-white px-4 py-3 text-[0.9231rem] font-medium text-zinc-700 dark:bg-zinc-900 dark:text-zinc-300"
                        >
                          {name}
                        </th>
                        {plans.map((plan) => {
                          const included = plan.features.some(
                            (feature) => feature.slug === slug,
                          );

                          return (
                            <td key={`${slug}-${plan.id}`} className="px-4 py-3">
                              {included ? (
                                <span className="inline-flex items-center gap-1.5 font-medium text-emerald-700 dark:text-emerald-400">
                                  <CheckCircleIcon className="h-4 w-4" />
                                  Included
                                </span>
                              ) : (
                                <span className="text-zinc-400 dark:text-zinc-500">—</span>
                              )}
                            </td>
                          );
                        })}
                      </tr>
                    ))}

                    {limitKeys.map((key) => (
                      <tr
                        key={`limit-${key}`}
                        className="border-b border-zinc-100 last:border-0 dark:border-zinc-800"
                      >
                        <th
                          scope="row"
                          className="sticky left-0 bg-white px-4 py-3 text-[0.9231rem] font-medium text-zinc-700 dark:bg-zinc-900 dark:text-zinc-300"
                        >
                          {formatLimitLabel(key)}
                        </th>
                        {plans.map((plan) => (
                          <td
                            key={`${key}-${plan.id}`}
                            className="px-4 py-3 text-zinc-700 dark:text-zinc-300"
                          >
                            {Object.hasOwn(plan.limits, key)
                              ? formatLimitValue(plan.limits[key])
                              : "—"}
                          </td>
                        ))}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          </Card>
        )}
      </div>
    </WorkspaceLayout>
  );
}
