import { apiBaseUrl, isRecord, request } from "@/lib/auth";

export interface AuditLogEntry {
  id: number;
  event: string;
  actor: { id: number; name: string } | null;
  house_id: string | null;
  reason: string | null;
  target_type: string | null;
  target_id: string | null;
  old_values: Record<string, unknown>;
  new_values: Record<string, unknown>;
  ip_address: string | null;
  created_at: string | null;
}

export interface AuditLogResponse {
  logs: AuditLogEntry[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
  };
}

export interface AuditLogParams {
  search?: string;
  event?: string;
  house_id?: string;
  actor_id?: number;
  page?: number;
  per_page?: number;
}

export async function getAdminAuditLogs(params: AuditLogParams = {}): Promise<AuditLogResponse> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === "") continue;
    query.set(key, String(value));
  }
  const suffix = query.size > 0 ? `?${query.toString()}` : "";
  const body = await request(`${apiBaseUrl()}/api/admin/audit-logs${suffix}`);
  if (!isRecord(body) || !Array.isArray(body.logs) || !isRecord(body.meta)) {
    throw new Error("Invalid audit log response.");
  }
  const meta = body.meta;
  return {
    logs: body.logs.filter(isRecord).map((log) => ({
      id: typeof log.id === "number" ? log.id : 0,
      event: typeof log.event === "string" ? log.event : "",
      actor:
        isRecord(log.actor) &&
        typeof log.actor.id === "number" &&
        typeof log.actor.name === "string"
          ? { id: log.actor.id, name: log.actor.name }
          : null,
      house_id: typeof log.house_id === "string" ? log.house_id : null,
      reason: typeof log.reason === "string" ? log.reason : null,
      target_type: typeof log.target_type === "string" ? log.target_type : null,
      target_id: typeof log.target_id === "string" ? log.target_id : null,
      old_values: isRecord(log.old_values) ? log.old_values : {},
      new_values: isRecord(log.new_values) ? log.new_values : {},
      ip_address: typeof log.ip_address === "string" ? log.ip_address : null,
      created_at: typeof log.created_at === "string" ? log.created_at : null,
    })),
    meta: {
      current_page: typeof meta.current_page === "number" ? meta.current_page : 1,
      per_page: typeof meta.per_page === "number" ? meta.per_page : 25,
      total: typeof meta.total === "number" ? meta.total : 0,
      last_page: typeof meta.last_page === "number" ? meta.last_page : 1,
      from: typeof meta.from === "number" ? meta.from : null,
      to: typeof meta.to === "number" ? meta.to : null,
    },
  };
}
