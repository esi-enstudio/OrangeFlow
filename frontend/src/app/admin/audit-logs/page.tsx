"use client";

import { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Button, Card, Input, Skeleton } from "@/components/ui";
import { getAdminAuditLogs, type AuditLogEntry, type AuditLogResponse } from "@/lib/audit-log";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export default function AdminAuditLogsPage() {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [data, setData] = useState<AuditLogResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [event, setEvent] = useState("");
  const [page, setPage] = useState(1);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setSearch(searchInput.trim());
      setPage(1);
    }, 350);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  const loadLogs = useCallback(async () => {
    setLoading(true);
    setPageError("");
    try {
      setData(await getAdminAuditLogs({ search, event, page, per_page: 25 }));
    } catch (loadError: unknown) {
      setPageError(loadError instanceof Error ? loadError.message : "Unable to load audit logs.");
    } finally {
      setLoading(false);
    }
  }, [event, page, search]);

  useEffect(() => {
    if (authState !== "ready") return;
    const timer = window.setTimeout(() => void loadLogs(), 0);
    return () => window.clearTimeout(timer);
  }, [authState, loadLogs]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  const logs = data?.logs ?? [];
  const meta = data?.meta;

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Audit Logs"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        <header>
          <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
            Audit logs
          </h1>
          <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
            Administrative actions, target changes, actors, and House context.
          </p>
        </header>
        {pageError && <Alert variant="error">{pageError}</Alert>}
        <Card className="overflow-hidden">
          <div className="flex flex-wrap gap-3 border-b border-zinc-100 p-5 dark:border-zinc-800">
            <Input
              type="search"
              value={searchInput}
              onChange={(event) => setSearchInput(event.currentTarget.value)}
              placeholder="Search action or reason"
              className="min-w-[240px] flex-1"
            />
            <Input
              value={event}
              onChange={(event) => {
                setEvent(event.currentTarget.value);
                setPage(1);
              }}
              placeholder="Exact event"
              className="max-w-[260px]"
            />
          </div>
          {loading && !data ? (
            <div className="space-y-3 p-5" role="status">
              {[0, 1, 2].map((row) => <Skeleton key={row} className="h-16 w-full" />)}
            </div>
          ) : logs.length === 0 ? (
            <p className="p-5 text-[0.9231rem] text-zinc-500">No audit logs match your filters.</p>
          ) : (
            <ol className="divide-y divide-zinc-100 dark:divide-zinc-800">
              {logs.map((log) => (
                <AuditLogRow key={log.id} log={log} />
              ))}
            </ol>
          )}
          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 p-5 dark:border-zinc-800">
            <p className="text-[0.8462rem] text-zinc-500">
              {meta?.total ? `Showing ${meta.from}–${meta.to} of ${meta.total}` : "No logs"}
            </p>
            <div className="flex items-center gap-2">
              <Button variant="secondary" size="compact" disabled={loading || page <= 1} onClick={() => setPage((value) => Math.max(1, value - 1))}>Previous</Button>
              <span className="text-[0.8462rem]">Page {meta?.current_page ?? page} of {meta?.last_page ?? 1}</span>
              <Button variant="secondary" size="compact" disabled={loading || !meta || page >= meta.last_page} onClick={() => setPage((value) => value + 1)}>Next</Button>
            </div>
          </div>
        </Card>
      </div>
    </WorkspaceLayout>
  );
}

function AuditLogRow({ log }: { log: AuditLogEntry }) {
  return (
    <li className="space-y-2 p-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="font-medium">{log.event}</p>
        <time className="text-[0.8462rem] text-zinc-500" dateTime={log.created_at ?? undefined}>
          {formatDate(log.created_at)}
        </time>
      </div>
      <p className="text-[0.8462rem] text-zinc-500">
        By {log.actor?.name ?? "System"} · House {log.house_id ?? "central"} · IP {log.ip_address ?? "—"}
      </p>
      {log.reason && <p className="text-[0.8462rem]">Reason: {log.reason}</p>}
      {Object.keys(log.new_values).length > 0 && (
        <dl className="grid gap-1 text-[0.8462rem] sm:grid-cols-2">
          {Object.entries(log.new_values).map(([key, value]) => (
            <div key={key} className="flex gap-1">
              <dt className="text-zinc-500">{key}:</dt>
              <dd className="break-words">{formatValue(value)}</dd>
            </div>
          ))}
        </dl>
      )}
    </li>
  );
}

function formatValue(value: unknown): string {
  if (value === null || value === undefined) return "—";
  if (typeof value === "boolean") return value ? "true" : "false";
  return typeof value === "object" ? JSON.stringify(value) : String(value);
}

function formatDate(value: string | null): string {
  if (!value) return "Unknown date";
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? "Unknown date"
    : new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(date);
}
