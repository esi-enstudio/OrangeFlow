"use client";

import { useCallback, useEffect, useRef, useState, type ChangeEvent } from "react";
import Image from "next/image";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Label,
  SectionHeader,
  Skeleton,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  buttonClassName,
} from "@/components/ui";
import {
  EyeIcon,
  EyeOffIcon,
  FolderIcon,
  PlusIcon,
  SearchIcon,
  UploadIcon,
  UserIcon,
  UsersIcon,
  XIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  createAdminUser,
  deleteAdminUser,
  getAdminUsers,
  removeAdminUserAvatar,
  updateAdminUser,
  updateAdminUserStatus,
  uploadAdminUserAvatar,
  type AdminUser,
} from "@/lib/user-management";
import {
  getHouseOptions,
  getHouseRoles,
  type HouseOption,
  type HouseRole,
} from "@/lib/house-management";
import {
  filterAdminUsers,
  type UserStatusFilter,
} from "@/lib/user-filters";
import {
  createUserSchema,
  updateUserSchema,
  type CreateUserFormValues,
} from "@/lib/validation/user-schemas";

const emptyUserForm: CreateUserFormValues = {
  name: "",
  email: "",
  phone: "",
  password: "",
  password_confirmation: "",
};

function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;

  return (
    <p id={id} role="alert" className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400">
      {message}
    </p>
  );
}

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function formatCreatedAt(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";

  return new Intl.DateTimeFormat(undefined, { dateStyle: "medium" }).format(date);
}

function getInitials(name: string): string {
  const initials = name
    .trim()
    .split(/\s+/)
    .map((part) => part[0] ?? "")
    .join("")
    .slice(0, 2)
    .toUpperCase();

  return initials || "U";
}

function avatarErrorMessage(error: unknown): string {
  if (error instanceof AuthError) {
    return error.fieldErrors.avatar?.[0] ?? error.message;
  }

  return getErrorMessage(error, "Unable to upload the photo. Please try again.");
}

const userStatusFilters: ReadonlyArray<{ value: UserStatusFilter; label: string }> = [
  { value: "all", label: "All" },
  { value: "active", label: "Active" },
  { value: "inactive", label: "Inactive" },
];

