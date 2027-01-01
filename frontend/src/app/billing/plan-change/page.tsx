"use client";

import { useCallback, useEffect, useMemo, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card, Label, SectionHeader, Spinner } from "@/components/ui";
import { TrendUpIcon } from "@/components/icons";
import { AuthError, getSessionUser, peekSessionUser, type AuthUser } from "@/lib/auth";
import {
  billingCycleLabel,
  formatMoney,
  getHousePlans,
  type BillingCycle,
  type HousePlan,
} from "@/lib/billing-checkout";
import {
  confirmPlanDowngrade,
  confirmPlanUpgrade,
  previewPlanChange,
  type PlanChangePreview,
} from "@/lib/plan-change";
import { getHouseSubscription, type HouseSubscription } from "@/lib/subscription";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

export default function PlanChangePage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [subscription, setSubscription] = useState<HouseSubscription | null>(null);
  const [plans, setPlans] = useState<HousePlan[]>([]);
  const [selectedPlanId, setSelectedPlanId] = useState("");
  const [selectedCycle, setSelectedCycle] = useState<BillingCycle>("monthly");
  const [preview, setPreview] = useState<PlanChangePreview | null>(null);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const [current, available] = await Promise.all([getHouseSubscription(), getHousePlans()]);
      setSubscription(current);
      setPlans(available);
      setError("");
    } catch (loadError) {
      setError(getErrorMessage(loadError, "Unable to load plan-change details."));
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

  const targetPlan = useMemo(
    () => plans.find((plan) => String(plan.id) === selectedPlanId) ?? null,
    [plans, selectedPlanId],
  );

  async function loadPreview() {
    if (!subscription || !targetPlan) return;
    setError("");
    try {
      const result = await previewPlanChange(subscription.id, {
        plan_id: targetPlan.id,
        billing_cycle: selectedCycle,
      });
      setPreview(result);
    } catch (previewError) {
      setError(getErrorMessage(previewError, "Unable to preview this plan change."));
    }
  }

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (!subscription || !targetPlan) return;
    setSubmitting(true);
    setError("");
    setSuccess("");
    try {
      if (preview?.change_type === "upgrade") {
        await confirmPlanUpgrade(subscription.id, {
          plan_id: targetPlan.id,
          billing_cycle: selectedCycle,
        });
        setSuccess("Upgrade checkout created. Submit the existing manual payment to activate it.");
      } else if (preview?.change_type === "downgrade") {
        await confirmPlanDowngrade(subscription.id, {
          plan_id: targetPlan.id,
          billing_cycle: selectedCycle,
        });
        setSuccess("Downgrade scheduled for the effective date.");
      }
    } catch (confirmError) {
      setError(getErrorMessage(confirmError, "Unable to confirm this plan change."));
    } finally {
      setSubmitting(false);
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
      <div className="mx-auto w-full max-w-[800px] space-y-5">
        <SectionHeader
          icon={<TrendUpIcon className="h-4 w-4" />}
          title="Change plan"
          description="Upgrade or schedule a downgrade."
        />
        {error && <Alert variant="error">{error}</Alert>}
        {success && <Alert variant="success">{success}</Alert>}
        {loading ? (
          <Card className="flex items-center justify-center p-10"><Spinner /></Card>
        ) : (
          <Card className="p-5">
            <form onSubmit={submit} className="space-y-5">
              <div>
                <Label htmlFor="target-plan">Target plan</Label>
                <select
                  id="target-plan"
                  className="mt-1 h-10 w-full rounded-lg border border-zinc-200 bg-white px-3"
                  value={selectedPlanId}
                  onChange={(event) => setSelectedPlanId(event.target.value)}
                >
                  <option value="">Select a plan</option>
                  {plans
                    .filter((plan) => plan.id !== subscription?.plan.id)
                    .map((plan) => (
                      <option key={plan.id} value={plan.id}>{plan.name}</option>
                    ))}
                </select>
              </div>
              <div>
                <Label htmlFor="billing-cycle">Billing cycle</Label>
                <select
                  id="billing-cycle"
                  className="mt-1 h-10 w-full rounded-lg border border-zinc-200 bg-white px-3"
                  value={selectedCycle}
                  onChange={(event) => setSelectedCycle(event.target.value as BillingCycle)}
                >
                  <option value="monthly">{billingCycleLabel("monthly")}</option>
                  <option value="quarterly">{billingCycleLabel("quarterly")}</option>
                  <option value="yearly">{billingCycleLabel("yearly")}</option>
                </select>
              </div>
              <Button type="button" variant="secondary" onClick={() => void loadPreview()} disabled={!targetPlan}>
                Preview
              </Button>
              {preview && (
                <dl className="grid gap-3 rounded-xl border border-zinc-200 p-4">
                  <div><dt>Remaining credit</dt><dd>{formatMoney(preview.credit_amount)}</dd></div>
                  <div><dt>Additional payable</dt><dd>{formatMoney(preview.charge_amount)}</dd></div>
                  <div><dt>Effective date</dt><dd>{preview.effective_date ?? "Immediately after approval"}</dd></div>
                  <div><dt>Limit warnings</dt><dd>{preview.limit_warnings.length ? preview.limit_warnings.map((warning) => warning.message).join("; ") : "None"}</dd></div>
                  {!preview.usage_comparison_available && (
                    <div><dt>Usage</dt><dd>Live usage is not tracked; current usage cannot be compared.</dd></div>
                  )}
                </dl>
              )}
              <div className="flex items-center gap-2">
                <Button type="submit" disabled={!preview || submitting}>
                  {submitting ? "Submitting..." : preview?.change_type === "upgrade" ? "Create upgrade checkout" : "Schedule downgrade"}
                </Button>
                <Link href="/billing/subscription" className="text-[13px] underline">Back</Link>
              </div>
            </form>
          </Card>
        )}
      </div>
    </WorkspaceLayout>
  );
}
