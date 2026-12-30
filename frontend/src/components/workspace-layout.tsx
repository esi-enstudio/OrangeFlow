"use client";

import { useState, type ReactNode } from "react";
import Link from "next/link";
import Image from "next/image";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import {
  BellIcon,
  DashboardIcon,
  LogOutIcon,
  MenuIcon,
  SearchIcon,
  SlidersIcon,
  TrendUpIcon,
  XIcon,
} from "@/components/icons";
import type { AuthUser } from "@/lib/auth";

const navItems = [
  { name: "Dashboard", icon: DashboardIcon },
  { name: "Reports", icon: TrendUpIcon },
  { name: "Settings", icon: SlidersIcon, href: "/settings" },
] as const;

export type WorkspaceSection = "Dashboard" | "Reports" | "Settings";

type WorkspaceLayoutProps = {
  user: AuthUser;
  activeNav: WorkspaceSection;
  onActiveNavChange: (section: WorkspaceSection) => void;
  children: ReactNode;
};

export function WorkspaceLayout({
  user,
  activeNav,
  onActiveNavChange,
  children,
}: WorkspaceLayoutProps) {
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const initials = user.name
    .split(/\s+/)
    .map((part) => part[0] ?? "")
    .join("")
    .slice(0, 2)
    .toUpperCase();
  const roleLabel =
    user.role === "super_admin"
      ? "Super Admin"
      : user.role.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());

  return (
    <div className="min-h-screen bg-[#f6f7f9] text-zinc-900 dark:bg-zinc-950 dark:text-zinc-100">
      {sidebarOpen && (
        <button
          type="button"
          aria-label="Close sidebar"
          onClick={() => setSidebarOpen(false)}
          className="fixed inset-0 z-30 bg-zinc-900/40 dark:bg-black/60 lg:hidden"
        />
      )}

      <aside
        className={`fixed inset-y-0 left-0 z-40 flex w-[220px] flex-col border-r border-zinc-200 bg-white transition-transform duration-200 dark:border-zinc-800 dark:bg-zinc-900 lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="flex h-14 items-center justify-between border-b border-zinc-100 px-4 dark:border-zinc-800">
          <Logo />
          <button
            type="button"
            onClick={() => setSidebarOpen(false)}
            aria-label="Close menu"
            className="rounded-md p-1.5 text-zinc-500 transition hover:bg-zinc-100 dark:hover:bg-zinc-800 lg:hidden"
          >
            <XIcon className="h-4 w-4" />
          </button>
        </div>

        <nav className="flex-1 space-y-1 px-3 py-4">
          <p className="px-2 pb-2 text-[0.7692rem] font-semibold uppercase tracking-wider text-zinc-400 dark:text-zinc-500">
            Workspace
          </p>
          {navItems.map((item) => {
            const Icon = item.icon;
            const active = activeNav === item.name;
            const className = `flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-[1rem] font-medium transition ${
              active
                ? "bg-orange-50 text-orange-700 dark:bg-orange-500/15 dark:text-orange-300"
                : "text-zinc-600 hover:bg-zinc-50 hover:text-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-50"
            }`;
            const content = (
              <>
                <Icon
                  className={`h-4 w-4 ${
                    active
                      ? "text-orange-600 dark:text-orange-400"
                      : "text-zinc-400 dark:text-zinc-500"
                  }`}
                />
                {item.name}
              </>
            );

            return "href" in item ? (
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
        </nav>

        <div className="border-t border-zinc-100 p-3 dark:border-zinc-800">
          <div className="flex items-center gap-1">
            <div className="flex min-w-0 flex-1 items-center gap-2.5 px-1.5 py-1.5">
              {user.avatarUrl ? (
                <Image
                  src={user.avatarUrl}
                  alt=""
                  width={32}
                  height={32}
                  unoptimized
                  className="h-8 w-8 shrink-0 rounded-full object-cover"
                />
              ) : (
                <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[0.8462rem] font-semibold text-orange-700 dark:bg-orange-500/20 dark:text-orange-300">
                  {initials}
                </div>
              )}
              <div className="min-w-0 flex-1">
                <p className="truncate text-[0.9231rem] font-medium text-zinc-900 dark:text-zinc-100">
                  {user.name}
                </p>
                <p className="truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  {roleLabel}
                </p>
              </div>
            </div>
            <Link
              href="/logout"
              aria-label="Sign out"
              title="Sign out"
              className="rounded-md p-1.5 text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-700 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
            >
              <LogOutIcon className="h-4 w-4 rotate-180" />
            </Link>
          </div>
        </div>
      </aside>

      <div className="lg:pl-[220px]">
        <header className="sticky top-0 z-20 flex h-14 items-center gap-3 border-b border-zinc-200 bg-white/90 px-4 backdrop-blur dark:border-zinc-800 dark:bg-zinc-900/90 sm:px-6">
          <button
            type="button"
            onClick={() => setSidebarOpen(true)}
            aria-label="Open menu"
            className="rounded-lg border border-zinc-200 p-1.5 text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800 lg:hidden"
          >
            <MenuIcon className="h-4 w-4" />
          </button>

          <div className="relative hidden w-full max-w-[260px] sm:block">
            <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
            <input
              type="search"
              placeholder="Search projects, tasks..."
              aria-label="Search"
              className="w-full rounded-lg border border-zinc-200 bg-zinc-50 py-1.5 pl-9 pr-3 text-[0.9231rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:bg-white focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-100 dark:placeholder:text-zinc-500 dark:focus:bg-zinc-900"
            />
          </div>

          <div className="ml-auto flex items-center gap-2">
            <ThemeToggle />
            <button
              type="button"
              aria-label="Notifications"
              className="relative rounded-lg border border-zinc-200 bg-white p-2 text-zinc-500 transition hover:bg-zinc-50 hover:text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
            >
              <BellIcon className="h-4 w-4" />
              <span className="absolute right-1.5 top-1.5 h-1.5 w-1.5 rounded-full bg-orange-500" />
            </button>
            <Link
              href="/profile"
              title="Open profile"
              className="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white py-1 pl-1 pr-2.5 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:bg-zinc-800"
            >
              {user.avatarUrl ? (
                <Image
                  src={user.avatarUrl}
                  alt=""
                  width={24}
                  height={24}
                  unoptimized
                  className="h-6 w-6 rounded-full object-cover"
                />
              ) : (
                <div className="flex h-6 w-6 items-center justify-center rounded-full bg-orange-100 text-[0.7692rem] font-semibold text-orange-700 dark:bg-orange-500/20 dark:text-orange-300">
                  {initials}
                </div>
              )}
              <span className="hidden text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300 md:inline">
                {user.name}
              </span>
            </Link>
          </div>
        </header>

        <main className="mx-auto max-w-[1200px] px-4 py-6 sm:px-6 lg:px-8">
          {children}
        </main>
      </div>
    </div>
  );
}
