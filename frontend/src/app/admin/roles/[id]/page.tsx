import { Suspense } from "react";
import { RoleDetailsClient } from "@/components/admin/role-details-client";

export const instant = false;

export default function RoleDetailsPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading role…</div>}>
      <RoleDetailsRoute params={params} />
    </Suspense>
  );
}

async function RoleDetailsRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <RoleDetailsClient roleId={Number(id)} />;
}
