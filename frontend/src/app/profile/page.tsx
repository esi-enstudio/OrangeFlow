"use client";

import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import { AuthError } from "@/lib/auth";
import {
  getProfile,
  removeAvatar,
  updatePassword,
  updateProfile,
  uploadAvatar,
  type Profile,
} from "@/lib/profile";
import { AlertIcon, ArrowLeftIcon, CheckCircleIcon, UploadIcon } from "@/components/icons";

const inputClass =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition placeholder:text-zinc-400 focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:placeholder:text-zinc-500";

const errorInputClass =
  "border-red-300 focus:border-red-500 focus:ring-red-500/20 dark:border-red-800 dark:focus:border-red-500";

const cardClass =
  "rounded-xl border border-zinc-200 bg-white shadow-[0_1px_2px_rgba(16,24,40,0.03)] dark:border-zinc-800 dark:bg-zinc-900 dark:shadow-none";

const labelClass =
  "mb-1.5 block text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300";

const primaryButtonClass =
  "inline-flex items-center justify-center gap-2 rounded-lg bg-orange-600 px-4 py-2.5 text-[1rem] font-medium text-white transition hover:bg-orange-700 focus:outline-none focus:ring-2 focus:ring-orange-500/40 disabled:cursor-not-allowed disabled:opacity-60 dark:hover:bg-orange-500";

const secondaryButtonClass =
  "inline-flex items-center justify-center rounded-lg border border-zinc-200 bg-white px-3.5 py-2 text-[0.9231rem] font-medium text-zinc-700 transition hover:bg-zinc-50 focus:outline-none focus:ring-2 focus:ring-orange-500/40 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800";

type ProfileFieldErrors = { name?: string; email?: string };
type PasswordFieldErrors = {
  current_password?: string;
  password?: string;
  password_confirmation?: string;
};

