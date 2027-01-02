"use client";

import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { PermissionForm } from "@/components/admin/permission-form";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Card } from "@/components/ui";
import type { AdminPermission } from "@/lib/permission-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export default function CreatePermissionPage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleSaved = (permission: AdminPermission) => {
    router.replace(`/admin/permissions/${permission.id}`);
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
            Create permission
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Register a new key in the centralized permission catalog.
          </p>
        </header>
        <Card className="p-5">
          <PermissionForm onSaved={handleSaved} cancelHref="/admin/permissions" />
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
