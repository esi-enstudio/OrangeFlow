"use client";

import Image from "next/image";
import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { HouseActivityPanel } from "@/components/admin/house-activity-panel";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { HouseMembersPanel } from "@/components/admin/house-members-panel";
import { HouseRolesPanel } from "@/components/admin/house-roles-panel";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Badge, Button, Card, Skeleton, buttonClassName } from "@/components/ui";
import {
  archiveHouse,
  getHouse,
  houseToInput,
  saveHouse,
  type House,
} from "@/lib/house-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

type HouseTab = "Overview" | "Members" | "Roles" | "Activity";

const tabs: ReadonlyArray<HouseTab> = ["Overview", "Members", "Roles", "Activity"];

export function HouseDetailsClient({ houseId }: { houseId: string }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [house, setHouse] = useState<House | null>(null);
  const [tab, setTab] = useState<HouseTab>("Overview");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [confirmArchive, setConfirmArchive] = useState(false);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");

  const loadHouse = useCallback(async () => {
    setPageError("");
    try {
      setHouse(await getHouse(houseId));
    } catch (loadError: unknown) {
      setPageError(loadError instanceof Error ? loadError.message : "Unable to load this House.");
    } finally {
      setLoading(false);
    }
  }, [houseId]);

  useEffect(() => {
    if (authState !== "ready") return;
    const timer = window.setTimeout(() => {
      void loadHouse();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [authState, loadHouse]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const toggleStatus = async () => {
    if (!house || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      const updated = await saveHouse(
        houseToInput(house, { is_active: !house.is_active }),
        house.id,
      );
      setHouse(updated);
      setPageSuccess(`${updated.name} was ${updated.is_active ? "activated" : "deactivated"}.`);
    } catch (statusError: unknown) {
      setPageError(statusError instanceof Error ? statusError.message : "Unable to update this House status.");
    } finally {
      setSaving(false);
    }
  };

  const handleArchive = async () => {
    if (!house || saving) return;
    setSaving(true);
    setPageError("");
    setPageSuccess("");
    try {
      await archiveHouse(house.id);
      router.replace("/admin/houses");
    } catch (archiveError: unknown) {
      setConfirmArchive(false);
      setPageError(archiveError instanceof Error ? archiveError.message : "Unable to archive this House.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Houses"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}

        {loading ? (
          <Card className="space-y-3 p-5" role="status" aria-label="Loading House details">
            <Skeleton className="h-8 w-64 max-w-full" />
            <Skeleton className="h-5 w-32" />
            <Skeleton className="h-10 w-full" />
          </Card>
        ) : house ? (
          <>
            <header className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                    {house.name}
                  </h1>
                  <Badge variant={house.is_active ? "green" : "orange"}>
                    {house.is_active ? "Active" : "Inactive"}
                  </Badge>
                </div>
                <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">{house.code}</p>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <Link
                  href={`/admin/houses/${house.id}/edit`}
                  className={buttonClassName({ variant: "secondary", size: "small" })}
                >
                  Edit
                </Link>
                <Button variant="secondary" size="small" disabled={saving} onClick={() => void toggleStatus()}>
                  {house.is_active ? "Deactivate" : "Activate"}
                </Button>
                {confirmArchive ? (
                  <>
                    <Button variant="danger" size="small" disabled={saving} onClick={() => void handleArchive()}>
                      Confirm archive
                    </Button>
                    <Button variant="secondary" size="small" disabled={saving} onClick={() => setConfirmArchive(false)}>
                      Cancel
                    </Button>
                  </>
                ) : (
                  <Button variant="danger" size="small" disabled={saving} onClick={() => setConfirmArchive(true)}>
                    Archive
                  </Button>
                )}
              </div>
            </header>

            <div className="flex flex-wrap gap-1.5 border-b border-zinc-200 dark:border-zinc-800" role="tablist" aria-label="House details">
              {tabs.map((tabName) => (
                <button
                  key={tabName}
                  type="button"
                  role="tab"
                  aria-selected={tab === tabName}
                  onClick={() => setTab(tabName)}
                  className={`border-b-2 px-3 py-2.5 text-[0.9231rem] font-medium transition-colors ${
                    tab === tabName
                      ? "border-orange-600 text-orange-700 dark:text-orange-400"
                      : "border-transparent text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100"
                  }`}
                >
                  {tabName}
                </button>
              ))}
            </div>

            {tab === "Overview" && (
              <Card className="p-5">
                {(house.banner_url || house.logo_url) && (
                  <div className="mb-5 flex flex-wrap items-start gap-4">
                    {house.banner_url && (
                      <Image
                        src={house.banner_url}
                        alt={`${house.name} banner`}
                        width={960}
                        height={240}
                        unoptimized
                        className="max-h-48 w-full rounded-lg border border-zinc-200 object-cover dark:border-zinc-700"
                      />
                    )}
                    {house.logo_url && (
                      <Image
                        src={house.logo_url}
                        alt={`${house.name} logo`}
                        width={128}
                        height={128}
                        unoptimized
                        className="h-24 w-24 rounded-lg border border-zinc-200 object-contain dark:border-zinc-700"
                      />
                    )}
                  </div>
                )}
                <dl className="grid gap-x-8 gap-y-5 sm:grid-cols-2 lg:grid-cols-3">
                  <OverviewItem label="House Code" value={house.code} />
                  <OverviewItem label="House Name" value={house.name} />
                  <OverviewItem label="District" value={house.district} />
                  <OverviewItem label="Region" value={house.region} />
                  <OverviewItem label="Warehouse Region" value={house.wh_region} />
                  <OverviewItem label="Cluster" value={house.cluster} />
                  <OverviewItem label="Email" value={house.email} />
                  <OverviewItem label="Lifting Date" value={house.lifting_date} />
                  <OverviewItem label="Members" value={String(house.members_count)} />
                  <OverviewItem label="Roles" value={String(house.roles_count)} />
                  <OverviewItem
                    label="Coordinates"
                    value={
                      house.latitude !== null || house.longitude !== null
                        ? `${house.latitude ?? "—"}, ${house.longitude ?? "—"}`
                        : null
                    }
                  />
                  <OverviewItem label="BTS ID" value={house.bts_id} />
                  <OverviewItem label="Address" value={house.address} />
                </dl>
              </Card>
            )}
            {tab === "Members" && (
              <HouseMembersPanel houseId={house.id} houseName={house.name} onChanged={() => void loadHouse()} />
            )}
            {tab === "Roles" && (
              <HouseRolesPanel houseId={house.id} houseName={house.name} onChanged={() => void loadHouse()} />
            )}
            {tab === "Activity" && <HouseActivityPanel houseId={house.id} />}
          </>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}

function OverviewItem({ label, value }: { label: string; value: string | null }) {
  return (
    <div>
      <dt className="text-[0.8462rem] font-medium text-zinc-500 dark:text-zinc-400">{label}</dt>
      <dd className="mt-1 break-words text-[1rem] font-medium text-zinc-900 dark:text-zinc-100">
        {value?.trim() || "—"}
      </dd>
    </div>
  );
}
