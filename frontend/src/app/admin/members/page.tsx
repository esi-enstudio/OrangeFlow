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
import { getAdminMembers, type MemberListResponse } from "@/lib/member-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

type MemberStatusFilter = "all" | "active" | "inactive";

export default function AdminMembersPage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [data, setData] = useState<MemberListResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [houseId, setHouseId] = useState("");
  const [status, setStatus] = useState<MemberStatusFilter>("all");
  const [page, setPage] = useState(1);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const loadMembers = useCallback(async () => {
    setLoading(true);
    setPageError("");
    try {
      const response = await getAdminMembers({
        search,
        house_id: houseId,
        status,
        page,
        per_page: 10,
      });
      setData(response);
      if (response.meta.last_page >= 1 && page > response.meta.last_page) {
        setPage(response.meta.last_page);
      }
    } catch (loadError: unknown) {
      setPageError(loadError instanceof Error ? loadError.message : "Unable to load members.");
    } finally {
      setLoading(false);
    }
  }, [houseId, page, search, status]);

  useEffect(() => {
    if (authState !== "ready") return;
    const timer = window.setTimeout(() => {
      void loadMembers();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [authState, loadMembers]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const members = data?.members ?? [];
  const meta = data?.meta;
  const counts = data?.counts ?? { total: 0, active: 0, inactive: 0 };
  const houses = data?.filters.houses ?? [];

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Members"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Members
            </h1>
            <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
              Manage global user accounts across their House memberships.
            </p>
          </div>
          <Link href="/admin/houses" className={buttonClassName({ size: "small" })}>
            <PlusIcon className="h-4 w-4" aria-hidden="true" />
            Assign member
          </Link>
        </header>

        {pageError && <Alert variant="error">{pageError}</Alert>}

        <div className="grid gap-3 sm:grid-cols-3">
          <Card className="p-4">
            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">Total members</p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">{counts.total}</p>
          </Card>
          <Card className="p-4">
            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">Active</p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums text-emerald-700 dark:text-emerald-400">{counts.active}</p>
          </Card>
          <Card className="p-4">
            <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">Inactive</p>
            <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums text-orange-700 dark:text-orange-400">{counts.inactive}</p>
          </Card>
        </div>

        <Card className="min-w-0 overflow-hidden">
          <div className="flex flex-wrap gap-3 border-b border-zinc-100 p-5 dark:border-zinc-800">
            <div className="relative min-w-[240px] flex-1">
              <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400" />
              <Input
                type="search"
                value={searchInput}
                onChange={(event) => setSearchInput(event.currentTarget.value)}
                placeholder="Search name, email, or phone"
                className="pl-9"
              />
            </div>
            <select
              value={houseId}
              onChange={(event) => {
                setHouseId(event.currentTarget.value);
                setPage(1);
              }}
              aria-label="Filter by House"
              className="rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
            >
              <option value="">All Houses</option>
              {houses.map((house) => (
                <option key={house.id} value={house.id}>{house.name} ({house.code})</option>
              ))}
            </select>
            <select
              value={status}
              onChange={(event) => {
                setStatus(event.currentTarget.value as MemberStatusFilter);
                setPage(1);
              }}
              aria-label="Filter member status"
              className="rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
            >
              <option value="all">All statuses</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>

          {loading && !data ? (
            <div className="space-y-3 p-5" role="status">
              {[0, 1, 2, 3].map((row) => <Skeleton key={row} className="h-12 w-full" />)}
            </div>
          ) : (
            <div className="p-5">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Member</TableHead>
                    <TableHead>Houses</TableHead>
                    <TableHead>Roles</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Details</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {members.length === 0 ? (
                    <TableRow>
                      <TableCell colSpan={5} className="py-12 text-center text-zinc-500">
                        No members match your filters.
                      </TableCell>
                    </TableRow>
                  ) : members.map((member) => (
                    <TableRow key={member.id}>
                      <TableCell>
                        <Link href={`/admin/members/${member.id}`} className="font-medium text-zinc-900 hover:text-orange-600 dark:text-zinc-100">
                          {member.name}
                        </Link>
                        <p className="text-[0.8462rem] text-zinc-500">{member.email}</p>
                      </TableCell>
                      <TableCell>
                        <p className="font-medium">{member.assigned_house_count}</p>
                        <p className="max-w-[220px] truncate text-[0.8462rem] text-zinc-500">
                          {member.houses.map((house) => house.name).join(", ") || "—"}
                        </p>
                      </TableCell>
                      <TableCell className="max-w-[220px] truncate text-[0.9231rem]">
                        {member.roles.join(", ") || "—"}
                      </TableCell>
                      <TableCell>
                        <Badge variant={member.membership_status === "active" ? "green" : "orange"}>
                          {member.membership_status === "active" ? "Active" : "Inactive"}
                        </Badge>
                      </TableCell>
                      <TableCell className="text-right">
                        <Link
                          href={`/admin/members/${member.id}`}
                          className={buttonClassName({ variant: "secondary", size: "compact" })}
                        >
                          View
                        </Link>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
              <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p className="text-[0.8462rem] text-zinc-500">
                  {meta?.total ? `Showing ${meta.from}–${meta.to} of ${meta.total}` : "No members"}
                </p>
                <div className="flex items-center gap-2">
                  <Button variant="secondary" size="compact" disabled={loading || page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))}>Previous</Button>
                  <span className="text-[0.8462rem]">Page {meta?.current_page ?? page} of {meta?.last_page ?? 1}</span>
                  <Button variant="secondary" size="compact" disabled={loading || !meta || page >= meta.last_page} onClick={() => setPage((value) => value + 1)}>Next</Button>
                </div>
              </div>
            </div>
          )}
        </Card>
      </div>
    </WorkspaceLayout>
  );
}
