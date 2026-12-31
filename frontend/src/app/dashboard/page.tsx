"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Badge, cardClassName } from "@/components/ui";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  ArrowUpRightIcon,
  CalendarIcon,
  CheckCircleIcon,
  CheckSquareIcon,
  FlagIcon,
  FolderIcon,
  PlusIcon,
  TrendUpIcon,
  UsersIcon,
} from "@/components/icons";
import {
  WorkspaceLayout,
  type WorkspaceSection,
} from "@/components/workspace-layout";
import { SessionCheckingScreen } from "@/components/session-checking-screen";

const stats = [
  {
    label: "Total projects",
    value: "24",
    delta: "+3",
    period: "this month",
    icon: FolderIcon,
    tone: "bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400",
  },
  {
    label: "Active tasks",
    value: "38",
    delta: "+6",
    period: "this week",
    icon: CheckSquareIcon,
    tone: "bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400",
  },
  {
    label: "Completed",
    value: "132",
    delta: "+18",
    period: "this month",
    icon: CheckCircleIcon,
    tone: "bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400",
  },
  {
    label: "Team members",
    value: "9",
    delta: "+1",
    period: "new member",
    icon: UsersIcon,
    tone: "bg-violet-50 text-violet-600 dark:bg-violet-500/15 dark:text-violet-400",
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
    tone: "bg-orange-100 text-orange-700 dark:bg-orange-500/20 dark:text-orange-300",
    badgeVariant: "green",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "commented on",
    target: "API auth flow",
    time: "22 min ago",
    status: "In review",
    tone: "bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300",
    badgeVariant: "violet",
  },
  {
    initials: "TK",
    name: "Tanvir Khan",
    action: "created project",
    target: "Mobile app v2",
    time: "1 hr ago",
    status: "In progress",
    tone: "bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300",
    badgeVariant: "orange",
  },
  {
    initials: "MR",
    name: "Mehedi Rahim",
    action: "updated task",
    target: "Password reset flow",
    time: "3 hr ago",
    status: "In progress",
    tone: "bg-violet-100 text-violet-700 dark:bg-violet-500/20 dark:text-violet-300",
    badgeVariant: "orange",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "added team member",
    target: "Nusrat Jahan",
    time: "Yesterday",
    status: "Completed",
    tone: "bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300",
    badgeVariant: "green",
  },
] as const;

const projects = [
  { name: "OrangeFlow Website", progress: 72, color: "bg-orange-500", meta: "8 tasks left" },
  { name: "Mobile app v2", progress: 45, color: "bg-blue-500", meta: "12 tasks left" },
  { name: "API auth flow", progress: 88, color: "bg-emerald-500", meta: "3 tasks left" },
];

