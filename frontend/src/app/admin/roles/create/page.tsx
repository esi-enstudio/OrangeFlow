"use client";

import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { RoleForm } from "@/components/admin/role-form";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Card } from "@/components/ui";
import type { AdminRole } from "@/lib/role-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export default function CreateRolePage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleSaved = (role: AdminRole) => {
    router.replace(`/admin/roles/${role.id}`);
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
            Create role
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Select a House, name the role, and assign permissions by module.
          </p>
        </header>
        <Card className="p-5">
          <RoleForm onSaved={handleSaved} cancelHref="/admin/roles" />
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
