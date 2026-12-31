"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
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
  Spinner,
  buttonClassName,
} from "@/components/ui";
import {
  FolderIcon,
  LockIcon,
  PlusIcon,
  SearchIcon,
  SlidersIcon,
  UsersIcon,
} from "@/components/icons";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";
import {
  assignHouseMember,
  deleteHouseRole,
  deletePermission,
  getAdminHouses,
  getHouseMembers,
  getHouseRoles,
  getPermissions,
  removeHouseMember,
  saveHouse,
  saveHouseRole,
  savePermission,
  syncMemberAccess,
  type House,
  type HouseInput,
  type HouseMember,
  type HousePermission,
  type HouseRole,
} from "@/lib/house-management";
import { getAdminUsers, type AdminUser } from "@/lib/user-management";

type HouseDraft = {
  cluster: string;
  region: string;
  wh_region: string;
  code: string;
  name: string;
  district: string;
  email: string;
  address: string;
  lifting_date: string;
  latitude: string;
  longitude: string;
  bts_id: string;
  is_active: boolean;
};
type MemberAccessDraft = { roleIds: number[]; permissionIds: number[] };
type FieldErrors = Record<string, string[]>;
type HouseStatusFilter = "all" | "active" | "inactive";

const houseStatusFilters: ReadonlyArray<{ value: HouseStatusFilter; label: string }> = [
  { value: "all", label: "All" },
  { value: "active", label: "Active" },
  { value: "inactive", label: "Inactive" },
];

const emptyHouseDraft: HouseDraft = {
  cluster: "",
  region: "",
  wh_region: "",
  code: "",
  name: "",
  district: "",
  email: "",
  address: "",
  lifting_date: "",
  latitude: "",
  longitude: "",
  bts_id: "",
  is_active: true,
};