function DashboardSection({ user }: { user: AuthUser }) {
  const firstName = user.name.trim().split(/\s+/)[0] || user.name;
  const todayLabel = new Date().toLocaleDateString("en-US", {
    weekday: "long",
    month: "short",
    day: "numeric",
  });

  return (
    <>
      {/* Greeting */}
      <section className="workspace-hero relative overflow-hidden rounded-2xl px-5 py-6 text-white sm:px-7 sm:py-7">
        <span
          aria-hidden="true"
          className="pointer-events-none absolute -right-16 -top-24 h-64 w-64 rounded-full border border-white/10"
        />
        <span
          aria-hidden="true"
          className="pointer-events-none absolute -right-6 -top-14 h-40 w-40 rounded-full border border-white/10"
        />
        <div className="relative flex flex-col gap-5 lg:flex-row lg:items-center lg:justify-between">
          <div className="min-w-0">
            <p className="inline-flex items-center gap-1.5 rounded-full border border-white/10 bg-white/5 px-2.5 py-1 text-[0.8462rem] font-medium text-orange-200">
              <CalendarIcon className="h-3.5 w-3.5" />
              {todayLabel}
            </p>
            <h1 className="mt-3 text-[1.8462rem] font-semibold leading-tight tracking-tight sm:text-[2.1538rem]">
              Welcome back, {firstName}.
            </h1>
            <p className="mt-1.5 max-w-[480px] text-[1rem] leading-relaxed text-zinc-300">
              Here is what is happening across your workspace today.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              className="inline-flex items-center gap-1.5 rounded-lg bg-orange-500 px-4 py-2.5 text-[0.9231rem] font-semibold text-white transition-colors hover:bg-orange-400 focus:outline-none focus:ring-2 focus:ring-orange-300/50"
            >
              <PlusIcon className="h-4 w-4" />
              New project
            </button>
            <Link
              href="/settings"
              className="inline-flex items-center gap-1.5 rounded-lg border border-white/15 bg-white/5 px-4 py-2.5 text-[0.9231rem] font-medium text-white transition-colors hover:bg-white/10 focus:outline-none focus:ring-2 focus:ring-white/20"
            >
              Workspace settings
            </Link>
          </div>
        </div>
      </section>

      {/* Stats */}
      <div className="mt-4 grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
        {stats.map((stat) => {
          const Icon = stat.icon;
          return (
            <article
              key={stat.label}
              className={`${cardClassName} min-w-0 p-4 transition-colors hover:border-orange-200 dark:hover:border-orange-900/60`}
            >
              <div className="flex items-start justify-between gap-2">
                <p className="truncate pt-1 text-[0.9231rem] font-medium text-zinc-500 dark:text-zinc-400">
                  {stat.label}
                </p>
                <span
                  className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${stat.tone}`}
                >
                  <Icon className="h-4 w-4" />
                </span>
              </div>
              <p className="mt-2 text-[1.8462rem] font-semibold leading-none tracking-tight text-zinc-900 dark:text-zinc-100">
                {stat.value}
              </p>
              <div className="mt-3 flex flex-wrap items-center gap-1.5 text-[0.8462rem]">
                <span className="inline-flex items-center gap-0.5 rounded-full bg-emerald-50 px-1.5 py-0.5 font-semibold text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                  <ArrowUpRightIcon className="h-3 w-3" />
                  {stat.delta}
                </span>
                <span className="truncate text-zinc-400 dark:text-zinc-500">
                  {stat.period}
                </span>
              </div>
            </article>
          );
        })}
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
        {/* Recent activity */}
        <section className={`${cardClassName} min-w-0 overflow-hidden lg:col-span-2`}>
          <div className="flex items-center justify-between gap-3 border-b border-zinc-100 px-5 py-4 dark:border-zinc-800">
            <div className="min-w-0">
              <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                Recent activity
              </h2>
              <p className="truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                Latest updates from your team
              </p>
            </div>
            <button
              type="button"
              className="shrink-0 text-[0.9231rem] font-medium text-orange-600 transition-colors hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
            >
              View all
            </button>
          </div>
          <ul className="divide-y divide-zinc-100 dark:divide-zinc-800">
            {activities.map((activity) => (
              <li
                key={`${activity.name}-${activity.target}-${activity.time}`}
                className="flex items-center gap-3 px-5 py-3.5 transition-colors hover:bg-zinc-50/70 dark:hover:bg-zinc-800/30"
              >
                <span
                  aria-hidden="true"
                  className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[0.8462rem] font-semibold ${activity.tone}`}
                >
                  {activity.initials}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="truncate text-[1rem] text-zinc-600 dark:text-zinc-400">
                    <span className="font-medium text-zinc-900 dark:text-zinc-100">
                      {activity.name}
                    </span>{" "}
                    {activity.action}{" "}
                    <span className="font-medium text-zinc-900 dark:text-zinc-100">
                      {activity.target}
                    </span>
                  </p>
                  <p className="mt-0.5 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                    {activity.time}
                  </p>
                </div>
                <Badge variant={activity.badgeVariant} className="hidden sm:inline-flex">
                  {activity.status}
                </Badge>
              </li>
            ))}
          </ul>
        </section>

        {/* Right column */}
        <div className="space-y-4">
          <section className={`${cardClassName} min-w-0 p-5`}>
            <div className="flex items-center justify-between gap-2">
              <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                Project progress
              </h2>
              <span className="rounded-full bg-zinc-100 px-2 py-0.5 text-[0.8462rem] font-medium text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                {projects.length} active
              </span>
            </div>

            <div className="mt-5 space-y-4">
              {projects.map((project) => (
                <div key={project.name}>
                  <div className="flex items-center justify-between gap-2 text-[0.9231rem]">
                    <span className="truncate font-medium text-zinc-800 dark:text-zinc-200">
                      {project.name}
                    </span>
                    <span className="shrink-0 tabular-nums text-zinc-500 dark:text-zinc-400">
                      {project.progress}%
                    </span>
                  </div>
                  <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                    <div
                      className={`h-full rounded-full ${project.color}`}
                      style={{ width: `${project.progress}%` }}
                    />
                  </div>
                  <p className="mt-1.5 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                    {project.meta}
                  </p>
                </div>
              ))}
            </div>
          </section>

          <section className="rounded-xl border border-orange-200/70 bg-gradient-to-br from-orange-50 to-amber-50/50 p-5 dark:border-orange-900/50 dark:from-orange-500/10 dark:to-orange-500/5">
            <div className="flex items-center gap-2">
              <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-orange-600 text-white shadow-sm">
                <FlagIcon className="h-3.5 w-3.5" />
              </span>
              <h2 className="text-[1.0769rem] font-semibold text-orange-950 dark:text-orange-200">
                Weekly focus
              </h2>
            </div>
            <p className="mt-3 text-[0.9231rem] leading-relaxed text-orange-900/75 dark:text-orange-100/75">
              Finish the authentication flow before Friday and keep the team updates in one
              place.
            </p>
            <div className="mt-3 flex items-center gap-2">
              <div className="h-1.5 flex-1 overflow-hidden rounded-full bg-orange-200/80 dark:bg-orange-950/60">
                <div className="h-full w-3/4 rounded-full bg-orange-600 dark:bg-orange-400" />
              </div>
              <span className="text-[0.8462rem] font-semibold text-orange-800 dark:text-orange-300">
                75%
              </span>
            </div>
          </section>
        </div>
      </div>
    </>
  );
}

