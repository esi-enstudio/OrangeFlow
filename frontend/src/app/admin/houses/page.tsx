"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import {
  Alert,
  Badge,
  Button,
  Card,
  Input,
  Skeleton,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
  buttonClassName,
} from "@/components/ui";
import { PlusIcon, SearchIcon } from "@/components/icons";
import {
  archiveHouse,
  getAdminHouses,
  houseToInput,
  saveHouse,
  type House,
  type HouseListResponse,
} from "@/lib/house-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

type StatusFilter = "all" | "active" | "inactive";
type ConfirmAction = { id: string; action: "status" | "archive" };

const PAGE_SIZE = 10;

const selectClassName =
  "w-full rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 disabled:cursor-not-allowed disabled:bg-zinc-50 disabled:text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:disabled:bg-zinc-800";

const statusFilters: ReadonlyArray<{ value: StatusFilter; label: string }> = [
  { value: "all", label: "All" },
  { value: "active", label: "Active" },
  { value: "inactive", label: "Inactive" },
];

const sortOptions: ReadonlyArray<{ value: string; label: string }> = [
  { value: "name", label: "Name" },
  { value: "code", label: "Code" },
  { value: "region", label: "Region" },
  { value: "district", label: "District" },
  { value: "cluster", label: "Cluster" },
  { value: "is_active", label: "Status" },
  { value: "created_at", label: "Created date" },
  { value: "updated_at", label: "Updated date" },
];

