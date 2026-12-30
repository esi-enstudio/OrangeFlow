"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { FontPreferencePicker } from "@/components/font-preference-picker";
import { Logo } from "@/components/logo";
import { Button, Card } from "@/components/ui";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  AuthError,
  getBlockedAccounts,
  getSessionUser,
  type OtpBlockedAccount,
  type AuthUser,
  unblockAccount,
  updateLoginOtpSetting,
} from "@/lib/auth";

export default function SettingsPage() {
  const router = useRouter();
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">("checking");
  const [authError, setAuthError] = useState("");
  const [user, setUser] = useState<AuthUser | null>(null);
  const [otpSaving, setOtpSaving] = useState(false);
  const [otpError, setOtpError] = useState("");
  const [blockedAccounts, setBlockedAccounts] = useState<OtpBlockedAccount[] | null>(null);
  const [blockedAccountsError, setBlockedAccountsError] = useState("");
  const [unblockingId, setUnblockingId] = useState<number | null>(null);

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

  useEffect(() => {
    if (user?.role !== "super_admin") return;

    let active = true;

    getBlockedAccounts()
      .then((accounts) => {
        if (active) setBlockedAccounts(accounts);
      })
      .catch((error: unknown) => {
        if (active) {
          setBlockedAccountsError(
            error instanceof Error ? error.message : "Unable to load blocked accounts.",
          );
        }
      });

    return () => {
      active = false;
    };
  }, [user?.role]);

  const handleOtpSettingChange = async () => {
    if (!user || otpSaving) return;

    setOtpError("");
    setOtpSaving(true);
    try {
      const loginOtpEnabled = await updateLoginOtpSetting(!user.loginOtpEnabled);
      setUser((currentUser) =>
        currentUser ? { ...currentUser, loginOtpEnabled } : currentUser,
      );
    } catch (error) {
      setOtpError(
        error instanceof Error ? error.message : "Unable to update the OTP setting.",
      );
    } finally {
      setOtpSaving(false);
    }
  };

  const handleUnblock = async (accountId: number) => {
    if (unblockingId !== null) return;

    setBlockedAccountsError("");
    setUnblockingId(accountId);
    try {
      await unblockAccount(accountId);
      setBlockedAccounts((accounts) =>
        accounts?.filter((account) => account.id !== accountId) ?? [],
      );
    } catch (error) {
      setBlockedAccountsError(
        error instanceof Error ? error.message : "Unable to unblock this account.",
      );
    } finally {
      setUnblockingId(null);
    }
  };

  if (authState !== "ready" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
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
            <Button
              variant="secondary"
              type="button"
              onClick={() => window.location.reload()}
              className="mt-4"
            >
              Try again
            </Button>
          )}
        </Card>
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
            Manage your preferences and account security.
          </p>
        </div>
      </div>

      <Card className="min-w-0 overflow-hidden">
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
      </Card>

      <Card className="mt-4 min-w-0 overflow-hidden">
        <div className="border-b border-zinc-100 px-5 py-3.5 dark:border-zinc-800">
          <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
            Security
          </h2>
          <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
            Manage the extra verification required when signing in.
          </p>
        </div>
        <div className="flex items-center justify-between gap-5 p-5">
          <div>
            <h3 className="text-[1rem] font-semibold text-zinc-800 dark:text-zinc-200">
              Email verification code
            </h3>
            <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Require a one-time code sent to your email every time you sign in.
            </p>
            <p className="mt-1 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
              Email is the current delivery method.
            </p>
          </div>
          <button
            type="button"
            role="switch"
            aria-checked={user.loginOtpEnabled}
            aria-label="Require an email verification code for every login"
            disabled={otpSaving}
            onClick={handleOtpSettingChange}
            className="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600"
          >
            <span
              aria-hidden="true"
              className={`absolute inset-0 rounded-full transition ${
                user.loginOtpEnabled ? "bg-orange-600" : "bg-zinc-300 dark:bg-zinc-700"
              }`}
            />
            <span
              aria-hidden="true"
              className={`relative ml-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform ${
                user.loginOtpEnabled ? "translate-x-5" : "translate-x-0"
              }`}
            />
          </button>
        </div>
        {otpError && (
          <p role="alert" className="px-5 pb-4 text-[0.9231rem] text-red-600 dark:text-red-400">
            {otpError}
          </p>
        )}
      </Card>

      {user.role === "super_admin" && (
        <Card className="mt-4 min-w-0 overflow-hidden">
          <div className="border-b border-zinc-100 px-5 py-3.5 dark:border-zinc-800">
            <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
              Blocked accounts
            </h2>
            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
              Accounts blocked after three incorrect email verification codes.
            </p>
          </div>
          <div className="p-5">
            {blockedAccountsError ? null : blockedAccounts === null ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Loading blocked accounts...
              </p>
            ) : blockedAccounts.length === 0 ? (
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                There are no blocked accounts.
              </p>
            ) : (
              <ul className="divide-y divide-zinc-100 dark:divide-zinc-800">
                {blockedAccounts.map((account) => (
                  <li
                    key={account.id}
                    className="flex flex-col gap-3 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between"
                  >
                    <div className="min-w-0">
                      <p className="truncate text-[1rem] font-medium text-zinc-900 dark:text-zinc-100">
                        {account.name}
                      </p>
                      <p className="truncate text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                        {account.email}
                      </p>
                      <p className="mt-0.5 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                        Blocked {new Date(account.blockedAt).toLocaleString()}
                      </p>
                    </div>
                    <Button
                      type="button"
                      variant="secondary"
                      disabled={unblockingId !== null}
                      onClick={() => handleUnblock(account.id)}
                    >
                      {unblockingId === account.id ? "Unblocking..." : "Unblock"}
                    </Button>
                  </li>
                ))}
              </ul>
            )}
            {blockedAccountsError && (
              <p role="alert" className="mt-3 text-[0.9231rem] text-red-600 dark:text-red-400">
                {blockedAccountsError}
              </p>
            )}
          </div>
        </Card>
      )}
    </WorkspaceLayout>
  );
}
