"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { getSessionUser, type AuthUser } from "@/lib/auth";
import {
  CheckCircleIcon,
  CheckSquareIcon,
  FolderIcon,
  PlusIcon,
  TrendUpIcon,
  UsersIcon,
} from "@/components/icons";
import {
  WorkspaceLayout,
  type WorkspaceSection,
} from "@/components/workspace-layout";

const stats = [
  {
    label: "Total projects",
    value: "24",
    change: "+3 this month",
    icon: FolderIcon,
    tone: "bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400",
  },
  {
    label: "Active tasks",
    value: "38",
    change: "+6 this week",
    icon: CheckSquareIcon,
    tone: "bg-blue-50 text-blue-600 dark:bg-blue-500/15 dark:text-blue-400",
  },
  {
    label: "Completed",
    value: "132",
    change: "+18 this month",
    icon: CheckCircleIcon,
    tone: "bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400",
  },
  {
    label: "Team members",
    value: "9",
    change: "+1 new member",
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
    badge:
      "bg-emerald-50 text-emerald-700 border-emerald-200/70 dark:border-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "commented on",
    target: "API auth flow",
    time: "22 min ago",
    status: "In review",
    tone: "bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300",
    badge:
      "bg-violet-50 text-violet-700 border-violet-200/70 dark:border-violet-800 dark:bg-violet-500/15 dark:text-violet-300",
  },
  {
    initials: "TK",
    name: "Tanvir Khan",
    action: "created project",
    target: "Mobile app v2",
    time: "1 hr ago",
    status: "In progress",
    tone: "bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300",
    badge:
      "bg-orange-50 text-orange-700 border-orange-200/70 dark:border-orange-800 dark:bg-orange-500/15 dark:text-orange-300",
  },
  {
    initials: "MR",
    name: "Mehedi Rahim",
    action: "updated task",
    target: "Password reset flow",
    time: "3 hr ago",
    status: "In progress",
    tone: "bg-violet-100 text-violet-700 dark:bg-violet-500/20 dark:text-violet-300",
    badge:
      "bg-orange-50 text-orange-700 border-orange-200/70 dark:border-orange-800 dark:bg-orange-500/15 dark:text-orange-300",
  },
  {
    initials: "SN",
    name: "Sadia Noor",
    action: "added team member",
    target: "Nusrat Jahan",
    time: "Yesterday",
    status: "Completed",
    tone: "bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300",
    badge:
      "bg-emerald-50 text-emerald-700 border-emerald-200/70 dark:border-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300",
  },
];

const projects = [
  { name: "OrangeFlow Website", progress: 72, color: "bg-orange-500", meta: "8 tasks left" },
  { name: "Mobile app v2", progress: 45, color: "bg-blue-500", meta: "12 tasks left" },
  { name: "API auth flow", progress: 88, color: "bg-emerald-500", meta: "3 tasks left" },
];

const cardClass =
  "rounded-xl border border-zinc-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.03)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none";

