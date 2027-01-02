const pageTitles: Record<string, string> = {
  "/login": "Login",
  "/dashboard": "Dashboard",
  "/profile": "Profile",
  "/logout": "Logout",
  "/password-reset": "Password Reset",
  "/settings": "Settings",
  "/billing/plans": "Plans & Billing",
  "/billing/checkout": "Checkout",
  "/billing/payments": "Payments",
  "/billing/subscription": "Subscription",
  "/billing/renewal": "Renew subscription",
  "/billing/plan-change": "Change plan",
  "/billing/payments/submit": "Submit Payment",
  "/billing/history": "Billing History",
  "/admin/payments": "Payment Verification",
  "/admin/payment-methods": "Payment Methods",
  "/admin/payment-gateways": "Payment Gateways",
  "/admin/invoices": "Invoices",
};

export function getPageTitle(pathname: string): string {
  const normalizedPathname = pathname.replace(/\/+$/, "") || "/";
  const pageTitle = Object.hasOwn(pageTitles, normalizedPathname)
    ? pageTitles[normalizedPathname]
    : undefined;
  const lastSegment = normalizedPathname
    .split("/")
    .filter(Boolean)
    .pop();
  const derivedTitle = lastSegment
    ?.split(/[-_]+/)
    .filter(Boolean)
    .map((word) => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
    .join(" ");

  if (pageTitle) {
    return `${pageTitle} · OrangeFlow`;
  }

  return derivedTitle ? `${derivedTitle} · OrangeFlow` : "OrangeFlow";
}