export default function AdminHousesPage() {
  const router = useRouter();
  const { user, authState, error: authError } = useSuperAdminSession();
  const [data, setData] = useState<HouseListResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<StatusFilter>("all");
  const [region, setRegion] = useState("");
  const [district, setDistrict] = useState("");
  const [cluster, setCluster] = useState("");
  const [sort, setSort] = useState("name");
  const [direction, setDirection] = useState<"asc" | "desc">("asc");
  const [page, setPage] = useState(1);
  const [busyId, setBusyId] = useState<string | null>(null);
  const [confirming, setConfirming] = useState<ConfirmAction | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 350);

    return () => clearTimeout(timer);
  }, [searchInput]);

  const loadHouses = useCallback(async () => {
    setLoading(true);
    setPageError("");
    try {
      const response = await getAdminHouses({
        search,
        status,
        region,
        district,
        cluster,
        sort,
        direction,
        page,
        per_page: PAGE_SIZE,
      });
      setData(response);
      if (response.meta.last_page >= 1 && page > response.meta.last_page) {
        setPage(response.meta.last_page);
      }
    } catch (error) {
      setPageError(error instanceof Error ? error.message : "Unable to load Houses.");
    } finally {
      setLoading(false);
    }
  }, [search, status, region, district, cluster, sort, direction, page]);

  useEffect(() => {
    if (authState === "ready" && user) {
      const timer = window.setTimeout(() => {
        void loadHouses();
      }, 0);
      return () => window.clearTimeout(timer);
    }
  }, [authState, user, loadHouses]);

  const toggleStatus = async (house: House) => {
    if (busyId !== null) return;
    setBusyId(house.id);
    setPageError("");
    setPageSuccess("");
    try {
      const updated = await saveHouse(
        houseToInput(house, { is_active: !house.is_active }),
        house.id,
      );
      setConfirming(null);
      setPageSuccess(`${updated.name} was ${updated.is_active ? "activated" : "deactivated"}.`);
      await loadHouses();
    } catch (error) {
      setConfirming(null);
      setPageError(
        error instanceof Error ? error.message : "Unable to update this House's status.",
      );
    } finally {
      setBusyId(null);
    }
  };

  const handleArchive = async (house: House) => {
    if (busyId !== null) return;
    setBusyId(house.id);
    setPageError("");
    setPageSuccess("");
    try {
      await archiveHouse(house.id);
      setConfirming(null);
      setPageSuccess(`${house.name} was archived.`);
      await loadHouses();
    } catch (error) {
      setConfirming(null);
      setPageError(error instanceof Error ? error.message : "Unable to archive this House.");
    } finally {
      setBusyId(null);
    }
  };

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={authError} />;
  }

  const houses = data?.houses ?? [];
  const meta = data?.meta;
  const counts = data?.counts ?? { total: 0, active: 0, inactive: 0 };
  const filters = data?.filters ?? { regions: [], districts: [], clusters: [] };
  const hasFilters =
    searchInput.trim() !== "" ||
    status !== "all" ||
    region !== "" ||
    district !== "" ||
    cluster !== "";

  const clearFilters = () => {
    setSearchInput("");
    setSearch("");
    setStatus("all");
    setRegion("");
    setDistrict("");
    setCluster("");
    setPage(1);
  };

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Houses"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Houses
            </h1>
            <p className="mt-1 text-pretty text-[1rem] text-zinc-500 dark:text-zinc-400">
              View, search, and manage distribution Houses, their status, members, and roles.
            </p>
          </div>
          <Link
            href="/admin/houses/create"
            className={buttonClassName({ size: "small" })}
          >
            <PlusIcon className="h-4 w-4" aria-hidden="true" />
            Create House
          </Link>
        </header>

        <div className="space-y-3" aria-live="polite">
          {pageError && <Alert variant="error">{pageError}</Alert>}
          {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}
        </div>

        <div className="grid gap-3 sm:grid-cols-3">
          <Card className="p-4">
            <p className="text-[0.8462rem] font-medium text-zinc-500 dark:text-zinc-400">
              Total Houses
            </p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums text-zinc-900 dark:text-zinc-100">
              {counts.total}
            </p>
          </Card>
          <Card className="p-4">
            <p className="text-[0.8462rem] font-medium text-zinc-500 dark:text-zinc-400">
              Active Houses
            </p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">
              {counts.active}
            </p>
          </Card>
          <Card className="p-4">
            <p className="text-[0.8462rem] font-medium text-zinc-500 dark:text-zinc-400">
              Inactive Houses
            </p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums text-orange-700 dark:text-orange-400">
              {counts.inactive}
            </p>
          </Card>
        </div>

        <Card className="min-w-0 overflow-hidden">
          <div className="space-y-4 border-b border-zinc-100 p-5 dark:border-zinc-800">
            <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_repeat(3,minmax(0,0.5fr))]">
              <div className="group relative min-w-0">
                <SearchIcon
                  aria-hidden="true"
                  className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400 transition-colors group-focus-within:text-orange-600 dark:text-zinc-500 dark:group-focus-within:text-orange-400"
                />
                <Input
                  type="search"
                  value={searchInput}
                  onChange={(event) => setSearchInput(event.currentTarget.value)}
                  placeholder="Search Houses by name or code"
                  aria-label="Search Houses by name or code"
                  autoComplete="off"
                  spellCheck={false}
                  className="pl-9"
                />
              </div>
              <select
                aria-label="Filter by region"
                value={region}
                onChange={(event) => {
                  setRegion(event.currentTarget.value);
                  setPage(1);
                }}
                className={selectClassName}
              >
                <option value="">All regions</option>
                {filters.regions.map((value) => (
                  <option key={value} value={value}>
                    {value}
                  </option>
                ))}
              </select>
              <select
                aria-label="Filter by district"
                value={district}
                onChange={(event) => {
                  setDistrict(event.currentTarget.value);
                  setPage(1);
                }}
                className={selectClassName}
              >
                <option value="">All districts</option>
                {filters.districts.map((value) => (
                  <option key={value} value={value}>
                    {value}
                  </option>
                ))}
              </select>
              <select
                aria-label="Filter by cluster"
                value={cluster}
                onChange={(event) => {
                  setCluster(event.currentTarget.value);
                  setPage(1);
                }}
                className={selectClassName}
              >
                <option value="">All clusters</option>
                {filters.clusters.map((value) => (
                  <option key={value} value={value}>
                    {value}
                  </option>
                ))}
              </select>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex flex-wrap gap-1.5" role="group" aria-label="Filter Houses by status">
                {statusFilters.map((filter) => {
                  const active = status === filter.value;
                  return (
                    <button
                      key={filter.value}
                      type="button"
                      aria-pressed={active}
                      onClick={() => {
                        setStatus(filter.value);
                        setPage(1);
                      }}
                      className={`rounded-md border px-2 py-1 text-[0.8462rem] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-orange-600 ${
                        active
                          ? "border-orange-300 bg-orange-50 text-orange-700 dark:border-orange-700 dark:bg-orange-500/10 dark:text-orange-200"
                          : "border-zinc-200 text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-400 dark:hover:bg-zinc-800"
                      }`}
                    >
                      {filter.label}
                    </button>
                  );
                })}
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <select
                  aria-label="Sort Houses by"
                  value={sort}
                  onChange={(event) => {
                    setSort(event.currentTarget.value);
                    setPage(1);
                  }}
                  className="w-auto rounded-lg border border-zinc-300 bg-white px-3 py-2 text-[0.9231rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"
                >
                  {sortOptions.map((option) => (
                    <option key={option.value} value={option.value}>
                      Sort: {option.label}
                    </option>
                  ))}
                </select>
                <select
                  aria-label="Sort direction"
                  value={direction}
                  onChange={(event) => {
                    setDirection(event.currentTarget.value === "desc" ? "desc" : "asc");
                    setPage(1);
                  }}
                  className="w-auto rounded-lg border border-zinc-300 bg-white px-3 py-2 text-[0.9231rem] text-zinc-900 outline-none transition focus:border-orange-500 focus:ring-2 focus:ring-orange-500/20 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100"
                >
                  <option value="asc">Ascending</option>
                  <option value="desc">Descending</option>
                </select>
                {hasFilters && (
                  <Button variant="secondary" size="compact" onClick={clearFilters}>
                    Clear filters
                  </Button>
                )}
              </div>
            </div>
          </div>

          {loading && !data ? (
            <div className="space-y-3 p-5" role="status" aria-label="Loading Houses">
              {[0, 1, 2, 3].map((row) => (
                <div key={row} className="flex items-center justify-between gap-4">
                  <div className="min-w-0 flex-1 space-y-1.5">
                    <Skeleton className="h-4 w-40" />
                    <Skeleton className="h-3.5 w-24" />
                  </div>
                  <Skeleton className="h-9 w-40" />
                </div>
              ))}
            </div>
          ) : (
            <div className="space-y-3 p-5">
              {loading && (
                <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400" role="status">
                  Updating Houses…
                </p>
              )}
              <Table className="whitespace-nowrap">
                <TableHeader>
                  <TableRow>
                    <TableHead className="w-14">SL</TableHead>
                    <TableHead>House</TableHead>
                    <TableHead>Code</TableHead>
                    <TableHead>Region</TableHead>
                    <TableHead>District</TableHead>
                    <TableHead>Cluster</TableHead>
                    <TableHead>Members</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {houses.length === 0 ? (
                    <TableRow>
                      <TableCell
                        colSpan={9}
                        className="py-12 text-center text-[0.9231rem] text-zinc-500 dark:text-zinc-400"
                      >
                        <p>
                          {hasFilters
                            ? "No Houses match your search or filters."
                            : "No Houses have been created yet."}
                        </p>
                        <div className="mt-3 flex flex-wrap items-center justify-center gap-2">
                          {hasFilters && (
                            <Button variant="secondary" size="compact" onClick={clearFilters}>
                              Clear filters
                            </Button>
                          )}
                          <Link
                            href="/admin/houses/create"
                            className={buttonClassName({ variant: "secondary", size: "compact" })}
                          >
                            <PlusIcon className="h-3.5 w-3.5" aria-hidden="true" />
                            Create House
                          </Link>
                        </div>
                      </TableCell>
                    </TableRow>
                  ) : (
                    houses.map((house, index) => {
                      const isBusy = busyId === house.id;
                      const isConfirming = confirming?.id === house.id;
                      const serial = (meta?.from ?? 1) + index;
                      return (
                        <TableRow key={house.id}>
                          <TableCell className="text-[0.9231rem] tabular-nums text-zinc-500 dark:text-zinc-400">
                            {serial}
                          </TableCell>
                          <TableCell>
                            <Link
                              href={`/admin/houses/${house.id}`}
                              className="font-medium text-zinc-900 hover:text-orange-600 hover:underline dark:text-zinc-100 dark:hover:text-orange-400"
                            >
                              {house.name}
                            </Link>
                          </TableCell>
                          <TableCell className="text-[0.9231rem]">{house.code}</TableCell>
                          <TableCell className="text-[0.9231rem]">{house.region ?? "—"}</TableCell>
                          <TableCell className="text-[0.9231rem]">{house.district ?? "—"}</TableCell>
                          <TableCell className="text-[0.9231rem]">{house.cluster ?? "—"}</TableCell>
                          <TableCell className="text-[0.9231rem] tabular-nums">
                            {house.members_count}
                          </TableCell>
                          <TableCell>
                            <Badge variant={house.is_active ? "green" : "orange"}>
                              {house.is_active ? "Active" : "Inactive"}
                            </Badge>
                          </TableCell>
                          <TableCell className="whitespace-nowrap">
                            {isConfirming ? (
                              <div
                                className="flex flex-wrap items-center justify-end gap-1.5"
                                role="group"
                                aria-label={
                                  confirming.action === "archive"
                                    ? `Confirm archiving ${house.name}`
                                    : `Confirm status change for ${house.name}`
                                }
                              >
                                <span
                                  className={`text-[0.8462rem] ${
                                    confirming.action === "archive"
                                      ? "text-red-600 dark:text-red-400"
                                      : "text-orange-600 dark:text-orange-400"
                                  }`}
                                >
                                  {confirming.action === "archive"
                                    ? "Archive this House?"
                                    : house.is_active
                                      ? "Deactivate this House?"
                                      : "Activate this House?"}
                                </span>
                                <Button
                                  variant={confirming.action === "archive" ? "danger" : "secondary"}
                                  size="compact"
                                  disabled={isBusy}
                                  onClick={() =>
                                    confirming.action === "archive"
                                      ? void handleArchive(house)
                                      : void toggleStatus(house)
                                  }
                                >
                                  {isBusy
                                    ? "Saving…"
                                    : confirming.action === "archive"
                                      ? "Confirm archive"
                                      : "Confirm"}
                                </Button>
                                <Button
                                  variant="secondary"
                                  size="compact"
                                  disabled={isBusy}
                                  onClick={() => setConfirming(null)}
                                >
                                  Cancel
                                </Button>
                              </div>
                            ) : (
                              <div className="flex flex-nowrap items-center justify-end gap-1.5">
                                <Link
                                  href={`/admin/houses/${house.id}`}
                                  className={buttonClassName({ variant: "secondary", size: "compact" })}
                                >
                                  View
                                </Link>
                                <Link
                                  href={`/admin/houses/${house.id}/edit`}
                                  className={buttonClassName({ variant: "secondary", size: "compact" })}
                                >
                                  Edit
                                </Link>
                                <Button
                                  variant="secondary"
                                  size="compact"
                                  disabled={busyId !== null}
                                  onClick={() => setConfirming({ id: house.id, action: "status" })}
                                >
                                  {house.is_active ? "Deactivate" : "Activate"}
                                </Button>
                                <Button
                                  variant="danger"
                                  size="compact"
                                  disabled={busyId !== null}
                                  onClick={() => setConfirming({ id: house.id, action: "archive" })}
                                >
                                  Archive
                                </Button>
                              </div>
                            )}
                          </TableCell>
                        </TableRow>
                      );
                    })
                  )}
                </TableBody>
              </Table>
              <div className="flex flex-wrap items-center justify-between gap-3">
                <p
                  role="status"
                  aria-live="polite"
                  className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                >
                  {meta && meta.total > 0
                    ? `Showing ${meta.from}–${meta.to} of ${meta.total} ${meta.total === 1 ? "House" : "Houses"}`
                    : "No Houses to show"}
                </p>
                <div className="flex items-center gap-2">
                  <Button
                    variant="secondary"
                    size="compact"
                    disabled={loading || page <= 1}
                    onClick={() => setPage((current) => Math.max(1, current - 1))}
                  >
                    Previous
                  </Button>
                  <span className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                    Page {meta?.current_page ?? page} of {meta?.last_page ?? 1}
                  </span>
                  <Button
                    variant="secondary"
                    size="compact"
                    disabled={loading || !meta || page >= meta.last_page}
                    onClick={() => setPage((current) => current + 1)}
                  >
                    Next
                  </Button>
                </div>
              </div>
            </div>
          )}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