function formatJoinedDate(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return "Unknown";
  }

  return date.toLocaleDateString("en-GB", {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

export default function ProfilePage() {
  const router = useRouter();
  const [profile, setProfile] = useState<Profile | null>(null);
  const [loadState, setLoadState] = useState<"loading" | "ready" | "error">("loading");
  const [loadError, setLoadError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);

  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [profileErrors, setProfileErrors] = useState<ProfileFieldErrors>({});
  const [profileError, setProfileError] = useState("");
  const [profileSuccess, setProfileSuccess] = useState("");
  const [savingProfile, setSavingProfile] = useState(false);

  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");
  const [showPasswords, setShowPasswords] = useState(false);
  const [passwordErrors, setPasswordErrors] = useState<PasswordFieldErrors>({});
  const [passwordError, setPasswordError] = useState("");
  const [passwordSuccess, setPasswordSuccess] = useState("");
  const [savingPassword, setSavingPassword] = useState(false);

  const fileInputRef = useRef<HTMLInputElement>(null);
  const [avatarFile, setAvatarFile] = useState<File | null>(null);
  const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
  const [avatarError, setAvatarError] = useState("");
  const [avatarSuccess, setAvatarSuccess] = useState("");
  const [uploadingAvatar, setUploadingAvatar] = useState(false);
  const [removingAvatar, setRemovingAvatar] = useState(false);

  useEffect(() => {
    let active = true;

    getProfile()
      .then((data) => {
        if (!active) return;
        setProfile(data);
        setName(data.name);
        setEmail(data.email);
        setLoadState("ready");
      })
      .catch((error: unknown) => {
        if (!active) return;

        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }

        setLoadError(
          error instanceof Error
            ? error.message
            : "Unable to load your profile. Please try again.",
        );
        setLoadState("error");
      });

    return () => {
      active = false;
    };
  }, [router, reloadKey]);

  useEffect(() => {
    return () => {
      if (avatarPreview) {
        URL.revokeObjectURL(avatarPreview);
      }
    };
  }, [avatarPreview]);

  function handleAvatarSelect(event: ChangeEvent<HTMLInputElement>) {
    const file = event.target.files?.[0];
    setAvatarError("");
    setAvatarSuccess("");

    if (!file) {
      return;
    }

    if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
      setAvatarError("Please choose a JPG, PNG or WebP image.");
      event.target.value = "";
      return;
    }

    if (file.size > 5 * 1024 * 1024) {
      setAvatarError("The image must be 5 MB or smaller.");
      event.target.value = "";
      return;
    }

    setAvatarFile(file);
    setAvatarPreview(URL.createObjectURL(file));
  }

  function handleAvatarCancel() {
    setAvatarFile(null);
    setAvatarPreview(null);
    setAvatarError("");

    if (fileInputRef.current) {
      fileInputRef.current.value = "";
    }
  }

  async function handleAvatarUpload() {
    if (!avatarFile) {
      return;
    }

    setAvatarError("");
    setAvatarSuccess("");
    setUploadingAvatar(true);

    try {
      const updated = await uploadAvatar(avatarFile);
      setProfile(updated);
      setAvatarFile(null);
      setAvatarPreview(null);

      if (fileInputRef.current) {
        fileInputRef.current.value = "";
      }

      setAvatarSuccess("Profile photo updated.");
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }
        setAvatarError(error.fieldErrors.avatar?.[0] ?? error.message);
      } else {
        setAvatarError(
          error instanceof Error
            ? error.message
            : "Unable to upload the photo. Please try again.",
        );
      }
    } finally {
      setUploadingAvatar(false);
    }
  }

  async function handleAvatarRemove() {
    setAvatarError("");
    setAvatarSuccess("");
    setRemovingAvatar(true);

    try {
      const updated = await removeAvatar();
      setProfile(updated);
      setAvatarSuccess("Profile photo removed.");
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }
        setAvatarError(error.message);
      } else {
        setAvatarError(
          error instanceof Error
            ? error.message
            : "Unable to remove the photo. Please try again.",
        );
      }
    } finally {
      setRemovingAvatar(false);
    }
  }

  async function handleProfileSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setProfileError("");
    setProfileSuccess("");

    const trimmedName = name.trim();
    const trimmedEmail = email.trim();
    const nextErrors: ProfileFieldErrors = {};

    if (!trimmedName) {
      nextErrors.name = "Please enter your name.";
    }
    if (!trimmedEmail) {
      nextErrors.email = "Please enter your email address.";
    } else if (!/^\S+@\S+\.\S+$/.test(trimmedEmail)) {
      nextErrors.email = "Please enter a valid email address.";
    }

    setProfileErrors(nextErrors);
    if (Object.keys(nextErrors).length > 0) {
      return;
    }

    setSavingProfile(true);
    try {
      const updated = await updateProfile({ name: trimmedName, email: trimmedEmail });
      setProfile(updated);
      setName(updated.name);
      setEmail(updated.email);
      setProfileSuccess("Your profile has been updated.");
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }

        const nextFieldErrors: ProfileFieldErrors = {
          name: error.fieldErrors.name?.[0],
          email: error.fieldErrors.email?.[0],
        };
        setProfileErrors(nextFieldErrors);

        if (!nextFieldErrors.name && !nextFieldErrors.email) {
          setProfileError(error.message);
        }
      } else {
        setProfileError(
          error instanceof Error
            ? error.message
            : "Unable to update your profile. Please try again.",
        );
      }
    } finally {
      setSavingProfile(false);
    }
  }

  async function handlePasswordSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPasswordError("");
    setPasswordSuccess("");

    const nextErrors: PasswordFieldErrors = {};

    if (!currentPassword) {
      nextErrors.current_password = "Please enter your current password.";
    }
    if (newPassword.length < 8) {
      nextErrors.password = "Password must be at least 8 characters long.";
    }
    if (newPassword !== confirmPassword) {
      nextErrors.password_confirmation = "Passwords do not match.";
    }

    setPasswordErrors(nextErrors);
    if (Object.keys(nextErrors).length > 0) {
      return;
    }

    setSavingPassword(true);
    try {
      const message = await updatePassword({
        current_password: currentPassword,
        password: newPassword,
        password_confirmation: confirmPassword,
      });
      setPasswordSuccess(message);
      setCurrentPassword("");
      setNewPassword("");
      setConfirmPassword("");
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }

        const nextFieldErrors: PasswordFieldErrors = {
          current_password: error.fieldErrors.current_password?.[0],
          password: error.fieldErrors.password?.[0],
          password_confirmation: error.fieldErrors.password_confirmation?.[0],
        };
        setPasswordErrors(nextFieldErrors);

        if (
          !nextFieldErrors.current_password &&
          !nextFieldErrors.password &&
          !nextFieldErrors.password_confirmation
        ) {
          setPasswordError(error.message);
        }
      } else {
        setPasswordError(
          error instanceof Error
            ? error.message
            : "Unable to update your password. Please try again.",
        );
      }
    } finally {
      setSavingPassword(false);
    }
  }

  if (loadState === "loading") {
    return (
      <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10 text-[1rem] text-zinc-500 dark:bg-zinc-950 dark:text-zinc-400">
        <div className="absolute right-4 top-4">
          <ThemeToggle />
        </div>
        <Logo />
        <p className="mt-8">Loading your profile...</p>
      </main>
    );
  }

  if (loadState !== "ready" || !profile) {
    return (
      <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f6f7f9] px-4 py-10 dark:bg-zinc-950">
        <div className="absolute right-4 top-4">
          <ThemeToggle />
        </div>
        <Logo />
        <div className={`${cardClass} mt-8 w-full max-w-[400px] p-8 text-center`}>
          <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-red-50 text-red-600 dark:bg-red-500/15 dark:text-red-400">
            <AlertIcon className="h-6 w-6" />
          </div>
          <h1 className="mt-5 text-[1.3846rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Unable to load your profile
          </h1>
          <p
            role="alert"
            className="mt-2 text-[1rem] leading-relaxed text-zinc-500 dark:text-zinc-400"
          >
            {loadError || "Please try again."}
          </p>
          <button
            type="button"
            onClick={() => {
              setLoadState("loading");
              setLoadError("");
              setReloadKey((value) => value + 1);
            }}
            className={`mt-6 w-full ${primaryButtonClass}`}
          >
            Try again
          </button>
          <Link
            href="/dashboard"
            className="mt-4 inline-flex items-center gap-1.5 text-[0.9231rem] font-medium text-zinc-500 transition hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200"
          >
            <ArrowLeftIcon className="h-3.5 w-3.5" />
            Back to dashboard
          </Link>
        </div>
      </main>
    );
  }

  const initials = profile.name
    .split(/\s+/)
    .map((part) => part[0] ?? "")
    .join("")
    .slice(0, 2)
    .toUpperCase();
  const roleLabel = profile.role === "super_admin" ? "Super Admin" : profile.role;
  const passwordInputType = showPasswords ? "text" : "password";

  return (
    <main className="min-h-screen bg-[#f6f7f9] px-4 py-8 dark:bg-zinc-950 sm:px-6">
      <div className="mx-auto w-full max-w-[760px]">
        <header className="flex flex-wrap items-center justify-between gap-3">
          <Logo />
          <div className="flex items-center gap-2">
            <ThemeToggle />
            <Link href="/dashboard" className={secondaryButtonClass}>
              <ArrowLeftIcon className="mr-1.5 h-3.5 w-3.5" />
              Back to dashboard
            </Link>
          </div>
        </header>

        <div className="mt-8">
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Profile
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Manage your personal information and account password.
          </p>
        </div>

        <section className={`${cardClass} mt-6 p-5 sm:p-6`}>
          <div className="flex flex-wrap items-center gap-4">
            {avatarPreview ? (
              <img
                src={avatarPreview}
                alt="Profile photo preview"
                className="h-16 w-16 shrink-0 rounded-full object-cover ring-2 ring-orange-500/60"
              />
            ) : profile.avatarUrl ? (
              <img
                src={profile.avatarUrl}
                alt={`${profile.name} profile photo`}
                className="h-16 w-16 shrink-0 rounded-full object-cover"
              />
            ) : (
              <div className="flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[1.3846rem] font-semibold text-orange-700 dark:bg-orange-500/20 dark:text-orange-300">
                {initials}
              </div>
            )}
            <div className="min-w-0 flex-1">
              <div className="flex flex-wrap items-center gap-2">
                <p className="truncate text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                  {profile.name}
                </p>
                <span className="inline-flex rounded-full border border-orange-200/70 bg-orange-50 px-2 py-0.5 text-[0.8462rem] font-medium text-orange-700 dark:border-orange-800 dark:bg-orange-500/15 dark:text-orange-300">
                  {roleLabel}
                </span>
              </div>
              <p className="truncate text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                {profile.email}
              </p>
              <p className="mt-0.5 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                Member since {formatJoinedDate(profile.createdAt)}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={() => fileInputRef.current?.click()}
                disabled={uploadingAvatar || removingAvatar}
                className={secondaryButtonClass}
              >
                <UploadIcon className="mr-1.5 h-4 w-4" />
                {profile.avatarUrl ? "Change photo" : "Upload photo"}
              </button>
              {profile.avatarUrl && !avatarPreview && (
                <button
                  type="button"
                  onClick={handleAvatarRemove}
                  disabled={uploadingAvatar || removingAvatar}
                  className="inline-flex items-center justify-center rounded-lg border border-zinc-200 bg-white px-3.5 py-2 text-[0.9231rem] font-medium text-red-600 transition hover:bg-red-50 focus:outline-none focus:ring-2 focus:ring-red-500/30 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-900 dark:text-red-400 dark:hover:bg-red-950/40"
                >
                  {removingAvatar ? "Removing..." : "Remove photo"}
                </button>
              )}
              <input
                ref={fileInputRef}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="hidden"
                onChange={handleAvatarSelect}
              />
            </div>
          </div>

          <p className="mt-3 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
            JPG, PNG or WebP, up to 5 MB. Photos are cropped to 512×512 and compressed to WebP.
          </p>

          {avatarPreview && avatarFile && (
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-orange-200 bg-orange-50/70 px-4 py-3 dark:border-orange-900/50 dark:bg-orange-500/10">
              <div className="min-w-0">
                <p className="text-[0.9231rem] font-medium text-orange-800 dark:text-orange-300">
                  Photo preview
                </p>
                <p className="truncate text-[0.8462rem] text-orange-700/80 dark:text-orange-200/80">
                  {avatarFile.name} · {(avatarFile.size / 1024).toFixed(0)} KB · not saved yet
                </p>
              </div>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  onClick={handleAvatarCancel}
                  disabled={uploadingAvatar}
                  className={secondaryButtonClass}
                >
                  Cancel
                </button>
                <button
                  type="button"
                  onClick={handleAvatarUpload}
                  disabled={uploadingAvatar}
                  className={`${primaryButtonClass} px-3.5 py-2 text-[0.9231rem]`}
                >
                  {uploadingAvatar ? "Uploading..." : "Save photo"}
                </button>
              </div>
            </div>
          )}

          {avatarError && (
            <div
              role="alert"
              className="mt-4 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300"
            >
              <AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{avatarError}</span>
            </div>
          )}

          {avatarSuccess && (
            <div
              role="status"
              className="mt-4 flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-[0.9231rem] text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300"
            >
              <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{avatarSuccess}</span>
            </div>
          )}
        </section>

        <form onSubmit={handleProfileSubmit} noValidate className={`${cardClass} mt-4 p-5 sm:p-6`}>
          <h2 className="text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
            Personal information
          </h2>
          <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            Update the name and email for your account.
          </p>

          <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="profile-name" className={labelClass}>
                Full name
              </label>
              <input
                id="profile-name"
                name="name"
                type="text"
                autoComplete="name"
                placeholder="Your full name"
                value={name}
                onChange={(event) => setName(event.target.value)}
                aria-invalid={Boolean(profileErrors.name)}
                aria-describedby={profileErrors.name ? "profile-name-error" : undefined}
                className={`${inputClass} ${profileErrors.name ? errorInputClass : ""}`}
              />
              <FieldError id="profile-name-error" message={profileErrors.name} />
            </div>

            <div>
              <label htmlFor="profile-email" className={labelClass}>
                Email address
              </label>
              <input
                id="profile-email"
                name="email"
                type="email"
                autoComplete="email"
                placeholder="you@company.com"
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                aria-invalid={Boolean(profileErrors.email)}
                aria-describedby={profileErrors.email ? "profile-email-error" : undefined}
                className={`${inputClass} ${profileErrors.email ? errorInputClass : ""}`}
              />
              <FieldError id="profile-email-error" message={profileErrors.email} />
            </div>
          </div>

          {profileError && (
            <div
              role="alert"
              className="mt-4 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300"
            >
              <AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{profileError}</span>
            </div>
          )}

          {profileSuccess && (
            <div
              role="status"
              className="mt-4 flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-[0.9231rem] text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300"
            >
              <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{profileSuccess}</span>
            </div>
          )}

          <div className="mt-5 flex justify-end">
            <button type="submit" disabled={savingProfile} className={primaryButtonClass}>
              {savingProfile ? "Saving..." : "Save changes"}
            </button>
          </div>
        </form>

        <form onSubmit={handlePasswordSubmit} noValidate className={`${cardClass} mt-4 p-5 sm:p-6`}>
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 className="text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                Change password
              </h2>
              <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Use at least 8 characters. Other devices will be signed out.
              </p>
            </div>
            <button
              type="button"
              onClick={() => setShowPasswords((value) => !value)}
              className="rounded-md px-2 py-1 text-[0.8462rem] font-medium text-zinc-500 transition hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100"
            >
              {showPasswords ? "Hide passwords" : "Show passwords"}
            </button>
          </div>

          <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <label htmlFor="current-password" className={labelClass}>
                Current password
              </label>
              <input
                id="current-password"
                name="current_password"
                type={passwordInputType}
                autoComplete="current-password"
                placeholder="Enter your current password"
                value={currentPassword}
                onChange={(event) => setCurrentPassword(event.target.value)}
                aria-invalid={Boolean(passwordErrors.current_password)}
                aria-describedby={
                  passwordErrors.current_password ? "current-password-error" : undefined
                }
                className={`${inputClass} ${
                  passwordErrors.current_password ? errorInputClass : ""
                }`}
              />
              <FieldError
                id="current-password-error"
                message={passwordErrors.current_password}
              />
            </div>

            <div>
              <label htmlFor="new-password" className={labelClass}>
                New password
              </label>
              <input
                id="new-password"
                name="password"
                type={passwordInputType}
                autoComplete="new-password"
                placeholder="At least 8 characters"
                value={newPassword}
                onChange={(event) => setNewPassword(event.target.value)}
                aria-invalid={Boolean(passwordErrors.password)}
                aria-describedby={passwordErrors.password ? "new-password-error" : undefined}
                className={`${inputClass} ${passwordErrors.password ? errorInputClass : ""}`}
              />
              <FieldError id="new-password-error" message={passwordErrors.password} />
            </div>

            <div>
              <label htmlFor="confirm-password" className={labelClass}>
                Confirm new password
              </label>
              <input
                id="confirm-password"
                name="password_confirmation"
                type={passwordInputType}
                autoComplete="new-password"
                placeholder="Repeat your new password"
                value={confirmPassword}
                onChange={(event) => setConfirmPassword(event.target.value)}
                aria-invalid={Boolean(passwordErrors.password_confirmation)}
                aria-describedby={
                  passwordErrors.password_confirmation
                    ? "confirm-password-error"
                    : undefined
                }
                className={`${inputClass} ${
                  passwordErrors.password_confirmation ? errorInputClass : ""
                }`}
              />
              <FieldError
                id="confirm-password-error"
                message={passwordErrors.password_confirmation}
              />
            </div>
          </div>

          {passwordError && (
            <div
              role="alert"
              className="mt-4 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 text-[0.9231rem] text-red-700 dark:border-red-900/60 dark:bg-red-950/50 dark:text-red-300"
            >
              <AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{passwordError}</span>
            </div>
          )}

          {passwordSuccess && (
            <div
              role="status"
              className="mt-4 flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-[0.9231rem] text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300"
            >
              <CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />
              <span>{passwordSuccess}</span>
            </div>
          )}

          <div className="mt-5 flex justify-end">
            <button type="submit" disabled={savingPassword} className={primaryButtonClass}>
              {savingPassword ? "Updating..." : "Update password"}
            </button>
          </div>
        </form>
      </div>
    </main>
  );
}
