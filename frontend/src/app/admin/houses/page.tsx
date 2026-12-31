"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card, Input, Label, Spinner } from "@/components/ui";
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
  syncHouseRolePermissions,
  syncMemberAccess,
  type House,
  type HouseInput,
  type HouseMember,
  type HousePermission,
  type HouseRole,
} from "@/lib/house-management";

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
}> = [
  { key: "code", label: "House code" },
  { key: "name", label: "House name" },
  { key: "cluster", label: "Cluster" },
  { key: "region", label: "Region" },
  { key: "wh_region", label: "Warehouse region" },
  { key: "district", label: "District" },
  { key: "email", label: "Email", type: "email" },
  { key: "address", label: "Address" },
  { key: "lifting_date", label: "Lifting date", type: "date" },
  { key: "latitude", label: "Latitude", type: "number" },
  { key: "longitude", label: "Longitude", type: "number" },
  { key: "bts_id", label: "BTS ID" },
];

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
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [members, setMembers] = useState<HouseMember[]>([]);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [selectedHouseId, setSelectedHouseId] = useState("");
  const [draft, setDraft] = useState<HouseDraft>({ ...emptyHouseDraft });
  const [editingHouseId, setEditingHouseId] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});
  const [newMemberId, setNewMemberId] = useState("");
  const [memberDrafts, setMemberDrafts] = useState<Record<number, MemberAccessDraft>>({});
  const [newRoleName, setNewRoleName] = useState("");
  const [newRolePermissionIds, setNewRolePermissionIds] = useState<number[]>([]);
  const [editingRoleId, setEditingRoleId] = useState<number | null>(null);
  const [editingRoleName, setEditingRoleName] = useState("");
  const [editingRolePermissionIds, setEditingRolePermissionIds] = useState<number[]>([]);
  const [newPermissionName, setNewPermissionName] = useState("");
  const [permissionDrafts, setPermissionDrafts] = useState<Record<number, string>>({});

  const refreshHouseDetails = useCallback(async (houseId: string) => {
    const [houseMembers, houseRoles] = await Promise.all([
      getHouseMembers(houseId),
      getHouseRoles(houseId),
    ]);
    setMembers(houseMembers);
    setRoles(houseRoles);
    setMemberDrafts(
      Object.fromEntries(
        houseMembers.map((member) => [
          member.id,
          {
            roleIds: houseRoles
              .filter((role) => member.roles.includes(role.name))
              .map((role) => role.id),
            permissionIds: permissions
              .filter((permission) => member.permissions.includes(permission.name))
              .map((permission) => permission.id),
          },
        ]),
      ),
    );
  }, [permissions]);

  const refreshData = useCallback(async (preferredHouseId?: string) => {
    setLoading(true);
    setPageError("");
    try {
      const [houseList, permissionList] = await Promise.all([
        getAdminHouses(),
        getPermissions(),
      ]);
      setHouses(houseList);
      setPermissions(permissionList);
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
      if (nextHouseId) {
        const [houseMembers, houseRoles] = await Promise.all([
          getHouseMembers(nextHouseId),
          getHouseRoles(nextHouseId),
        ]);
        setMembers(houseMembers);
        setRoles(houseRoles);
        setMemberDrafts(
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
        );
      } else {
        setMembers([]);
        setRoles([]);
        setMemberDrafts({});
      }
    } catch (error) {
      setPageError(getErrorMessage(error, "Unable to load House administration data."));
    } finally {
      setLoading(false);
    }
  }, []);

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
    const selected = houses.find((house) => house.id === houseId);
    setDraft(houseDraft(selected));
    setEditingHouseId(selected?.id ?? null);
    if (houseId) {
      setLoading(true);
      refreshHouseDetails(houseId)
        .catch((error: unknown) => {
          setPageError(getErrorMessage(error, "Unable to load this House."));
        })
        .finally(() => setLoading(false));
    } else {
      setMembers([]);
      setRoles([]);
    }
  };

  const handleHouseSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setFieldErrors({});
    try {
      const house = await saveHouse(houseInput(draft), editingHouseId ?? undefined);
      setPageSuccess(editingHouseId ? "House details updated." : "House created.");
      await refreshData(house.id);
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
      setPageError(getErrorMessage(error, "Unable to save this House."));
    } finally {
      setSaving(false);
    }
  };

  const handleAddMember = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!selectedHouseId || saving) return;
    const memberId = Number(newMemberId);
    if (!Number.isSafeInteger(memberId) || memberId <= 0) {
      setFieldErrors({ user_id: ["Enter a valid user ID."] });
      return;
    }
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    setFieldErrors({});
    try {
      await assignHouseMember(selectedHouseId, memberId);
      setNewMemberId("");
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("User assigned to this House.");
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
    try {
      await saveHouseRole(selectedHouseId, {
        name: newRoleName,
        permission_ids: newRolePermissionIds,
      });
      setNewRoleName("");
      setNewRolePermissionIds([]);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House role created.");
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
    try {
      await saveHouseRole(selectedHouseId, { name: editingRoleName }, roleId);
      await syncHouseRolePermissions(
        selectedHouseId,
        roleId,
        editingRolePermissionIds,
      );
      setEditingRoleId(null);
      await refreshHouseDetails(selectedHouseId);
      setPageSuccess("House role updated.");
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
    try {
      await savePermission(newPermissionName);
      setNewPermissionName("");
      await refreshData(selectedHouseId);
      setPageSuccess("Permission created.");
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
    try {
      await savePermission(permissionDrafts[permissionId] ?? "", permissionId);
      await refreshData(selectedHouseId);
      setPageSuccess("Permission updated.");
    } catch (error) {
      if (error instanceof AuthError) setFieldErrors(error.fieldErrors);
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
    } finally {
      setSaving(false);
    }
  };

  if (authState === "checking") return <SessionCheckingScreen />;

  if (authState === "error" || !user) {
    return (
      <main className="mx-auto max-w-xl p-6">
        <Alert variant="error">{pageError || "Unable to verify your session."}</Alert>
        <Button variant="secondary" className="mt-4" onClick={() => router.refresh()}>
          Try again
        </Button>
      </main>
    );
  }

  const selectedHouse = houses.find((house) => house.id === selectedHouseId) ?? null;

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Houses"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto max-w-[1180px] space-y-5">
        <header>
          <h1 className="text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            House management
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Manage House details, member access, roles, and the shared permission catalog.
          </p>
        </header>

        {pageError && <Alert variant="error">{pageError}</Alert>}
        {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
        {loading && (
          <div className="flex items-center gap-2 text-[0.9231rem] text-zinc-500" role="status">
            <Spinner className="h-4 w-4" />
            Loading House data…
          </div>
        )}

        <Card className="overflow-hidden">
          <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
            <h2 className="text-[1.1538rem] font-semibold">House details</h2>
            <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Create a House or select one to update its business details.
            </p>
          </div>
          <div className="grid gap-5 p-5 lg:grid-cols-[240px_minmax(0,1fr)]">
            <div className="space-y-2">
              <Button
                variant={editingHouseId === null ? "primary" : "secondary"}
                className="w-full justify-start"
                onClick={() => {
                  setEditingHouseId(null);
                  setSelectedHouseId("");
                  setDraft({ ...emptyHouseDraft });
                  setMembers([]);
                  setRoles([]);
                }}
              >
                + Create House
              </Button>
              {houses.length === 0 && !loading ? (
                <p className="px-2 py-3 text-[0.9231rem] text-zinc-500">
                  No Houses have been created.
                </p>
              ) : (
                houses.map((house) => (
                  <button
                    key={house.id}
                    type="button"
                    onClick={() => selectHouse(house.id)}
                    className={`w-full rounded-lg border px-3 py-2 text-left transition ${
                      selectedHouseId === house.id
                        ? "border-orange-300 bg-orange-50 text-orange-800 dark:border-orange-700 dark:bg-orange-500/10 dark:text-orange-200"
                        : "border-zinc-200 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
                    }`}
                  >
                    <span className="block truncate text-[1rem] font-medium">{house.name}</span>
                    <span className="mt-0.5 block text-[0.8462rem] text-zinc-500">
                      {house.code} · {house.is_active ? "Active" : "Inactive"}
                    </span>
                  </button>
                ))
              )}
            </div>

            <form onSubmit={handleHouseSubmit} className="space-y-4">
              <div className="grid gap-3 sm:grid-cols-2">
                {houseFields.map(({ key, label, type = "text" }) => (
                  <Label key={key} className={key === "address" ? "sm:col-span-2" : ""}>
                    {label}
                    <Input
                      type={type}
                      required={key === "code" || key === "name"}
                      value={draft[key]}
                      onChange={(event) =>
                        setDraft((current) => ({ ...current, [key]: event.currentTarget.value }))
                      }
                      invalid={Boolean(fieldErrors[key]?.length)}
                      className="mt-1.5"
                    />
                    {fieldErrors[key]?.[0] && (
                      <span className="mt-1 block text-[0.8462rem] text-red-600">
                        {fieldErrors[key][0]}
                      </span>
                    )}
                  </Label>
                ))}
              </div>
              <label className="inline-flex items-center gap-2 text-[0.9231rem] text-zinc-700 dark:text-zinc-300">
                <input
                  type="checkbox"
                  checked={draft.is_active}
                  onChange={(event) =>
                    setDraft((current) => ({ ...current, is_active: event.currentTarget.checked }))
                  }
                  className="h-4 w-4 accent-orange-600"
                />
                House is active
              </label>
              <Button type="submit" disabled={saving}>
                {saving ? "Saving…" : editingHouseId ? "Save House" : "Create House"}
              </Button>
            </form>
          </div>
        </Card>

        {selectedHouse && (
          <>
            <Card className="overflow-hidden">
              <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                <h2 className="text-[1.1538rem] font-semibold">Members</h2>
                <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                  Assign existing user accounts to {selectedHouse.name} and manage their House-specific roles.
                </p>
              </div>
              <form onSubmit={handleAddMember} className="flex flex-col gap-2 p-5 sm:flex-row sm:items-end">
                <Label className="max-w-sm flex-1">
                  Existing user ID
                  <Input
                    type="number"
                    min="1"
                    value={newMemberId}
                    onChange={(event) => setNewMemberId(event.currentTarget.value)}
                    className="mt-1.5"
                    aria-invalid={Boolean(fieldErrors.user_id?.length)}
                  />
                </Label>
                <Button type="submit" disabled={saving || !newMemberId}>
                  Assign member
                </Button>
                {fieldErrors.user_id?.[0] && (
                  <span className="text-[0.8462rem] text-red-600">{fieldErrors.user_id[0]}</span>
                )}
              </form>
              {members.length === 0 ? (
                <p className="px-5 pb-5 text-[0.9231rem] text-zinc-500">
                  This House has no assigned members yet.
                </p>
              ) : (
                <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {members.map((member) => {
                    const access = memberDrafts[member.id] ?? { roleIds: [], permissionIds: [] };
                    return (
                      <div key={member.id} className="space-y-3 p-5">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                          <div>
                            <p className="font-medium text-zinc-900 dark:text-zinc-100">
                              {member.name} <span className="text-zinc-400">#{member.id}</span>
                            </p>
                            <p className="text-[0.9231rem] text-zinc-500">{member.email}</p>
                          </div>
                          <Button
                            variant="danger"
                            size="compact"
                            disabled={saving}
                            onClick={() => void handleRemoveMember(member.id)}
                          >
                            Remove from House
                          </Button>
                        </div>
                        <div className="grid gap-3 md:grid-cols-2">
                          <fieldset className="space-y-2">
                            <legend className="mb-1 text-[0.9231rem] font-semibold">Roles</legend>
                            {roles.map((role) => (
                              <label key={role.id} className="flex items-center gap-2 text-[0.9231rem]">
                                <input
                                  type="checkbox"
                                  checked={access.roleIds.includes(role.id)}
                                  onChange={(event) =>
                                    setMemberDrafts((current) => ({
                                      ...current,
                                      [member.id]: {
                                        ...access,
                                        roleIds: event.currentTarget.checked
                                          ? [...access.roleIds, role.id]
                                          : access.roleIds.filter((id) => id !== role.id),
                                      },
                                    }))
                                  }
                                  className="h-4 w-4 accent-orange-600"
                                />
                                {role.name}
                              </label>
                            ))}
                          </fieldset>
                          <fieldset className="space-y-2">
                            <legend className="mb-1 text-[0.9231rem] font-semibold">
                              Direct permissions
                            </legend>
                            {permissions.map((permission) => (
                              <label key={permission.id} className="flex items-center gap-2 text-[0.9231rem]">
                                <input
                                  type="checkbox"
                                  checked={access.permissionIds.includes(permission.id)}
                                  onChange={(event) =>
                                    setMemberDrafts((current) => ({
                                      ...current,
                                      [member.id]: {
                                        ...access,
                                        permissionIds: event.currentTarget.checked
                                          ? [...access.permissionIds, permission.id]
                                          : access.permissionIds.filter((id) => id !== permission.id),
                                      },
                                    }))
                                  }
                                  className="h-4 w-4 accent-orange-600"
                                />
                                {permission.name}
                              </label>
                            ))}
                            {permissions.length === 0 && (
                              <p className="text-[0.8462rem] text-zinc-500">
                                Add permissions below to grant direct access.
                              </p>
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

            <Card className="overflow-hidden">
              <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                <h2 className="text-[1.1538rem] font-semibold">House roles</h2>
                <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                  Roles are private to this House; permissions come from the shared catalog.
                </p>
              </div>
              <form onSubmit={handleCreateRole} className="space-y-3 border-b border-zinc-100 p-5 dark:border-zinc-800">
                <Label className="block max-w-sm">
                  New role name
                  <Input
                    value={newRoleName}
                    onChange={(event) => setNewRoleName(event.currentTarget.value)}
                    className="mt-1.5"
                    required
                  />
                </Label>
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
                <p className="p-5 text-[0.9231rem] text-zinc-500">No roles are configured.</p>
              ) : (
                <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {roles.map((role) => (
                    <div key={role.id} className="flex flex-col gap-3 p-5 sm:flex-row sm:items-start">
                      <div className="min-w-0 flex-1">
                        {editingRoleId === role.id ? (
                          <div className="space-y-3">
                            <Label className="block max-w-sm">
                              Role name
                              <Input
                                value={editingRoleName}
                                onChange={(event) => setEditingRoleName(event.currentTarget.value)}
                                className="mt-1.5"
                                required
                              />
                            </Label>
                            <PermissionCheckboxes
                              permissions={permissions}
                              selected={editingRolePermissionIds}
                              onChange={setEditingRolePermissionIds}
                              label="Role permissions"
                            />
                            <div className="flex gap-2">
                              <Button
                                size="small"
                                disabled={saving || !editingRoleName.trim()}
                                onClick={() => void handleSaveRole(role.id)}
                              >
                                Save role
                              </Button>
                              <Button
                                variant="secondary"
                                size="small"
                                onClick={() => setEditingRoleId(null)}
                              >
                                Cancel
                              </Button>
                            </div>
                          </div>
                        ) : (
                          <>
                            <p className="font-medium text-zinc-900 dark:text-zinc-100">
                              {role.name}
                              {role.name === "member" && (
                                <span className="ml-2 text-[0.8462rem] text-zinc-500">default</span>
                              )}
                            </p>
                            <p className="mt-1 text-[0.9231rem] text-zinc-500">
                              {role.permissions.map((permission) => permission.name).join(", ") ||
                                "No permissions"}
                            </p>
                          </>
                        )}
                      </div>
                      {editingRoleId !== role.id && (
                        <div className="flex gap-2">
                          <Button
                            variant="secondary"
                            size="compact"
                            onClick={() => {
                              setEditingRoleId(role.id);
                              setEditingRoleName(role.name);
                              setEditingRolePermissionIds(role.permissions.map((permission) => permission.id));
                            }}
                          >
                            Edit
                          </Button>
                          <Button
                            variant="danger"
                            size="compact"
                            disabled={saving || role.name === "member"}
                            onClick={() => void handleDeleteRole(role.id)}
                          >
                            Delete
                          </Button>
                        </div>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </Card>
          </>
        )}

        <Card className="overflow-hidden">
          <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
            <h2 className="text-[1.1538rem] font-semibold">Permission catalog</h2>
            <p className="mt-1 text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
              Permission definitions are shared; grants remain attached to House roles or members.
            </p>
          </div>
          <form onSubmit={handleCreatePermission} className="flex flex-col gap-2 p-5 sm:flex-row sm:items-end">
            <Label className="max-w-sm flex-1">
              New permission
              <Input
                value={newPermissionName}
                onChange={(event) => setNewPermissionName(event.currentTarget.value)}
                className="mt-1.5"
                required
              />
            </Label>
            <Button type="submit" disabled={saving || !newPermissionName.trim()}>
              Add permission
            </Button>
          </form>
          {permissions.length === 0 ? (
            <p className="px-5 pb-5 text-[0.9231rem] text-zinc-500">No permissions have been created.</p>
          ) : (
            <ul className="divide-y divide-zinc-100 px-5 dark:divide-zinc-800">
              {permissions.map((permission) => (
                <li key={permission.id} className="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
                  <Input
                    value={permissionDrafts[permission.id] ?? permission.name}
                    onChange={(event) =>
                      setPermissionDrafts((current) => ({
                        ...current,
                        [permission.id]: event.currentTarget.value,
                      }))
                    }
                    aria-label={`Permission ${permission.name}`}
                    className="sm:max-w-sm"
                  />
                  <div className="flex gap-2">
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
                      onClick={() => void handleDeletePermission(permission.id)}
                    >
                      Delete
                    </Button>
                  </div>
                </li>
              ))}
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
    return <p className="text-[0.8462rem] text-zinc-500">Create permissions in the catalog below.</p>;
  }

  return (
    <fieldset className="space-y-2">
      <legend className="text-[0.9231rem] font-semibold">{label}</legend>
      <div className="grid gap-2 sm:grid-cols-2">
        {permissions.map((permission) => (
          <label key={permission.id} className="flex items-center gap-2 text-[0.9231rem]">
            <input
              type="checkbox"
              checked={selected.includes(permission.id)}
              onChange={(event) =>
                onChange(
                  event.currentTarget.checked
                    ? [...selected, permission.id]
                    : selected.filter((id) => id !== permission.id),
                )
              }
              className="h-4 w-4 accent-orange-600"
            />
            {permission.name}
          </label>
        ))}
      </div>
    </fieldset>
  );
}
