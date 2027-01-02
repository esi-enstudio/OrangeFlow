"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { RoleForm } from "@/components/admin/role-form";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Card, Skeleton } from "@/components/ui";
import { getAdminRole, type AdminRole } from "@/lib/role-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function EditRoleClient({ roleId }: { roleId: number }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [role, setRole] = useState<AdminRole | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready" || !Number.isSafeInteger(roleId) || roleId <= 0) return;
    let active = true;
    getAdminRole(roleId)
      .then((loadedRole) => {
        if (active) setRole(loadedRole);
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

  const handleSaved = (savedRole: AdminRole) => {
    router.replace(`/admin/roles/${savedRole.id}`);
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Roles"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[900px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Edit role
          </h1>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="p-5">
          {loading ? (
            <div className="space-y-3" role="status">
              <Skeleton className="h-10 w-full" />
              <Skeleton className="h-24 w-full" />
            </div>
          ) : role ? (
            <RoleForm role={role} onSaved={handleSaved} cancelHref={`/admin/roles/${role.id}`} />
          ) : null}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
