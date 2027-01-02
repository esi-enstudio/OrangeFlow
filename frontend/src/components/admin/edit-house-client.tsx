"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { HouseForm } from "@/components/admin/house-form";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Card, Skeleton } from "@/components/ui";
import { getHouse, type House } from "@/lib/house-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function EditHouseClient({ houseId }: { houseId: string }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [house, setHouse] = useState<House | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready") return;

    let active = true;
    getHouse(houseId)
      .then((loadedHouse) => {
        if (active) setHouse(loadedHouse);
      })
      .catch((loadError: unknown) => {
        if (active) {
          setPageError(
            loadError instanceof Error ? loadError.message : "Unable to load this House.",
          );
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [authState, houseId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleSaved = (savedHouse: House) => {
    router.replace(`/admin/houses/${savedHouse.id}`);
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
            Edit House
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Update this House&apos;s business information.
          </p>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="p-5">
          {loading ? (
            <div className="grid gap-3 sm:grid-cols-2" role="status" aria-label="Loading House">
              {[0, 1, 2, 3, 4, 5].map((field) => (
                <Skeleton key={field} className="h-10 w-full" />
              ))}
            </div>
          ) : house ? (
            <HouseForm
              house={house}
              onSaved={handleSaved}
              cancelHref={`/admin/houses/${house.id}`}
            />
          ) : null}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
