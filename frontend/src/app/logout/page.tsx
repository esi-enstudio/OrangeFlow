"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import { Button, Card, buttonClassName } from "@/components/ui";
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

      <Card className="mt-8 w-full max-w-[400px] p-8 text-center">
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
            className={buttonClassName({ className: "mt-7 w-full" })}
          >
            Sign in again
          </Link>
        ) : status === "error" ? (
          <Button
            type="button"
            onClick={() => window.location.reload()}
            className="mt-7 w-full"
          >
            Retry sign out
          </Button>
        ) : null}
        <Link
          href="/"
          className="mt-4 inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
        >
          <ArrowLeftIcon className="h-3.5 w-3.5" />
          Back to home
        </Link>
      </Card>

      <p className="mt-6 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
        © OrangeFlow. All rights reserved.
      </p>
    </main>
  );
}
