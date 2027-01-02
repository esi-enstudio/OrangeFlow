"use client";

import { useEffect, useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card } from "@/components/ui";
import {
  getHouse,
  getHouseMembers,
  getHouseRoles,
  getPermissions,
  syncMemberAccess,
  type House,
  type HouseMember,
  type HousePermission,
  type HouseRole,
} from "@/lib/house-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function MemberAccessClient({
  houseId,
  userId,
}: {
  houseId: string;
  userId: number;
}) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [house, setHouse] = useState<House | null>(null);
  const [member, setMember] = useState<HouseMember | null>(null);
  const [roles, setRoles] = useState<HouseRole[]>([]);
  const [permissions, setPermissions] = useState<HousePermission[]>([]);
  const [roleIds, setRoleIds] = useState<number[]>([]);
  const [permissionIds, setPermissionIds] = useState<number[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready" || !Number.isSafeInteger(userId) || userId <= 0) return;
    let active = true;
    Promise.all([
      getHouse(houseId),
      getHouseMembers(houseId),
      getHouseRoles(houseId),
      getPermissions(),
    ])
      .then(([loadedHouse, loadedMembers, loadedRoles, loadedPermissions]) => {
        if (!active) return;
        const loadedMember = loadedMembers.find((candidate) => candidate.id === userId) ?? null;
        setHouse(loadedHouse);
        setMember(loadedMember);
        setRoles(loadedRoles);
        setPermissions(loadedPermissions);
        setRoleIds(
          loadedRoles
            .filter((role) => loadedMember?.roles.includes(role.name))
            .map((role) => role.id),
        );
        setPermissionIds(
          loadedPermissions
            .filter((permission) => loadedMember?.permissions.includes(permission.name))
            .map((permission) => permission.id),
        );
      })
      .catch((loadError: unknown) => {
        if (active) {
          setPageError(loadError instanceof Error ? loadError.message : "Unable to load member access.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [authState, houseId, userId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (saving || loading) return;
    if (roleIds.length === 0) {
      setPageError("Each member must keep at least one House role.");
      return;
    }
    setSaving(true);
    setPageError("");
    try {
      await syncMemberAccess(houseId, userId, roleIds, permissionIds);
      router.push(`/admin/members/${userId}`);
    } catch (submitError: unknown) {
      setPageError(submitError instanceof Error ? submitError.message : "Unable to update member access.");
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
            Member access
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            {member && house ? `${member.name} · ${house.name}` : "Manage House-specific access."}
          </p>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="p-5">
          {loading ? (
            <p className="text-[0.9231rem] text-zinc-500">Loading access…</p>
          ) : member ? (
            <form onSubmit={handleSubmit} className="space-y-5">
              <fieldset className="space-y-2">
                <legend className="text-[0.9231rem] font-semibold">Assigned roles</legend>
                {roles.map((role) => (
                  <label key={role.id} className="flex items-center gap-2 text-[0.9231rem]">
                    <input
                      type="checkbox"
                      checked={roleIds.includes(role.id)}
                      onChange={(event) => {
                        const checked = event.currentTarget.checked;
                        setRoleIds((current) =>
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
              </fieldset>

              <fieldset className="space-y-2">
                <legend className="text-[0.9231rem] font-semibold">Direct permissions</legend>
                {permissions.map((permission) => (
                  <label key={permission.id} className="flex items-center gap-2 text-[0.9231rem]">
                    <input
                      type="checkbox"
                      checked={permissionIds.includes(permission.id)}
                      onChange={(event) => {
                        const checked = event.currentTarget.checked;
                        setPermissionIds((current) =>
                          checked
                            ? [...current, permission.id]
                            : current.filter((permissionId) => permissionId !== permission.id),
                        );
                      }}
                      className="h-4 w-4 accent-orange-600"
                    />
                    {permission.name}
                  </label>
                ))}
              </fieldset>

              <div className="flex flex-wrap gap-2">
                <Button type="submit" disabled={saving || roleIds.length === 0}>
                  {saving ? "Saving…" : "Save member access"}
                </Button>
                <Button type="button" variant="secondary" onClick={() => router.push(`/admin/members/${userId}`)}>
                  Cancel
                </Button>
              </div>
            </form>
          ) : (
            <Alert variant="error">This user is not assigned to the selected House.</Alert>
          )}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
