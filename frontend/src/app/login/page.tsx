"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import { getSessionUser, login } from "@/lib/auth";
import { Alert, Button, Input, Label, Spinner } from "@/components/ui";
import { loginSchema, type LoginFormValues } from "@/lib/validation/auth-schemas";
import {
  AlertIcon,
  CheckCircleIcon,
  EyeIcon,
  EyeOffIcon,
  LockIcon,
  MailIcon,
} from "@/components/icons";

export default function LoginPage() {
  const router = useRouter();
  const [checkingSession, setCheckingSession] = useState(true);
  const {
    register,
    handleSubmit: handleFormSubmit,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: "", password: "", remember: true },
  });
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((user) => {
        if (!active) return;

        if (user) {
          router.replace("/dashboard");
          return;
        }

        setCheckingSession(false);
      })
      .catch((sessionError: unknown) => {
        if (!active) return;

        setError(
          sessionError instanceof Error
            ? sessionError.message
            : "Unable to verify your session. Please try again.",
        );
        setCheckingSession(false);
      });

    return () => {
      active = false;
    };
  }, [router]);

  const handleSubmit = handleFormSubmit(async ({ email, password, remember }) => {
    setError("");

    try {
      await login(email, password, remember);
      router.replace("/dashboard");
    } catch (loginError) {
      setError(
        loginError instanceof Error
          ? loginError.message
          : "Unable to sign in. Please try again.",
      );
    }
  });

  if (checkingSession) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-white text-[1rem] text-zinc-500 dark:bg-zinc-950 dark:text-zinc-400">
        Checking your session...
      </main>
    );
  }

  return (
    <div className="grid min-h-screen bg-white dark:bg-zinc-950 lg:grid-cols-[1.05fr_1fr]">
      {/* Brand panel */}
      <div className="relative hidden flex-col justify-between overflow-hidden bg-zinc-950 p-10 text-white dark:bg-zinc-900 lg:flex">
        <div className="pointer-events-none absolute -right-24 -top-24 h-[420px] w-[420px] rounded-full bg-orange-600/30 blur-3xl" />
        <div className="pointer-events-none absolute -bottom-32 -left-20 h-[360px] w-[360px] rounded-full bg-orange-500/10 blur-3xl" />

        <div className="relative">
          <Logo light />
        </div>

        <div className="relative max-w-[420px]">
          <p className="mb-4 inline-flex items-center gap-1.5 rounded-full border border-white/10 bg-white/5 px-3 py-1 text-[0.8462rem] font-medium uppercase tracking-wider text-orange-300">
            Workspace
          </p>
          <h1 className="text-[2.4615rem] font-semibold leading-[1.15] tracking-tight">
            Run your work in one calm place.
          </h1>
          <p className="mt-4 text-[1rem] leading-relaxed text-zinc-400">
            OrangeFlow brings projects, tasks and team updates together, so you always
            know what comes next.
          </p>

          <ul className="mt-8 space-y-3">
            {[
              "Clear overview of every active project",
              "Fast task tracking with simple statuses",
              "Secure access with password reset support",
            ].map((item) => (
              <li key={item} className="flex items-start gap-2.5 text-[1rem] text-zinc-200">
                <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0 text-orange-400" />
                <span>{item}</span>
              </li>
            ))}
          </ul>
        </div>

        <p className="relative text-[0.8462rem] text-zinc-500">
          © OrangeFlow. All rights reserved.
        </p>
      </div>

      {/* Form panel */}
      <div className="flex flex-col items-center justify-center bg-white px-5 py-10 dark:bg-zinc-950 sm:px-10">
        <div className="w-full max-w-[380px]">
          <div className="mb-6 flex justify-end">
            <ThemeToggle />
          </div>

          <div className="mb-8 lg:hidden">
            <Logo />
          </div>

          <h2 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Welcome back
          </h2>
          <p className="mt-1.5 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Sign in to your OrangeFlow workspace.
          </p>

          <form onSubmit={handleSubmit} noValidate className="mt-7 space-y-4">
            {error && (
              <Alert
                variant="error"
                icon={<AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />}
              >
                {error}
              </Alert>
            )}

            <div>
              <Label htmlFor="email">
                Email address
              </Label>
              <div className="relative">
                <MailIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
                <Input
                  id="email"
                  type="email"
                  autoComplete="email"
                  placeholder="you@company.com"
                  invalid={Boolean(errors.email)}
                  aria-describedby={errors.email ? "login-email-error" : undefined}
                  className="py-2.5 pl-9 pr-3"
                  {...register("email")}
                />
              </div>
              {errors.email && (
                <p id="login-email-error" role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
                  {errors.email.message}
                </p>
              )}
            </div>

            <div>
              <Label htmlFor="password">
                Password
              </Label>
              <div className="relative">
                <LockIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
                <Input
                  id="password"
                  type={showPassword ? "text" : "password"}
                  autoComplete="current-password"
                  placeholder="Enter your password"
                  invalid={Boolean(errors.password)}
                  aria-describedby={errors.password ? "login-password-error" : undefined}
                  className="py-2.5 pl-9 pr-10"
                  {...register("password")}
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
              {errors.password && (
                <p id="login-password-error" role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
                  {errors.password.message}
                </p>
              )}
            </div>

            <div className="flex items-center justify-between pt-0.5">
              <label className="inline-flex cursor-pointer items-center gap-2 text-[0.9231rem] text-zinc-600 dark:text-zinc-400">
                <input
                  type="checkbox"
                  className="h-3.5 w-3.5 rounded border-zinc-300 accent-orange-600 dark:border-zinc-600"
                  {...register("remember")}
                />
                Remember me
              </label>
              <Link
                href="/password-reset"
                className="text-[0.9231rem] font-medium text-orange-600 transition hover:text-orange-700 dark:text-orange-400 dark:hover:text-orange-300"
              >
                Forgot password?
              </Link>
            </div>

            <Button
              type="submit"
              disabled={isSubmitting}
              className="mt-1 w-full"
            >
              {isSubmitting && <Spinner className="h-4 w-4" />}
              {isSubmitting ? "Signing in..." : "Sign in"}
            </Button>
          </form>

          <p className="mt-7 text-center text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            Need an account? Ask your workspace admin to invite you.
          </p>
        </div>
      </div>
    </div>
  );
}
