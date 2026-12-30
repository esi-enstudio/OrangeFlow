"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import { AlertIcon, ArrowLeftIcon, CheckCircleIcon } from "@/components/icons";
import { logout } from "@/lib/auth";

export default function LogoutPage() {
  const [status, setStatus] = useState<"signing-out" | "done" | "error">("signing-out");
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    logout()
      .then(() => {
        if (active) setStatus("done");
      })
      .catch((logoutError: unknown) => {
        if (!active) return;
        setError(
          logoutError instanceof Error
            ? logoutError.message
            : "Unable to end your session. Please try again.",
        );
        setStatus("error");
      });

    return () => {
      active = false;
    };
  }, []);

  return (
    <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10 dark:bg-zinc-950">
      <div className="absolute right-4 top-4">
        <ThemeToggle />
      </div>

      <Logo />

      <div className="mt-8 w-full max-w-[400px] rounded-2xl border border-zinc-200 bg-white p-8 text-center shadow-[0_1px_2px_rgba(16,24,40,0.04)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none">
        <div
          className={`mx-auto flex h-12 w-12 items-center justify-center rounded-full ${
            status === "error"
              ? "bg-red-50 text-red-600 dark:bg-red-500/15 dark:text-red-400"
              : status === "done"
                ? "bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400"
                : "bg-zinc-100 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400"
          }`}
        >
          {status === "error" ? (
            <AlertIcon className="h-6 w-6" />
          ) : (
            <CheckCircleIcon className="h-6 w-6" />
          )}
        </div>
        <h1
          className="mt-5 text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
          aria-live="polite"
        >
          {status === "signing-out"
            ? "Signing out..."
            : status === "done"
              ? "You have been signed out"
              : "Unable to sign out"}
        </h1>
        <p
          className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400"
          role={status === "error" ? "alert" : undefined}
        >
          {status === "signing-out"
            ? "Ending your session..."
            : status === "done"
              ? "Your session ended safely. Sign in again whenever you are ready to get back to work."
              : error}
        </p>

        {status === "done" ? (
          <Link
            href="/login"
            className="mt-7 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
          >
            Sign in again
          </Link>
        ) : status === "error" ? (
          <button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-7 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
          >
            Retry sign out
          </button>
        ) : null}
        <Link
          href="/"
          className="mt-4 inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
        >
          <ArrowLeftIcon className="h-3.5 w-3.5" />
          Back to home
        </Link>
      </div>

      <p className="mt-6 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
        © OrangeFlow. All rights reserved.
      </p>
    </main>
  );
}
