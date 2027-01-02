"use client";

import { Suspense, useState } from "react";
import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { Logo } from "@/components/logo";
import {
  Button,
  Card,
  Input,
  Label,
  Skeleton,
  buttonClassName,
} from "@/components/ui";
import {
  resetPasswordSchema,
  resetRequestSchema,
  type ResetPasswordFormValues,
  type ResetRequestFormValues,
} from "@/lib/validation/auth-schemas";
import {
  ArrowLeftIcon,
  CheckCircleIcon,
  EyeIcon,
  EyeOffIcon,
  LockIcon,
  MailIcon,
} from "@/components/icons";
import {
  AuthError,
  requestPasswordReset,
  resetPassword,
} from "@/lib/auth";

const resetCardClass = "w-full max-w-[400px] p-8";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof AuthError && error.message.trim() !== ""
    ? error.message
    : fallback;
}

function ResetContent() {
  const searchParams = useSearchParams();
  const token = searchParams.get("token");
  const email = searchParams.get("email")?.trim() ?? "";

  const requestForm = useForm<ResetRequestFormValues>({
    resolver: zodResolver(resetRequestSchema),
    defaultValues: { email: "" },
  });
  const passwordForm = useForm<ResetPasswordFormValues>({
    resolver: zodResolver(resetPasswordSchema),
    defaultValues: { email, password: "", password_confirmation: "" },
  });
  const [showPassword, setShowPassword] = useState(false);
  const [sent, setSent] = useState(false);
  const [done, setDone] = useState(false);

  const handleRequestReset = requestForm.handleSubmit(async ({ email }) => {
    requestForm.clearErrors("root.server");

    try {
      await requestPasswordReset(email);
      setSent(true);
    } catch (error) {
      requestForm.setError("root.server", {
        type: "server",
        message: getErrorMessage(error, "Unable to send a reset link right now."),
      });
    }
  });

  const handleSavePassword = passwordForm.handleSubmit(async (values) => {
    passwordForm.clearErrors("root.server");

    if (!token) {
      passwordForm.setError("root.server", {
        type: "server",
        message: "This password reset link is invalid or expired.",
      });
      return;
    }

    try {
      await resetPassword({ ...values, token });
      setDone(true);
    } catch (error) {
      passwordForm.setError("root.server", {
        type: "server",
        message: getErrorMessage(error, "Unable to update your password right now."),
      });
    }
  });

  // Step 3: password updated
  if (token && done) {
    return (
      <Card className={`${resetCardClass} text-center`}>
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
          className={buttonClassName({ className: "mt-7 w-full" })}
        >
          Back to sign in
        </Link>
      </Card>
    );
  }

  // Step 3b: set a new password (link has a token)
  if (token) {
    return (
      <Card className={resetCardClass}>
        <div className="mb-5 flex h-11 w-11 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
          <LockIcon className="h-5 w-5" />
        </div>
        <h1 className="text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Set a new password
        </h1>
        <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
          Choose a strong password with at least 12 characters, including letters and numbers.
        </p>

        <form onSubmit={handleSavePassword} noValidate className="mt-6 space-y-4">
          <div>
            <Label htmlFor="reset-password-email">
              Email address
            </Label>
            <div className="relative">
              <MailIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <Input
                id="reset-password-email"
                type="email"
                autoComplete="email"
                placeholder="you@company.com"
                invalid={Boolean(passwordForm.formState.errors.email)}
                aria-describedby={
                  passwordForm.formState.errors.email ? "reset-password-email-error" : undefined
                }
                className="pl-9"
                {...passwordForm.register("email")}
              />
            </div>
            {passwordForm.formState.errors.email && (
              <p id="reset-password-email-error" role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
                {passwordForm.formState.errors.email.message}
              </p>
            )}
          </div>

          <div>
            <Label htmlFor="new-password">
              New password
            </Label>
            <div className="relative">
              <LockIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <Input
                id="new-password"
                type={showPassword ? "text" : "password"}
                autoComplete="new-password"
                placeholder="At least 12 characters"
                invalid={Boolean(passwordForm.formState.errors.password)}
                aria-describedby={
                  passwordForm.formState.errors.password ? "new-password-error" : undefined
                }
                className="pl-9 pr-10"
                {...passwordForm.register("password")}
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
            {passwordForm.formState.errors.password && (
              <p id="new-password-error" role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
                {passwordForm.formState.errors.password.message}
              </p>
            )}
          </div>

          <div>
            <Label htmlFor="confirm-password">
              Confirm password
            </Label>
            <div className="relative">
              <LockIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
              <Input
                id="confirm-password"
                type={showPassword ? "text" : "password"}
                autoComplete="new-password"
                placeholder="Repeat your new password"
                invalid={Boolean(
                  passwordForm.formState.errors.password_confirmation,
                )}
                aria-describedby={
                  passwordForm.formState.errors.password_confirmation
                    ? "confirm-password-error"
                    : undefined
                }
                className="pl-9"
                {...passwordForm.register("password_confirmation")}
              />
            </div>
            {passwordForm.formState.errors.password_confirmation && (
              <p id="confirm-password-error" role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                {passwordForm.formState.errors.password_confirmation.message}
              </p>
            )}
          </div>

          {passwordForm.formState.errors.root?.server && (
            <p role="alert" className="text-[0.9231rem] text-red-600 dark:text-red-400">
              {passwordForm.formState.errors.root.server.message}
            </p>
          )}

          <Button
            type="submit"
            disabled={passwordForm.formState.isSubmitting}
            className="w-full"
          >
            {passwordForm.formState.isSubmitting ? "Saving..." : "Save new password"}
          </Button>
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
      </Card>
    );
  }

  // Step 2: email sent
  if (sent) {
    return (
      <Card className={`${resetCardClass} text-center`}>
        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
          <MailIcon className="h-6 w-6" />
        </div>
        <h1 className="mt-5 text-[1.5385rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Check your email
        </h1>
        <p className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400">
          If an account exists for{" "}
          <span className="font-medium text-zinc-800 dark:text-zinc-200">{requestForm.getValues("email").trim()}</span>, we will send a
          link to reset your password.
        </p>
        <Link
          href="/login"
          className={buttonClassName({ className: "mt-6 w-full" })}
        >
          Back to sign in
        </Link>
        <button
          type="button"
          onClick={() => {
            setSent(false);
          }}
          className="mt-4 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
        >
          Use a different email
        </button>
      </Card>
    );
  }

  // Step 1: request reset link
  return (
    <Card className={resetCardClass}>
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
        <div>
          <Label htmlFor="reset-email">
            Email address
          </Label>
          <div className="relative">
            <MailIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
            <Input
              id="reset-email"
              type="email"
              autoComplete="email"
              placeholder="you@company.com"
              invalid={Boolean(requestForm.formState.errors.email)}
              aria-describedby={
                requestForm.formState.errors.email ? "reset-email-error" : undefined
              }
              className="pl-9"
              {...requestForm.register("email")}
            />
          </div>
          {requestForm.formState.errors.email && (
            <p id="reset-email-error" role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
              {requestForm.formState.errors.email.message}
            </p>
          )}
        </div>

        {requestForm.formState.errors.root?.server && (
          <p role="alert" className="text-[0.9231rem] text-red-600 dark:text-red-400">
            {requestForm.formState.errors.root.server.message}
          </p>
        )}

        <Button
          type="submit"
          disabled={requestForm.formState.isSubmitting}
          className="w-full"
        >
          {requestForm.formState.isSubmitting ? "Sending..." : "Send reset link"}
        </Button>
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
    </Card>
  );
}

export default function PasswordResetPage() {
  return (
    <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10 dark:bg-zinc-950">
      <Logo />
      <div className="mt-8 flex w-full justify-center">
        <Suspense
          fallback={
            <Card className={resetCardClass}>
              <Skeleton className="h-11 w-11" />
              <Skeleton className="mt-5 h-7 w-3/4" />
              <Skeleton className="mt-3 h-4 w-full" />
              <Skeleton className="mt-2 h-4 w-5/6" />
              <Skeleton className="mt-6 h-10 w-full" />
            </Card>
          }
        >
          <ResetContent />
        </Suspense>
      </div>
    </main>
  );
}
