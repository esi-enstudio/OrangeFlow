import type { SubscriptionStatus } from "@/lib/subscription";

export function subscriptionStatusVariant(
  status: SubscriptionStatus,
): "green" | "orange" | "violet" {
  if (status === "active" || status === "trialing") return "green";
  if (status === "expired" || status === "cancelled") return "violet";
  return "orange";
}

export function isRenewableSubscriptionStatus(status: SubscriptionStatus): boolean {
  return status === "active" || status === "trialing" || status === "expired";
}

export function formatSubscriptionDate(value: string | null): string {
  if (!value) return "—";

  const date = new Date(`${value}T00:00:00`);
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleDateString("en-US", {
        year: "numeric",
        month: "short",
        day: "numeric",
      });
}

export function formatSubscriptionCycle(cycle: string): string {
  return cycle.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
}
