"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import {
  Alert,
  Button,
  Card,
  Label,
  SectionHeader,
  Spinner,
  buttonClassName,
} from "@/components/ui";
import { PlusIcon, UsersIcon } from "@/components/icons";
import { AuthError } from "@/lib/auth";
import {
  assignHouseMember,
  getHouseMembers,
  getHouseRoles,
  getPermissions,
  removeHouseMember,
  syncMemberAccess,
  type HouseMember,
  type HousePermission,
  type HouseRole,
} from "@/lib/house-management";
import { getAdminUsers, type AdminUser } from "@/lib/user-management";

type MemberAccessDraft = { roleIds: number[]; permissionIds: number[] };
type FieldErrors = Record<string, string[]>;

const selectClassName =
  "mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 disabled:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:disabled:bg-zinc-800";

function buildMemberDrafts(
  houseMembers: HouseMember[],
  houseRoles: HouseRole[],
  permissionList: HousePermission[],
): Record<number, MemberAccessDraft> {
  return Object.fromEntries(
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
  );
}

export function HouseMembersPanel({
  houseId,
  houseName,
  onChanged,
}: {
  houseId: string;
  houseName: string;
  onChanged?: () => void;
}) {
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [adminUsers, setAdminUsers] = useState<AdminUser[]>([]);
  const [members, setMembers] = useState<HouseMember[]>([]);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [confirming, setConfirming] = useState<number | null>(null);
  const [memberFieldErrors, setMemberFieldErrors] = useState<FieldErrors>({});
  const [newMemberId, setNewMemberId] = useState("");
  const [memberDrafts, setMemberDrafts] = useState<Record<number, MemberAccessDraft>>({});

  const refreshMembers = useCallback(async () => {
    const [houseMembers, houseRoles] = await Promise.all([
      getHouseMembers(houseId),
      getHouseRoles(houseId),
    ]);
    setMembers(houseMembers);
    setRoles(houseRoles);
    setMemberDrafts(buildMemberDrafts(houseMembers, houseRoles, permissions));
    setConfirming(null);
    setNewMemberId("");
  }, [houseId, permissions]);

  useEffect(() => {
    let active = true;

    Promise.all([
      getPermissions(),
      getAdminUsers(),
      getHouseMembers(houseId),
      getHouseRoles(houseId),
    ])
      .then(([permissionList, userList, houseMembers, houseRoles]) => {
        if (!active) return;
        setPermissions(permissionList);
        setAdminUsers(userList);
        setMembers(houseMembers);
        setRoles(houseRoles);
        setMemberDrafts(buildMemberDrafts(houseMembers, houseRoles, permissionList));
      })
      .catch((error: unknown) => {
        if (!active) return;
        setPageError(error instanceof Error ? error.message : "Unable to load House members.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [houseId]);

  const handleAddMember = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving || loading) return;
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
      await assignHouseMember(houseId, memberId);
      await refreshMembers();
      onChanged?.();
      setPageSuccess("User assigned to this House.");
    } catch (error) {
      if (error instanceof AuthError) setMemberFieldErrors(error.fieldErrors);
      setPageError(error instanceof Error ? error.message : "Unable to assign this user.");
    } finally {
      setSaving(false);
    }
  };

  const handleRemoveMember = async (memberId: number) => {
    if (saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await removeHouseMember(houseId, memberId);
      await refreshMembers();
      onChanged?.();
      setPageSuccess("House membership removed.");
    } catch (error) {
      setPageError(error instanceof Error ? error.message : "Unable to remove this membership.");
      setConfirming(null);
    } finally {
      setSaving(false);
    }
  };

  const handleMemberAccess = async (member: HouseMember) => {
    if (saving) return;
    const access = memberDrafts[member.id];
    if (!access?.roleIds.length) {
      setPageError("Each House member must keep at least one role.");
      return;
    }
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await syncMemberAccess(houseId, member.id, access.roleIds, access.permissionIds);
      await refreshMembers();
      setPageSuccess(`Access updated for ${member.name}.`);
    } catch (error) {
      setPageError(error instanceof Error ? error.message : "Unable to update member access.");
    } finally {
      setSaving(false);
    }
  };

  const memberIds = new Set(members.map((member) => member.id));
  const availableUsers = adminUsers.filter((adminUser) => !memberIds.has(adminUser.id));

  return (
    <Card className="min-w-0 overflow-hidden">
      <SectionHeader
        icon={<UsersIcon className="h-4 w-4" />}
        title="Members"
        description={`Assign user accounts to ${houseName} and manage their House-specific roles.`}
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
      <div className="space-y-3 border-b border-zinc-100 p-5 dark:border-zinc-800" aria-live="polite">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
      </div>
      <form onSubmit={handleAddMember} className="border-b border-zinc-100 p-5 dark:border-zinc-800">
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
          <Button type="submit" disabled={saving || loading || !newMemberId || availableUsers.length === 0}>
            Assign member
          </Button>
        </div>
        {adminUsers.length === 0 && !loading && (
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
        {adminUsers.length > 0 && availableUsers.length === 0 && !loading && (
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
      {loading ? (
        <div className="flex items-center gap-2 p-5 text-[0.9231rem] text-zinc-500 dark:text-zinc-400" role="status">
          <Spinner className="h-4 w-4" />
          Loading members…
        </div>
      ) : members.length === 0 ? (
        <div className="p-5">
          <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            This House has no assigned members yet.
          </p>
        </div>
      ) : (
        <div className="divide-y divide-zinc-100 dark:divide-zinc-800">
          {members.map((member) => {
            const access = memberDrafts[member.id] ?? { roleIds: [], permissionIds: [] };
            return (
              <div key={member.id} className="space-y-4 p-5">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                  <div className="min-w-0">
                    <p className="truncate font-medium text-zinc-900 dark:text-zinc-100">
                      {member.name} <span className="font-normal text-zinc-400">#{member.id}</span>
                    </p>
                    <p className="truncate text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
                      {member.email}
                    </p>
                  </div>
                  {confirming === member.id ? (
                    <div className="flex flex-wrap items-center gap-2">
                      <span role="alert" className="text-[0.8462rem] text-red-600 dark:text-red-400">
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
                      onClick={() => setConfirming(member.id)}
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
                        <label key={role.id} className="flex cursor-pointer items-center gap-2 text-[0.9231rem]">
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
                        Add permissions in the Roles tab to grant direct access.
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
                                      : existing.permissionIds.filter((id) => id !== permission.id),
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
  );
}