export default function AdminUsersPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [userSearch, setUserSearch] = useState("");
  const [userStatusFilter, setUserStatusFilter] = useState<UserStatusFilter>("all");
  const [userHouseFilter, setUserHouseFilter] = useState("all");
  const [usersLoading, setUsersLoading] = useState(true);
  const [usersError, setUsersError] = useState("");
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [userFormError, setUserFormError] = useState("");
  const [createdUser, setCreatedUser] = useState<AdminUser | null>(null);
  const [editingUser, setEditingUser] = useState<AdminUser | null>(null);
  const [formModalOpen, setFormModalOpen] = useState(false);
  const [houseOptions, setHouseOptions] = useState<HouseOption[]>([]);
  const [houseRoles, setHouseRoles] = useState<HouseRole[]>([]);
  const [selectedHouseId, setSelectedHouseId] = useState("");
  const [selectedRoleId, setSelectedRoleId] = useState<number | null>(null);
  const [housesLoading, setHousesLoading] = useState(false);
  const [rolesLoading, setRolesLoading] = useState(false);
  const [assignmentError, setAssignmentError] = useState("");
  const [deletingUserId, setDeletingUserId] = useState<number | null>(null);
  const [statusConfirmUserId, setStatusConfirmUserId] = useState<number | null>(null);
  const [statusBusyUserId, setStatusBusyUserId] = useState<number | null>(null);
  const [busyUserId, setBusyUserId] = useState<number | null>(null);
  const [showPasswords, setShowPasswords] = useState(false);
  const avatarInputRef = useRef<HTMLInputElement>(null);
  const [avatarFile, setAvatarFile] = useState<File | null>(null);
  const [avatarPreview, setAvatarPreview] = useState<string | null>(null);
  const [avatarError, setAvatarError] = useState("");
  const [avatarBusy, setAvatarBusy] = useState(false);
  const [avatarInputKey, setAvatarInputKey] = useState(0);

  const form = useForm<CreateUserFormValues>({
    resolver: zodResolver(editingUser ? updateUserSchema : createUserSchema),
    defaultValues: emptyUserForm,
  });

  const refreshUsers = useCallback(async () => {
    setUsersLoading(true);
    setUsersError("");
    try {
      setUsers(await getAdminUsers());
    } catch (error) {
      setUsersError(getErrorMessage(error, "Unable to load user accounts."));
    } finally {
      setUsersLoading(false);
    }
  }, []);

  useEffect(() => {
    return () => {
      if (avatarPreview) {
        URL.revokeObjectURL(avatarPreview);
      }
    };
  }, [avatarPreview]);

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role !== "super_admin") {
          router.replace("/dashboard");
          return;
        }

        setUser(sessionUser);
        setAuthState("ready");
        void refreshUsers();
      })
      .catch((error: unknown) => {
        if (!active) return;
        if (error instanceof AuthError && error.status === 401) {
          router.replace("/login");
          return;
        }
        setPageError(getErrorMessage(error, "Unable to verify your session."));
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [refreshUsers, router]);

  const clearAlerts = () => {
    setPageError("");
    setPageSuccess("");
    setUserFormError("");
    setCreatedUser(null);
  };

  const clearAvatarSelection = () => {
    setAvatarFile(null);
    setAvatarPreview(null);
    setAvatarError("");
    setAvatarInputKey((key) => key + 1);
  };

  const applyUpdatedUser = (updated: AdminUser) => {
    setUsers((current) =>
      current
        .map((listedUser) => (listedUser.id === updated.id ? updated : listedUser))
        .sort((a, b) => a.name.localeCompare(b.name)),
    );
  };

  const loadHouses = useCallback(async () => {
    setHousesLoading(true);
    try {
      const houses = await getHouseOptions();
      setHouseOptions(houses.filter((house) => house.is_active));
    } catch {
      setHouseOptions([]);
      setAssignmentError("Unable to load Houses. You can assign a House later.");
    } finally {
      setHousesLoading(false);
    }
  }, []);

  const handleHouseChange = async (houseId: string) => {
    setSelectedHouseId(houseId);
    setSelectedRoleId(null);
    setHouseRoles([]);
    setAssignmentError("");

    if (houseId === "") return;

    setRolesLoading(true);
    try {
      const roles = await getHouseRoles(houseId);
      setHouseRoles(roles);
      const preferredRole =
        roles.find((role) => role.name.toLowerCase() === "member") ?? roles[0] ?? null;
      setSelectedRoleId(preferredRole?.id ?? null);
    } catch {
      setAssignmentError("Unable to load roles for this House.");
    } finally {
      setRolesLoading(false);
    }
  };

  const closeUserForm = useCallback(() => {
    if (form.formState.isSubmitting || avatarBusy) return;

    setFormModalOpen(false);
    setEditingUser(null);
    setAvatarFile(null);
    setAvatarPreview(null);
    setAvatarError("");
    setAvatarInputKey((key) => key + 1);
    setSelectedHouseId("");
    setSelectedRoleId(null);
    setHouseRoles([]);
    setAssignmentError("");
    setUserFormError("");
    form.clearErrors();
    form.reset(emptyUserForm);
  }, [avatarBusy, form]);

  const openCreateUser = () => {
    clearAlerts();
    setEditingUser(null);
    setDeletingUserId(null);
    setStatusConfirmUserId(null);
    clearAvatarSelection();
    setSelectedHouseId("");
    setSelectedRoleId(null);
    setHouseRoles([]);
    setAssignmentError("");
    void loadHouses();
    form.clearErrors();
    form.reset(emptyUserForm);
    setFormModalOpen(true);
  };

  const startEditingUser = (target: AdminUser) => {
    clearAlerts();
    clearAvatarSelection();
    setDeletingUserId(null);
    setStatusConfirmUserId(null);
    setEditingUser(target);
    form.clearErrors();
    form.reset({
      name: target.name,
      email: target.email,
      phone: target.phone ?? "",
      password: "",
      password_confirmation: "",
    });
    setFormModalOpen(true);
  };

  useEffect(() => {
    if (!formModalOpen) return;

    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") closeUserForm();
    };

    window.addEventListener("keydown", handleKeyDown);
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";

    return () => {
      window.removeEventListener("keydown", handleKeyDown);
      document.body.style.overflow = previousOverflow;
    };
  }, [closeUserForm, formModalOpen]);

  const handleAvatarSelect = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    setAvatarError("");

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
  };

  const handleRemoveAvatar = async () => {
    if (!editingUser || avatarBusy) {
      return;
    }

    const target = editingUser;
    setAvatarError("");
    setPageError("");
    setPageSuccess("");
    setAvatarBusy(true);

    try {
      const updated = await removeAdminUserAvatar(target.id);
      applyUpdatedUser(updated);
      setEditingUser(updated);
      clearAvatarSelection();
      setPageSuccess(`${updated.name}'s photo was removed.`);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setAvatarError(getErrorMessage(error, "Unable to remove the photo. Please try again."));
    } finally {
      setAvatarBusy(false);
    }
  };

  const handleSubmitUser = form.handleSubmit(async (values) => {
    const target = editingUser;
    clearAlerts();
    setAvatarError("");
    setAssignmentError("");
    form.clearErrors();

    if (target === null && selectedHouseId !== "" && selectedRoleId === null) {
      setAssignmentError(
        houseRoles.length === 0
          ? "This House has no roles. Create a role in House settings or leave the House blank."
          : "Choose a role for the selected House.",
      );
      return;
    }

    try {
      if (target) {
        let updated = await updateAdminUser(target.id, values);

        if (avatarFile) {
          try {
            updated = await uploadAdminUserAvatar(target.id, avatarFile);
          } catch (error) {
            if (error instanceof AuthError && error.status === 401) {
              router.replace("/login");
              return;
            }
            applyUpdatedUser(updated);
            setEditingUser(updated);
            form.reset({
              name: updated.name,
              email: updated.email,
              phone: updated.phone ?? "",
              password: "",
              password_confirmation: "",
            });
            setAvatarError(avatarErrorMessage(error));
            return;
          }
        }

        applyUpdatedUser(updated);
        setFormModalOpen(false);
        setEditingUser(null);
        clearAvatarSelection();
        setPageSuccess(`${updated.name} was updated.`);
        form.reset(emptyUserForm);
        return;
      }

      let created = await createAdminUser({
        ...values,
        house_id: selectedHouseId === "" ? undefined : selectedHouseId,
        role_id: selectedRoleId ?? undefined,
      });

      if (avatarFile) {
        try {
          created = await uploadAdminUserAvatar(created.id, avatarFile);
        } catch (error) {
          if (error instanceof AuthError && error.status === 401) {
            router.replace("/login");
            return;
          }
          setUsers((current) =>
            [...current, created].sort((a, b) => a.name.localeCompare(b.name)),
          );
          setCreatedUser(created);
          setEditingUser(created);
          form.reset({
            name: created.name,
            email: created.email,
            phone: created.phone ?? "",
            password: "",
            password_confirmation: "",
          });
          setPageSuccess(`${created.name} was created.`);
          setAvatarError(`The account was created, but the photo was not uploaded. ${avatarErrorMessage(error)}`);
          return;
        }
      }

      setUsers((current) =>
        [...current, created].sort((a, b) => a.name.localeCompare(b.name)),
      );
      setCreatedUser(created);
      setFormModalOpen(false);
      setEditingUser(null);
      setSelectedHouseId("");
      setSelectedRoleId(null);
      setHouseRoles([]);
      setPageSuccess(`${created.name} was created.`);
      clearAvatarSelection();
      form.reset(emptyUserForm);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      if (error instanceof AuthError) {
        for (const field of [
          "name",
          "email",
          "phone",
          "password",
          "password_confirmation",
        ] as const) {
          const message = error.fieldErrors[field]?.[0];
          if (message) {
            form.setError(field, { type: "server", message });
          }
        }
        const assignmentMessage =
          error.fieldErrors.house_id?.[0] ?? error.fieldErrors.role_id?.[0];
        if (assignmentMessage) {
          setAssignmentError(assignmentMessage);
        }
      }
      setUserFormError(
        getErrorMessage(
          error,
          target ? "Unable to update this user." : "Unable to create this user.",
        ),
      );
    }
  });

  const handleStatusChange = async (target: AdminUser, isActive: boolean) => {
    clearAlerts();
    setStatusBusyUserId(target.id);

    try {
      const updated = await updateAdminUserStatus(target.id, isActive);
      applyUpdatedUser(updated);
      if (editingUser?.id === updated.id) {
        setEditingUser(updated);
      }
      setStatusConfirmUserId(null);
      setPageSuccess(`${updated.name} was ${updated.isActive ? "activated" : "deactivated"}.`);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setStatusConfirmUserId(null);
      setPageError(getErrorMessage(error, "Unable to update this user's status."));
    } finally {
      setStatusBusyUserId(null);
    }
  };

  const handleDeleteUser = async (target: AdminUser) => {
    clearAlerts();
    setStatusConfirmUserId(null);
    setBusyUserId(target.id);

    try {
      await deleteAdminUser(target.id);
      setUsers((current) => current.filter((listedUser) => listedUser.id !== target.id));
      if (editingUser?.id === target.id) {
        setFormModalOpen(false);
        setEditingUser(null);
        clearAvatarSelection();
        form.reset(emptyUserForm);
      }
      setDeletingUserId(null);
      setPageSuccess(`${target.name} was deleted.`);
    } catch (error) {
      if (error instanceof AuthError && error.status === 401) {
        router.replace("/login");
        return;
      }
      setDeletingUserId(null);
      setPageError(getErrorMessage(error, "Unable to delete this user."));
    } finally {
      setBusyUserId(null);
    }
  };

  if (authState === "checking") return <SessionCheckingScreen />;

  if (authState === "error" || !user) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
        <Card className="w-full max-w-[420px] p-6 text-center">
          <Logo />
          <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
            {pageError || "Unable to verify your session."}
          </p>
          <Button
            variant="secondary"
            type="button"
            onClick={() => window.location.reload()}
            className="mt-4"
          >
            Try again
          </Button>
        </Card>
      </main>
    );
  }

  const errors = form.formState.errors;
  const actionsDisabled =
    busyUserId !== null ||
    statusBusyUserId !== null ||
    avatarBusy ||
    form.formState.isSubmitting;
  const filteredUsers = filterAdminUsers(users, {
    search: userSearch,
    status: userStatusFilter,
    houseId: userHouseFilter,
  });
  const userStatusCounts = {
    all: users.length,
    active: users.filter((listedUser) => listedUser.isActive).length,
    inactive: users.filter((listedUser) => !listedUser.isActive).length,
  };
  const houseFilterOptions = Array.from(
    new Map(
      users.flatMap((listedUser) => listedUser.houses.map((house) => [house.id, house])),
    ).values(),
  ).sort((first, second) =>
    first.name.localeCompare(second.name, undefined, { sensitivity: "base" }),
  );
  const hasUserFilters =
    userSearch.trim().length > 0 ||
    userStatusFilter !== "all" ||
    userHouseFilter !== "all";
  const clearUserFilters = () => {
    setUserSearch("");
    setUserStatusFilter("all");
    setUserHouseFilter("all");
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Users"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Users
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              Create, edit, activate or deactivate, and remove user accounts and review which Houses each account can access.
            </p>
          </div>
          <Button type="button" size="small" onClick={openCreateUser}>
            <PlusIcon className="h-4 w-4" aria-hidden="true" />
            Create user
          </Button>
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && (
            <Alert variant="success">
              {pageSuccess}{" "}
              {createdUser && createdUser.houses.length === 0 && (
                <Link
                  href="/admin/houses"
                  className="font-semibold underline underline-offset-2 hover:text-emerald-800 dark:hover:text-emerald-200"
                >
                  Assign {createdUser.name} to a House
                </Link>
              )}
            </Alert>
          )}
        </div>

          <Card className="min-w-0 overflow-hidden">
            <SectionHeader
              icon={<UsersIcon className="h-4 w-4" />}
              title="Users"
              description="Only standard user accounts are listed here. Super-admin accounts are managed from the server."
              action={
                <Link
                  href="/admin/houses"
                  className={buttonClassName({ variant: "secondary", size: "compact" })}
                >
                  <FolderIcon className="h-3.5 w-3.5" aria-hidden="true" />
                  Manage Houses
                </Link>
              }
            />
            {usersError ? (
              <div className="space-y-3 p-5">
                <Alert variant="error">{usersError}</Alert>
                <Button variant="secondary" size="small" onClick={() => void refreshUsers()}>
                  Try again
                </Button>
              </div>
            ) : usersLoading ? (
              <div className="space-y-3 p-5" role="status" aria-label="Loading users">
                {[0, 1, 2].map((row) => (
                  <div key={row} className="flex items-center justify-between gap-4">
                    <div className="min-w-0 flex-1 space-y-1.5">
                      <Skeleton className="h-4 w-36" />
                      <Skeleton className="h-3.5 w-52 max-w-full" />
                    </div>
                    <Skeleton className="h-6 w-20 rounded-full" />
                  </div>
                ))}
              </div>
            ) : users.length === 0 ? (
              <div className="p-5">
                <div className="space-y-3">
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No users have been created yet. Use the Create user button to add the first account.
                  </p>
                  <Button type="button" size="small" onClick={openCreateUser}>
                    <PlusIcon className="h-4 w-4" aria-hidden="true" />
                    Create user
                  </Button>
                </div>
              </div>
            ) : (
              <div className="p-5">
                <div className="-mx-5 -mt-5 mb-5 space-y-4 border-b border-zinc-100 p-5 dark:border-zinc-800">
                  <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_minmax(220px,0.55fr)]">
                    <div className="group relative min-w-0">
                      <SearchIcon
                        aria-hidden="true"
                        className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 transition-colors group-focus-within:text-orange-600 dark:text-zinc-500 dark:group-focus-within:text-orange-400"
                      />
                      <Input
                        type="search"
                        value={userSearch}
                        onChange={(event) => setUserSearch(event.currentTarget.value)}
                        placeholder="Search users by name, email or phone"
                        aria-label="Search users by name, email or phone"
                        autoComplete="off"
                        spellCheck={false}
                        className="pl-9"
                      />
                    </div>
                    <div>
                      <select
                        id="user-house-filter"
                        aria-label="Filter users by House"
                        value={userHouseFilter}
                        onChange={(event) => setUserHouseFilter(event.currentTarget.value)}
                        className="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"
                      >
                        <option value="all">All Houses</option>
                        {houseFilterOptions.map((house) => (
                          <option key={house.id} value={house.id}>
                            {house.name}
                          </option>
                        ))}
                      </select>
                    </div>
                  </div>
                  <div className="flex flex-wrap items-center justify-between gap-3">
                    <div
                      className="flex flex-wrap gap-1.5"
                      role="group"
                      aria-label="Filter users by status"
                    >
                      {userStatusFilters.map((filter) => {
                        const active = userStatusFilter === filter.value;
                        return (
                          <button
                            key={filter.value}
                            type="button"
                            aria-pressed={active}
                            onClick={() => setUserStatusFilter(filter.value)}
                            className={`rounded-md border px-2 py-1 text-[0.8462rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                              active
                                ? "border-orange-300 bg-orange-50 text-orange-700 dark:border-orange-700 dark:bg-orange-500/10 dark:text-orange-200"
                                : "border-zinc-200 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800"
                            }`}
                          >
                            {filter.label} ({userStatusCounts[filter.value]})
                          </button>
                        );
                      })}
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                      <p
                        role="status"
                        aria-live="polite"
                        className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                      >
                        Showing {filteredUsers.length} of {users.length}{" "}
                        {users.length === 1 ? "user" : "users"}
                      </p>
                      {hasUserFilters && (
                        <Button
                          variant="secondary"
                          size="compact"
                          onClick={clearUserFilters}
                        >
                          Clear filters
                        </Button>
                      )}
                    </div>
                  </div>
                </div>
                <Table className="whitespace-nowrap">
                  <TableHeader>
                    <TableRow>
                      <TableHead className="w-14">SL</TableHead>
                      <TableHead>Name</TableHead>
                      <TableHead>Email</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead>Houses</TableHead>
                      <TableHead>Created</TableHead>
                      <TableHead className="text-right">Actions</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {filteredUsers.length === 0 ? (
                      <TableRow>
                        <TableCell
                          colSpan={7}
                          className="py-12 text-center text-[0.9231rem] text-zinc-500 dark:text-zinc-400"
                        >
                          <p>No users match your search or filters.</p>
                          <Button
                            variant="secondary"
                            size="compact"
                            onClick={clearUserFilters}
                            className="mt-2"
                          >
                            Clear filters
                          </Button>
                        </TableCell>
                      </TableRow>
                    ) : filteredUsers.map((listedUser, index) => (
                      <TableRow key={listedUser.id}>
                        <TableCell className="text-[0.9231rem] tabular-nums text-zinc-500 dark:text-zinc-400">
                          {index + 1}
                        </TableCell>
                        <TableCell>
                          <div className="flex min-w-0 items-center gap-2.5">
                            {listedUser.avatarUrl ? (
                              <Image
                                src={listedUser.avatarUrl}
                                alt=""
                                width={36}
                                height={36}
                                unoptimized
                                loading="lazy"
                                decoding="async"
                                className="h-9 w-9 shrink-0 rounded-full object-cover ring-1 ring-zinc-200 dark:ring-zinc-700"
                              />
                            ) : (
                              <span
                                aria-hidden="true"
                                className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[0.8462rem] font-semibold text-orange-700 ring-1 ring-orange-200 dark:bg-orange-500/20 dark:text-orange-300 dark:ring-orange-900/60"
                              >
                                {getInitials(listedUser.name)}
                              </span>
                            )}
                            <div className="min-w-0">
                              <p className="truncate font-medium text-zinc-900 dark:text-zinc-100">
                                {listedUser.name}
                              </p>
                              {listedUser.phone && (
                                <p className="truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                  {listedUser.phone}
                                </p>
                              )}
                            </div>
                          </div>
                        </TableCell>
                        <TableCell>
                          <span className="text-[0.9231rem]">
                            {listedUser.email}
                          </span>
                        </TableCell>
                        <TableCell className="whitespace-nowrap">
                          <Badge variant={listedUser.isActive ? "green" : "orange"}>
                            {listedUser.isActive ? "Active" : "Inactive"}
                          </Badge>
                        </TableCell>
                        <TableCell>
                          {listedUser.houses.length === 0 ? (
                            <span className="text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                              Not assigned
                            </span>
                          ) : (
                            <div className="flex flex-nowrap gap-1.5">
                              {listedUser.houses.map((house) => (
                                <Badge
                                  key={house.id}
                                  variant="blue"
                                  className="max-w-[220px] truncate"
                                  title={house.name}
                                >
                                  {house.name}
                                </Badge>
                              ))}
                            </div>
                          )}
                        </TableCell>
                        <TableCell className="whitespace-nowrap text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                          {formatCreatedAt(listedUser.createdAt)}
                        </TableCell>
                        <TableCell className="whitespace-nowrap">
                          {statusConfirmUserId === listedUser.id ? (
                            <div
                              className="flex flex-nowrap items-center justify-end gap-1.5"
                              role="group"
                              aria-label={`Confirm deactivating ${listedUser.name}`}
                            >
                              <span className="text-[0.8462rem] text-orange-600 dark:text-orange-400">
                                Deactivate user?
                              </span>
                              <Button
                                variant="danger"
                                size="compact"
                                onClick={() => void handleStatusChange(listedUser, false)}
                                disabled={statusBusyUserId === listedUser.id}
                              >
                                {statusBusyUserId === listedUser.id
                                  ? "Updating…"
                                  : "Deactivate"}
                              </Button>
                              <Button
                                variant="secondary"
                                size="compact"
                                onClick={() => setStatusConfirmUserId(null)}
                                disabled={statusBusyUserId === listedUser.id}
                              >
                                Cancel
                              </Button>
                            </div>
                          ) : deletingUserId === listedUser.id ? (
                            <div
                              className="flex flex-nowrap items-center justify-end gap-1.5"
                              role="group"
                              aria-label={`Confirm deleting ${listedUser.name}`}
                            >
                              <span className="text-[0.8462rem] text-red-600 dark:text-red-400">
                                Delete user?
                              </span>
                              <Button
                                variant="danger"
                                size="compact"
                                onClick={() => void handleDeleteUser(listedUser)}
                                disabled={busyUserId === listedUser.id}
                              >
                                {busyUserId === listedUser.id ? "Deleting…" : "Delete"}
                              </Button>
                              <Button
                                variant="secondary"
                                size="compact"
                                onClick={() => setDeletingUserId(null)}
                                disabled={busyUserId === listedUser.id}
                              >
                                Cancel
                              </Button>
                            </div>
                          ) : (
                            <div className="flex flex-nowrap items-center justify-end gap-1.5">
                              {listedUser.isActive ? (
                                <Button
                                  variant="secondary"
                                  size="compact"
                                  onClick={() => {
                                    clearAlerts();
                                    setDeletingUserId(null);
                                    setStatusConfirmUserId(listedUser.id);
                                  }}
                                  disabled={actionsDisabled}
                                >
                                  Deactivate
                                </Button>
                              ) : (
                                <Button
                                  variant="secondary"
                                  size="compact"
                                  onClick={() => void handleStatusChange(listedUser, true)}
                                  disabled={actionsDisabled}
                                >
                                  Activate
                                </Button>
                              )}
                              <Button
                                variant="secondary"
                                size="compact"
                                onClick={() => startEditingUser(listedUser)}
                                disabled={actionsDisabled}
                              >
                                Edit
                              </Button>
                              <Button
                                variant="danger"
                                size="compact"
                                onClick={() => {
                                  clearAlerts();
                                  setStatusConfirmUserId(null);
                                  setDeletingUserId(listedUser.id);
                                }}
                                disabled={actionsDisabled}
                              >
                                Delete
                              </Button>
                            </div>
                          )}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            )}
          </Card>

        {formModalOpen && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
            <button
              type="button"
              aria-label="Close user form"
              className="absolute inset-0 bg-zinc-950/45 backdrop-blur-sm"
              onClick={closeUserForm}
            />
            <Card role="dialog" aria-modal="true" aria-label={editingUser ? `Edit ${editingUser.name}` : "Create user"} className="relative max-h-[calc(100vh-2rem)] w-full max-w-[560px] overflow-y-auto shadow-xl">
              <SectionHeader
                icon={<UserIcon className="h-4 w-4" />}
                title={editingUser ? "Edit user" : "Create user"}
                description={
                  editingUser
                    ? `Update ${editingUser.name}'s account details or set a new password.`
                    : "Add an account that can be assigned to one or more Houses."
                }
                action={
                  <Button
                    type="button"
                    variant="secondary"
                    size="compact"
                    onClick={closeUserForm}
                    aria-label="Close user form"
                  >
                    <XIcon className="h-4 w-4" aria-hidden="true" />
                  </Button>
                }
              />
              <form onSubmit={handleSubmitUser} className="space-y-4 p-5" noValidate>
                {userFormError && <Alert variant="error">{userFormError}</Alert>}
                <div>
                  <p
                    id="user-avatar-label"
                    className="text-[0.9231rem] font-medium text-zinc-700 dark:text-zinc-300"
                  >
                    Profile photo
                  </p>
                  <div className="mt-2 flex flex-wrap items-center gap-3">
                    {avatarPreview ? (
                      <Image
                        src={avatarPreview}
                        alt="Selected profile photo preview"
                        width={64}
                        height={64}
                        unoptimized
                        className="h-16 w-16 shrink-0 rounded-full object-cover ring-2 ring-orange-500/60"
                      />
                    ) : editingUser?.avatarUrl ? (
                      <Image
                        src={editingUser.avatarUrl}
                        alt={`${editingUser.name} profile photo`}
                        width={64}
                        height={64}
                        unoptimized
                        loading="lazy"
                        decoding="async"
                        className="h-16 w-16 shrink-0 rounded-full object-cover ring-1 ring-zinc-200 dark:ring-zinc-700"
                      />
                    ) : (
                      <span
                        aria-hidden="true"
                        className="flex h-16 w-16 shrink-0 items-center justify-center rounded-full bg-orange-100 text-[1.1538rem] font-semibold text-orange-700 ring-1 ring-orange-200 dark:bg-orange-500/20 dark:text-orange-300 dark:ring-orange-900/60"
                      >
                        {getInitials(editingUser?.name ?? "New user")}
                      </span>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                      <Button
                        type="button"
                        variant="secondary"
                        size="small"
                        onClick={() => avatarInputRef.current?.click()}
                        disabled={form.formState.isSubmitting || avatarBusy}
                        aria-describedby="user-avatar-hint"
                      >
                        <UploadIcon className="mr-1.5 h-4 w-4" aria-hidden="true" />
                        {avatarFile || editingUser?.avatarUrl ? "Change photo" : "Upload photo"}
                      </Button>
                      {avatarFile && (
                        <Button
                          type="button"
                          variant="secondary"
                          size="small"
                          onClick={clearAvatarSelection}
                          disabled={form.formState.isSubmitting || avatarBusy}
                        >
                          Cancel photo
                        </Button>
                      )}
                      {editingUser?.avatarUrl && !avatarFile && (
                        <Button
                          type="button"
                          variant="danger"
                          size="small"
                          onClick={() => void handleRemoveAvatar()}
                          disabled={form.formState.isSubmitting || avatarBusy}
                        >
                          {avatarBusy ? "Removing…" : "Remove photo"}
                        </Button>
                      )}
                    </div>
                    <input
                      key={avatarInputKey}
                      ref={avatarInputRef}
                      id="user-avatar-input"
                      type="file"
                      accept="image/jpeg,image/png,image/webp"
                      className="hidden"
                      onChange={handleAvatarSelect}
                      aria-labelledby="user-avatar-label"
                    />
                  </div>
                  <p
                    id="user-avatar-hint"
                    className="mt-2 text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                  >
                    JPG, PNG or WebP, up to 5 MB. Photos are cropped to 512×512 when saved.{" "}
                    {editingUser
                      ? "Uploaded when you save changes."
                      : "Uploaded after the account is created."}
                  </p>
                  {avatarFile && (
                    <p className="mt-1 truncate text-[0.8462rem] text-zinc-400 dark:text-zinc-500">
                      {avatarFile.name} · {(avatarFile.size / 1024).toFixed(0)} KB
                    </p>
                  )}
                  {avatarError && (
                    <p
                      role="alert"
                      className="mt-1.5 text-[0.8462rem] text-red-600 dark:text-red-400"
                    >
                      {avatarError}
                    </p>
                  )}
                </div>
                <Label className="block">
                  Name
                  <Input
                    id="new-user-name"
                    type="text"
                    autoFocus
                    autoComplete="off"
                    placeholder="Enter full name"
                    maxLength={255}
                    invalid={Boolean(errors.name)}
                    aria-describedby={errors.name ? "new-user-name-error" : undefined}
                    className="mt-1.5"
                    {...form.register("name")}
                  />
                  <FieldError id="new-user-name-error" message={errors.name?.message} />
                </Label>
                <Label className="block">
                  Email
                  <Input
                    id="new-user-email"
                    type="email"
                    autoComplete="off"
                    spellCheck={false}
                    placeholder="name@example.com"
                    maxLength={255}
                    invalid={Boolean(errors.email)}
                    aria-describedby={errors.email ? "new-user-email-error" : undefined}
                    className="mt-1.5"
                    {...form.register("email")}
                  />
                  <FieldError id="new-user-email-error" message={errors.email?.message} />
                </Label>
                <Label className="block">
                  Phone
                  <Input
                    id="new-user-phone"
                    type="number"
                    autoComplete="off"
                    inputMode="numeric"
                    min={0}
                    step={1}
                    maxLength={30}
                    placeholder="Enter phone number"
                    invalid={Boolean(errors.phone)}
                    aria-describedby={errors.phone ? "new-user-phone-error" : undefined}
                    className="mt-1.5"
                    {...form.register("phone")}
                  />
                  <FieldError id="new-user-phone-error" message={errors.phone?.message} />
                </Label>
                <Label className="block">
                  Password
                  <div className="relative mt-1.5">
                    <Input
                      id="new-user-password"
                      type={showPasswords ? "text" : "password"}
                      autoComplete="new-password"
                      placeholder={editingUser ? "Enter new password (optional)" : "Enter temporary password"}
                      maxLength={255}
                      invalid={Boolean(errors.password)}
                      aria-describedby={
                        errors.password
                          ? "new-user-password-error"
                          : "new-user-password-hint"
                      }
                      className="pr-10"
                      {...form.register("password")}
                    />
                    <button
                      type="button"
                      onClick={() => setShowPasswords((value) => !value)}
                      aria-label={showPasswords ? "Hide passwords" : "Show passwords"}
                      aria-pressed={showPasswords}
                      className="absolute right-2 top-1/2 -translate-y-1/2 rounded-md p-1.5 text-zinc-400 transition hover:bg-zinc-100 hover:text-zinc-600 dark:hover:bg-zinc-800 dark:hover:text-zinc-300"
                    >
                      {showPasswords ? (
                        <EyeOffIcon className="h-4 w-4" />
                      ) : (
                        <EyeIcon className="h-4 w-4" />
                      )}
                    </button>
                  </div>
                  <span
                    id="new-user-password-hint"
                    className="mt-1.5 block text-[0.8462rem] font-normal text-zinc-500 dark:text-zinc-400"
                  >
                    {editingUser
                      ? "Leave both password fields blank to keep the current password. Otherwise use at least 8 characters with letters and numbers."
                      : "Use at least 8 characters with letters and numbers. Share the temporary password securely."}
                  </span>
                  <FieldError id="new-user-password-error" message={errors.password?.message} />
                </Label>
                <Label className="block">
                  Confirm password
                  <Input
                    id="new-user-password-confirmation"
                    type={showPasswords ? "text" : "password"}
                    autoComplete="new-password"
                    placeholder="Re-enter password"
                    maxLength={255}
                    invalid={Boolean(errors.password_confirmation)}
                    aria-describedby={
                      errors.password_confirmation
                        ? "new-user-password-confirmation-error"
                        : undefined
                    }
                    className="mt-1.5"
                    {...form.register("password_confirmation")}
                  />
                  <FieldError
                    id="new-user-password-confirmation-error"
                    message={errors.password_confirmation?.message}
                  />
                </Label>
                {!editingUser && (
                  <fieldset className="space-y-3 rounded-xl border border-zinc-200 p-3.5 dark:border-zinc-800">
                    <legend className="px-1 text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                      House access (optional)
                    </legend>
                    <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                      Assign a House and role now, or leave this blank and assign access later from House settings.
                    </p>
                    <div className="grid gap-4 sm:grid-cols-2">
                      <div>
                        <Label htmlFor="new-user-house">House</Label>
                        <select
                          id="new-user-house"
                          value={selectedHouseId}
                          disabled={housesLoading || form.formState.isSubmitting}
                          onChange={(event) => void handleHouseChange(event.target.value)}
                          className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:disabled:bg-zinc-800"
                        >
                          <option value="">
                            {housesLoading ? "Loading Houses…" : "No House assignment"}
                          </option>
                          {houseOptions.map((house) => (
                            <option key={house.id} value={house.id}>
                              {house.name}
                            </option>
                          ))}
                        </select>
                      </div>
                      <div>
                        <Label htmlFor="new-user-role">Role</Label>
                        <select
                          id="new-user-role"
                          value={selectedRoleId ?? ""}
                          disabled={
                            selectedHouseId === "" ||
                            rolesLoading ||
                            houseRoles.length === 0 ||
                            form.formState.isSubmitting
                          }
                          onChange={(event) =>
                            setSelectedRoleId(
                              event.target.value === "" ? null : Number(event.target.value),
                            )
                          }
                          className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:disabled:bg-zinc-800"
                        >
                          <option value="">
                            {rolesLoading
                              ? "Loading roles…"
                              : selectedHouseId === ""
                                ? "Select a House first"
                                : houseRoles.length === 0
                                  ? "No roles"
                                  : "Choose a role"}
                          </option>
                          {houseRoles.map((role) => (
                            <option key={role.id} value={role.id}>
                              {role.name}
                            </option>
                          ))}
                        </select>
                      </div>
                    </div>
                    {selectedHouseId !== "" && !rolesLoading && houseRoles.length === 0 && (
                      <p className="text-[0.8462rem] text-orange-600 dark:text-orange-400">
                        This House has no roles yet. Create a role in House settings or leave the House blank.
                      </p>
                    )}
                    {assignmentError && (
                      <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                        {assignmentError}
                      </p>
                    )}
                  </fieldset>
                )}
                <div className="flex flex-wrap gap-2 pt-2">
                  <Button
                    type="submit"
                    disabled={form.formState.isSubmitting || avatarBusy}
                    className="w-full sm:w-auto"
                  >
                    {editingUser ? null : (
                      <PlusIcon className="h-4 w-4" aria-hidden="true" />
                    )}
                    {form.formState.isSubmitting
                      ? editingUser
                        ? "Saving…"
                        : "Creating…"
                      : editingUser
                        ? "Save changes"
                        : "Create user"}
                  </Button>
                  {editingUser && (
                    <Button
                      type="button"
                      variant="secondary"
                      onClick={closeUserForm}
                      disabled={form.formState.isSubmitting || avatarBusy}
                      className="w-full sm:w-auto"
                    >
                      Cancel
                    </Button>
                  )}
                </div>
              </form>
            </Card>
          </div>
        )}
      </div>
    </WorkspaceLayout>
  );
}