export default function DashboardPage() {
  const router = useRouter();
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(() =>
    peekSessionUser() ? "ready" : "checking",
  );
  const [authError, setAuthError] = useState("");
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [activeNav, setActiveNav] = useState<WorkspaceSection>("Dashboard");

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((currentUser) => {
        if (!active) return;

        if (!currentUser) {
          router.replace("/login");
          return;
        }

        setUser(currentUser);
        setAuthState("ready");
      })
      .catch((error: unknown) => {
        if (!active) return;

        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }

        setAuthError(
          error instanceof Error
            ? error.message
            : "Unable to verify your session. Please try again.",
        );
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [router]);

  if (authState === "checking") {
    return <SessionCheckingScreen />;
  }

  if (authState !== "ready" || !user) {
    return (
      <main className="flex min-h-screen flex-col items-center justify-center gap-3 bg-[#f5f6f8] px-4 text-center dark:bg-zinc-950">
        <p role="alert" className="text-[1rem] text-red-700 dark:text-red-300">
          {authError || "Your session could not be verified."}
        </p>
        <Link
          href="/login"
          className="rounded-lg bg-orange-600 px-4 py-2 text-[1rem] font-medium text-white hover:bg-orange-700 dark:hover:bg-orange-500"
        >
          Back to sign in
        </Link>
      </main>
    );
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav={activeNav}
      onActiveNavChange={setActiveNav}
    >
      {activeNav !== "Dashboard" ? (
        <div className="flex min-h-[420px] flex-col items-center justify-center rounded-2xl border border-dashed border-zinc-300 bg-white p-8 text-center dark:border-zinc-700 dark:bg-zinc-900">
          <span className="flex h-12 w-12 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
            <TrendUpIcon className="h-5 w-5" />
          </span>
          <h1 className="mt-4 text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            {activeNav}
          </h1>
          <p className="mt-1.5 max-w-[340px] text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
            This section is not built yet. It is part of the dashboard design preview.
          </p>
          <button
            type="button"
            onClick={() => setActiveNav("Dashboard")}
            className="mt-5 rounded-lg bg-orange-600 px-4 py-2 text-[0.9231rem] font-medium text-white transition-colors hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
          >
            Back to dashboard
          </button>
        </div>
      ) : (
        <DashboardSection user={user} />
      )}
    </WorkspaceLayout>
  );
}
