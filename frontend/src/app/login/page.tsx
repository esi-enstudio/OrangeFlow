"use client";

import {
  useEffect,
  useRef,
  useState,
  type FormEvent,
  type KeyboardEvent,
} from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import {
  getSessionUser,
  login,
  resendLoginOtp,
  verifyLoginOtp,
} from "@/lib/auth";
import { Alert, Button, Input, Label, Spinner } from "@/components/ui";
import {
  loginOtpSchema,
  loginSchema,
  type LoginFormValues,
} from "@/lib/validation/auth-schemas";
import {
  formatResendCountdown,
  secondsUntilResend,
} from "@/lib/otp-resend-timer";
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
  const [challengeId, setChallengeId] = useState<string | null>(null);
  const [pendingEmail, setPendingEmail] = useState("");
  const [resendCooldownVersion, setResendCooldownVersion] = useState(0);
  const [resendCountdown, setResendCountdown] = useState(0);
  const [otpDigits, setOtpDigits] = useState<string[]>(() =>
    Array.from({ length: 6 }, () => ""),
  );
  const otpInputRefs = useRef<Array<HTMLInputElement | null>>([]);
  const [verificationPending, setVerificationPending] = useState(false);
  const [resendPending, setResendPending] = useState(false);
  const [resendMessage, setResendMessage] = useState("");
  const otpVerificationInFlight = useRef(false);

  useEffect(() => {
    if (resendCooldownVersion === 0) return;

    const deadline = Date.now() + 60_000;
    const updateCountdown = () => {
      const remaining = secondsUntilResend(deadline);
      setResendCountdown(remaining);

      if (remaining === 0) {
        window.clearInterval(timer);
      }
    };

    const timer = window.setInterval(updateCountdown, 1000);
    updateCountdown();
    return () => window.clearInterval(timer);
  }, [resendCooldownVersion]);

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
      const result = await login(email, password, remember);
      if (result.otpRequired) {
        setPendingEmail(result.email ?? email);
        setOtpDigits(Array.from({ length: 6 }, () => ""));
        setResendCountdown(60);
        setResendCooldownVersion((version) => version + 1);
        setChallengeId(result.challengeId);
        return;
      }

      router.replace("/dashboard");
    } catch (loginError) {
      setError(
        loginError instanceof Error
          ? loginError.message
          : "Unable to sign in. Please try again.",
      );
    }
  });

  const verifyOtpCode = async (code: string) => {
    if (!challengeId || otpVerificationInFlight.current) return;

    setError("");
    setResendMessage("");
    const parsed = loginOtpSchema.safeParse({ code });
    if (!parsed.success) {
      setError(parsed.error.issues[0]?.message ?? "Enter the 6-digit code.");
      return;
    }

    otpVerificationInFlight.current = true;
    setVerificationPending(true);
    try {
      await verifyLoginOtp(challengeId, parsed.data.code);
      router.replace("/dashboard");
    } catch (verificationError) {
      setError(
        verificationError instanceof Error
          ? verificationError.message
          : "Unable to verify the code. Please try again.",
      );
    } finally {
      otpVerificationInFlight.current = false;
      setVerificationPending(false);
    }
  };

  const handleOtpChange = (index: number, value: string) => {
    const enteredDigits = value.replace(/\D/g, "").slice(0, 6);
    const nextDigits = [...otpDigits];
    let focusIndex = index;

    if (enteredDigits.length > 1) {
      nextDigits.fill("");
      Array.from(enteredDigits).forEach((digit, digitIndex) => {
        nextDigits[digitIndex] = digit;
      });
      focusIndex = enteredDigits.length - 1;
    } else {
      nextDigits[index] = enteredDigits;
      if (enteredDigits !== "") {
        focusIndex = Math.min(index + 1, nextDigits.length - 1);
      }
    }

    setOtpDigits(nextDigits);
    otpInputRefs.current[focusIndex]?.focus();

    if (nextDigits.every((digit) => digit !== "")) {
      void verifyOtpCode(nextDigits.join(""));
    }
  };

  const handleOtpKeyDown = (index: number, event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === "Backspace" && !otpDigits[index] && index > 0) {
      event.preventDefault();
      const previousIndex = index - 1;
      setOtpDigits((current) =>
        current.map((digit, digitIndex) => (digitIndex === previousIndex ? "" : digit)),
      );
      otpInputRefs.current[previousIndex]?.focus();
    } else if (event.key === "ArrowLeft" && index > 0) {
      event.preventDefault();
      otpInputRefs.current[index - 1]?.focus();
    } else if (event.key === "ArrowRight" && index < otpDigits.length - 1) {
      event.preventDefault();
      otpInputRefs.current[index + 1]?.focus();
    }
  };

  const handleOtpSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    await verifyOtpCode(otpDigits.join(""));
  };

  const handleResend = async () => {
    if (!challengeId || resendCountdown > 0) return;

    setError("");
    setResendMessage("");
    setResendPending(true);
    try {
      await resendLoginOtp(challengeId);
      setResendCountdown(60);
      setResendCooldownVersion((version) => version + 1);
      setResendMessage("A new code has been sent to your email.");
    } catch (resendError) {
      setError(
        resendError instanceof Error
          ? resendError.message
          : "Unable to resend the code. Please try again.",
      );
    } finally {
      setResendPending(false);
    }
  };

  const returnToCredentials = () => {
    setChallengeId(null);
    setPendingEmail("");
    setResendCooldownVersion(0);
    setResendCountdown(0);
    setOtpDigits(Array.from({ length: 6 }, () => ""));
    setError("");
    setResendMessage("");
  };

  if (checkingSession) {
    return <SessionCheckingScreen />;
  }

  return (
    <div className="grid min-h-screen bg-white dark:bg-zinc-950 lg:grid-cols-[1.05fr_1fr]">
      {/* Brand panel */}
      <div className="auth-brand-panel relative hidden flex-col justify-between overflow-hidden p-10 text-white lg:flex">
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
          <div className="mb-8 lg:hidden">
            <Logo />
          </div>

          <h2 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            {challengeId ? "Check your email" : "Welcome back"}
          </h2>
          <p className="mt-1.5 text-[1rem] text-zinc-500 dark:text-zinc-400">
            {challengeId
              ? `Enter the verification code sent to ${pendingEmail}.`
              : "Sign in to your OrangeFlow workspace."}
          </p>

          {error && (
            <div className="mt-5">
              <Alert
                variant="error"
                icon={<AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />}
              >
                {error}
              </Alert>
            </div>
          )}

          {challengeId ? (
            <form onSubmit={handleOtpSubmit} noValidate className="mt-7 space-y-4">
              <div>
                <fieldset>
                  <legend className="text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300">
                    6-digit verification code
                  </legend>
                  <div className="mt-2 grid grid-cols-6 gap-2">
                    {otpDigits.map((digit, index) => (
                      <Input
                        key={`otp-digit-${index}`}
                        ref={(element) => {
                          otpInputRefs.current[index] = element;
                        }}
                        id={`otp-digit-${index + 1}`}
                        type="text"
                        inputMode="numeric"
                        autoComplete={index === 0 ? "one-time-code" : "off"}
                        autoFocus={index === 0}
                        pattern="[0-9]*"
                        maxLength={6}
                        value={digit}
                        aria-label={`Digit ${index + 1} of 6`}
                        aria-describedby="otp-help"
                        invalid={Boolean(error)}
                        onChange={(event) => handleOtpChange(index, event.target.value)}
                        onKeyDown={(event) => handleOtpKeyDown(index, event)}
                        className="aspect-square px-0 py-0 text-center text-2xl! tracking-[0.3em]"
                      />
                    ))}
                  </div>
                </fieldset>
                <p id="otp-help" className="mt-1.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  {resendCountdown > 0
                    ? `This code expires in ${formatResendCountdown(resendCountdown)}.`
                    : "This code has expired. Request a new code to continue."}
                </p>
              </div>

              <Button
                type="submit"
                disabled={verificationPending}
                className="w-full"
              >
                {verificationPending && <Spinner className="h-4 w-4" />}
                {verificationPending ? "Verifying..." : "Verify and sign in"}
              </Button>

              {resendMessage && (
                <p role="status" className="text-center text-[0.9231rem] text-emerald-700 dark:text-emerald-400">
                  {resendMessage}
                </p>
              )}
              <div className="flex items-center justify-between text-[0.9231rem]">
                {resendCountdown === 0 && (
                  <button
                    type="button"
                    onClick={handleResend}
                    disabled={resendPending}
                    className="font-medium text-orange-600 transition hover:text-orange-700 disabled:cursor-not-allowed disabled:opacity-60 dark:text-orange-400"
                  >
                    {resendPending ? "Sending..." : "Resend code"}
                  </button>
                )}
                <button
                  type="button"
                  onClick={returnToCredentials}
                  className="text-zinc-500 transition hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-200"
                >
                  Use another account
                </button>
              </div>
            </form>
          ) : (
            <form onSubmit={handleSubmit} noValidate className="mt-7 space-y-4">
              <div>
                <Label htmlFor="email">
                  Email or phone number
                </Label>
                <div className="relative">
                  <MailIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500" />
                  <Input
                    id="email"
                    type="text"
                    autoComplete="username"
                    spellCheck={false}
                    placeholder="you@company.com or 01712345678"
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
          )}

          <p className="mt-7 text-center text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            Need an account? Ask your workspace admin to invite you.
          </p>
        </div>
      </div>
    </div>
  );
}
