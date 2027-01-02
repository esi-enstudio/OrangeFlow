"use client";

import { useRouter } from "next/navigation";
import { HouseForm } from "@/components/admin/house-form";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Card } from "@/components/ui";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";
import type { House } from "@/lib/house-management";

export default function CreateHousePage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleSaved = (house: House) => {
    router.replace(`/admin/houses/${house.id}`);
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Houses"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[900px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Create House
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Add a distribution House and set its business information.
          </p>
        </header>
        <Card className="p-5">
          <HouseForm
            onSaved={handleSaved}
            cancelHref="/admin/houses"
          />
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
