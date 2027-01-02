import { Suspense } from "react";
import { EditHouseClient } from "@/components/admin/edit-house-client";

export const instant = false;

export default function EditHousePage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  return (
    <Suspense fallback={<div className="p-6">Loading House…</div>}>
      <EditHouseRoute params={params} />
    </Suspense>
  );
}

async function EditHouseRoute({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <EditHouseClient houseId={id} />;
}
