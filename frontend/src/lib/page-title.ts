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
  const pageTitle = pageTitles[normalizedPathname];

  return pageTitle ? `${pageTitle} · OrangeFlow` : "OrangeFlow";
}
