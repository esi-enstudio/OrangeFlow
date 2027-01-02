"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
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
} from "@/components/ui";
import { PlusIcon, TrendUpIcon, XIcon } from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  archivePlan,
  createFeature,
  getAdminFeatures,
  getAdminPlans,
  savePlan,
  type BillingCycle,
  type Feature,
  type Plan,
} from "@/lib/plan-management";
import {
  BILLING_CYCLES,
  BUILTIN_LIMIT_KEYS,
  buildPlanInput,
  draftFromPlan,
  emptyPlanDraft,
  isValidLimitKey,
  slugify,
  validatePlanDraft,
  type PlanFormDraft,
  type PriceDraft,
} from "@/lib/validation/plan-schemas";

const textareaClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

const LIMIT_LABELS: Record<(typeof BUILTIN_LIMIT_KEYS)[number], string> = {
  max_employees: "Max employees",
  max_users: "Max users",
  storage_limit_mb: "Storage limit (MB)",
};

const billingCycleLabels: Record<BillingCycle, string> = {
  monthly: "Monthly",
  quarterly: "Quarterly",
  yearly: "Yearly",
};

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

function normalizeServerErrors(
  fieldErrors: Record<string, string[]>,
  draft: PlanFormDraft,
): Record<string, string> {
  const enabledCycles = BILLING_CYCLES.filter(
    (cycle) => draft.prices[cycle.value].enabled,
  ).map((cycle) => cycle.value);
  const normalized: Record<string, string> = {};

  for (const [key, messages] of Object.entries(fieldErrors)) {
    const message = messages[0];
    if (!message) continue;

    const priceMatch = /^prices\.(\d+)\.(.+)$/.exec(key);
    if (priceMatch) {
      const cycle = enabledCycles[Number(priceMatch[1])];
      if (cycle) {
        normalized[`prices.${cycle}.${priceMatch[2]}`] = message;
        continue;
      }
    }

    const limitMatch = /^limits\.(.+)$/.exec(key);
    if (limitMatch && !(BUILTIN_LIMIT_KEYS as readonly string[]).includes(limitMatch[1])) {
      const customIndex = draft.customLimits.findIndex(
        (limit) => limit.key.trim() === limitMatch[1],
      );
      if (customIndex >= 0) {
        const keyIsValid = isValidLimitKey(limitMatch[1]);
        normalized[`limits.custom_${customIndex}.${keyIsValid ? "value" : "key"}`] = message;
        continue;
      }
    }

    normalized[key] = message;
  }

  return normalized;
}

function formatLimitValue(value: number | null): string {
  return value === null ? "Unlimited" : value.toLocaleString();
}

