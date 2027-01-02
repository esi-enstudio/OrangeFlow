"use client";

import { useEffect, useState, type ComponentType, type ReactNode } from "react";
import Link from "next/link";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import { Badge, TenantSwitcher } from "@/components/ui";
import {
  BellIcon,
  CalendarIcon,
  CheckCircleIcon,
  ChevronRightIcon,
  DashboardIcon,
  FolderIcon,
  LogOutIcon,
  LockIcon,
  MenuIcon,
  SearchIcon,
  SlidersIcon,
  TrendUpIcon,
  UserIcon,
  UsersIcon,
  XIcon,
} from "@/components/icons";
import type { AuthUser } from "@/lib/auth";
import { getCurrentUser, updateSessionCache } from "@/lib/auth";
import {
  getHouseContext,
  updateHouseContext,
  type HouseContext,
} from "@/lib/house-management";
import {
  getHouseNotifications,
  markAllNotificationsRead,
  markNotificationRead,
  type AppNotification,
} from "@/lib/notifications";

export type WorkspaceSection =
  | "Dashboard"
  | "Reports"
  | "Settings"
  | "Profile"
  | "Users"
  | "Members"
  | "Roles"
  | "Permissions"
  | "Audit Logs"
  | "Houses"
  | "Plans"
  | "Billing"
  | "Payments"
  | "Subscription"
  | "Payment Verification"
  | "Payment Methods"
  | "Payment Gateways"
  | "Invoices";

type NavItem = {
  name: WorkspaceSection;
  icon: ComponentType<{ className?: string }>;
  href?: string;
};

const navSections: ReadonlyArray<{ label: string; items: readonly NavItem[] }> = [
  {
    label: "Workspace",
    items: [
      { name: "Dashboard", icon: DashboardIcon },
      { name: "Billing", icon: TrendUpIcon, href: "/billing/plans" },
      { name: "Payments", icon: TrendUpIcon, href: "/billing/payments" },
      { name: "Subscription", icon: CalendarIcon, href: "/billing/subscription" },
    ],
  },
  {
    label: "Account",
    items: [
      { name: "Settings", icon: SlidersIcon, href: "/settings" },
      { name: "Profile", icon: UserIcon, href: "/profile" },
    ],
  },
  {
    label: "Administration",
    items: [
      { name: "Users", icon: UsersIcon, href: "/admin/users" },
      { name: "Members", icon: UsersIcon, href: "/admin/members" },
      { name: "Roles", icon: LockIcon, href: "/admin/roles" },
      { name: "Permissions", icon: LockIcon, href: "/admin/permissions" },
      { name: "Audit Logs", icon: SlidersIcon, href: "/admin/audit-logs" },
      { name: "Houses", icon: FolderIcon, href: "/admin/houses" },
      { name: "Plans", icon: TrendUpIcon, href: "/admin/plans" },
      {
        name: "Payment Verification",
        icon: CheckCircleIcon,
        href: "/admin/payments",
      },
      {
        name: "Payment Methods",
        icon: TrendUpIcon,
        href: "/admin/payment-methods",
      },
      {
        name: "Payment Gateways",
        icon: SlidersIcon,
        href: "/admin/payment-gateways",
      },
      {
        name: "Invoices",
        icon: CheckCircleIcon,
        href: "/admin/invoices",
      },
    ],
  },
];

function getInitials(name: string): string {
  return name
    .split(/\s+/)
    .map((part) => part[0] ?? "")
    .join("")
    .slice(0, 2)
    .toUpperCase();
}

function formatRoleName(role: string): string {
  return role.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
}

function getRoleLabel(user: AuthUser): string {
  if (user.role === "super_admin") return "Super Admin";

  return user.roles.length > 0
    ? user.roles.map(formatRoleName).join(", ")
    : formatRoleName(user.role);
}

function UserAvatar({
  user,
  initials,
  size,
}: {
  user: AuthUser;
  initials: string;
  size: "sm" | "md";
}) {
  const dimension = size === "sm" ? "h-6 w-6" : "h-8 w-8";

  if (user.avatarUrl) {
    return (
      <Image
        src={user.avatarUrl}
        alt=""
        width={size === "sm" ? 24 : 32}
        height={size === "sm" ? 24 : 32}
        unoptimized
        loading={size === "sm" ? "eager" : "lazy"}
        decoding="async"
        className={`${dimension} shrink-0 rounded-full object-cover`}
      />
    );
  }

  return (
    <span
      aria-hidden="true"
      className={`flex ${dimension} shrink-0 items-center justify-center rounded-full bg-orange-100 font-semibold text-orange-700 dark:bg-orange-500/20 dark:text-orange-300 ${
        size === "sm" ? "text-[0.7692rem]" : "text-[0.8462rem]"
      }`}
    >
      {initials}
    </span>
  );
}

