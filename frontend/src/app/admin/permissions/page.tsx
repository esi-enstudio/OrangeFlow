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
  deleteAdminPermission,
  getAdminPermissions,
  type PermissionListResponse,
} from "@/lib/permission-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

type PermissionStatus = "all" | "active" | "inactive";

export default function AdminPermissionsPage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [data, setData] = useState<PermissionListResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");
  const [pageSuccess, setPageSuccess] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [moduleName, setModuleName] = useState("");
  const [status, setStatus] = useState<PermissionStatus>("all");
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

  const loadPermissions = useCallback(async () => {
    setLoading(true);
    setPageError("");
    try {
      const response = await getAdminPermissions({
        search,
        module: moduleName,
        status,
        page,
        per_page: 10,
      });
      setData(response);
    } catch (loadError: unknown) {
      setPageError(loadError instanceof Error ? loadError.message : "Unable to load permissions.");
    } finally {
      setLoading(false);
    }
  }, [moduleName, page, search, status]);

  useEffect(() => {
    if (authState !== "ready") return;
    const timer = window.setTimeout(() => {
      void loadPermissions();
    }, 0);
    return () => window.clearTimeout(timer);
  }, [authState, loadPermissions]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const handleDelete = async (permissionId: number) => {
    if (busyId !== null) return;
    setBusyId(permissionId);
    setPageError("");
    setPageSuccess("");
    try {
      await deleteAdminPermission(permissionId);
      setConfirming(null);
      setPageSuccess("Permission deleted.");
      await loadPermissions();
    } catch (deleteError: unknown) {
      setConfirming(null);
      setPageError(deleteError instanceof Error ? deleteError.message : "Unable to delete permission.");
    } finally {
      setBusyId(null);
    }
  };

  const permissions = data?.permissions ?? [];
  const meta = data?.meta;
  const modules = data?.filters.modules ?? [];
  const groups = permissions.reduce<Record<string, typeof permissions>>((acc, permission) => {
    const key = permission.module?.trim() || "General";
    acc[key] ??= [];
    acc[key].push(permission);
    return acc;
  }, {});

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Permissions"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header className="flex flex-wrap items-end justify-between gap-3">
          <div>
            <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
              Permissions
            </h1>
            <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
              Centralized permission catalog grouped by module.
            </p>
          </div>
          <Link href="/admin/permissions/create" className={buttonClassName({ size: "small" })}>
            <PlusIcon className="h-4 w-4" aria-hidden="true" />
            Create permission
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
                placeholder="Search key, display name, or description"
                className="pl-9"
              />
            </div>
            <select
              value={moduleName}
              onChange={(event) => {
                setModuleName(event.currentTarget.value);
                setPage(1);
              }}
              aria-label="Filter by module"
              className="rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
            >
              <option value="">All modules</option>
              {modules.map((module) => (
                <option key={module} value={module}>{module}</option>
              ))}
            </select>
            <select
              value={status}
              onChange={(event) => {
                setStatus(event.currentTarget.value as PermissionStatus);
                setPage(1);
              }}
              aria-label="Filter permission status"
              className="rounded-lg border border-zinc-300 bg-white px-3 py-2.5 text-[1rem] dark:border-zinc-700 dark:bg-zinc-900"
            >
              <option value="all">All statuses</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>

          {loading && !data ? (
            <p className="p-5 text-[0.9231rem] text-zinc-500" role="status">Loading permissions…</p>
          ) : (
            <div className="space-y-5 p-5">
              {Object.entries(groups).sort(([a], [b]) => a.localeCompare(b)).map(([groupName, groupPermissions]) => (
                <Card key={groupName} className="overflow-hidden">
                  <div className="border-b border-zinc-100 px-5 py-3 dark:border-zinc-800">
                    <h2 className="font-semibold">{groupName}</h2>
                  </div>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Permission</TableHead>
                        <TableHead>Key</TableHead>
                        <TableHead>Guard</TableHead>
                        <TableHead>Status</TableHead>
                        <TableHead className="text-right">Actions</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {groupPermissions.map((permission) => (
                        <TableRow key={permission.id}>
                          <TableCell>
                            <Link href={`/admin/permissions/${permission.id}`} className="font-medium hover:text-orange-600">
                              {permission.display_name || permission.name}
                            </Link>
                            {permission.description && (
                              <p className="max-w-[300px] truncate text-[0.8462rem] text-zinc-500">{permission.description}</p>
                            )}
                          </TableCell>
                          <TableCell className="break-all text-[0.9231rem]">{permission.name}</TableCell>
                          <TableCell>{permission.guard_name}</TableCell>
                          <TableCell>
                            <Badge variant={permission.is_active ? "green" : "orange"}>
                              {permission.is_active ? "Active" : "Inactive"}
                            </Badge>
                          </TableCell>
                          <TableCell className="text-right">
                            {confirming === permission.id ? (
                              <div className="flex flex-wrap justify-end gap-2">
                                <span className="text-[0.8462rem] text-red-600">Delete permission?</span>
                                <Button variant="danger" size="compact" disabled={busyId !== null} onClick={() => void handleDelete(permission.id)}>Confirm</Button>
                                <Button variant="secondary" size="compact" disabled={busyId !== null} onClick={() => setConfirming(null)}>Cancel</Button>
                              </div>
                            ) : (
                              <div className="flex flex-wrap justify-end gap-2">
                                <Link href={`/admin/permissions/${permission.id}`} className={buttonClassName({ variant: "secondary", size: "compact" })}>View</Link>
                                <Link href={`/admin/permissions/${permission.id}/edit`} className={buttonClassName({ variant: "secondary", size: "compact" })}>Edit</Link>
                                <Button variant="danger" size="compact" disabled={busyId !== null} onClick={() => setConfirming(permission.id)}>Delete</Button>
                              </div>
                            )}
                          </TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </Card>
              ))}

              {permissions.length === 0 && (
                <Card className="p-8 text-center text-[0.9231rem] text-zinc-500">No permissions match your filters.</Card>
              )}

              <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-[0.8462rem] text-zinc-500">{meta?.total ? `Showing ${meta.from}–${meta.to} of ${meta.total}` : "No permissions"}</p>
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
