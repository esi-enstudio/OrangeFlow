"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Badge, Button, Card, Skeleton, buttonClassName } from "@/components/ui";
import {
  deleteAdminRole,
  getAdminRole,
  getRoleActivity,
  type AdminRole,
  type RoleActivityEntry,
} from "@/lib/role-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function RoleDetailsClient({ roleId }: { roleId: number }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [role, setRole] = useState<AdminRole | null>(null);
  const [activity, setActivity] = useState<RoleActivityEntry[]>([]);
  const [loading, setLoading] = useState(true);
  const [deleting, setDeleting] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready" || !Number.isSafeInteger(roleId) || roleId <= 0) return;
    let active = true;
    Promise.all([getAdminRole(roleId), getRoleActivity(roleId)])
      .then(([loadedRole, loadedActivity]) => {
        if (!active) return;
        setRole(loadedRole);
        setActivity(loadedActivity);
      })
      .catch((loadError: unknown) => {
        if (active) setPageError(loadError instanceof Error ? loadError.message : "Unable to load role.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [authState, roleId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleDelete = async () => {
    if (!role || deleting) return;
    setDeleting(true);
    setPageError("");
    try {
      await deleteAdminRole(role.id);
      router.replace("/admin/roles");
    } catch (deleteError: unknown) {
      setConfirmDelete(false);
      setPageError(deleteError instanceof Error ? deleteError.message : "Unable to delete role.");
    } finally {
      setDeleting(false);
    }
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Roles"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {loading ? (
          <Card className="space-y-3 p-5" role="status">
            <Skeleton className="h-8 w-64" />
            <Skeleton className="h-5 w-48" />
            <Skeleton className="h-32 w-full" />
          </Card>
        ) : role ? (
          <>
            <header className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                    {role.name}
                  </h1>
                  {role.name === "member" && <Badge variant="blue">Default</Badge>}
                </div>
                {role.description && (
                  <p className="mt-1 max-w-[700px] text-[1rem] text-zinc-500 dark:text-zinc-400">
                    {role.description}
                  </p>
                )}
              </div>
              <div className="flex flex-wrap gap-2">
                <Link
                  href={`/admin/roles/${role.id}/edit`}
                  className={buttonClassName({ variant: "secondary", size: "small" })}
                >
                  Edit
                </Link>
                {confirmDelete ? (
                  <>
                    <Button variant="danger" size="small" disabled={deleting} onClick={() => void handleDelete()}>
                      Confirm delete
                    </Button>
                    <Button variant="secondary" size="small" disabled={deleting} onClick={() => setConfirmDelete(false)}>
                      Cancel
                    </Button>
                  </>
                ) : (
                  <Button
                    variant="danger"
                    size="small"
                    disabled={deleting || role.name === "member"}
                    onClick={() => setConfirmDelete(true)}
                  >
                    Delete
                  </Button>
                )}
              </div>
            </header>

            <div className="grid gap-3 sm:grid-cols-3">
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">House</p>
                <p className="mt-1 font-semibold">{role.house?.name ?? "—"}</p>
              </Card>
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Permissions</p>
                <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">{role.permissions.length}</p>
              </Card>
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Assigned members</p>
                <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">{role.assigned_member_count}</p>
              </Card>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
              <Card className="overflow-hidden">
                <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                  <h2 className="font-semibold">Role permissions</h2>
                </div>
                {role.permissions.length === 0 ? (
                  <p className="p-5 text-[0.9231rem] text-zinc-500">No permissions assigned.</p>
                ) : (
                  <div className="flex flex-wrap gap-2 p-5">
                    {role.permissions.map((permission) => (
                      <Badge key={permission.id} variant="blue">{permission.name}</Badge>
                    ))}
                  </div>
                )}
              </Card>

              <Card className="overflow-hidden">
                <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                  <h2 className="font-semibold">Assigned members</h2>
                </div>
                {role.assigned_members.length === 0 ? (
                  <p className="p-5 text-[0.9231rem] text-zinc-500">No members assigned.</p>
                ) : (
                  <ul className="divide-y divide-zinc-100 dark:divide-zinc-800">
                    {role.assigned_members.map((member) => (
                      <li key={member.id} className="p-5">
                        <Link href={`/admin/members/${member.id}`} className="font-medium hover:text-orange-600">
                          {member.name}
                        </Link>
                        <p className="text-[0.8462rem] text-zinc-500">{member.email}</p>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            </div>

            <Card className="overflow-hidden">
              <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                <h2 className="font-semibold">Role change history</h2>
              </div>
              {activity.length === 0 ? (
                <p className="p-5 text-[0.9231rem] text-zinc-500">No activity recorded.</p>
              ) : (
                <ol className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {activity.map((entry) => (
                    <li key={entry.id} className="p-5">
                      <p className="font-medium">{formatRoleEvent(entry.event)}</p>
                      <p className="mt-1 text-[0.8462rem] text-zinc-500">
                        By {entry.actor?.name ?? "System"} · {formatDate(entry.created_at)}
                      </p>
                    </li>
                  ))}
                </ol>
              )}
            </Card>
          </>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}

function formatRoleEvent(event: string): string {
  const labels: Record<string, string> = {
    "role.created": "Role created",
    "role.updated": "Role updated",
    "role.deleted": "Role deleted",
  };
  return labels[event] ?? event;
}

function formatDate(value: string | null): string {
  if (!value) return "Unknown date";
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? "Unknown date"
    : new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(date);
}
