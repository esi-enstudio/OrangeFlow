"use client";

import { Suspense, useState, type FormEvent } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import {
  AlertIcon,
  ArrowLeftIcon,
  CheckCircleIcon,
  EyeIcon,
  EyeOffIcon,
  LockIcon,
  MailIcon,
} from "@/components/icons";

const inputClass =
  "w-full rounded-lg border border-zinc-300 bg-white py-2.5 pl-9 pr-3 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

const cardClass =
  "w-full max-w-[400px] rounded-2xl border border-zinc-200 bg-white p-8 shadow-[0_1px_2px_rgba(16,24,40,0.04)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none";

function ResetContent() {
  const searchParams = useSearchParams();
  const token = searchParams.get("token");

  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState("");
  const [sent, setSent] = useState(false);
  const [done, setDone] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  function handleRequestReset(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError("");

    const trimmedEmail = email.trim();
    if (!trimmedEmail) {
      setError("Please enter your email address.");
      return;
    }
    if (!/^\S+@\S+\.\S+$/.test(trimmedEmail)) {
      setError("Please enter a valid email address.");
      return;
    }

    setSubmitting(true);
    window.setTimeout(() => {
      setSubmitting(false);
      setSent(true);
    }, 600);
  }

  function handleSavePassword(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError("");

    if (password.length < 8) {
      setError("Password must be at least 8 characters long.");
      return;
    }
    if (password !== confirmPassword) {
      setError("Passwords do not match.");
      return;
    }

    setSubmitting(true);
    window.setTimeout(() => {
      setSubmitting(false);
      setDone(true);
    }, 600);
  }

  // Step 3: password updated
  if (token && done) {
    return (
      <div className={`${cardClass} text-center`}>
        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
          <CheckCircleIcon className="h-6 w-6" />
        </div>
        <h1 className="mt-5 text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Password updated
        </h1>
        <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
          Your new password is saved. You can now sign in with it.
        </p>
        <Link
          href="/login"
          className="mt-7 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
        >
          Back to sign in
        </Link>
      </div>
    );
  }

  // Step 3b: set a new password (link has a token)
  if (token) {
    return (
      <div className={cardClass}>
        <div className="mb-5 flex h-11 w-11 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
          <LockIcon className="h-5 w-5" />
        </div>
        <h1 className="text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Set a new password
        </h1>
        <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
          Choose a strong password with at least 8 characters.
        </p>

        <form onSubmit={handleSavePassword} noValidate className="mt-6 space-y-4">
          {error && (
            <div
              role="alert"
              className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300"
            >
              <AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{error}</span>
            </div>
          )}

          <div>
            <label
              htmlFor="new-password"
              className="mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300"
            >
              New password
            </label>
            <div className="relative">
              <LockIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <input
                id="new-password"
                type={showPassword ? "text" : "password"}
                autoComplete="new-password"
                placeholder="At least 8 characters"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                className={`${inputClass} pr-10`}
              />
              <button
                type="button"
                onClick={() => setShowPassword((value) => !value)}
                aria-label={showPassword ? "Hide password" : "Show password"}
                className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-600 dark:hover:bg-zinc-800 dark:hover:text-zinc-300"
              >
                {showPassword ? (
                  <EyeOffIcon className="h-4 w-4" />
                ) : (
                  <EyeIcon className="h-4 w-4" />
                )}
              </button>
            </div>
          </div>

          <div>
            <label
              htmlFor="confirm-password"
              className="mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300"
            >
              Confirm password
            </label>
            <div className="relative">
              <LockIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <input
                id="confirm-password"
                type={showPassword ? "text" : "password"}
                autoComplete="new-password"
                placeholder="Repeat your new password"
                value={confirmPassword}
                onChange={(event) => setConfirmPassword(event.target.value)}
                className={inputClass}
              />
            </div>
          </div>

          <button
            type="submit"
            disabled={submitting}
            className="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:bg-orange-500"
          >
            {submitting ? "Saving..." : "Save new password"}
          </button>
        </form>

        <div className="mt-6 text-center">
          <Link
            href="/login"
            className="inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
          >
            <ArrowLeftIcon className="h-3.5 w-3.5" />
            Back to sign in
          </Link>
        </div>
      </div>
    );
  }

  // Step 2: email sent
  if (sent) {
    return (
      <div className={`${cardClass} text-center`}>
        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
          <MailIcon className="h-6 w-6" />
        </div>
        <h1 className="mt-5 text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Check your email
        </h1>
        <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
          If an account exists for{" "}
          <span className="font-medium text-zinc-800 dark:text-zinc-200">{email.trim()}</span>, we sent a
          link to reset your password.
        </p>
        <p className="mt-4 rounded-lg border border-zinc-200 bg-zinc-50 px-3 py-2 text-[0.9231rem] text-zinc-500 dark:border-zinc-800 dark:bg-zinc-800/60 dark:text-zinc-400">
          Design preview only. No email was sent.
        </p>
        <Link
          href="/login"
          className="mt-6 inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:hover:bg-orange-500"
        >
          Back to sign in
        </Link>
        <button
          type="button"
          onClick={() => {
            setSent(false);
            setError("");
          }}
          className="mt-4 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
        >
          Use a different email
        </button>
      </div>
    );
  }

  // Step 1: request reset link
  return (
    <div className={cardClass}>
      <div className="mb-5 flex h-11 w-11 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
        <LockIcon className="h-5 w-5" />
      </div>
      <h1 className="text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
        Forgot your password?
      </h1>
      <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
        Enter your email address and we will send you a link to reset your password.
      </p>

      <form onSubmit={handleRequestReset} noValidate className="mt-6 space-y-4">
        {error && (
          <div
            role="alert"
            className="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300"
          >
            <AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        <div>
          <label
            htmlFor="reset-email"
            className="mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300"
          >
            Email address
          </label>
          <div className="relative">
            <MailIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
            <input
              id="reset-email"
              type="email"
              autoComplete="email"
              placeholder="you@company.com"
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              className={inputClass}
            />
          </div>
        </div>

        <button
          type="submit"
          disabled={submitting}
          className="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:bg-orange-500"
        >
          {submitting ? "Sending..." : "Send reset link"}
        </button>
      </form>

      <div className="mt-6 text-center">
        <Link
          href="/login"
          className="inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
        >
          <ArrowLeftIcon className="h-3.5 w-3.5" />
          Back to sign in
        </Link>
      </div>
    </div>
  );
}

export default function PasswordResetPage() {
  return (
    <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10 dark:bg-zinc-950">
      <div className="absolute right-4 top-4">
        <ThemeToggle />
      </div>

      <Logo />
      <div className="mt-8 flex w-full justify-center">
        <Suspense
          fallback={
            <div className={`${cardClass} text-center text-[1rem] text-zinc-500 dark:text-zinc-400`}>
              Loading...
            </div>
          }
        >
          <ResetContent />
        </Suspense>
      </div>
    </main>
  );
}
