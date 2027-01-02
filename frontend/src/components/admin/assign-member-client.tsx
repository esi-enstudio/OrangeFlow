"use client";

import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card, Label } from "@/components/ui";
import { AuthError } from "@/lib/auth";
import { getAdminUsers, type AdminUser } from "@/lib/user-management";
import {
  assignHouseMember,
  getHouse,
  getHouseMembers,
  getHouseRoles,
  syncMemberAccess,
  type House,
  type HouseRole,
  type HouseMember,
} from "@/lib/house-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function AssignMemberClient({ houseId }: { houseId: string }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [house, setHouse] = useState<House | null>(null);
  const [users, setUsers] = useState<AdminUser[]>([]);
  const [members, setMembers] = useState<HouseMember[]>([]);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [selectedUserId, setSelectedUserId] = useState("");
  const [selectedRoleIds, setSelectedRoleIds] = useState<number[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready") return;
    let active = true;
    Promise.all([
      getHouse(houseId),
      getAdminUsers(),
      getHouseMembers(houseId),
      getHouseRoles(houseId),
    ])
      .then(([loadedHouse, loadedUsers, loadedMembers, loadedRoles]) => {
        if (!active) return;
        setHouse(loadedHouse);
        setUsers(loadedUsers);
        setMembers(loadedMembers);
        setRoles(loadedRoles);
        const memberRole = loadedRoles.find((role) => role.name === "member");
        setSelectedRoleIds(memberRole ? [memberRole.id] : []);
      })
      .catch((loadError: unknown) => {
        if (active) {
          setPageError(loadError instanceof Error ? loadError.message : "Unable to load assignment data.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [authState, houseId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const memberIds = new Set(members.map((member) => member.id));
  const availableUsers = users.filter((candidate) => !memberIds.has(candidate.id));

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving || loading) return;
    const userId = Number(selectedUserId);
    if (!Number.isSafeInteger(userId) || userId <= 0) {
      setPageError("Select an existing user.");
      return;
    }
    if (selectedRoleIds.length === 0) {
      setPageError("Select at least one House role.");
      return;
    }

    setSaving(true);
    setPageError("");
    try {
      await assignHouseMember(houseId, userId);
      await syncMemberAccess(houseId, userId, selectedRoleIds, []);
      router.push(`/admin/members/${userId}`);
    } catch (submitError: unknown) {
      setPageError(
        submitError instanceof AuthError
          ? submitError.message
          : submitError instanceof Error
            ? submitError.message
            : "Unable to assign this member.",
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Members"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[800px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Assign member
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            {house ? `Assign an existing user to ${house.name}.` : "Assign an existing user to this House."}
          </p>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="p-5">
          <form onSubmit={handleSubmit} className="space-y-5">
            <Label>
              Existing user
              <select
                value={selectedUserId}
                onChange={(event) => setSelectedUserId(event.currentTarget.value)}
                disabled={loading || saving || availableUsers.length === 0}
                className="mt-1.5 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
              >
                <option value="">
                  {availableUsers.length === 0 ? "No users available" : "Select a user…"}
                </option>
                {availableUsers.map((candidate) => (
                  <option key={candidate.id} value={candidate.id}>
                    {candidate.name} ({candidate.email})
                  </option>
                ))}
              </select>
            </Label>

            <fieldset className="space-y-2">
              <legend className="text-[0.9231rem] font-semibold">House roles</legend>
              {roles.map((role) => (
                <label key={role.id} className="flex items-center gap-2 text-[0.9231rem]">
                  <input
                    type="checkbox"
                    checked={selectedRoleIds.includes(role.id)}
                    onChange={(event) => {
                      const checked = event.currentTarget.checked;
                      setSelectedRoleIds((current) =>
                        checked
                          ? [...current, role.id]
                          : current.filter((roleId) => roleId !== role.id),
                      );
                    }}
                    className="h-4 w-4 accent-orange-600"
                  />
                  {role.name}
                </label>
              ))}
              {roles.length === 0 && (
                <p className="text-[0.9231rem] text-zinc-500">No House roles are configured.</p>
              )}
            </fieldset>

            <div className="flex flex-wrap gap-2">
              <Button type="submit" disabled={loading || saving || !selectedUserId || selectedRoleIds.length === 0}>
                {saving ? "Assigning…" : "Assign member"}
              </Button>
              <Button type="button" variant="secondary" onClick={() => router.push(`/admin/houses/${houseId}`)}>
                Cancel
              </Button>
            </div>
          </form>
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
