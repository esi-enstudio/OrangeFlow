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
import { deleteAdminRole, getAdminRoles, type RoleListResponse } from "@/lib/role-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export default function AdminRolesPage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [data, setData] = useState<RoleListResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [houseId, setHouseId] = useState("");
  const [page, setPage] = useState(1);
  const [confirming, setConfirming] = useState<number | null>(null);
  const [busyId, setBusyId] = useState<number | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const loadRoles = useCallback(async () => {
    setLoading(true);
    setPageError("");
    try {
      const response = await getAdminRoles({
        search,
        house_id: houseId,
        page,
        per_page: 10,
      });
      setData(response);
    } catch (loadError: unknown) {
      setPageError(loadError instanceof Error ? loadError.message : "Unable to load roles.");
    } finally {
      setLoading(false);
    }
  }, [houseId, page, search]);

  useEffect(() => {
    if (authState !== "ready") return;
    const timer = window.setTimeout(() => {
      void loadRoles();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [authState, loadRoles]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleDelete = async (roleId: number) => {
    if (busyId !== null) return;
    setBusyId(roleId);
    setPageError("");
    setPageSuccess("");
    try {
      await deleteAdminRole(roleId);
      setConfirming(null);
      setPageSuccess("Role deleted.");
      await loadRoles();
    } catch (deleteError: unknown) {
      setConfirming(null);
      setPageError(deleteError instanceof Error ? deleteError.message : "Unable to delete role.");
    } finally {
      setBusyId(null);
    }
  };

  const roles = data?.roles ?? [];
  const meta = data?.meta;
  const houses = data?.filters.houses ?? [];

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Roles"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Roles
            </h1>
            <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
              Manage House-scoped roles and their permission assignments.
            </p>
          </div>
          <Link href="/admin/roles/create" className={buttonClassName({ size: "small" })}>
            <PlusIcon className="h-4 w-4" aria-hidden="true" />
            Create role
          </Link>
        </header>

        {pageError && <Alert variant="error">{pageError}</Alert>}
        {pageSuccess && <Alert variant="success">{pageSuccess}</Alert>}

        <Card className="overflow-hidden">
          <div className="flex flex-wrap gap-3 border-b border-zinc-100 p-5 dark:border-zinc-800">
            <div className="relative min-w-[240px] flex-1">
              <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-400" />
              <Input
                type="search"
                value={searchInput}
                onChange={(event) => setSearchInput(event.currentTarget.value)}
                placeholder="Search role name or description"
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
                    <TableHead>Role</TableHead>
                    <TableHead>House</TableHead>
                    <TableHead>Permissions</TableHead>
                    <TableHead>Members</TableHead>
                    <TableHead className="text-right">Actions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {roles.length === 0 ? (
                    <TableRow>
                      <TableCell colSpan={5} className="py-12 text-center text-zinc-500">No roles match your filters.</TableCell>
                    </TableRow>
                  ) : roles.map((role) => (
                    <TableRow key={role.id}>
                      <TableCell>
                        <Link href={`/admin/roles/${role.id}`} className="font-medium text-zinc-900 hover:text-orange-600 dark:text-zinc-100">
                          {role.name}
                        </Link>
                        {role.description && <p className="max-w-[300px] truncate text-[0.8462rem] text-zinc-500">{role.description}</p>}
                        {role.name === "member" && <Badge variant="blue">Default</Badge>}
                      </TableCell>
                      <TableCell>{role.house?.name ?? "—"}</TableCell>
                      <TableCell>{role.permissions.length}</TableCell>
                      <TableCell className="tabular-nums">{role.assigned_member_count}</TableCell>
                      <TableCell className="text-right">
                        {confirming === role.id ? (
                          <div className="flex flex-wrap justify-end gap-2">
                            <span className="text-[0.8462rem] text-red-600">Delete role?</span>
                            <Button variant="danger" size="compact" disabled={busyId !== null} onClick={() => void handleDelete(role.id)}>Confirm</Button>
                            <Button variant="secondary" size="compact" disabled={busyId !== null} onClick={() => setConfirming(null)}>Cancel</Button>
                          </div>
                        ) : (
                          <div className="flex flex-wrap justify-end gap-2">
                            <Link href={`/admin/roles/${role.id}`} className={buttonClassName({ variant: "secondary", size: "compact" })}>View</Link>
                            <Link href={`/admin/roles/${role.id}/edit`} className={buttonClassName({ variant: "secondary", size: "compact" })}>Edit</Link>
                            <Button
                              variant="danger"
                              size="compact"
                              disabled={busyId !== null || role.name === "member"}
                              onClick={() => setConfirming(role.id)}
                            >
                              Delete
                            </Button>
                          </div>
                        )}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
              <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p className="text-[0.8462rem] text-zinc-500">{meta?.total ? `Showing ${meta.from}–${meta.to} of ${meta.total}` : "No roles"}</p>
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
