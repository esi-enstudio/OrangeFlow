import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface RolePermission {
  id: number;
  name: string;
}

export interface RoleHouse {
  id: string;
  name: string;
  code: string;
}

export interface AdminRoleMember {
  id: number;
  name: string;
  email: string;
}

export interface AdminRole {
  id: number;
  name: string;
  description: string | null;
  house: RoleHouse | null;
  permissions: RolePermission[];
  assigned_member_count: number;
  assigned_members: AdminRoleMember[];
}

export interface RoleActivityEntry {
  id: number;
  event: string;
  actor: { id: number; name: string } | null;
  old_values: Record<string, unknown>;
  new_values: Record<string, unknown>;
  created_at: string | null;
}

export interface RoleListParams {
  search?: string;
  house_id?: string;
  page?: number;
  per_page?: number;
}

export interface RoleListResponse {
  roles: AdminRole[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
  };
  filters: {
    houses: RoleHouse[];
  };
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function parseRole(value: unknown): AdminRole {
  const role = requireRecord(value, "Invalid role response.");
  if (
    typeof role.id !== "number" ||
    typeof role.name !== "string" ||
    (role.description !== null && typeof role.description !== "string") ||
    !Array.isArray(role.permissions)
  ) {
    throw new Error("Invalid role response.");
  }

  const house = isRecord(role.house)
    ? {
        id: typeof role.house.id === "string" ? role.house.id : "",
        name: typeof role.house.name === "string" ? role.house.name : "",
        code: typeof role.house.code === "string" ? role.house.code : "",
      }
    : null;

  return {
    id: role.id,
    name: role.name,
    description: typeof role.description === "string" ? role.description : null,
    house,
    permissions: role.permissions
      .filter(isRecord)
      .map((permission) => ({
        id: typeof permission.id === "number" ? permission.id : 0,
        name: typeof permission.name === "string" ? permission.name : "",
      }))
      .filter((permission) => permission.id > 0),
    assigned_member_count:
      typeof role.assigned_member_count === "number" ? role.assigned_member_count : 0,
    assigned_members: Array.isArray(role.assigned_members)
      ? role.assigned_members.filter(isRecord).map((member) => ({
          id: typeof member.id === "number" ? member.id : 0,
          name: typeof member.name === "string" ? member.name : "",
          email: typeof member.email === "string" ? member.email : "",
        }))
      : [],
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

export async function getAdminRoles(params: RoleListParams = {}): Promise<RoleListResponse> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === "") continue;
    query.set(key, String(value));
  }
  const suffix = query.size > 0 ? `?${query.toString()}` : "";
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/roles${suffix}`),
    "Invalid role list response.",
  );
  if (!isRecord(body.meta) || !isRecord(body.filters) || !Array.isArray(body.roles)) {
    throw new Error("Invalid role list response.");
  }
  const meta = body.meta;
  const filters = body.filters;
  return {
    roles: body.roles.map(parseRole),
    meta: {
      current_page: typeof meta.current_page === "number" ? meta.current_page : 1,
      per_page: typeof meta.per_page === "number" ? meta.per_page : 10,
      total: typeof meta.total === "number" ? meta.total : 0,
      last_page: typeof meta.last_page === "number" ? meta.last_page : 1,
      from: typeof meta.from === "number" ? meta.from : null,
      to: typeof meta.to === "number" ? meta.to : null,
    },
    filters: {
      houses: Array.isArray(filters.houses)
        ? filters.houses.filter(isRecord).map((house) => ({
            id: typeof house.id === "string" ? house.id : "",
            name: typeof house.name === "string" ? house.name : "",
            code: typeof house.code === "string" ? house.code : "",
          }))
        : [],
    },
  };
}

export async function getAdminRole(roleId: number): Promise<AdminRole> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/roles/${roleId}`),
    "Invalid role response.",
  );
  return parseRole(body.role);
}

export async function saveAdminRole(
  input: {
    house_id?: string;
    name: string;
    description?: string | null;
    permission_ids: number[];
  },
  roleId?: number,
): Promise<AdminRole> {
  const body = requireRecord(
    await mutate(
      `${apiBaseUrl()}/api/admin/roles${roleId ? `/${roleId}` : ""}`,
      roleId ? "PATCH" : "POST",
      input,
    ),
    "Invalid role response.",
  );
  return parseRole(body.role);
}

export async function deleteAdminRole(roleId: number): Promise<void> {
  const token = await csrfToken();
  await request(`${apiBaseUrl()}/api/admin/roles/${roleId}`, {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function getRoleActivity(roleId: number): Promise<RoleActivityEntry[]> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/roles/${roleId}/activity`),
    "Invalid role activity response.",
  );
  if (!Array.isArray(body.activity)) throw new Error("Invalid role activity response.");
  return body.activity.filter(isRecord).map((entry) => ({
    id: typeof entry.id === "number" ? entry.id : 0,
    event: typeof entry.event === "string" ? entry.event : "",
    actor:
      isRecord(entry.actor) &&
      typeof entry.actor.id === "number" &&
      typeof entry.actor.name === "string"
        ? { id: entry.actor.id, name: entry.actor.name }
        : null,
    old_values: isRecord(entry.old_values) ? entry.old_values : {},
    new_values: isRecord(entry.new_values) ? entry.new_values : {},
    created_at: typeof entry.created_at === "string" ? entry.created_at : null,
  }));
}
