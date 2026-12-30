"use client";

import { useState } from "react";
import Link from "next/link";
import { Logo } from "@/components/logo";
import {
  BellIcon,
  CheckCircleIcon,
  CheckSquareIcon,
  DashboardIcon,
  FolderIcon,
  LogOutIcon,
  MenuIcon,
  PlusIcon,
  SearchIcon,
  SlidersIcon,
  TrendUpIcon,
  UsersIcon,
  XIcon,
} from "@/components/icons";

const navItems = [
  { name: "Dashboard", icon: DashboardIcon },
  { name: "Projects", icon: FolderIcon },
  { name: "Tasks", icon: CheckSquareIcon },
  { name: "Reports", icon: TrendUpIcon },
  { name: "Settings", icon: SlidersIcon },
];

const stats = [
  {
    label: "Total projects",
    value: "24",
    change: "+3 this month",
    icon: FolderIcon,
    tone: "bg-orange-50 text-orange-600",
  },
  {
    label: "Active tasks",
    value: "38",
    change: "+6 this week",
    icon: CheckSquareIcon,
    tone: "bg-blue-50 text-blue-600",
  },
  {
    label: "Completed",
    value: "132",
    change: "+18 this month",
    icon: CheckCircleIcon,
    tone: "bg-emerald-50 text-emerald-600",
  },
  {
    label: "Team members",
    value: "9",
    change: "+1 new member",
    icon: UsersIcon,
    tone: "bg-violet-50 text-violet-600",
  },
];

const activities = [
  {
    initials: "AR",
    name: "Arif Rahman",
    action: "completed task",
    target: "Design login page",
    time: "5 min ago",
    status: "Completed",
    tone: "bg-orange-100 text-orange-700",
    badge: "bg-emerald-50 text-emerald-700 border-emerald-200/70",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "commented on",
    target: "API auth flow",
    time: "22 min ago",
    status: "In review",
    tone: "bg-blue-100 text-blue-700",
    badge: "bg-violet-50 text-violet-700 border-violet-200/70",
  },
  {
    initials: "TK",
    name: "Tanvir Khan",
    action: "created project",
    target: "Mobile app v2",
    time: "1 hr ago",
    status: "In progress",
    tone: "bg-emerald-100 text-emerald-700",
    badge: "bg-orange-50 text-orange-700 border-orange-200/70",
  },
  {
    initials: "MR",
    name: "Mehedi Rahim",
    action: "updated task",
    target: "Password reset flow",
    time: "3 hr ago",
    status: "In progress",
    tone: "bg-violet-100 text-violet-700",
    badge: "bg-orange-50 text-orange-700 border-orange-200/70",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "added team member",
    target: "Nusrat Jahan",
    time: "Yesterday",
    status: "Completed",
    tone: "bg-blue-100 text-blue-700",
    badge: "bg-emerald-50 text-emerald-700 border-emerald-200/70",
  },
];

const projects = [
  { name: "OrangeFlow Website", progress: 72, color: "bg-orange-500", meta: "8 tasks left" },
  { name: "Mobile app v2", progress: 45, color: "bg-blue-500", meta: "12 tasks left" },
  { name: "API auth flow", progress: 88, color: "bg-emerald-500", meta: "3 tasks left" },
];

const cardClass =
  "rounded-xl border border-zinc-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.03)]";

