import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface AdminPermission {
  id: number;
  name: string;
  display_name: string | null;
  module: string | null;
  description: string | null;
  guard_name: string;
  is_active: boolean;
  role_usage_count?: number;
  direct_user_usage_count?: number;
}

export interface PermissionListParams {
  search?: string;
  module?: string;
  status?: "all" | "active" | "inactive";
  page?: number;
  per_page?: number;
}

export interface PermissionListResponse {
  permissions: AdminPermission[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
  };
  filters: { modules: string[] };
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function parsePermission(value: unknown): AdminPermission {
  const permission = requireRecord(value, "Invalid permission response.");
  if (
    typeof permission.id !== "number" ||
    typeof permission.name !== "string" ||
    typeof permission.guard_name !== "string" ||
    typeof permission.is_active !== "boolean"
  ) {
    throw new Error("Invalid permission response.");
  }
  return {
    id: permission.id,
    name: permission.name,
    display_name: typeof permission.display_name === "string" ? permission.display_name : null,
    module: typeof permission.module === "string" ? permission.module : null,
    description: typeof permission.description === "string" ? permission.description : null,
    guard_name: permission.guard_name,
    is_active: permission.is_active,
    role_usage_count:
      typeof permission.role_usage_count === "number" ? permission.role_usage_count : undefined,
    direct_user_usage_count:
      typeof permission.direct_user_usage_count === "number"
        ? permission.direct_user_usage_count
        : undefined,
  };
}

async function mutate(url: string, method: string, input: unknown): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method,
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });
}

export async function getAdminPermissions(
  params: PermissionListParams = {},
): Promise<PermissionListResponse> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === "" || value === "all") continue;
    query.set(key, String(value));
  }
  const suffix = query.size > 0 ? `?${query.toString()}` : "";
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/permissions${suffix}`),
    "Invalid permission list response.",
  );
  if (!isRecord(body.meta) || !isRecord(body.filters) || !Array.isArray(body.permissions)) {
    throw new Error("Invalid permission list response.");
  }
  const meta = body.meta;
  const filters = body.filters;
  return {
    permissions: body.permissions.map(parsePermission),
    meta: {
      current_page: typeof meta.current_page === "number" ? meta.current_page : 1,
      per_page: typeof meta.per_page === "number" ? meta.per_page : 10,
      total: typeof meta.total === "number" ? meta.total : 0,
      last_page: typeof meta.last_page === "number" ? meta.last_page : 1,
      from: typeof meta.from === "number" ? meta.from : null,
      to: typeof meta.to === "number" ? meta.to : null,
    },
    filters: {
      modules: Array.isArray(filters.modules)
        ? filters.modules.filter((value): value is string => typeof value === "string")
        : [],
    },
  };
}

export async function getAdminPermission(permissionId: number): Promise<AdminPermission> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/permissions/${permissionId}`),
    "Invalid permission response.",
  );
  return parsePermission(body.permission);
}

export async function saveAdminPermission(
  input: {
    name?: string;
    display_name?: string | null;
    module?: string | null;
    description?: string | null;
    is_active?: boolean;
  },
  permissionId?: number,
): Promise<AdminPermission> {
  const body = requireRecord(
    await mutate(
      `${apiBaseUrl()}/api/admin/permissions${permissionId ? `/${permissionId}` : ""}`,
      permissionId ? "PATCH" : "POST",
      input,
    ),
    "Invalid permission response.",
  );
  return parsePermission(body.permission);
}

export async function deleteAdminPermission(permissionId: number): Promise<void> {
  const token = await csrfToken();
  await request(`${apiBaseUrl()}/api/admin/permissions/${permissionId}`, {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}
