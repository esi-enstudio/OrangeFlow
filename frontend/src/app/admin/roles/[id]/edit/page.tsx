import { Suspense } from "react";
import { EditRoleClient } from "@/components/admin/edit-role-client";

export const instant = false;

export default function EditRolePage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading role…</div>}>
      <EditRoleRoute params={params} />
    </Suspense>
  );
}

async function EditRoleRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <EditRoleClient roleId={Number(id)} />;
}