export default function DashboardPage() {
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [activeNav, setActiveNav] = useState("Dashboard");

  return (
    <div className="min-h-screen bg-[#f6f7f9] text-zinc-900">
      {/* Mobile overlay */}
      {sidebarOpen && (
        <button
          type="button"
          aria-label="Close sidebar"
          onClick={() => setSidebarOpen(false)}
          className="fixed inset-0 z-30 bg-zinc-900/40 lg:hidden"
        />
      )}

      {/* Sidebar */}
      <aside
        className={`fixed inset-y-0 left-0 z-40 flex w-[220px] flex-col border-r border-zinc-200 bg-white transition-transform duration-200 lg:translate-x-0 ${
          sidebarOpen ? "translate-x-0" : "-translate-x-full"
        }`}
      >
        <div className="flex h-14 items-center justify-between border-b border-zinc-100 px-4">
          <Logo />
          <button
            type="button"
            onClick={() => setSidebarOpen(false)}
            aria-label="Close menu"
            className="rounded-md p-1.5 text-zinc-500 transition hover:bg-zinc-100 lg:hidden"
          >
            <XIcon className="h-4 w-4" />
          </button>
        </div>

        <nav className="flex-1 space-y-1 px-3 py-4">
          <p className="px-2 pb-2 text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
            Workspace
          </p>
          {navItems.map((item) => {
            const Icon = item.icon;
            const active = activeNav === item.name;
            return (
              <button
                key={item.name}
                type="button"
                onClick={() => {
                  setActiveNav(item.name);
                  setSidebarOpen(false);
                }}
                aria-current={active ? "page" : undefined}
                className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-[13px] font-medium transition ${
                  active
                    ? "bg-orange-50 text-orange-700"
                    : "text-zinc-600 hover:bg-zinc-50 hover:text-zinc-900"
                }`}
              >
                <Icon
                  className={`h-4 w-4 ${active ? "text-orange-600" : "text-zinc-400"}`}
                />
                {item.name}
              </button>
            );
          })}
        </nav>

        <div className="border-t border-zinc-100 p-3">
          <div className="flex items-center gap-2.5 rounded-lg px-1.5 py-1.5">
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[11px] font-semibold text-orange-700">
              AR
            </div>
            <div className="min-w-0 flex-1">
              <p className="truncate text-[12px] font-medium text-zinc-900">Arif Rahman</p>
              <p className="truncate text-[11px] text-zinc-500">Admin</p>
            </div>
            <Link
              href="/logout"
              aria-label="Sign out"
              title="Sign out"
              className="rounded-md p-1.5 text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-700"
            >
              <LogOutIcon className="h-4 w-4" />
            </Link>
          </div>
        </div>
      </aside>

      {/* Main column */}
      <div className="lg:pl-[220px]">
        <header className="sticky top-0 z-20 flex h-14 items-center gap-3 border-b border-zinc-200 bg-white/90 px-4 backdrop-blur sm:px-6">
          <button
            type="button"
            onClick={() => setSidebarOpen(true)}
            aria-label="Open menu"
            className="rounded-lg border border-zinc-200 p-1.5 text-zinc-600 transition hover:bg-zinc-50 lg:hidden"
          >
            <MenuIcon className="h-4 w-4" />
          </button>

          <div className="relative hidden w-full max-w-[260px] sm:block">
            <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400" />
            <input
              type="search"
              placeholder="Search projects, tasks..."
              aria-label="Search"
              className="w-full rounded-lg border border-zinc-200 bg-zinc-50 py-1.5 pl-9 pr-3 text-[12px] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:bg-white focus:ring-2 focus:ring-orange-500/20"
            />
          </div>

          <div className="ml-auto flex items-center gap-2">
            <button
              type="button"
              aria-label="Notifications"
              className="relative rounded-lg border border-zinc-200 bg-white p-2 text-zinc-500 transition hover:bg-zinc-50 hover:text-zinc-700"
            >
              <BellIcon className="h-4 w-4" />
              <span className="absolute right-1.5 top-1.5 h-1.5 w-1.5 rounded-full bg-orange-500" />
            </button>
            <div className="flex items-center gap-2 rounded-lg border border-zinc-200 bg-white py-1 pl-1 pr-2.5">
              <div className="flex h-6 w-6 items-center justify-center rounded-full bg-orange-100 text-[10px] font-semibold text-orange-700">
                AR
              </div>
              <span className="hidden text-[12px] font-medium text-zinc-700 md:inline">
                Arif Rahman
              </span>
            </div>
          </div>
        </header>

        <main className="mx-auto max-w-[1200px] px-4 py-6 sm:px-6 lg:px-8">
          {activeNav !== "Dashboard" ? (
            <div className="flex min-h-[420px] flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 bg-white p-8 text-center">
              <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-zinc-100 text-zinc-500">
                <FolderIcon className="h-5 w-5" />
              </div>
              <h1 className="mt-4 text-[18px] font-semibold tracking-tight text-zinc-900">
                {activeNav}
              </h1>
              <p className="mt-1.5 max-w-[320px] text-[13px] text-zinc-500">
                This section is not built yet. It is part of the dashboard design preview.
              </p>
              <button
                type="button"
                onClick={() => setActiveNav("Dashboard")}
                className="mt-5 rounded-lg border border-zinc-200 bg-white px-3.5 py-2 text-[12px] font-medium text-zinc-700 transition hover:bg-zinc-50"
              >
                Back to dashboard
              </button>
            </div>
          ) : (
            <>
              {/* Greeting */}
              <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                  <h1 className="text-[22px] font-semibold tracking-tight text-zinc-900">
                    Dashboard
                  </h1>
                  <p className="mt-1 text-[13px] text-zinc-500">
                    Welcome back, Arif. Here is what is happening in your workspace today.
                  </p>
                </div>
                <button
                  type="button"
                  className="inline-flex items-center gap-1.5 rounded-lg bg-orange-600 px-3.5 py-2 text-[12px] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40"
                >
                  <PlusIcon className="h-4 w-4" />
                  New project
                </button>
              </div>

              {/* Stats */}
              <div className="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {stats.map((stat) => {
                  const Icon = stat.icon;
                  return (
                    <div key={stat.label} className={`${cardClass} p-4`}>
                      <div className="flex items-start justify-between">
                        <p className="text-[12px] font-medium text-zinc-500">{stat.label}</p>
                        <span
                          className={`flex h-8 w-8 items-center justify-center rounded-lg ${stat.tone}`}
                        >
                          <Icon className="h-4 w-4" />
                        </span>
                      </div>
                      <p className="mt-2 text-[24px] font-semibold leading-none tracking-tight text-zinc-900">
                        {stat.value}
                      </p>
                      <p className="mt-2.5 text-[11px] font-medium text-emerald-600">
                        {stat.change}
                      </p>
                    </div>
                  );
                })}
              </div>

              <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                {/* Recent activity */}
                <section className={`${cardClass} lg:col-span-2`}>
                  <div className="flex items-center justify-between border-b border-zinc-100 px-5 py-3.5">
                    <div>
                      <h2 className="text-[14px] font-semibold text-zinc-900">
                        Recent activity
                      </h2>
                      <p className="text-[11px] text-zinc-500">
                        Latest updates from your team
                      </p>
                    </div>
                    <button
                      type="button"
                      className="text-[12px] font-medium text-orange-600 transition hover:text-orange-700"
                    >
                      View all
                    </button>
                  </div>
                  <ul className="divide-y divide-zinc-100">
                    {activities.map((activity) => (
                      <li
                        key={`${activity.name}-${activity.target}-${activity.time}`}
                        className="flex items-center gap-3 px-5 py-3"
                      >
                        <div
                          className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold ${activity.tone}`}
                        >
                          {activity.initials}
                        </div>
                        <div className="min-w-0 flex-1">
                          <p className="truncate text-[13px] text-zinc-600">
                            <span className="font-medium text-zinc-900">
                              {activity.name}
                            </span>{" "}
                            {activity.action}{" "}
                            <span className="font-medium text-zinc-900">
                              {activity.target}
                            </span>
                          </p>
                          <p className="text-[11px] text-zinc-400">{activity.time}</p>
                        </div>
                        <span
                          className={`hidden shrink-0 rounded-full border px-2 py-0.5 text-[11px] font-medium sm:inline-flex ${activity.badge}`}
                        >
                          {activity.status}
                        </span>
                      </li>
                    ))}
                  </ul>
                </section>

                {/* Project progress */}
                <section className={`${cardClass} p-5`}>
                  <h2 className="text-[14px] font-semibold text-zinc-900">
                    Project progress
                  </h2>

                  <div className="mt-4 space-y-4">
                    {projects.map((project) => (
                      <div key={project.name}>
                        <div className="flex items-center justify-between text-[12px]">
                          <span className="font-medium text-zinc-800">{project.name}</span>
                          <span className="text-zinc-500">{project.progress}%</span>
                        </div>
                        <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100">
                          <div
                            className={`h-full rounded-full ${project.color}`}
                            style={{ width: `${project.progress}%` }}
                          />
                        </div>
                        <p className="mt-1 text-[11px] text-zinc-400">{project.meta}</p>
                      </div>
                    ))}
                  </div>

                  <div className="mt-5 rounded-lg border border-orange-100 bg-orange-50/60 p-3">
                    <p className="text-[12px] font-medium text-orange-800">Weekly focus</p>
                    <p className="mt-1 text-[11px] leading-relaxed text-orange-700/80">
                      Finish the authentication flow before Friday.
                    </p>
                  </div>
                </section>
              </div>
            </>
          )}
        </main>
      </div>
    </div>
  );
}
