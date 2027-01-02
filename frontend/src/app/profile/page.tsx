"use client";

import { useEffect, useRef, useState, type ChangeEvent } from "react";
import Image from "next/image";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { Logo } from "@/components/logo";
import { ThemeToggle } from "@/components/theme-toggle";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Label,
  Skeleton,
  buttonClassName,
  cardClassName,
} from "@/components/ui";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  AuthError,
  peekSessionUser,
  updateSessionCache,
  type AuthUser,
} from "@/lib/auth";
import {
  profilePasswordSchema,
  profileSchema,
  type ProfileFormValues,
  type ProfilePasswordFormValues,
} from "@/lib/validation/auth-schemas";
import {
  getProfile,
  removeAvatar,
  updatePassword,
  updateProfile,
  uploadAvatar,
  type Profile,
} from "@/lib/profile";
import {
  AlertIcon,
  ArrowLeftIcon,
  CheckCircleIcon,
  LockIcon,
  UploadIcon,
  UserIcon,
} from "@/components/icons";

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
  const profileForm = useForm<ProfileFormValues>({
    resolver: zodResolver(profileSchema),
    defaultValues: { name: "", email: "", phone: "" },
    mode: "onChange",
  });
  const resetProfileForm = profileForm.reset;
  const passwordForm = useForm<ProfilePasswordFormValues>({
    resolver: zodResolver(profilePasswordSchema),
    defaultValues: {
      current_password: "",
      password: "",
      password_confirmation: "",
    },
  });
  const [cachedUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [profile, setProfile] = useState<Profile | null>(null);
  const [loadState, setLoadState] = useState<"loading" | "ready" | "error">("loading");
  const [loadError, setLoadError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);

  const [profileError, setProfileError] = useState("");
  const [profileSuccess, setProfileSuccess] = useState("");

  const [showPasswords, setShowPasswords] = useState(false);
  const [passwordError, setPasswordError] = useState("");
  const [passwordSuccess, setPasswordSuccess] = useState("");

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
        resetProfileForm({
          name: data.name,
          email: data.email,
          phone: data.phone ?? "",
        });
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
  }, [resetProfileForm, router, reloadKey]);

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
      updateSessionCache({ avatarUrl: updated.avatarUrl });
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
      updateSessionCache({ avatarUrl: updated.avatarUrl });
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

  const handleProfileSubmit = profileForm.handleSubmit(async (values) => {
    setProfileError("");
    setProfileSuccess("");

    try {
      const updated = await updateProfile(values);
      setProfile(updated);
      updateSessionCache({ name: updated.name, email: updated.email });
      profileForm.reset({
        name: updated.name,
        email: updated.email,
        phone: updated.phone ?? "",
      });
      setProfileSuccess("Your profile has been updated.");
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }

        const nameError = error.fieldErrors.name?.[0];
        const emailError = error.fieldErrors.email?.[0];
        const phoneError = error.fieldErrors.phone?.[0];
        if (nameError) profileForm.setError("name", { message: nameError });
        if (emailError) profileForm.setError("email", { message: emailError });
        if (phoneError) profileForm.setError("phone", { message: phoneError });

        if (!nameError && !emailError && !phoneError) {
          setProfileError(error.message);
        }
      } else {
        setProfileError(
          error instanceof Error
            ? error.message
            : "Unable to update your profile. Please try again.",
        );
      }
    }
  });

  const handlePasswordSubmit = passwordForm.handleSubmit(async (values) => {
    setPasswordError("");
    setPasswordSuccess("");

    try {
      const message = await updatePassword(values);
      setPasswordSuccess(message);
      passwordForm.reset();
    } catch (error) {
      if (error instanceof AuthError) {
        if (error.status === 401) {
          router.replace("/login");
          return;
        }

        const currentPasswordError = error.fieldErrors.current_password?.[0];
        const passwordValidationError = error.fieldErrors.password?.[0];
        const confirmationError = error.fieldErrors.password_confirmation?.[0];
        if (currentPasswordError) {
          passwordForm.setError("current_password", {
            message: currentPasswordError,
          });
        }
        if (passwordValidationError) {
          passwordForm.setError("password", { message: passwordValidationError });
        }
        if (confirmationError) {
          passwordForm.setError("password_confirmation", {
            message: confirmationError,
          });
        }

        if (
          !currentPasswordError &&
          !passwordValidationError &&
          !confirmationError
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
    }
  });

  if (loadState === "loading") {
    if (cachedUser) {
      return (
        <WorkspaceLayout
          user={cachedUser}
          activeNav="Profile"
          onActiveNavChange={() => router.push("/dashboard")}
        >
          <div
            className="mx-auto w-full max-w-[860px]"
            role="status"
            aria-label="Loading your profile"
          >
            <Skeleton className="h-8 w-32" />
            <Skeleton className="mt-2 h-4 w-64 max-w-full" />

            <Card className="mt-6 p-5 sm:p-6">
              <div className="flex items-center gap-4">
                <Skeleton className="h-20 w-20 shrink-0 rounded-full" />
                <div className="space-y-2">
                  <Skeleton className="h-5 w-40" />
                  <Skeleton className="h-4 w-52" />
                  <Skeleton className="h-3.5 w-36" />
                </div>
              </div>
              <Skeleton className="mt-5 h-4 w-72 max-w-full" />
            </Card>

            <Card className="mt-4 p-5 sm:p-6">
              <Skeleton className="h-5 w-44" />
              <Skeleton className="mt-2 h-4 w-64 max-w-full" />
              <div className="mt-5 grid gap-4 sm:grid-cols-2">
                <Skeleton className="h-11 w-full rounded-lg" />
                <Skeleton className="h-11 w-full rounded-lg" />
              </div>
              <div className="mt-5 flex justify-end">
                <Skeleton className="h-9 w-28 rounded-lg" />
              </div>
            </Card>
          </div>
        </WorkspaceLayout>
      );
    }

    return (
      <main className="relative flex min-h-screen flex-col items-center justify-center bg-[#f5f6f8] px-4 py-10 text-[1rem] text-zinc-500 dark:bg-zinc-950 dark:text-zinc-400">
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
        <Card className="mt-8 w-full max-w-[400px] p-8 text-center">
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
          <Button
            type="button"
            onClick={() => {
              setLoadState("loading");
              setLoadError("");
              setReloadKey((value) => value + 1);
            }}
            className="mt-6 w-full"
          >
            Try again
          </Button>
          <Link
            href="/dashboard"
            className={`${buttonClassName({ variant: "secondary", size: "small" })} mt-4`}
          >
            <ArrowLeftIcon className="h-3.5 w-3.5" />
            Back to dashboard
          </Link>
        </Card>
      </main>
    );
  }

  const initials = profile.name
    .split(/\s+/)
    .map((part) => part[0] ?? "")
    .join("")
    .slice(0, 2)
    .toUpperCase();
  const roleLabel =
    profile.role === "super_admin"
      ? "Super Admin"
      : profile.roles.length > 0
        ? profile.roles
            .map((role) => role.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase()))
            .join(", ")
        : profile.role.replaceAll("_", " ").replace(/^\w/, (letter) => letter.toUpperCase());
  const passwordInputType = showPasswords ? "text" : "password";
  const workspaceUser: AuthUser = {
    id: profile.id,
    name: profile.name,
    email: profile.email,
    role: profile.role,
    roles: profile.roles,
    avatarUrl: profile.avatarUrl,
    loginOtpEnabled: cachedUser?.loginOtpEnabled ?? false,
  };

  return (
    <WorkspaceLayout
      user={workspaceUser}
      activeNav="Profile"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[860px]">
        <div className="mb-6">
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Profile
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Manage your personal information and account password.
          </p>
        </div>

        <Card className="relative overflow-hidden p-5 sm:p-6">
          <div
            aria-hidden="true"
            className="pointer-events-none absolute inset-x-0 top-0 h-20 bg-gradient-to-r from-orange-500/10 via-amber-100/40 to-transparent dark:from-orange-500/15 dark:via-orange-500/5"
          />
          <div className="relative flex flex-wrap items-center gap-4">
            {avatarPreview ? (
              <Image
                src={avatarPreview}
                alt="Profile photo preview"
                width={80}
                height={80}
                unoptimized
                className="h-20 w-20 shrink-0 rounded-full object-cover ring-2 ring-orange-500/60"
              />
            ) : profile.avatarUrl ? (
              <Image
                src={profile.avatarUrl}
                alt={`${profile.name} profile photo`}
                width={80}
                height={80}
                unoptimized
                loading="lazy"
                decoding="async"
                className="h-20 w-20 shrink-0 rounded-full object-cover ring-1 ring-zinc-200 dark:ring-zinc-700"
              />
            ) : (
              <div className="flex h-20 w-20 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[1.5385rem] font-semibold text-orange-700 ring-1 ring-orange-200 dark:bg-orange-500/20 dark:text-orange-300 dark:ring-orange-900/60">
                {initials}
              </div>
            )}
            <div className="min-w-0 flex-1">
              <div className="flex flex-wrap items-center gap-2">
                <p className="truncate text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                  {profile.name}
                </p>
                <Badge>
                  {roleLabel}
                </Badge>
              </div>
              <p className="truncate text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                {profile.email}
              </p>
              <p className="mt-0.5 text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                Member since {formatJoinedDate(profile.createdAt)}
              </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <Button
                variant="secondary"
                size="small"
                type="button"
                onClick={() => fileInputRef.current?.click()}
                disabled={uploadingAvatar || removingAvatar}
              >
                <UploadIcon className="mr-1.5 h-4 w-4" />
                {profile.avatarUrl ? "Change photo" : "Upload photo"}
              </Button>
              {profile.avatarUrl && !avatarPreview && (
                <Button
                  variant="danger"
                  size="small"
                  type="button"
                  onClick={handleAvatarRemove}
                  disabled={uploadingAvatar || removingAvatar}
                >
                  {removingAvatar ? "Removing..." : "Remove photo"}
                </Button>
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
                <Button
                  variant="secondary"
                  size="small"
                  type="button"
                  onClick={handleAvatarCancel}
                  disabled={uploadingAvatar}
                >
                  Cancel
                </Button>
                <Button
                  size="small"
                  type="button"
                  onClick={handleAvatarUpload}
                  disabled={uploadingAvatar}
                >
                  {uploadingAvatar ? "Uploading..." : "Save photo"}
                </Button>
              </div>
            </div>
          )}

          {avatarError && (
            <Alert
              variant="error"
              className="mt-4"
              icon={<AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {avatarError}
            </Alert>
          )}

          {avatarSuccess && (
            <Alert
              variant="success"
              className="mt-4"
              icon={<CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {avatarSuccess}
            </Alert>
          )}
        </Card>

        <form
          onSubmit={handleProfileSubmit}
          noValidate
          className={`${cardClassName} mt-4 p-5 sm:p-6`}
        >
          <div className="flex items-start gap-3">
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
              <UserIcon className="h-4 w-4" />
            </span>
            <div>
              <h2 className="text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                Personal information
              </h2>
              <p className="mt-0.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                Update the name, email and phone number for your account.
              </p>
            </div>
          </div>

          <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <div>
              <Label htmlFor="profile-name">
                Full name
              </Label>
              <Input
                id="profile-name"
                type="text"
                autoComplete="name"
                placeholder="Your full name"
                invalid={Boolean(profileForm.formState.errors.name)}
                aria-describedby={
                  profileForm.formState.errors.name ? "profile-name-error" : undefined
                }
                {...profileForm.register("name")}
              />
              <FieldError
                id="profile-name-error"
                message={profileForm.formState.errors.name?.message}
              />
            </div>

            <div>
              <Label htmlFor="profile-email">
                Email address
              </Label>
              <Input
                id="profile-email"
                type="email"
                autoComplete="email"
                placeholder="you@company.com"
                invalid={Boolean(profileForm.formState.errors.email)}
                aria-describedby={
                  profileForm.formState.errors.email ? "profile-email-error" : undefined
                }
                {...profileForm.register("email")}
              />
              <FieldError
                id="profile-email-error"
                message={profileForm.formState.errors.email?.message}
              />
            </div>

            <div>
              <Label htmlFor="profile-phone">
                Phone number
              </Label>
              <Input
                id="profile-phone"
                type="number"
                inputMode="numeric"
                autoComplete="tel"
                max={99999999999}
                required
                step={1}
                placeholder="017XXXXXXXX"
                invalid={Boolean(profileForm.formState.errors.phone)}
                aria-describedby={
                  profileForm.formState.errors.phone
                    ? "profile-phone-help profile-phone-error"
                    : "profile-phone-help"
                }
                {...profileForm.register("phone", {
                  onChange: (event: ChangeEvent<HTMLInputElement>) => {
                    const value = event.currentTarget.value.slice(0, 11);
                    event.currentTarget.value = value;
                    profileForm.setValue("phone", value, {
                      shouldDirty: true,
                      shouldValidate: true,
                    });
                  },
                })}
              />
              <FieldError
                id="profile-phone-error"
                message={profileForm.formState.errors.phone?.message}
              />
              <p
                id="profile-phone-help"
                className="mt-1.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400"
              >
                Enter exactly 11 digits starting with 01. This number can also be used to sign in.
              </p>
            </div>
          </div>

          {profileError && (
            <Alert
              variant="error"
              className="mt-4"
              icon={<AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {profileError}
            </Alert>
          )}

          {profileSuccess && (
            <Alert
              variant="success"
              className="mt-4"
              icon={<CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {profileSuccess}
            </Alert>
          )}

          <div className="mt-5 flex justify-end">
            <Button type="submit" disabled={profileForm.formState.isSubmitting}>
              {profileForm.formState.isSubmitting ? "Saving..." : "Save changes"}
            </Button>
          </div>
        </form>

        <form
          onSubmit={handlePasswordSubmit}
          noValidate
          className={`${cardClassName} mt-4 p-5 sm:p-6`}
        >
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div className="flex items-start gap-3">
              <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-orange-50 text-orange-600 dark:bg-orange-500/15 dark:text-orange-400">
                <LockIcon className="h-4 w-4" />
              </span>
              <div>
                <h2 className="text-[1.1538rem] font-semibold text-zinc-900 dark:text-zinc-100">
                  Change password
                </h2>
                <p className="mt-0.5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                  Use at least 12 characters with letters and numbers. Other devices will be signed out.
                </p>
              </div>
            </div>
            <Button
              variant="ghost"
              size="compact"
              type="button"
              onClick={() => setShowPasswords((value) => !value)}
            >
              {showPasswords ? "Hide passwords" : "Show passwords"}
            </Button>
          </div>

          <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Label htmlFor="current-password">
                Current password
              </Label>
              <Input
                id="current-password"
                type={passwordInputType}
                autoComplete="current-password"
                placeholder="Enter your current password"
                invalid={Boolean(
                  passwordForm.formState.errors.current_password,
                )}
                aria-describedby={
                  passwordForm.formState.errors.current_password
                    ? "current-password-error"
                    : undefined
                }
                {...passwordForm.register("current_password")}
              />
              <FieldError
                id="current-password-error"
                message={passwordForm.formState.errors.current_password?.message}
              />
            </div>

            <div>
              <Label htmlFor="new-password">
                New password
              </Label>
              <Input
                id="new-password"
                type={passwordInputType}
                autoComplete="new-password"
                placeholder="At least 12 characters"
                invalid={Boolean(passwordForm.formState.errors.password)}
                aria-describedby={
                  passwordForm.formState.errors.password ? "new-password-error" : undefined
                }
                {...passwordForm.register("password")}
              />
              <FieldError
                id="new-password-error"
                message={passwordForm.formState.errors.password?.message}
              />
            </div>

            <div>
              <Label htmlFor="confirm-password">
                Confirm new password
              </Label>
              <Input
                id="confirm-password"
                type={passwordInputType}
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
                {...passwordForm.register("password_confirmation")}
              />
              <FieldError
                id="confirm-password-error"
                message={
                  passwordForm.formState.errors.password_confirmation?.message
                }
              />
            </div>
          </div>

          {passwordError && (
            <Alert
              variant="error"
              className="mt-4"
              icon={<AlertIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {passwordError}
            </Alert>
          )}

          {passwordSuccess && (
            <Alert
              variant="success"
              className="mt-4"
              icon={<CheckCircleIcon className="mt-0.5 h-4 w-4 shrink-0" />}
            >
              {passwordSuccess}
            </Alert>
          )}

          <div className="mt-5 flex justify-end">
            <Button type="submit" disabled={passwordForm.formState.isSubmitting}>
              {passwordForm.formState.isSubmitting ? "Updating..." : "Update password"}
            </Button>
          </div>
        </form>
      </div>
    </WorkspaceLayout>
  );
}
