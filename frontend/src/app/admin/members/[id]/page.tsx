import { Suspense } from "react";
import { MemberDetailsClient } from "@/components/admin/member-details-client";

export const instant = false;

export default function MemberDetailsPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading member…</div>}>
      <MemberDetailsRoute params={params} />
    </Suspense>
  );
}

async function MemberDetailsRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <MemberDetailsClient memberId={Number(id)} />;
}
