"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { PermissionForm } from "@/components/admin/permission-form";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Card, Skeleton } from "@/components/ui";
import {
  getAdminPermission,
  type AdminPermission,
} from "@/lib/permission-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function EditPermissionClient({ permissionId }: { permissionId: number }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [permission, setPermission] = useState<AdminPermission | null>(null);
  const [loading, setLoading] = useState(true);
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

  const handleSaved = (savedPermission: AdminPermission) => {
    router.replace(`/admin/permissions/${savedPermission.id}`);
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Permissions"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[800px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Edit permission
          </h1>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="p-5">
          {loading ? (
            <Skeleton className="h-64 w-full" />
          ) : permission ? (
            <PermissionForm
              permission={permission}
              onSaved={handleSaved}
              cancelHref={`/admin/permissions/${permission.id}`}
            />
          ) : null}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