type WorkspaceLayoutProps = {
  user: AuthUser;
  activeNav: WorkspaceSection;
  blockedAccountCount?: number | null;
  onActiveNavChange: (section: WorkspaceSection) => void;
  children: ReactNode;
};

export function WorkspaceLayout({
  user,
  activeNav,
  blockedAccountCount,
  onActiveNavChange,
  children,
}: WorkspaceLayoutProps) {
  const router = useRouter();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [refreshedUser, setRefreshedUser] = useState<AuthUser | null>(null);
  const [houseContext, setHouseContext] = useState<HouseContext | null>(null);
  const [houseContextError, setHouseContextError] = useState("");
  const [houseSwitching, setHouseSwitching] = useState(false);
  const [houseSwitchError, setHouseSwitchError] = useState("");
  const [notificationsOpen, setNotificationsOpen] = useState(false);
  const [notifications, setNotifications] = useState<AppNotification[]>([]);
  const [unreadNotificationCount, setUnreadNotificationCount] = useState(0);
  const initials = getInitials(user.name);
  const roleLabel = getRoleLabel(refreshedUser ?? user);

  useEffect(() => {
    if (user.role === "super_admin") return;

    let active = true;
    getHouseContext()
      .then((context) => {
        if (active) setHouseContext(context);
      })
      .catch((error: unknown) => {
        if (active) {
          setHouseContextError(
            error instanceof Error ? error.message : "Unable to load your Houses.",
          );
        }
      });

    return () => {
      active = false;
    };
  }, [user.role]);

  useEffect(() => {
    if (user.role === "super_admin") return;

    let active = true;
    const loadNotifications = async () => {
      try {
        const result = await getHouseNotifications();
        if (active) {
          setNotifications(result.notifications);
          setUnreadNotificationCount(result.unreadCount);
        }
      } catch {
        // The bell remains available even if one polling attempt fails.
      }
    };

    void loadNotifications();
    const interval = window.setInterval(() => void loadNotifications(), 60000);

    return () => {
      active = false;
      window.clearInterval(interval);
    };
  }, [user.role]);

  const handleHouseChange = async (houseId: string) => {
    if (houseSwitching || houseId.length === 0) return;

    setHouseSwitching(true);
    setHouseSwitchError("");
    try {
      const house = await updateHouseContext(houseId);
      if (houseContext) setHouseContext({ ...houseContext, house });
      const refreshedUser = await getCurrentUser();
      setRefreshedUser(refreshedUser);
      updateSessionCache({ roles: refreshedUser.roles });
      router.refresh();
    } catch (error) {
      setHouseSwitchError(
        error instanceof Error ? error.message : "Unable to switch Houses.",
      );
    } finally {
      setHouseSwitching(false);
    }
  };

  const handleMarkNotificationRead = async (notificationId: string) => {
    await markNotificationRead(notificationId);
    setNotifications((current) =>
      current.map((notification) =>
        notification.id === notificationId
          ? { ...notification, read_at: new Date().toISOString() }
          : notification,
      ),
    );
    setUnreadNotificationCount((count) => Math.max(0, count - 1));
  };

  const handleMarkAllNotificationsRead = async () => {
    await markAllNotificationsRead();
    setNotifications((current) =>
      current.map((notification) => ({
        ...notification,
        read_at: notification.read_at ?? new Date().toISOString(),
      })),
    );
    setUnreadNotificationCount(0);
  };

  useEffect(() => {
    if (!sidebarOpen) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        setSidebarOpen(false);
      }
    };
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    window.addEventListener("keydown", handleKeyDown);

    return () => {
      document.body.style.overflow = previousOverflow;
      window.removeEventListener("keydown", handleKeyDown);
    };
  }, [sidebarOpen]);

  return (
    <div className="min-h-screen bg-[#f5f6f8] text-zinc-900 dark:bg-zinc-950 dark:text-zinc-100">
      <a
        href="#workspace-main"
        className="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-orange-600 focus:px-4 focus:py-2 focus:text-white"
      >
        Skip to content
      </a>

      {sidebarOpen && (
        <button
          type="button"
          aria-label="Close sidebar"
          onClick={() => setSidebarOpen(false)}
          className="fixed inset-0 z-30 bg-zinc-950/45 backdrop-blur-sm lg:hidden"
        />
      )}

      <aside
        aria-label="Workspace navigation"
        className={`fixed inset-y-0 left-0 z-40 flex w-[260px] flex-col border-r border-zinc-200 bg-white transition-transform duration-200 ease-out dark:border-zinc-800 dark:bg-zinc-900 lg:w-[240px] lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="flex h-16 items-center justify-between border-b border-zinc-100 px-4 dark:border-zinc-800">
          <Logo />
          <button
            type="button"
            onClick={() => setSidebarOpen(false)}
            aria-label="Close menu"
            className="rounded-lg p-1.5 text-zinc-500 transition-colors hover:bg-zinc-100 dark:hover:bg-zinc-800 lg:hidden"
          >
            <XIcon className="h-4 w-4" />
          </button>
        </div>

        <nav className="flex-1 space-y-5 overflow-y-auto px-3 py-4">
          {navSections
            .map((section) => ({
              ...section,
              items: section.items.filter((item) =>
                item.name === "Billing" ||
                item.name === "Payments" ||
                item.name === "Subscription"
                  ? user.role !== "super_admin"
                  : true,
              ),
            }))
            .filter(
              (section) =>
                section.items.length > 0 &&
                (user.role === "super_admin" || section.label !== "Administration"),
            )
            .map((section) => (
            <div key={section.label}>
              <p className="px-3 pb-2 text-[0.7692rem] font-semibold uppercase tracking-[0.08em] text-zinc-400 dark:text-zinc-500">
                {section.label}
              </p>
              <div className="space-y-1">
                {section.items.map((item) => {
                  const Icon = item.icon;
                  const active = activeNav === item.name;
                  const className = `group relative flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-[1rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                    active
                      ? "bg-orange-50 text-orange-700 dark:bg-orange-500/15 dark:text-orange-200"
                      : "text-zinc-600 hover:bg-zinc-100/80 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-50"
                  }`;
                  const content = (
                    <>
                      {active && (
                        <span
                          aria-hidden="true"
                          className="absolute left-0 top-1/2 h-4 w-[3px] -translate-y-1/2 rounded-r-full bg-orange-500"
                        />
                      )}
                      <Icon
                        className={`h-4 w-4 shrink-0 transition-colors ${
                          active
                            ? "text-orange-600 dark:text-orange-400"
                            : "text-zinc-400 group-hover:text-zinc-600 dark:text-zinc-500 dark:group-hover:text-zinc-300"
                        }`}
                      />
                      <span className="truncate">{item.name}</span>
                      {item.name === "Settings" &&
                        blockedAccountCount != null &&
                        blockedAccountCount > 0 && (
                          <Badge
                            variant="orange"
                            aria-label={`${blockedAccountCount} blocked accounts`}
                            className="ml-auto min-w-5 justify-center text-[0.7692rem] leading-none"
                          >
                            {blockedAccountCount}
                          </Badge>
                        )}
                    </>
                  );

                  return item.href ? (
                    <Link
                      key={item.name}
                      href={item.href}
                      aria-current={active ? "page" : undefined}
                      onClick={() => setSidebarOpen(false)}
                      className={className}
                    >
                      {content}
                    </Link>
                  ) : (
                    <button
                      key={item.name}
                      type="button"
                      onClick={() => {
                        onActiveNavChange(item.name);
                        setSidebarOpen(false);
                      }}
                      aria-current={active ? "page" : undefined}
                      className={className}
                    >
                      {content}
                    </button>
                  );
                })}
              </div>
            </div>
            ))}
        </nav>

        <div className="border-t border-zinc-100 p-3 dark:border-zinc-800">
          <div className="flex items-center gap-1 rounded-xl border border-zinc-200/80 bg-zinc-50/80 p-1.5 dark:border-zinc-800 dark:bg-zinc-800/40">
            <Link
              href="/profile"
              onClick={() => setSidebarOpen(false)}
              className="flex min-w-0 flex-1 items-center gap-2.5 rounded-lg p-1.5 transition-colors hover:bg-white dark:hover:bg-zinc-800"
            >
              <UserAvatar user={user} initials={initials} size="md" />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                  {user.name}
                </span>
                <span className="block truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  {roleLabel}
                </span>
              </span>
            </Link>
            <Link
              href="/logout"
              aria-label="Sign out"
              title="Sign out"
              className="rounded-lg p-2 text-zinc-400 transition-colors hover:bg-white hover:text-zinc-700 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
            >
              <LogOutIcon className="h-4 w-4 rotate-180" />
            </Link>
          </div>
        </div>
      </aside>

      <div className="lg:pl-[240px]">
        <header className="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-zinc-200 bg-white px-4 dark:border-zinc-800 dark:bg-zinc-900 sm:px-6 lg:px-8">
          <button
            type="button"
            onClick={() => setSidebarOpen(true)}
            aria-label="Open menu"
            className="rounded-lg border border-zinc-200 p-1.5 text-zinc-600 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 lg:hidden"
          >
            <MenuIcon className="h-4 w-4" />
          </button>

          <div className="flex min-w-0 items-center gap-2">
            <span className="hidden text-[0.9231rem] text-zinc-400 dark:text-zinc-500 lg:inline">
              Workspace
            </span>
            <ChevronRightIcon className="hidden h-3.5 w-3.5 shrink-0 text-zinc-300 dark:text-zinc-600 lg:block" />
            <span className="truncate text-[1rem] font-semibold text-zinc-900 dark:text-zinc-100 lg:text-[0.9231rem] lg:font-medium">
              {activeNav}
            </span>
          </div>

          <div className="ml-auto flex items-center gap-2">
            {houseContext && houseContext.houses.length > 0 && (
              <div className="w-32 sm:w-44">
                <TenantSwitcher
                  tenants={houseContext.houses}
                  value={houseContext.house?.id ?? ""}
                  onChange={handleHouseChange}
                  disabled={houseSwitching}
                />
              </div>
            )}
            {(houseContextError || houseSwitchError) && (
              <span
                role="alert"
                className="hidden max-w-48 truncate text-[0.8462rem] text-red-600 sm:inline dark:text-red-400"
              >
                {houseSwitchError || houseContextError}
              </span>
            )}
            <div className="relative hidden w-full max-w-[240px] lg:block xl:max-w-[280px]">
              <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <input
                type="search"
                placeholder="Search projects, tasks..."
                aria-label="Search"
                className="w-full rounded-lg border border-zinc-200 bg-zinc-50 py-1.5 pl-9 pr-3 text-[0.9231rem] text-zinc-900 outline-none transition-colors placeholder:text-zinc-400 focus:border-orange-500 focus:bg-white focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-100 dark:placeholder:text-zinc-500 dark:focus:bg-zinc-900"
              />
            </div>
            <ThemeToggle />
            {user.role !== "super_admin" && (
              <div className="relative">
                <button
                  type="button"
                  aria-label="Notifications"
                  aria-expanded={notificationsOpen}
                  onClick={() => setNotificationsOpen((open) => !open)}
                  className="relative rounded-lg border border-zinc-200 bg-white p-2 text-zinc-500 transition-colors hover:bg-zinc-50 hover:text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
                >
                  <BellIcon className="h-4 w-4" />
                  {unreadNotificationCount > 0 && (
                    <span className="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-orange-600 px-1 text-[0.6154rem] font-semibold text-white">
                      {unreadNotificationCount > 99 ? "99+" : unreadNotificationCount}
                    </span>
                  )}
                </button>
                {notificationsOpen && (
                  <div className="absolute right-0 top-full z-50 mt-2 w-[320px] rounded-xl border border-zinc-200 bg-white shadow-lg dark:border-zinc-800 dark:bg-zinc-900">
                    <div className="flex items-center justify-between border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                      <span className="text-[0.9231rem] font-semibold">Notifications</span>
                      {unreadNotificationCount > 0 && (
                        <button
                          type="button"
                          onClick={() => void handleMarkAllNotificationsRead()}
                          className="text-[0.8462rem] font-medium text-orange-600"
                        >
                          Mark all read
                        </button>
                      )}
                    </div>
                    <div className="max-h-[360px] overflow-y-auto p-2">
                      {notifications.length === 0 ? (
                        <p className="px-2 py-6 text-center text-[0.8462rem] text-zinc-500">
                          No notifications.
                        </p>
                      ) : notifications.map((notification) => (
                        <button
                          key={notification.id}
                          type="button"
                          onClick={() => void handleMarkNotificationRead(notification.id)}
                          className={`w-full rounded-lg px-3 py-2 text-left ${
                            notification.read_at
                              ? "text-zinc-600 dark:text-zinc-400"
                              : "bg-orange-50 text-zinc-900 dark:bg-orange-500/10 dark:text-zinc-100"
                          }`}
                        >
                          <span className="block text-[0.8462rem] font-semibold">
                            {notification.title}
                          </span>
                          <span className="mt-0.5 block text-[0.7692rem] text-zinc-500 dark:text-zinc-400">
                            {notification.message}
                          </span>
                        </button>
                      ))}
                    </div>
                  </div>
                )}
              </div>
            )}
            <Link
              href="/profile"
              title="Open profile"
              className="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white py-1 pl-1 pr-2.5 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:bg-zinc-800"
            >
              <UserAvatar user={user} initials={initials} size="sm" />
              <span className="hidden max-w-[140px] truncate text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300 md:inline">
                {user.name}
              </span>
            </Link>
          </div>
        </header>

        <main
          id="workspace-main"
          className="mx-auto w-full max-w-[1240px] px-4 py-6 sm:px-6 lg:px-8 lg:py-8"
        >
          {children}
        </main>
      </div>
    </div>
  );
}
