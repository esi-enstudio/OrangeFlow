"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { FontPreferencePicker } from "@/components/font-preference-picker";
import { Logo } from "@/components/logo";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { AuthError, getSessionUser, type AuthUser } from "@/lib/auth";

const cardClass =
  "rounded-xl border border-zinc-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.03)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none";

const secondaryButtonClass =
  "inline-flex items-center justify-center rounded-lg border border-zinc-200 bg-white px-3.5 py-2 text-[0.9231rem] font-medium text-zinc-700 transition hover:bg-zinc-50 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800";

export default function SettingsPage() {
  const router = useRouter();
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">("checking");
  const [authError, setAuthError] = useState("");
  const [user, setUser] = useState<AuthUser | null>(null);

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((user) => {
        if (!active) return;

        if (!user) {
          router.replace("/login");
          return;
        }

        setUser(user);
        setAuthState("ready");
      })
      .catch((error: unknown) => {
        if (!active) return;

        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }

        setAuthError(
          error instanceof Error ? error.message : "Unable to verify your session.",
        );
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [router]);

  if (authState !== "ready" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <div className={`${cardClass} w-full max-w-[420px] p-6 text-center`}>
          <Logo />
          {authState === "checking" ? (
            <p className="mt-5 text-[1rem] text-zinc-500 dark:text-zinc-400">
              Checking your session...
            </p>
          ) : (
            <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
              {authError}
            </p>
          )}
          {authState === "error" && (
            <button
              type="button"
              onClick={() => window.location.reload()}
              className={`${secondaryButtonClass} mt-4`}
            >
              Try again
            </button>
          )}
        </div>
      </main>
    );
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Settings"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mb-6">
        <div>
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Settings
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Manage your preferences and how OrangeFlow looks.
          </p>
        </div>
      </div>

      <section className={`${cardClass} min-w-0 overflow-hidden`}>
        <div className="border-b border-zinc-100 px-5 py-3.5 dark:border-zinc-800">
          <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
            Appearance
          </h2>
          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
            Adjust the typography used across the app.
          </p>
        </div>
        <div className="p-5">
          <h3 className="text-[1rem] font-semibold text-zinc-800 dark:text-zinc-200">
            Typography
          </h3>
          <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            Select a font family and preview how it reads.
          </p>
          <FontPreferencePicker />
        </div>
      </section>
    </WorkspaceLayout>
  );
}
