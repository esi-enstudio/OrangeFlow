const pageTitles: Record<string, string> = {
  "/login": "Login",
  "/dashboard": "Dashboard",
  "/profile": "Profile",
  "/logout": "Logout",
  "/password-reset": "Password Reset",
  "/settings": "Settings",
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
