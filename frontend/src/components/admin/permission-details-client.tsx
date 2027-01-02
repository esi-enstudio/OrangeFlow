"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card, Skeleton, buttonClassName } from "@/components/ui";
import {
  deleteAdminPermission,
  getAdminPermission,
  type AdminPermission,
} from "@/lib/permission-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function PermissionDetailsClient({ permissionId }: { permissionId: number }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [permission, setPermission] = useState<AdminPermission | null>(null);
  const [loading, setLoading] = useState(true);
  const [deleting, setDeleting] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready" || !Number.isSafeInteger(permissionId) || permissionId <= 0) return;
    let active = true;
    getAdminPermission(permissionId)
      .then((loadedPermission) => {
        if (active) setPermission(loadedPermission);
      })
      .catch((loadError: unknown) => {
        if (active) setPageError(loadError instanceof Error ? loadError.message : "Unable to load permission.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [authState, permissionId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleDelete = async () => {
    if (!permission || deleting) return;
    setDeleting(true);
    setPageError("");
    try {
      await deleteAdminPermission(permission.id);
      router.replace("/admin/permissions");
    } catch (deleteError: unknown) {
      setConfirmDelete(false);
      setPageError(deleteError instanceof Error ? deleteError.message : "Unable to delete permission.");
    } finally {
      setDeleting(false);
    }
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Permissions"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[900px] space-y-5">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {loading ? (
          <Card className="p-5" role="status">
            <Skeleton className="h-64 w-full" />
          </Card>
        ) : permission ? (
          <>
            <header className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                  {permission.display_name || permission.name}
                </h1>
                <p className="mt-1 break-all text-[1rem] text-zinc-500 dark:text-zinc-400">
                  {permission.name}
                </p>
              </div>
              <div className="flex flex-wrap gap-2">
                <Link
                  href={`/admin/permissions/${permission.id}/edit`}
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
                  <Button variant="danger" size="small" disabled={deleting} onClick={() => setConfirmDelete(true)}>
                    Delete
                  </Button>
                )}
              </div>
            </header>

            <Card className="p-5">
              <dl className="grid gap-5 sm:grid-cols-2">
                <Detail label="Module" value={permission.module} />
                <Detail label="Guard" value={permission.guard_name} />
                <Detail label="Status" value={permission.is_active ? "Active" : "Inactive"} />
                <Detail label="Description" value={permission.description} />
              </dl>
            </Card>

            <div className="grid gap-3 sm:grid-cols-2">
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Roles using permission</p>
                <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">
                  {permission.role_usage_count ?? 0}
                </p>
              </Card>
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Users with direct permission</p>
                <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">
                  {permission.direct_user_usage_count ?? 0}
                </p>
              </Card>
            </div>
          </>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}

function Detail({ label, value }: { label: string; value: string | null }) {
  return (
    <div>
      <dt className="text-[0.8462rem] font-medium text-zinc-500">{label}</dt>
      <dd className="mt-1 break-words font-medium">{value?.trim() || "—"}</dd>
    </div>
  );
}
