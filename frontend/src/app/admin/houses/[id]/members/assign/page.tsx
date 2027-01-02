import { Suspense } from "react";
import { AssignMemberClient } from "@/components/admin/assign-member-client";

export const instant = false;

export default function AssignMemberPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading assignment…</div>}>
      <AssignMemberRoute params={params} />
    </Suspense>
  );
}

async function AssignMemberRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <AssignMemberClient houseId={id} />;
}
