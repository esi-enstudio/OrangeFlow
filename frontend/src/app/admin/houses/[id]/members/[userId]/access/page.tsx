import { Suspense } from "react";
import { MemberAccessClient } from "@/components/admin/member-access-client";

export const instant = false;

export default function MemberAccessPage({
  params,
}: {
  params: Promise<{ id: string; userId: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading member access…</div>}>
      <MemberAccessRoute params={params} />
    </Suspense>
  );
}

async function MemberAccessRoute({
  params,
}: {
  params: Promise<{ id: string; userId: string }>;
}) {
  const { id, userId } = await params;
  return <MemberAccessClient houseId={id} userId={Number(userId)} />;
}