export default function AdminPlansPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [plans, setPlans] = useState<Plan[]>([]);
  const [features, setFeatures] = useState<Feature[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [draft, setDraft] = useState<PlanFormDraft>(() => emptyPlanDraft());
  const [editingPlanId, setEditingPlanId] = useState<number | null>(null);
  const [slugTouched, setSlugTouched] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [togglingId, setTogglingId] = useState<number | null>(null);
  const [confirmArchiveId, setConfirmArchiveId] = useState<number | null>(null);
  const [archivingId, setArchivingId] = useState<number | null>(null);
  const [featureName, setFeatureName] = useState("");
  const [featureSlug, setFeatureSlug] = useState("");
  const [featureDescription, setFeatureDescription] = useState("");
  const [featureSortOrder, setFeatureSortOrder] = useState("0");
  const [featureSaving, setFeatureSaving] = useState(false);
  const [featureErrors, setFeatureErrors] = useState<Record<string, string>>({});
  const formRef = useRef<HTMLDivElement>(null);

  const refreshData = useCallback(async () => {
    setLoading(true);
    try {
      const [planList, featureList] = await Promise.all([
        getAdminPlans(),
        getAdminFeatures(),
      ]);
      setPlans(planList);
      setFeatures(featureList);
      setLoadError("");
    } catch (error) {
      setLoadError(getErrorMessage(error, "Unable to load plans and features."));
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
        void refreshData();
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setPageError(getErrorMessage(error, "Unable to verify your session."));
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [refreshData, router]);

  const clearAlerts = () => {
    setPageError("");
    setPageSuccess("");
  };

  const resetForm = () => {
    setEditingPlanId(null);
    setDraft(emptyPlanDraft());
    setSlugTouched(false);
    setFieldErrors({});
  };

  const startCreating = () => {
    clearAlerts();
    resetForm();
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const startEditing = (plan: Plan) => {
    clearAlerts();
    setConfirmArchiveId(null);
    setEditingPlanId(plan.id);
    setDraft(draftFromPlan(plan));
    setSlugTouched(true);
    setFieldErrors({});
    formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
  };

  const updateDraft = <K extends keyof PlanFormDraft>(
    key: K,
    value: PlanFormDraft[K],
  ) => {
    setDraft((current) => ({ ...current, [key]: value }));
  };

  const handleNameChange = (value: string) => {
    setDraft((current) => ({
      ...current,
      name: value,
      slug: !slugTouched && editingPlanId === null ? slugify(value) : current.slug,
    }));
  };

  const updatePrice = (cycle: BillingCycle, patch: Partial<PriceDraft>) => {
    setDraft((current) => ({
      ...current,
      prices: {
        ...current.prices,
        [cycle]: { ...current.prices[cycle], ...patch },
      },
    }));
  };

  const toggleFeature = (featureId: number) => {
    setDraft((current) => ({
      ...current,
      featureIds: current.featureIds.includes(featureId)
        ? current.featureIds.filter((id) => id !== featureId)
        : [...current.featureIds, featureId],
    }));
  };

  const updateBuiltinLimit = (
    key: (typeof BUILTIN_LIMIT_KEYS)[number],
    value: string,
  ) => {
    setDraft((current) => ({
      ...current,
      builtinLimits: { ...current.builtinLimits, [key]: value },
    }));
  };

  const addCustomLimit = () => {
    setDraft((current) => ({
      ...current,
      customLimits: [...current.customLimits, { key: "", value: "" }],
    }));
  };

  const updateCustomLimit = (
    index: number,
    patch: Partial<{ key: string; value: string }>,
  ) => {
    setDraft((current) => ({
      ...current,
      customLimits: current.customLimits.map((limit, limitIndex) =>
        limitIndex === index ? { ...limit, ...patch } : limit,
      ),
    }));
  };

  const removeCustomLimit = (index: number) => {
    setDraft((current) => ({
      ...current,
      customLimits: current.customLimits.filter(
        (_, limitIndex) => limitIndex !== index,
      ),
    }));
  };

  const handleSavePlan = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;

    const errors = validatePlanDraft(draft);
    setFieldErrors(errors);
    if (Object.keys(errors).length > 0) {
      setPageError("Please fix the highlighted fields before saving the plan.");
      setPageSuccess("");
      return;
    }

    const isEditing = editingPlanId !== null;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await savePlan(buildPlanInput(draft), editingPlanId ?? undefined);
      await refreshData();
      resetForm();
      setPageSuccess(isEditing ? "Plan updated." : "Plan created.");
    } catch (error) {
      if (error instanceof AuthError) {
        setFieldErrors(normalizeServerErrors(error.fieldErrors, draft));
      }
      setPageError(getErrorMessage(error, "Unable to save the plan."));
    } finally {
      setSaving(false);
    }
  };

  const handleToggleActive = async (plan: Plan) => {
    if (togglingId !== null) return;

    setTogglingId(plan.id);
    setPageError("");
    setPageSuccess("");
    try {
      await savePlan({ is_active: !plan.is_active }, plan.id);
      await refreshData();
      setPageSuccess(
        plan.is_active ? `${plan.name} deactivated.` : `${plan.name} activated.`,
      );
    } catch (error) {
      if (error instanceof AuthError) {
        setFieldErrors(normalizeServerErrors(error.fieldErrors, draft));
      }
      setPageError(getErrorMessage(error, "Unable to update the plan status."));
    } finally {
      setTogglingId(null);
    }
  };

  const handleArchive = async (plan: Plan) => {
    if (archivingId !== null) return;

    setArchivingId(plan.id);
    setPageError("");
    setPageSuccess("");
    try {
      await archivePlan(plan.id);
      if (editingPlanId === plan.id) {
        resetForm();
      }
      await refreshData();
      setConfirmArchiveId(null);
      setPageSuccess(`${plan.name} archived.`);
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to archive the plan."));
    } finally {
      setArchivingId(null);
    }
  };

  const handleCreateFeature = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (featureSaving) return;

    const errors: Record<string, string> = {};
    const name = featureName.trim();
    const slug = (featureSlug.trim() === "" ? slugify(name) : featureSlug.trim()).toLowerCase();
    const sortOrder = featureSortOrder.trim() === "" ? "0" : featureSortOrder.trim();

    if (name.length === 0) errors.name = "Enter a feature name.";
    if (slug.length === 0) {
      errors.slug = "Enter a slug.";
    } else if (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug)) {
      errors.slug = "Use lowercase letters, numbers, and single hyphens.";
    }
    if (!/^\d+$/.test(sortOrder) || Number(sortOrder) > 65535) {
      errors.sort_order = "Sort order must be a whole number between 0 and 65535.";
    }

    setFeatureErrors(errors);
    if (Object.keys(errors).length > 0) return;

    setFeatureSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      const created = await createFeature({
        name,
        slug,
        description: featureDescription.trim() === "" ? null : featureDescription.trim(),
        sort_order: Number(sortOrder),
      });
      setFeatures((current) =>
        [...current, created].sort(
          (first, second) =>
            first.sort_order - second.sort_order || first.name.localeCompare(second.name),
        ),
      );
      setFeatureName("");
      setFeatureSlug("");
      setFeatureDescription("");
      setFeatureSortOrder("0");
      setPageSuccess(`Feature “${created.name}” created.`);
    } catch (error) {
      if (error instanceof AuthError) {
        setFeatureErrors(
          Object.fromEntries(
            Object.entries(error.fieldErrors).map(([key, messages]) => [
              key,
              messages[0] ?? "Invalid value.",
            ]),
          ),
        );
      }
      setPageError(getErrorMessage(error, "Unable to create the feature."));
    } finally {
      setFeatureSaving(false);
    }
  };

  if (authState === "checking") return <SessionCheckingScreen />;

  if (authState === "error" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
          <Logo />
          <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
            {pageError || "Unable to verify your session."}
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

  const editingPlan = plans.find((plan) => plan.id === editingPlanId) ?? null;

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Plans"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Plans &amp; pricing
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Manage billing plans, per-cycle pricing, included features, and configurable limits.
            </p>
          </div>
          {editingPlanId !== null && (
            <Button type="button" variant="secondary" size="small" onClick={startCreating}>
              <PlusIcon className="h-4 w-4" />
              New plan
            </Button>
          )}
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
          {loadError && <Alert variant="error">{loadError}</Alert>}
        </div>

        <div ref={formRef} className="scroll-mt-24">
          <Card className="min-w-0 overflow-hidden">
            <SectionHeader
              icon={<TrendUpIcon className="h-4 w-4" />}
              title={editingPlan ? `Edit ${editingPlan.name}` : "Create plan"}
              description={
                editingPlan
                  ? "Changing a billing cycle creates a new price version. Existing financial records stay unchanged."
                  : "Define a new plan, its billing cycles, features, and limits."
              }
              action={
                editingPlan ? (
                  <Button type="button" variant="secondary" size="small" onClick={startCreating}>
                    Cancel editing
                  </Button>
                ) : undefined
              }
            />

            <form onSubmit={handleSavePlan} className="space-y-6 p-5" noValidate>
              <div className="grid gap-4 md:grid-cols-2">
                <div>
                  <Label htmlFor="plan-name">Name</Label>
                  <Input
                    id="plan-name"
                    value={draft.name}
                    maxLength={255}
                    invalid={Boolean(fieldErrors.name)}
                    aria-describedby={fieldErrors.name ? "plan-name-error" : undefined}
                    onChange={(event) => handleNameChange(event.target.value)}
                    placeholder="Starter Plan"
                  />
                  <FieldError id="plan-name-error" message={fieldErrors.name} />
                </div>
                <div>
                  <Label htmlFor="plan-slug">Slug</Label>
                  <Input
                    id="plan-slug"
                    value={draft.slug}
                    maxLength={255}
                    invalid={Boolean(fieldErrors.slug)}
                    aria-describedby={fieldErrors.slug ? "plan-slug-error" : undefined}
                    onChange={(event) => {
                      setSlugTouched(true);
                      updateDraft("slug", event.target.value);
                    }}
                    placeholder="starter-plan"
                  />
                  <FieldError id="plan-slug-error" message={fieldErrors.slug} />
                </div>
              </div>

              <div>
                <Label htmlFor="plan-description">Description</Label>
                <textarea
                  id="plan-description"
                  rows={3}
                  maxLength={5000}
                  value={draft.description}
                  aria-invalid={Boolean(fieldErrors.description) || undefined}
                  aria-describedby={fieldErrors.description ? "plan-description-error" : undefined}
                  onChange={(event) => updateDraft("description", event.target.value)}
                  className={`mt-1.5 ${textareaClassName}`}
                  placeholder="Who is this plan for?"
                />
                <FieldError id="plan-description-error" message={fieldErrors.description} />
              </div>

              <div className="grid gap-4 md:grid-cols-3">
                <div>
                  <Label htmlFor="plan-display-order">Display order</Label>
                  <Input
                    id="plan-display-order"
                    type="number"
                    min={0}
                    max={65535}
                    value={draft.display_order}
                    invalid={Boolean(fieldErrors.display_order)}
                    aria-describedby={
                      fieldErrors.display_order ? "plan-display-order-error" : undefined
                    }
                    onChange={(event) => updateDraft("display_order", event.target.value)}
                  />
                  <FieldError
                    id="plan-display-order-error"
                    message={fieldErrors.display_order}
                  />
                </div>
                <label className="flex items-center gap-2.5 rounded-lg border border-zinc-200 px-3 py-2.5 text-[0.9231rem] dark:border-zinc-800">
                  <input
                    type="checkbox"
                    className="h-4 w-4 accent-orange-600"
                    checked={draft.is_popular}
                    onChange={(event) => updateDraft("is_popular", event.target.checked)}
                  />
                  <span>
                    <span className="block font-medium text-zinc-800 dark:text-zinc-200">
                      Popular plan
                    </span>
                    <span className="block text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Highlight in pricing UI
                    </span>
                  </span>
                </label>
                <label className="flex items-center gap-2.5 rounded-lg border border-zinc-200 px-3 py-2.5 text-[0.9231rem] dark:border-zinc-800">
                  <input
                    type="checkbox"
                    className="h-4 w-4 accent-orange-600"
                    checked={draft.is_active}
                    onChange={(event) => updateDraft("is_active", event.target.checked)}
                  />
                  <span>
                    <span className="block font-medium text-zinc-800 dark:text-zinc-200">
                      Active
                    </span>
                    <span className="block text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Available for purchase
                    </span>
                  </span>
                </label>
              </div>

              <fieldset>
                <legend className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                  Billing cycles &amp; pricing
                </legend>
                <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  Enable each cycle the plan offers. Discounts are absolute amounts in the same currency as the price.
                </p>
                <div className="mt-3 space-y-3">
                  {BILLING_CYCLES.map((cycle) => {
                    const row = draft.prices[cycle.value];
                    const priceErrorKey = `prices.${cycle.value}.price`;
                    const discountErrorKey = `prices.${cycle.value}.discount`;
                    const durationErrorKey = `prices.${cycle.value}.duration_days`;
                    const priceValue = Number(row.price);
                    const discountValue = Number(row.discount);
                    const finalValue =
                      row.enabled &&
                      row.price.trim() !== "" &&
                      row.discount.trim() !== "" &&
                      Number.isFinite(priceValue) &&
                      Number.isFinite(discountValue) &&
                      priceValue >= discountValue
                        ? (priceValue - discountValue).toFixed(2)
                        : null;

                    return (
                      <div
                        key={cycle.value}
                        className="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800"
                      >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <label className="flex items-center gap-2 text-[0.9231rem] font-medium text-zinc-800 dark:text-zinc-200">
                            <input
                              type="checkbox"
                              className="h-4 w-4 accent-orange-600"
                              checked={row.enabled}
                              onChange={(event) =>
                                updatePrice(cycle.value, { enabled: event.target.checked })
                              }
                            />
                            {cycle.label}
                          </label>
                          {row.enabled && finalValue && (
                            <span className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              Final price:{" "}
                              <span className="font-semibold text-zinc-800 dark:text-zinc-200">
                                {finalValue}
                              </span>
                            </span>
                          )}
                        </div>
                        {row.enabled && (
                          <div className="mt-3 grid gap-3 sm:grid-cols-3">
                            <div>
                              <Label htmlFor={`price-${cycle.value}-price`}>Price</Label>
                              <Input
                                id={`price-${cycle.value}-price`}
                                inputMode="decimal"
                                value={row.price}
                                invalid={Boolean(fieldErrors[priceErrorKey])}
                                aria-describedby={
                                  fieldErrors[priceErrorKey]
                                    ? `price-${cycle.value}-price-error`
                                    : undefined
                                }
                                onChange={(event) =>
                                  updatePrice(cycle.value, { price: event.target.value })
                                }
                                placeholder="1000.00"
                              />
                              <FieldError
                                id={`price-${cycle.value}-price-error`}
                                message={fieldErrors[priceErrorKey]}
                              />
                            </div>
                            <div>
                              <Label htmlFor={`price-${cycle.value}-discount`}>Discount</Label>
                              <Input
                                id={`price-${cycle.value}-discount`}
                                inputMode="decimal"
                                value={row.discount}
                                invalid={Boolean(fieldErrors[discountErrorKey])}
                                aria-describedby={
                                  fieldErrors[discountErrorKey]
                                    ? `price-${cycle.value}-discount-error`
                                    : undefined
                                }
                                onChange={(event) =>
                                  updatePrice(cycle.value, { discount: event.target.value })
                                }
                                placeholder="0"
                              />
                              <FieldError
                                id={`price-${cycle.value}-discount-error`}
                                message={fieldErrors[discountErrorKey]}
                              />
                            </div>
                            <div>
                              <Label htmlFor={`price-${cycle.value}-duration`}>
                                Duration (days)
                              </Label>
                              <Input
                                id={`price-${cycle.value}-duration`}
                                type="number"
                                min={1}
                                max={3650}
                                value={row.duration_days}
                                invalid={Boolean(fieldErrors[durationErrorKey])}
                                aria-describedby={
                                  fieldErrors[durationErrorKey]
                                    ? `price-${cycle.value}-duration-error`
                                    : undefined
                                }
                                onChange={(event) =>
                                  updatePrice(cycle.value, {
                                    duration_days: event.target.value,
                                  })
                                }
                              />
                              <FieldError
                                id={`price-${cycle.value}-duration-error`}
                                message={fieldErrors[durationErrorKey]}
                              />
                            </div>
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>
              </fieldset>

              <fieldset>
                <legend className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                  Features
                </legend>
                <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  Select the features included in this plan.
                </p>
                {features.length === 0 ? (
                  <p className="mt-3 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No features yet. Add one below to assign it to plans.
                  </p>
                ) : (
                  <div className="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    {features.map((feature) => (
                      <label
                        key={feature.id}
                        className="flex items-start gap-2.5 rounded-lg border border-zinc-200 px-3 py-2 text-[0.9231rem] dark:border-zinc-800"
                      >
                        <input
                          type="checkbox"
                          className="mt-0.5 h-4 w-4 accent-orange-600"
                          checked={draft.featureIds.includes(feature.id)}
                          onChange={() => toggleFeature(feature.id)}
                        />
                        <span className="min-w-0">
                          <span className="block truncate font-medium text-zinc-800 dark:text-zinc-200">
                            {feature.name}
                            {!feature.is_active && (
                              <span className="ml-1.5 text-[0.7692rem] font-normal text-zinc-400">
                                (inactive)
                              </span>
                            )}
                          </span>
                          <span className="block truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            {feature.slug}
                          </span>
                        </span>
                      </label>
                    ))}
                  </div>
                )}
              </fieldset>

              <fieldset>
                <legend className="text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                  Plan limits
                </legend>
                <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  Leave a value blank for unlimited. Limits are stored as whole numbers.
                </p>
                <div className="mt-3 grid gap-3 sm:grid-cols-3">
                  {BUILTIN_LIMIT_KEYS.map((key) => (
                    <div key={key}>
                      <Label htmlFor={`limit-${key}`}>{LIMIT_LABELS[key]}</Label>
                      <Input
                        id={`limit-${key}`}
                        inputMode="numeric"
                        value={draft.builtinLimits[key]}
                        invalid={Boolean(fieldErrors[`limits.${key}`])}
                        aria-describedby={
                          fieldErrors[`limits.${key}`] ? `limit-${key}-error` : undefined
                        }
                        onChange={(event) => updateBuiltinLimit(key, event.target.value)}
                        placeholder="Unlimited"
                      />
                      <FieldError
                        id={`limit-${key}-error`}
                        message={fieldErrors[`limits.${key}`]}
                      />
                    </div>
                  ))}
                </div>

                {draft.customLimits.length > 0 && (
                  <div className="mt-4 space-y-3">
                    {draft.customLimits.map((limit, index) => {
                      const keyError = fieldErrors[`limits.custom_${index}.key`];
                      const valueError = fieldErrors[`limits.custom_${index}.value`];
                      return (
                        <div
                          key={index}
                          className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-start"
                        >
                          <div>
                            <Label htmlFor={`custom-limit-key-${index}`}>Limit key</Label>
                            <Input
                              id={`custom-limit-key-${index}`}
                              value={limit.key}
                              invalid={Boolean(keyError)}
                              aria-describedby={
                                keyError ? `custom-limit-key-error-${index}` : undefined
                              }
                              onChange={(event) =>
                                updateCustomLimit(index, { key: event.target.value })
                              }
                              placeholder="max_warehouses"
                            />
                            <FieldError
                              id={`custom-limit-key-error-${index}`}
                              message={keyError}
                            />
                          </div>
                          <div>
                            <Label htmlFor={`custom-limit-value-${index}`}>Value</Label>
                            <Input
                              id={`custom-limit-value-${index}`}
                              inputMode="numeric"
                              value={limit.value}
                              invalid={Boolean(valueError)}
                              aria-describedby={
                                valueError ? `custom-limit-value-error-${index}` : undefined
                              }
                              onChange={(event) =>
                                updateCustomLimit(index, { value: event.target.value })
                              }
                              placeholder="Unlimited"
                            />
                            <FieldError
                              id={`custom-limit-value-error-${index}`}
                              message={valueError}
                            />
                          </div>
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="mt-6"
                            aria-label={`Remove limit row ${index + 1}`}
                            onClick={() => removeCustomLimit(index)}
                          >
                            <XIcon className="h-4 w-4" />
                          </Button>
                        </div>
                      );
                    })}
                  </div>
                )}

                <Button
                  type="button"
                  variant="secondary"
                  size="small"
                  className="mt-3"
                  onClick={addCustomLimit}
                >
                  <PlusIcon className="h-4 w-4" />
                  Add custom limit
                </Button>
              </fieldset>

              <div className="flex flex-wrap items-center gap-2 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                <Button type="submit" disabled={saving}>
                  {saving && <Spinner className="h-4 w-4" />}
                  {saving
                    ? "Saving…"
                    : editingPlan
                      ? "Save changes"
                      : "Create plan"}
                </Button>
                {editingPlan && (
                  <Button type="button" variant="secondary" onClick={startCreating}>
                    Cancel
                  </Button>
                )}
              </div>
            </form>
          </Card>
        </div>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<TrendUpIcon className="h-4 w-4" />}
            title="Plans"
            description={`${plans.length} plan${plans.length === 1 ? "" : "s"} configured.`}
          />

          {loading && plans.length === 0 ? (
            <div className="space-y-4 p-5" role="status" aria-live="polite">
              <Skeleton className="h-5 w-48" />
              <Skeleton className="h-20 w-full" />
              <Skeleton className="h-20 w-full" />
            </div>
          ) : plans.length === 0 ? (
            <div className="p-5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              No plans yet. Create the first plan using the form above.
            </div>
          ) : (
            <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
              {plans.map((plan) => {
                const isEditing = editingPlanId === plan.id;
                const isToggling = togglingId === plan.id;
                const isArchiving = archivingId === plan.id;
                const priceEntries = plan.prices;

                return (
                  <article
                    key={plan.id}
                    className={`p-5 ${isEditing ? "bg-orange-50/40 dark:bg-orange-500/5" : ""}`}
                  >
                    <div className="flex flex-wrap items-start justify-between gap-3">
                      <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                          <h3 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                            {plan.name}
                          </h3>
                          <Badge variant={plan.is_active ? "green" : "blue"}>
                            {plan.is_active ? "Active" : "Inactive"}
                          </Badge>
                          {plan.is_popular && <Badge variant="orange">Popular</Badge>}
                          {isEditing && <Badge variant="violet">Editing</Badge>}
                        </div>
                        <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                          <span className="font-mono">{plan.slug}</span>
                          <span aria-hidden="true"> · </span>
                          Order {plan.display_order}
                        </p>
                        {plan.description && (
                          <p className="mt-1.5 max-w-2xl text-pretty text-[0.9231rem] text-zinc-600 dark:text-zinc-300">
                            {plan.description}
                          </p>
                        )}
                      </div>

                      <div className="flex flex-wrap items-center gap-2">
                        <Button
                          type="button"
                          variant="secondary"
                          size="small"
                          onClick={() => startEditing(plan)}
                        >
                          Edit
                        </Button>
                        <Button
                          type="button"
                          variant="secondary"
                          size="small"
                          disabled={togglingId !== null}
                          onClick={() => void handleToggleActive(plan)}
                        >
                          {isToggling && <Spinner className="h-3.5 w-3.5" />}
                          {plan.is_active ? "Deactivate" : "Activate"}
                        </Button>
                        {plan.is_active ? (
                          <Button
                            type="button"
                            variant="danger"
                            size="small"
                            disabled
                            title="Deactivate the plan before archiving."
                            aria-label={`Archive ${plan.name} (deactivate first)`}
                          >
                            Archive
                          </Button>
                        ) : confirmArchiveId === plan.id ? (
                          <>
                            <Button
                              type="button"
                              variant="danger"
                              size="small"
                              disabled={archivingId !== null}
                              onClick={() => void handleArchive(plan)}
                            >
                              {isArchiving && <Spinner className="h-3.5 w-3.5" />}
                              Confirm archive
                            </Button>
                            <Button
                              type="button"
                              variant="ghost"
                              size="small"
                              disabled={archivingId !== null}
                              onClick={() => setConfirmArchiveId(null)}
                            >
                              Cancel
                            </Button>
                          </>
                        ) : (
                          <Button
                            type="button"
                            variant="danger"
                            size="small"
                            disabled={archivingId !== null}
                            onClick={() => setConfirmArchiveId(plan.id)}
                          >
                            Archive
                          </Button>
                        )}
                      </div>
                    </div>

                    <div className="mt-4 grid gap-4 lg:grid-cols-3">
                      <div>
                        <h4 className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                          Pricing
                        </h4>
                        {priceEntries.length === 0 ? (
                          <p className="mt-1.5 text-[0.8462rem] text-amber-600 dark:text-amber-400">
                            No current prices — this plan is hidden from public pricing.
                          </p>
                        ) : (
                          <ul className="mt-1.5 space-y-1.5">
                            {priceEntries.map((price) => (
                              <li
                                key={price.id}
                                className="rounded-lg border border-zinc-200 px-3 py-2 text-[0.8462rem] dark:border-zinc-800"
                              >
                                <span className="font-medium text-zinc-800 dark:text-zinc-200">
                                  {billingCycleLabels[price.billing_cycle]}
                                </span>
                                <span className="mt-0.5 block text-zinc-600 dark:text-zinc-300">
                                  {price.price}
                                  {price.discount !== "0.00" && (
                                    <span className="text-zinc-500 dark:text-zinc-400">
                                      {" "}
                                      − {price.discount}
                                    </span>
                                  )}{" "}
                                  ={" "}
                                  <span className="font-semibold text-zinc-900 dark:text-zinc-100">
                                    {price.final_price}
                                  </span>
                                </span>
                                <span className="mt-0.5 block text-[0.7692rem] text-zinc-500 dark:text-zinc-400">
                                  {price.duration_days} days · v{price.version}
                                </span>
                              </li>
                            ))}
                          </ul>
                        )}
                      </div>

                      <div>
                        <h4 className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                          Features
                        </h4>
                        {plan.features.length === 0 ? (
                          <p className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            No features assigned.
                          </p>
                        ) : (
                          <div className="mt-1.5 flex flex-wrap gap-1.5">
                            {plan.features.map((feature) => (
                              <Badge key={feature.id} variant="blue">
                                {feature.name}
                              </Badge>
                            ))}
                          </div>
                        )}
                      </div>

                      <div>
                        <h4 className="text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                          Limits
                        </h4>
                        {Object.keys(plan.limits).length === 0 ? (
                          <p className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                            No limits configured.
                          </p>
                        ) : (
                          <dl className="mt-1.5 space-y-1 text-[0.8462rem]">
                            {Object.entries(plan.limits).map(([key, value]) => (
                              <div key={key} className="flex items-center justify-between gap-2">
                                <dt className="truncate font-mono text-zinc-500 dark:text-zinc-400">
                                  {key}
                                </dt>
                                <dd className="shrink-0 text-zinc-800 dark:text-zinc-200">
                                  {formatLimitValue(value)}
                                </dd>
                              </div>
                            ))}
                          </dl>
                        )}
                      </div>
                    </div>
                  </article>
                );
              })}
            </div>
          )}
        </Card>

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<PlusIcon className="h-4 w-4" />}
            title="Feature catalog"
            description="Shared features that can be assigned to any plan."
          />
          <div className="space-y-4 p-5">
            {features.length > 0 && (
              <div className="flex flex-wrap gap-1.5">
                {features.map((feature) => (
                  <Badge key={feature.id} variant={feature.is_active ? "blue" : "orange"}>
                    {feature.name}
                    {!feature.is_active && " (inactive)"}
                  </Badge>
                ))}
              </div>
            )}

            <form onSubmit={handleCreateFeature} className="space-y-3" noValidate>
              <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                  <Label htmlFor="feature-name">Feature name</Label>
                  <Input
                    id="feature-name"
                    value={featureName}
                    maxLength={255}
                    invalid={Boolean(featureErrors.name)}
                    aria-describedby={featureErrors.name ? "feature-name-error" : undefined}
                    onChange={(event) => {
                      const value = event.target.value;
                      setFeatureName(value);
                      if (featureSlug === "" || featureSlug === slugify(featureName)) {
                        setFeatureSlug(slugify(value));
                      }
                    }}
                    placeholder="Warehouse Management"
                  />
                  <FieldError id="feature-name-error" message={featureErrors.name} />
                </div>
                <div>
                  <Label htmlFor="feature-slug">Slug</Label>
                  <Input
                    id="feature-slug"
                    value={featureSlug}
                    maxLength={255}
                    invalid={Boolean(featureErrors.slug)}
                    aria-describedby={featureErrors.slug ? "feature-slug-error" : undefined}
                    onChange={(event) => setFeatureSlug(event.target.value)}
                    placeholder="warehouse-management"
                  />
                  <FieldError id="feature-slug-error" message={featureErrors.slug} />
                </div>
                <div>
                  <Label htmlFor="feature-sort-order">Sort order</Label>
                  <Input
                    id="feature-sort-order"
                    type="number"
                    min={0}
                    max={65535}
                    value={featureSortOrder}
                    invalid={Boolean(featureErrors.sort_order)}
                    aria-describedby={
                      featureErrors.sort_order ? "feature-sort-order-error" : undefined
                    }
                    onChange={(event) => setFeatureSortOrder(event.target.value)}
                  />
                  <FieldError
                    id="feature-sort-order-error"
                    message={featureErrors.sort_order}
                  />
                </div>
                <div>
                  <Label htmlFor="feature-description">Description</Label>
                  <Input
                    id="feature-description"
                    value={featureDescription}
                    maxLength={2000}
                    invalid={Boolean(featureErrors.description)}
                    aria-describedby={
                      featureErrors.description ? "feature-description-error" : undefined
                    }
                    onChange={(event) => setFeatureDescription(event.target.value)}
                    placeholder="Optional"
                  />
                  <FieldError
                    id="feature-description-error"
                    message={featureErrors.description}
                  />
                </div>
              </div>
              <Button type="submit" variant="secondary" size="small" disabled={featureSaving}>
                {featureSaving && <Spinner className="h-3.5 w-3.5" />}
                {featureSaving ? "Adding feature…" : "Add feature"}
              </Button>
            </form>
          </div>
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
