"use client";

import { useEffect, useRef, useState, type ChangeEvent, type ReactNode } from "react";
import Image from "next/image";
import { useRouter } from "next/navigation";
import { FontPreferencePicker } from "@/components/font-preference-picker";
import { Logo } from "@/components/logo";
import { useProjectBranding } from "@/components/project-branding-provider";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { Button, Card, Skeleton } from "@/components/ui";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { FolderIcon, LockIcon, SlidersIcon, UserIcon } from "@/components/icons";
import {
  AuthError,
  getBlockedAccounts,
  getSessionUser,
  peekSessionUser,
  type OtpBlockedAccount,
  type AuthUser,
  unblockAccount,
  updateLoginOtpSetting,
  updateSessionCache,
} from "@/lib/auth";
import { isProjectLogoSizeAllowed } from "@/lib/project-branding-data";
import { uploadProjectLogo } from "@/lib/project-branding";

function SettingsSectionHeader({
  icon,
  title,
  description,
}: {
  icon: ReactNode;
  title: string;
  description: string;
}) {
  return (
    <div className="flex items-start gap-3 border-b border-zinc-100 px-5 py-4 dark:border-zinc-800">
      <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
        {icon}
      </span>
      <div className="min-w-0">
        <h2 className="text-[1.0769rem] font-semibold text-zinc-900 dark:text-zinc-100">
          {title}
        </h2>
        <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">{description}</p>
      </div>
    </div>
  );
}