export default function DashboardPage() {
  const router = useRouter();
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">("checking");
  const [authError, setAuthError] = useState("");
  const [user, setUser] = useState<AuthUser | null>(null);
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
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] text-[1rem] text-zinc-500 dark:bg-zinc-950 dark:text-zinc-400">
        Checking your session...
      </main>
    );
  }

  if (authState !== "ready" || !user) {
    return (
      <main className="flex min-h-screen flex-col items-center justify-center gap-3 bg-[#f6f7f9] px-4 text-center dark:bg-zinc-950">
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
            <div className="flex min-h-[420px] flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 bg-white p-8 text-center dark:border-zinc-700 dark:bg-zinc-900">
              <div className="flex h-11 w-11 items-center justify-center rounded-xl bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                <TrendUpIcon className="h-5 w-5" />
              </div>
              <h1 className="mt-4 text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                {activeNav}
              </h1>
              <p className="mt-1.5 max-w-[320px] text-[1rem] text-zinc-500 dark:text-zinc-400">
                This section is not built yet. It is part of the dashboard design preview.
              </p>
              <button
                type="button"
                onClick={() => setActiveNav("Dashboard")}
                className="mt-5 rounded-lg border border-zinc-200 bg-white px-3.5 py-2 text-[0.9231rem] font-medium text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800"
              >
                Back to dashboard
              </button>
            </div>
          ) : (
            <>
              {/* Greeting */}
              <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                  <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                    Dashboard
                  </h1>
                  <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
                    Welcome back, {user.name.split(/\s+/)[0]}. Here is what is happening in your workspace today.
                  </p>
                </div>
                <button
                  type="button"
                  className="inline-flex items-center gap-1.5 rounded-lg bg-orange-600 px-3.5 py-2 text-[0.9231rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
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
                        <p className="text-[0.9231rem] font-medium text-zinc-500 dark:text-zinc-400">
                          {stat.label}
                        </p>
                        <span
                          className={`flex h-8 w-8 items-center justify-center rounded-lg ${stat.tone}`}
                        >
                          <Icon className="h-4 w-4" />
                        </span>
                      </div>
                      <p className="mt-2 text-[1.8462rem] font-semibold leading-none tracking-tight text-zinc-900 dark:text-zinc-100">
                        {stat.value}
                      </p>
                      <p className="mt-2.5 text-[0.8462rem] font-medium text-emerald-600 dark:text-emerald-400">
                        {stat.change}
                      </p>
                    </div>
                  );
                })}
              </div>

              <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-3">
                {/* Recent activity */}
                <section className={`${cardClass} lg:col-span-2`}>
                  <div className="flex items-center justify-between border-b border-zinc-100 px-5 py-3.5 dark:border-zinc-800">
                    <div>
                      <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                        Recent activity
                      </h2>
                      <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                        Latest updates from your team
                      </p>
                    </div>
                    <button
                      type="button"
                      className="text-[0.9231rem] font-medium text-orange-600 transition hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
                    >
                      View all
                    </button>
                  </div>
                  <ul className="divide-y divide-zinc-100 dark:divide-zinc-800">
                    {activities.map((activity) => (
                      <li
                        key={`${activity.name}-${activity.target}-${activity.time}`}
                        className="flex items-center gap-3 px-5 py-3"
                      >
                        <div
                          className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-[0.8462rem] font-semibold ${activity.tone}`}
                        >
                          {activity.initials}
                        </div>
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
                          <p className="text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                            {activity.time}
                          </p>
                        </div>
                        <span
                          className={`hidden shrink-0 rounded-full border px-2 py-0.5 text-[0.8462rem] font-medium sm:inline-flex ${activity.badge}`}
                        >
                          {activity.status}
                        </span>
                      </li>
                    ))}
                  </ul>
                </section>

                {/* Project progress */}
                <section className={`${cardClass} p-5`}>
                  <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
                    Project progress
                  </h2>

                  <div className="mt-4 space-y-4">
                    {projects.map((project) => (
                      <div key={project.name}>
                        <div className="flex items-center justify-between text-[0.9231rem]">
                          <span className="font-medium text-zinc-800 dark:text-zinc-200">
                            {project.name}
                          </span>
                          <span className="text-zinc-500 dark:text-zinc-400">
                            {project.progress}%
                          </span>
                        </div>
                        <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                          <div
                            className={`h-full rounded-full ${project.color}`}
                            style={{ width: `${project.progress}%` }}
                          />
                        </div>
                        <p className="mt-1 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                          {project.meta}
                        </p>
                      </div>
                    ))}
                  </div>

                  <div className="mt-5 rounded-lg border border-orange-100 bg-orange-50/60 p-3 dark:border-orange-900/50 dark:bg-orange-500/10">
                    <p className="text-[0.9231rem] font-medium text-orange-800 dark:text-orange-300">
                      Weekly focus
                    </p>
                    <p className="mt-1 text-[0.8462rem] leading-relaxed text-orange-700/80 dark:text-orange-200/80">
                      Finish the authentication flow before Friday.
                    </p>
                  </div>
                </section>
              </div>
            </>
          )}
    </WorkspaceLayout>
  );
}