const houseFields: ReadonlyArray<{
  key: keyof Omit<HouseDraft, "is_active">;
  label: string;
  type?: string;
  step?: string;
  inputMode?: "decimal";
  maxLength?: number;
}> = [
  { key: "code", label: "House code", maxLength: 255 },
  { key: "name", label: "House name", maxLength: 255 },
  { key: "cluster", label: "Cluster", maxLength: 255 },
  { key: "region", label: "Region", maxLength: 255 },
  { key: "wh_region", label: "Warehouse region", maxLength: 255 },
  { key: "district", label: "District", maxLength: 255 },
  { key: "email", label: "Email", type: "email", maxLength: 255 },
  { key: "address", label: "Address", maxLength: 5000 },
  { key: "lifting_date", label: "Lifting date", type: "date" },
  {
    key: "latitude",
    label: "Latitude",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  {
    key: "longitude",
    label: "Longitude",
    type: "number",
    step: "any",
    inputMode: "decimal",
  },
  { key: "bts_id", label: "BTS ID", maxLength: 255 },
];

const selectClassName =
  "mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 disabled:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:disabled:bg-zinc-800";

function getErrorMessage(error: unknown, fallback: string): string {
  return error instanceof Error ? error.message : fallback;
}

function houseDraft(house?: House): HouseDraft {
  if (!house) return { ...emptyHouseDraft };

  return {
    cluster: house.cluster ?? "",
    region: house.region ?? "",
    wh_region: house.wh_region ?? "",
    code: house.code,
    name: house.name,
    district: house.district ?? "",
    email: house.email ?? "",
    address: house.address ?? "",
    lifting_date: house.lifting_date ?? "",
    latitude: house.latitude ?? "",
    longitude: house.longitude ?? "",
    bts_id: house.bts_id ?? "",
    is_active: house.is_active,
  };
}

function houseInput(draft: HouseDraft): HouseInput {
  return {
    ...draft,
    cluster: draft.cluster || null,
    region: draft.region || null,
    wh_region: draft.wh_region || null,
    district: draft.district || null,
    email: draft.email || null,
    address: draft.address || null,
    lifting_date: draft.lifting_date || null,
    latitude: draft.latitude || null,
    longitude: draft.longitude || null,
    bts_id: draft.bts_id || null,
  };
}

export default function AdminHousesPage() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [houses, setHouses] = useState<House[]>([]);
  const [houseSearch, setHouseSearch] = useState("");
  const [houseStatusFilter, setHouseStatusFilter] = useState<HouseStatusFilter>("all");
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [adminUsers, setAdminUsers] = useState<AdminUser[]>([]);
  const [members, setMembers] = useState<HouseMember[]>([]);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [selectedHouseId, setSelectedHouseId] = useState("");
  const [draft, setDraft] = useState<HouseDraft>({ ...emptyHouseDraft });
  const [editingHouseId, setEditingHouseId] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [hasLoadedData, setHasLoadedData] = useState(false);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [confirming, setConfirming] = useState<string | null>(null);
  const [houseFieldErrors, setHouseFieldErrors] = useState<FieldErrors>({});
  const [memberFieldErrors, setMemberFieldErrors] = useState<FieldErrors>({});
  const [roleFieldErrors, setRoleFieldErrors] = useState<FieldErrors>({});
  const [permissionFieldErrors, setPermissionFieldErrors] = useState<FieldErrors>({});
  const [newMemberId, setNewMemberId] = useState("");
  const [memberDrafts, setMemberDrafts] = useState<Record<number, MemberAccessDraft>>({});
  const [newRoleName, setNewRoleName] = useState("");
  const [newRolePermissionIds, setNewRolePermissionIds] = useState<number[]>([]);
  const [editingRoleId, setEditingRoleId] = useState<number | null>(null);
  const [editingRoleName, setEditingRoleName] = useState("");
  const [editingRolePermissionIds, setEditingRolePermissionIds] = useState<number[]>([]);
  const [newPermissionName, setNewPermissionName] = useState("");
  const [permissionDrafts, setPermissionDrafts] = useState<Record<number, string>>({});

  const buildMemberDrafts = useCallback(
    (
      houseMembers: HouseMember[],
      houseRoles: HouseRole[],
      permissionList: HousePermission[],
    ): Record<number, MemberAccessDraft> =>
      Object.fromEntries(
        houseMembers.map((member) => [
          member.id,
          {
            roleIds: houseRoles
              .filter((role) => member.roles.includes(role.name))
              .map((role) => role.id),
            permissionIds: permissionList
              .filter((permission) => member.permissions.includes(permission.name))
              .map((permission) => permission.id),
          },
        ]),
      ),
    [],
  );

  const refreshHouseDetails = useCallback(
    async (houseId: string) => {
      const [houseMembers, houseRoles] = await Promise.all([
        getHouseMembers(houseId),
        getHouseRoles(houseId),
      ]);
      setMembers(houseMembers);
      setRoles(houseRoles);
      setMemberDrafts(buildMemberDrafts(houseMembers, houseRoles, permissions));
      setConfirming(null);
      setNewMemberId("");
    },
    [buildMemberDrafts, permissions],
  );

  const refreshData = useCallback(
    async (preferredHouseId?: string) => {
      setLoading(true);
      setPageError("");
      try {
        const [houseList, permissionList, userList] = await Promise.all([
          getAdminHouses(),
          getPermissions(),
          getAdminUsers(),
        ]);
        setHouses(houseList);
        setPermissions(permissionList);
        setAdminUsers(userList);
        setPermissionDrafts(
          Object.fromEntries(permissionList.map((permission) => [permission.id, permission.name])),
        );
        const nextHouseId =
          preferredHouseId && houseList.some((house) => house.id === preferredHouseId)
            ? preferredHouseId
            : houseList[0]?.id ?? "";
        setSelectedHouseId(nextHouseId);
        const selectedHouse = houseList.find((house) => house.id === nextHouseId);
        setDraft(houseDraft(selectedHouse));
        setEditingHouseId(selectedHouse?.id ?? null);
        setNewMemberId("");
        setConfirming(null);
        if (nextHouseId) {
          const [houseMembers, houseRoles] = await Promise.all([
            getHouseMembers(nextHouseId),
            getHouseRoles(nextHouseId),
          ]);
          setMembers(houseMembers);
          setRoles(houseRoles);
          setMemberDrafts(buildMemberDrafts(houseMembers, houseRoles, permissionList));
        } else {
          setMembers([]);
          setRoles([]);
          setMemberDrafts({});
        }
      } catch (error) {
        setPageError(getErrorMessage(error, "Unable to load House administration data."));
      } finally {
        setLoading(false);
        setHasLoadedData(true);
      }
    },
    [buildMemberDrafts],
  );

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
        void refreshData();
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
  }, [refreshData, router]);

  const selectHouse = (houseId: string) => {
    setSelectedHouseId(houseId);
    setPageSuccess("");
    setPageError("");
    setHouseFieldErrors({});
    setMemberFieldErrors({});
    setRoleFieldErrors({});
    setPermissionFieldErrors({});
    setConfirming(null);
    setNewMemberId("");
    const selected = houses.find((house) => house.id === houseId);
    setDraft(houseDraft(selected));
    setEditingHouseId(selected?.id ?? null);
    setMembers([]);
    setRoles([]);
    setMemberDrafts({});
    if (houseId) {
      setLoading(true);
      refreshHouseDetails(houseId)
        .catch((error: unknown) => {
          setPageError(getErrorMessage(error, "Unable to load this House."));
          setSelectedHouseId("");
          setEditingHouseId(null);
        })
        .finally(() => setLoading(false));
    }
  };

  const handleCreateHouseMode = () => {
    setEditingHouseId(null);
    setSelectedHouseId("");
    setDraft({ ...emptyHouseDraft });
    setMembers([]);
    setRoles([]);
    setMemberDrafts({});
    setNewMemberId("");
    setConfirming(null);
    setHouseFieldErrors({});
    setMemberFieldErrors({});
    setRoleFieldErrors({});
    setPermissionFieldErrors({});
    setPageError("");
    setPageSuccess("");
  };

  const handleHouseSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setHouseFieldErrors({});
    try {
      const house = await saveHouse(houseInput(draft), editingHouseId ?? undefined);
      setPageSuccess(editingHouseId ? "House details updated." : "House created.");
      await refreshData(house.id);
    } catch (error) {
      if (error instanceof AuthError) setHouseFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to save this House."));
    } finally {
      setSaving(false);
    }
  };

  const handleAddMember = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!selectedHouseId || saving || loading) return;
    const memberId = Number(newMemberId);
    if (!Number.isSafeInteger(memberId) || memberId <= 0) {
      setMemberFieldErrors({ user_id: ["Select a user to assign to this House."] });
      return;
    }
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setMemberFieldErrors({});
    try {
      await assignHouseMember(selectedHouseId, memberId);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("User assigned to this House.");
    } catch (error) {
      if (error instanceof AuthError) setMemberFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to assign this user."));
    } finally {
      setSaving(false);
    }
  };

  const handleRemoveMember = async (memberId: number) => {
    if (!selectedHouseId || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await removeHouseMember(selectedHouseId, memberId);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House membership removed.");
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to remove this membership."));
      setConfirming(null);
    } finally {
      setSaving(false);
    }
  };

  const handleMemberAccess = async (member: HouseMember) => {
    if (!selectedHouseId || saving) return;
    const access = memberDrafts[member.id];
    if (!access?.roleIds.length) {
      setPageError("Each House member must keep at least one role.");
      return;
    }
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await syncMemberAccess(
        selectedHouseId,
        member.id,
        access.roleIds,
        access.permissionIds,
      );
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess(`Access updated for ${member.name}.`);
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to update member access."));
    } finally {
      setSaving(false);
    }
  };

  const handleCreateRole = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!selectedHouseId || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setRoleFieldErrors({});
    try {
      await saveHouseRole(selectedHouseId, {
        name: newRoleName.trim(),
        permission_ids: newRolePermissionIds,
      });
      setNewRoleName("");
      setNewRolePermissionIds([]);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House role created.");
    } catch (error) {
      if (error instanceof AuthError) setRoleFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to create this role."));
    } finally {
      setSaving(false);
    }
  };

  const handleSaveRole = async (roleId: number) => {
    if (!selectedHouseId || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setRoleFieldErrors({});
    try {
      await saveHouseRole(
        selectedHouseId,
        {
          name: editingRoleName.trim(),
          permission_ids: editingRolePermissionIds,
        },
        roleId,
      );
      setEditingRoleId(null);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House role updated.");
    } catch (error) {
      if (error instanceof AuthError) setRoleFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to update this role."));
    } finally {
      setSaving(false);
    }
  };

  const handleDeleteRole = async (roleId: number) => {
    if (!selectedHouseId || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await deleteHouseRole(selectedHouseId, roleId);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House role deleted.");
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to delete this role."));
      setConfirming(null);
    } finally {
      setSaving(false);
    }
  };

  const handleCreatePermission = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setPermissionFieldErrors({});
    try {
      await savePermission(newPermissionName.trim());
      setNewPermissionName("");
      await refreshData(selectedHouseId);
      setPageSuccess("Permission created.");
    } catch (error) {
      if (error instanceof AuthError) setPermissionFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to create this permission."));
    } finally {
      setSaving(false);
    }
  };

  const handleSavePermission = async (permissionId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setPermissionFieldErrors({});
    try {
      await savePermission(
        (permissionDrafts[permissionId] ?? "").trim(),
        permissionId,
      );
      await refreshData(selectedHouseId);
      setPageSuccess("Permission updated.");
    } catch (error) {
      if (error instanceof AuthError) setPermissionFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to update this permission."));
    } finally {
      setSaving(false);
    }
  };

  const handleDeletePermission = async (permissionId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await deletePermission(permissionId);
      await refreshData(selectedHouseId);
      setPageSuccess("Permission deleted.");
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to delete this permission."));
      setConfirming(null);
    } finally {
      setSaving(false);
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

  const initialLoading = loading && !hasLoadedData;
  const selectedHouse = houses.find((house) => house.id === selectedHouseId) ?? null;
  const memberIds = new Set(members.map((member) => member.id));
  const availableUsers = adminUsers.filter((adminUser) => !memberIds.has(adminUser.id));
  const normalizedHouseSearch = houseSearch.trim().toLocaleLowerCase();
  const filteredHouses = houses.filter((house) => {
    if (houseStatusFilter === "active" && !house.is_active) return false;
    if (houseStatusFilter === "inactive" && house.is_active) return false;
    if (!normalizedHouseSearch) return true;

    return `${house.name} ${house.code}`.toLocaleLowerCase().includes(normalizedHouseSearch);
  });
  const houseCounts = {
    all: houses.length,
    active: houses.filter((house) => house.is_active).length,
    inactive: houses.filter((house) => !house.is_active).length,
  };
  const hasHouseFilters = normalizedHouseSearch.length > 0 || houseStatusFilter !== "all";
  const clearHouseFilters = () => {
    setHouseSearch("");
    setHouseStatusFilter("all");
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Houses"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Houses
          </h1>
          <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
            Manage House details, member access, roles, and the shared permission catalog.
          </p>
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
        </div>

        {loading && hasLoadedData && (
          <div
            className="flex items-center gap-2 text-[0.9231rem] text-zinc-500 dark:text-zinc-400"
            role="status"
            aria-live="polite"
          >
            <Spinner className="h-4 w-4" />
            Loading House data…
          </div>
        )}

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<FolderIcon className="h-4 w-4" />}
            title="House details"
            description="Create a House or select one to update its business details."
          />
          {initialLoading ? (
            <div
              className="grid gap-5 p-5 lg:grid-cols-[250px_minmax(0,1fr)]"
              role="status"
              aria-label="Loading Houses"
            >
              <div className="space-y-2">
                <Skeleton className="h-10 w-full" />
                {[0, 1, 2].map((row) => (
                  <div
                    key={row}
                    className="space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800"
                  >
                    <div className="flex items-center justify-between gap-3">
                      <Skeleton className="h-4 w-28" />
                      <Skeleton className="h-5 w-14 rounded-full" />
                    </div>
                    <Skeleton className="h-3.5 w-20" />
                  </div>
                ))}
              </div>
              <div className="grid content-start gap-3 sm:grid-cols-2">
                {[0, 1, 2, 3, 4, 5].map((field) => (
                  <div key={field} className="space-y-1.5">
                    <Skeleton className="h-4 w-24" />
                    <Skeleton className="h-10 w-full" />
                  </div>
                ))}
                <Skeleton className="h-9 w-28 sm:col-span-2" />
              </div>
            </div>
          ) : (
          <div className="grid gap-5 p-5 lg:grid-cols-[250px_minmax(0,1fr)]">
            <div className="min-w-0 space-y-2">
              <Button
                variant={editingHouseId === null ? "primary" : "secondary"}
                className="w-full justify-start"
                aria-pressed={editingHouseId === null}
                onClick={handleCreateHouseMode}
              >
                <PlusIcon className="h-4 w-4" aria-hidden="true" />
                Create House
              </Button>
              {houses.length === 0 && !loading ? (
                <p className="rounded-lg border border-dashed border-zinc-200 px-3 py-4 text-[0.9231rem] text-zinc-500 dark:border-zinc-700 dark:text-zinc-400">
                  No Houses have been created yet.
                </p>
              ) : houses.length > 0 ? (
                <>
                  <div className="relative">
                    <SearchIcon
                      aria-hidden="true"
                      className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 dark:text-zinc-500"
                    />
                    <Input
                      type="search"
                      value={houseSearch}
                      onChange={(event) => setHouseSearch(event.currentTarget.value)}
                      placeholder="Search name or code…"
                      aria-label="Search Houses by name or code"
                      autoComplete="off"
                      spellCheck={false}
                      className="pl-9"
                    />
                  </div>
                  <div
                    className="flex flex-wrap gap-1.5"
                    role="group"
                    aria-label="Filter Houses by status"
                  >
                    {houseStatusFilters.map((filter) => {
                      const active = houseStatusFilter === filter.value;
                      return (
                        <button
                          key={filter.value}
                          type="button"
                          aria-pressed={active}
                          onClick={() => setHouseStatusFilter(filter.value)}
                          className={`rounded-md border px-2 py-1 text-[0.8462rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                            active
                              ? "border-orange-300 bg-orange-50 text-orange-700 dark:border-orange-700 dark:bg-orange-500/10 dark:text-orange-200"
                              : "border-zinc-200 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800"
                          }`}
                        >
                          {filter.label} ({houseCounts[filter.value]})
                        </button>
                      );
                    })}
                  </div>
                  <p
                    role="status"
                    aria-live="polite"
                    className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                  >
                    {hasHouseFilters
                      ? `Showing ${filteredHouses.length} of ${houses.length} Houses`
                      : `${houses.length} ${houses.length === 1 ? "House" : "Houses"}`}
                  </p>
                  {filteredHouses.length === 0 ? (
                    <div className="rounded-lg border border-dashed border-zinc-200 px-3 py-4 text-[0.9231rem] dark:border-zinc-700">
                      <p className="text-zinc-500 dark:text-zinc-400">
                        No Houses match your search or filter.
                      </p>
                      <Button
                        variant="secondary"
                        size="compact"
                        onClick={clearHouseFilters}
                        className="mt-2"
                      >
                        Clear filters
                      </Button>
                    </div>
                  ) : (
                    <div
                      className="max-h-[420px] space-y-1.5 overflow-y-auto pr-1"
                      role="group"
                      aria-label="Houses"
                    >
                      {filteredHouses.map((house) => {
                        const active = selectedHouseId === house.id && editingHouseId !== null;
                        return (
                          <button
                            key={house.id}
                            type="button"
                            onClick={() => selectHouse(house.id)}
                            aria-pressed={active}
                            className={`w-full rounded-lg border px-3 py-2 text-left transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                              active
                                ? "border-orange-300 bg-orange-50 text-orange-800 dark:border-orange-700 dark:bg-orange-500/10 dark:text-orange-200"
                                : "border-zinc-200 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
                            }`}
                          >
                            <span className="flex items-center justify-between gap-2">
                              <span className="block min-w-0 truncate text-[1rem] font-medium">
                                {house.name}
                              </span>
                              <Badge variant={house.is_active ? "green" : "orange"}>
                                {house.is_active ? "Active" : "Inactive"}
                              </Badge>
                            </span>
                            <span className="mt-0.5 block truncate text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                              {house.code}
                            </span>
                          </button>
                        );
                      })}
                    </div>
                  )}
                </>
              ) : null}
            </div>

            <form onSubmit={handleHouseSubmit} className="min-w-0 space-y-4">
              <div className="grid gap-3 sm:grid-cols-2">
                {houseFields.map(({ key, label, type = "text", step, inputMode, maxLength }) => (
                  <Label key={key} className={key === "address" ? "sm:col-span-2" : ""}>
                    {label}
                    <Input
                      type={type}
                      step={step}
                      inputMode={inputMode}
                      name={key}
                      maxLength={maxLength}
                      autoComplete="off"
                      spellCheck={key === "email" ? false : undefined}
                      required={key === "code" || key === "name"}
                      value={draft[key]}
                      onChange={(event) => {
                        const value = event.currentTarget.value;
                        setDraft((current) => ({ ...current, [key]: value }));
                      }}
                      invalid={Boolean(houseFieldErrors[key]?.length)}
                      className="mt-1.5"
                    />
                    {houseFieldErrors[key]?.[0] && (
                      <span
                        role="alert"
                        className="mt-1 block text-[0.8462rem] font-normal text-red-600 dark:text-red-400"
                      >
                        {houseFieldErrors[key][0]}
                      </span>
                    )}
                  </Label>
                ))}
              </div>
              <div className="flex flex-col items-start gap-4">
                <label className="inline-flex cursor-pointer items-center gap-2 text-[0.9231rem] text-zinc-700 dark:text-zinc-300">
                  <input
                    type="checkbox"
                    name="is_active"
                    checked={draft.is_active}
                    onChange={(event) => {
                      const checked = event.currentTarget.checked;
                      setDraft((current) => ({ ...current, is_active: checked }));
                    }}
                    className="h-4 w-4 accent-orange-600"
                  />
                  House is active
                </label>
                <Button type="submit" disabled={saving}>
                  {saving ? "Saving…" : editingHouseId ? "Save House" : "Create House"}
                </Button>
              </div>
            </form>
          </div>
          )}
        </Card>

        {selectedHouse && (
          <>
            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<UsersIcon className="h-4 w-4" />}
                title="Members"
                description={`Assign user accounts to ${selectedHouse.name} and manage their House-specific roles.`}
                action={
                  <Link
                    href="/admin/users"
                    className={buttonClassName({ variant: "secondary", size: "compact" })}
                  >
                    <PlusIcon className="h-3.5 w-3.5" aria-hidden="true" />
                    Create user
                  </Link>
                }
              />
              <form
                onSubmit={handleAddMember}
                className="border-b border-zinc-100 p-5 dark:border-zinc-800"
              >
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                  <Label className="mb-0! min-w-0 flex-1 sm:max-w-md">
                    Add user to this House
                    <select
                      value={newMemberId}
                      onChange={(event) => setNewMemberId(event.currentTarget.value)}
                      disabled={saving || loading || availableUsers.length === 0}
                      aria-invalid={Boolean(memberFieldErrors.user_id?.length) || undefined}
                      className={selectClassName}
                    >
                      <option value="">
                        {availableUsers.length === 0 ? "No users available" : "Select a user…"}
                      </option>
                      {availableUsers.map((availableUser) => (
                        <option key={availableUser.id} value={availableUser.id}>
                          {availableUser.name} ({availableUser.email})
                        </option>
                      ))}
                    </select>
                  </Label>
                  <Button
                    type="submit"
                    disabled={
                      saving || loading || !newMemberId || availableUsers.length === 0
                    }
                  >
                    Assign member
                  </Button>
                </div>
                {adminUsers.length === 0 && (
                  <p className="mt-2 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    No user accounts exist yet.{" "}
                    <Link
                      href="/admin/users"
                      className="font-medium text-orange-600 underline-offset-2 hover:underline dark:text-orange-400"
                    >
                      Create a user
                    </Link>{" "}
                    before assigning House membership.
                  </p>
                )}
                {adminUsers.length > 0 && availableUsers.length === 0 && (
                  <p className="mt-2 text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    All existing users are already members of this House.
                  </p>
                )}
                {memberFieldErrors.user_id?.[0] && (
                  <p role="alert" className="mt-2 text-[0.8462rem] text-red-600 dark:text-red-400">
                    {memberFieldErrors.user_id[0]}
                  </p>
                )}
              </form>
              {members.length === 0 ? (
                <div className="p-5">
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    This House has no assigned members yet.
                  </p>
                </div>
              ) : (
                <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {members.map((member) => {
                    const access = memberDrafts[member.id] ?? {
                      roleIds: [],
                      permissionIds: [],
                    };
                    const confirmKey = `member-${member.id}`;
                    return (
                      <div key={member.id} className="space-y-4 p-5">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                          <div className="min-w-0">
                            <p className="truncate font-medium text-zinc-900 dark:text-zinc-100">
                              {member.name}{" "}
                              <span className="font-normal text-zinc-400">#{member.id}</span>
                            </p>
                            <p className="truncate text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                              {member.email}
                            </p>
                          </div>
                          {confirming === confirmKey ? (
                            <div className="flex flex-wrap items-center gap-2">
                              <span
                                role="alert"
                                className="text-[0.8462rem] text-red-600 dark:text-red-400"
                              >
                                Remove member from this House?
                              </span>
                              <Button
                                variant="danger"
                                size="compact"
                                disabled={saving}
                                onClick={() => void handleRemoveMember(member.id)}
                              >
                                Confirm
                              </Button>
                              <Button
                                variant="secondary"
                                size="compact"
                                disabled={saving}
                                onClick={() => setConfirming(null)}
                              >
                                Cancel
                              </Button>
                            </div>
                          ) : (
                            <Button
                              variant="danger"
                              size="compact"
                              disabled={saving}
                              onClick={() => setConfirming(confirmKey)}
                            >
                              Remove
                            </Button>
                          )}
                        </div>
                        <div className="grid gap-4 rounded-lg border border-zinc-200/80 bg-zinc-50/50 p-4 dark:border-zinc-800 dark:bg-zinc-800/20 md:grid-cols-2">
                          <fieldset className="min-w-0 space-y-2">
                            <legend className="mb-2 text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                              Roles
                            </legend>
                            {roles.length === 0 ? (
                              <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                No roles are configured for this House.
                              </p>
                            ) : (
                              roles.map((role) => (
                                <label
                                  key={role.id}
                                  className="flex cursor-pointer items-center gap-2 text-[0.9231rem]"
                                >
                                  <input
                                    type="checkbox"
                                    name={`member-${member.id}-role-${role.id}`}
                                    checked={access.roleIds.includes(role.id)}
                                    onChange={(event) => {
                                      const checked = event.currentTarget.checked;
                                      setMemberDrafts((current) => {
                                        const existing = current[member.id] ?? access;
                                        return {
                                          ...current,
                                          [member.id]: {
                                            ...existing,
                                            roleIds: checked
                                              ? [...existing.roleIds, role.id]
                                              : existing.roleIds.filter((id) => id !== role.id),
                                          },
                                        };
                                      });
                                    }}
                                    className="h-4 w-4 shrink-0 accent-orange-600"
                                  />
                                  <span className="min-w-0 break-words">{role.name}</span>
                                </label>
                              ))
                            )}
                          </fieldset>
                          <fieldset className="min-w-0 space-y-2">
                            <legend className="mb-2 text-[0.9231rem] font-semibold text-zinc-800 dark:text-zinc-200">
                              Direct permissions
                            </legend>
                            {permissions.length === 0 ? (
                              <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                Add permissions below to grant direct access.
                              </p>
                            ) : (
                              permissions.map((permission) => (
                                <label
                                  key={permission.id}
                                  className="flex cursor-pointer items-center gap-2 text-[0.9231rem]"
                                >
                                  <input
                                    type="checkbox"
                                    name={`member-${member.id}-permission-${permission.id}`}
                                    checked={access.permissionIds.includes(permission.id)}
                                    onChange={(event) => {
                                      const checked = event.currentTarget.checked;
                                      setMemberDrafts((current) => {
                                        const existing = current[member.id] ?? access;
                                        return {
                                          ...current,
                                          [member.id]: {
                                            ...existing,
                                            permissionIds: checked
                                              ? [...existing.permissionIds, permission.id]
                                              : existing.permissionIds.filter(
                                                  (id) => id !== permission.id,
                                                ),
                                          },
                                        };
                                      });
                                    }}
                                    className="h-4 w-4 shrink-0 accent-orange-600"
                                  />
                                  <span className="min-w-0 break-words">{permission.name}</span>
                                </label>
                              ))
                            )}
                          </fieldset>
                        </div>
                        <Button
                          variant="secondary"
                          size="small"
                          disabled={saving}
                          onClick={() => void handleMemberAccess(member)}
                        >
                          Save member access
                        </Button>
                      </div>
                    );
                  })}
                </div>
              )}
            </Card>

            <Card className="min-w-0 overflow-hidden">
              <SectionHeader
                icon={<LockIcon className="h-4 w-4" />}
                title="House roles"
                description="Roles are private to this House; permissions come from the shared catalog."
              />
              <form
                onSubmit={handleCreateRole}
                className="space-y-3 border-b border-zinc-100 p-5 dark:border-zinc-800"
              >
                <Label className="block max-w-sm">
                  New role name
                  <Input
                    type="text"
                    name="new-role-name"
                    autoComplete="off"
                    maxLength={255}
                    value={newRoleName}
                    onChange={(event) => setNewRoleName(event.currentTarget.value)}
                    invalid={Boolean(roleFieldErrors.name?.length)}
                    className="mt-1.5"
                    required
                  />
                </Label>
                {roleFieldErrors.name?.[0] && (
                  <p role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
                    {roleFieldErrors.name[0]}
                  </p>
                )}
                <PermissionCheckboxes
                  permissions={permissions}
                  selected={newRolePermissionIds}
                  onChange={setNewRolePermissionIds}
                  label="Role permissions"
                />
                <Button type="submit" disabled={saving || !newRoleName.trim()}>
                  Create role
                </Button>
              </form>
              {roles.length === 0 ? (
                <div className="p-5">
                  <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                    No roles are configured.
                  </p>
                </div>
              ) : (
                <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {roles.map((role) => {
                    const confirmKey = `role-${role.id}`;
                    return (
                      <div key={role.id} className="p-5">
                        {editingRoleId === role.id ? (
                          <form
                            onSubmit={(event) => {
                              event.preventDefault();
                              void handleSaveRole(role.id);
                            }}
                            className="space-y-3"
                          >
                            <Label className="block max-w-sm">
                              Role name
                              <Input
                                type="text"
                                name={`edit-role-name-${role.id}`}
                                autoComplete="off"
                                maxLength={255}
                                value={editingRoleName}
                                onChange={(event) =>
                                  setEditingRoleName(event.currentTarget.value)
                                }
                                invalid={Boolean(roleFieldErrors.name?.length)}
                                disabled={role.name === "member"}
                                className="mt-1.5"
                                required
                              />
                            </Label>
                            {role.name === "member" && (
                              <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                                The default member role name cannot be changed.
                              </p>
                            )}
                            {roleFieldErrors.name?.[0] && (
                              <p
                                role="alert"
                                className="text-[0.8462rem] text-red-600 dark:text-red-400"
                              >
                                {roleFieldErrors.name[0]}
                              </p>
                            )}
                            <PermissionCheckboxes
                              permissions={permissions}
                              selected={editingRolePermissionIds}
                              onChange={setEditingRolePermissionIds}
                              label="Role permissions"
                            />
                            <div className="flex flex-wrap gap-2">
                              <Button
                                type="submit"
                                size="small"
                                disabled={saving || !editingRoleName.trim()}
                              >
                                Save role
                              </Button>
                              <Button
                                variant="secondary"
                                size="small"
                                disabled={saving}
                                onClick={() => {
                                  setEditingRoleId(null);
                                  setRoleFieldErrors({});
                                }}
                              >
                                Cancel
                              </Button>
                            </div>
                          </form>
                        ) : (
                          <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0 flex-1">
                              <div className="flex flex-wrap items-center gap-2">
                                <p className="font-medium text-zinc-900 dark:text-zinc-100">
                                  {role.name}
                                </p>
                                {role.name === "member" && (
                                  <Badge variant="blue">Default</Badge>
                                )}
                              </div>
                              <p className="mt-1 break-words text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                                {role.permissions.length > 0
                                  ? role.permissions
                                      .map((permission) => permission.name)
                                      .join(", ")
                                  : "No permissions assigned"}
                              </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                              {confirming === confirmKey ? (
                                <>
                                  <span
                                    role="alert"
                                    className="text-[0.8462rem] text-red-600 dark:text-red-400"
                                  >
                                    Delete this role?
                                  </span>
                                  <Button
                                    variant="danger"
                                    size="compact"
                                    disabled={saving}
                                    onClick={() => void handleDeleteRole(role.id)}
                                  >
                                    Confirm
                                  </Button>
                                  <Button
                                    variant="secondary"
                                    size="compact"
                                    disabled={saving}
                                    onClick={() => setConfirming(null)}
                                  >
                                    Cancel
                                  </Button>
                                </>
                              ) : (
                                <>
                                  <Button
                                    variant="secondary"
                                    size="compact"
                                    disabled={saving}
                                    onClick={() => {
                                      setEditingRoleId(role.id);
                                      setEditingRoleName(role.name);
                                      setEditingRolePermissionIds(
                                        role.permissions.map((permission) => permission.id),
                                      );
                                      setRoleFieldErrors({});
                                      setConfirming(null);
                                    }}
                                  >
                                    Edit
                                  </Button>
                                  <Button
                                    variant="danger"
                                    size="compact"
                                    disabled={saving || role.name === "member"}
                                    onClick={() => setConfirming(confirmKey)}
                                  >
                                    Delete
                                  </Button>
                                </>
                              )}
                            </div>
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>
              )}
            </Card>
          </>
        )}

        <Card className="min-w-0 overflow-hidden">
          <SectionHeader
            icon={<SlidersIcon className="h-4 w-4" />}
            title="Permission catalog"
            description="Permission definitions are shared; grants remain attached to House roles or members."
          />
          <form
            onSubmit={handleCreatePermission}
            className="border-b border-zinc-100 p-5 dark:border-zinc-800"
          >
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
              <Label className="mb-0! max-w-sm min-w-0 flex-1">
                New permission
                <Input
                  type="text"
                  name="new-permission-name"
                  autoComplete="off"
                  spellCheck={false}
                  maxLength={255}
                  value={newPermissionName}
                  onChange={(event) => setNewPermissionName(event.currentTarget.value)}
                  invalid={Boolean(permissionFieldErrors.name?.length)}
                  className="mt-1.5"
                  required
                />
              </Label>
              <Button
                type="submit"
                disabled={saving || !newPermissionName.trim()}
              >
                Add permission
              </Button>
            </div>
            {permissionFieldErrors.name?.[0] && (
              <p role="alert" className="mt-2 text-[0.8462rem] text-red-600 dark:text-red-400">
                {permissionFieldErrors.name[0]}
              </p>
            )}
          </form>
          {permissions.length === 0 ? (
            <div className="p-5">
              <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                No permissions have been created.
              </p>
            </div>
          ) : (
            <ul className="divide-y divide-zinc-100 px-5 dark:divide-zinc-800">
              {permissions.map((permission) => {
                const confirmKey = `permission-${permission.id}`;
                return (
                  <li
                    key={permission.id}
                    className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center"
                  >
                    <Input
                      type="text"
                      name={`permission-${permission.id}`}
                      autoComplete="off"
                      spellCheck={false}
                      maxLength={255}
                      value={permissionDrafts[permission.id] ?? permission.name}
                      onChange={(event) => {
                        const value = event.currentTarget.value;
                        setPermissionDrafts((current) => ({
                          ...current,
                          [permission.id]: value,
                        }));
                      }}
                      aria-label={`Permission name for ${permission.name}`}
                      className="sm:max-w-sm"
                    />
                    <div className="flex flex-wrap items-center gap-2">
                      {confirming === confirmKey ? (
                        <>
                          <span
                            role="alert"
                            className="text-[0.8462rem] text-red-600 dark:text-red-400"
                          >
                            Delete this permission?
                          </span>
                          <Button
                            variant="danger"
                            size="compact"
                            disabled={saving}
                            onClick={() => void handleDeletePermission(permission.id)}
                          >
                            Confirm
                          </Button>
                          <Button
                            variant="secondary"
                            size="compact"
                            disabled={saving}
                            onClick={() => setConfirming(null)}
                          >
                            Cancel
                          </Button>
                        </>
                      ) : (
                        <>
                          <Button
                            variant="secondary"
                            size="compact"
                            disabled={saving}
                            onClick={() => void handleSavePermission(permission.id)}
                          >
                            Save
                          </Button>
                          <Button
                            variant="danger"
                            size="compact"
                            disabled={saving}
                            onClick={() => setConfirming(confirmKey)}
                          >
                            Delete
                          </Button>
                        </>
                      )}
                    </div>
                  </li>
                );
              })}
            </ul>
          )}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}

function PermissionCheckboxes({
  permissions,
  selected,
  onChange,
  label,
}: {
  permissions: HousePermission[];
  selected: number[];
  onChange: (permissionIds: number[]) => void;
  label: string;
}) {
  if (permissions.length === 0) {
    return (
      <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
        Create permissions in the catalog below.
      </p>
    );
  }

  return (
    <fieldset className="space-y-2">
      <legend className="text-[0.9231rem] font-semibold">{label}</legend>
      <div className="grid gap-2 sm:grid-cols-2">
        {permissions.map((permission) => (
          <label
            key={permission.id}
            className="flex cursor-pointer items-center gap-2 text-[0.9231rem]"
          >
            <input
              type="checkbox"
              checked={selected.includes(permission.id)}
              onChange={(event) => {
                const checked = event.currentTarget.checked;
                onChange(
                  checked
                    ? [...selected, permission.id]
                    : selected.filter((id) => id !== permission.id),
                );
              }}
              className="h-4 w-4 shrink-0 accent-orange-600"
            />
            <span className="min-w-0 break-words">{permission.name}</span>
          </label>
        ))}
      </div>
    </fieldset>
  );
}
