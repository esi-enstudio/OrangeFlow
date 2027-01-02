import { Suspense } from "react";
import { EditPermissionClient } from "@/components/admin/edit-permission-client";

export const instant = false;

export default function EditPermissionPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading permission…</div>}>
      <EditPermissionRoute params={params} />
    </Suspense>
  );
}

async function EditPermissionRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <EditPermissionClient permissionId={Number(id)} />;
}