export default function SettingsPage() {
  const router = useRouter();
  const { logoUrl, loadError: brandingLoadError, setLogoUrl } = useProjectBranding();
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(() =>
    peekSessionUser() ? "ready" : "checking",
  );
  const [authError, setAuthError] = useState("");
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [otpSaving, setOtpSaving] = useState(false);
  const [otpError, setOtpError] = useState("");
  const [blockedAccounts, setBlockedAccounts] = useState<OtpBlockedAccount[] | null>(null);
  const [blockedAccountsError, setBlockedAccountsError] = useState("");
  const [unblockingId, setUnblockingId] = useState<number | null>(null);
  const [selectedLogo, setSelectedLogo] = useState<File | null>(null);
  const [logoPreviewUrl, setLogoPreviewUrl] = useState<string | null>(null);
  const [logoSaving, setLogoSaving] = useState(false);
  const [logoError, setLogoError] = useState("");
  const logoInputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    return () => {
      if (logoPreviewUrl) URL.revokeObjectURL(logoPreviewUrl);
    };
  }, [logoPreviewUrl]);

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
      updateSessionCache({ loginOtpEnabled });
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

  const handleLogoSelection = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = "";

    if (!file) return;

    setLogoError("");
    if (!isProjectLogoSizeAllowed(file.size)) {
      setSelectedLogo(null);
      setLogoPreviewUrl(null);
      setLogoError("The project logo must be 500 KB or smaller.");
      return;
    }

    setSelectedLogo(file);
    setLogoPreviewUrl(URL.createObjectURL(file));
  };

  const handleLogoUpload = async () => {
    if (!selectedLogo || logoSaving) return;

    setLogoError("");
    setLogoSaving(true);
    try {
      const branding = await uploadProjectLogo(selectedLogo);
      setLogoUrl(branding.logoUrl);
      setSelectedLogo(null);
    } catch (error) {
      setLogoError(
        error instanceof Error ? error.message : "Unable to upload the project logo.",
      );
    } finally {
      setLogoSaving(false);
    }
  };

  if (authState === "checking") {
    return <SessionCheckingScreen />;
  }

  if (authState !== "ready" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
          <Logo />
          <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
            {authError}
          </p>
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
      blockedAccountCount={blockedAccounts?.length ?? null}
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[920px]">
      <div className="mb-6">
        <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
          Settings
        </h1>
        <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
          Manage your preferences and account security.
        </p>
      </div>

      {user.role === "super_admin" && (
        <Card className="mb-4 min-w-0 overflow-hidden">
          <SettingsSectionHeader
            icon={<FolderIcon className="h-4 w-4" />}
            title="Project logo"
            description="Set the logo shown across the workspace."
          />
          <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center">
            <div
              aria-label="Project logo preview"
              className="flex h-[76px] w-[76px] shrink-0 items-center justify-center overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900"
            >
              {logoPreviewUrl ?? logoUrl ? (
                <Image
                  src={logoPreviewUrl ?? logoUrl ?? ""}
                  alt="Project logo preview"
                  width={150}
                  height={150}
                  unoptimized
                  className="h-full w-full object-cover"
                />
              ) : (
                <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-orange-600 text-[0.9231rem] font-semibold text-white shadow-sm">
                  OF
                </span>
              )}
            </div>
            <div className="min-w-0 flex-1">
              <p className="text-[1rem] font-semibold text-zinc-800 dark:text-zinc-200">
                Workspace branding
              </p>
              <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                JPEG, PNG, or WebP. Maximum 500 KB; images are center-cropped to 150 × 150.
              </p>
              <input
                ref={logoInputRef}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                aria-label="Choose project logo"
                className="sr-only"
                onChange={handleLogoSelection}
              />
              <div className="mt-3 flex flex-wrap gap-2">
                <Button
                  type="button"
                  variant="secondary"
                  disabled={logoSaving}
                  onClick={() => logoInputRef.current?.click()}
                >
                  Choose image
                </Button>
                <Button
                  type="button"
                  disabled={!selectedLogo || logoSaving}
                  onClick={handleLogoUpload}
                >
                  {logoSaving ? "Uploading..." : "Upload logo"}
                </Button>
              </div>
              {selectedLogo && (
                <p className="mt-2 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  Selected: {selectedLogo.name}
                </p>
              )}
              {brandingLoadError && (
                <p role="alert" className="mt-2 text-[0.9231rem] text-red-600 dark:text-red-400">
                  {brandingLoadError}
                </p>
              )}
              {logoError && (
                <p role="alert" className="mt-2 text-[0.9231rem] text-red-600 dark:text-red-400">
                  {logoError}
                </p>
              )}
              {!logoError && !brandingLoadError && logoUrl && !selectedLogo && (
                <p role="status" className="mt-2 text-[0.8462rem] text-green-700 dark:text-green-400">
                  Project logo is set.
                </p>
              )}
            </div>
          </div>
        </Card>
      )}

      <Card className="min-w-0 overflow-hidden">
        <SettingsSectionHeader
          icon={<SlidersIcon className="h-4 w-4" />}
          title="Appearance"
          description="Adjust the typography used across the app."
        />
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
        <SettingsSectionHeader
          icon={<LockIcon className="h-4 w-4" />}
          title="Security"
          description="Manage the extra verification required when signing in."
        />
        <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:gap-5">
          <div className="min-w-0">
            <h3 className="text-[1rem] font-semibold text-zinc-800 dark:text-zinc-200">
              2-Step Verification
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
          <SettingsSectionHeader
            icon={<UserIcon className="h-4 w-4" />}
            title="Blocked accounts"
            description="Accounts blocked after three incorrect email verification codes."
          />
          <div className="p-5">
            {blockedAccountsError ? null : blockedAccounts === null ? (
              <div className="space-y-3" role="status" aria-label="Loading blocked accounts">
                <div className="flex items-center justify-between gap-4">
                  <div className="space-y-1.5">
                    <Skeleton className="h-4 w-32" />
                    <Skeleton className="h-3.5 w-44" />
                  </div>
                  <Skeleton className="h-8 w-20 rounded-lg" />
                </div>
                <div className="flex items-center justify-between gap-4">
                  <div className="space-y-1.5">
                    <Skeleton className="h-4 w-28" />
                    <Skeleton className="h-3.5 w-40" />
                  </div>
                  <Skeleton className="h-8 w-20 rounded-lg" />
                </div>
              </div>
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
      </div>
    </WorkspaceLayout>
  );
}
