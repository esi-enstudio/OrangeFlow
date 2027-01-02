import { Suspense } from "react";
import { PermissionDetailsClient } from "@/components/admin/permission-details-client";

export const instant = false;

export default function PermissionDetailsPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading permission…</div>}>
      <PermissionDetailsRoute params={params} />
    </Suspense>
  );
}

async function PermissionDetailsRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <PermissionDetailsClient permissionId={Number(id)} />;
}
