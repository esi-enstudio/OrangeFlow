import { Suspense } from "react";
import { HouseDetailsClient } from "@/components/admin/house-details-client";

export const instant = false;

export default function HouseDetailsPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading House…</div>}>
      <HouseDetailsRoute params={params} />
    </Suspense>
  );
}

async function HouseDetailsRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <HouseDetailsClient houseId={id} />;
}
