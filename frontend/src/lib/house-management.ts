import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface House {
  id: string;
  cluster: string | null;
  region: string | null;
  wh_region: string | null;
  code: string;
  name: string;
  district: string | null;
  email: string | null;
  address: string | null;
  lifting_date: string | null;
  latitude: string | null;
  longitude: string | null;
  bts_id: string | null;
  logo_url: string | null;
  banner_url: string | null;
  is_active: boolean;
  members_count: number;
  roles_count: number;
}

export interface HouseContext {
  house: Pick<House, "id" | "name"> | null;
  houses: Pick<House, "id" | "name">[];
}

export interface HousePermission {
  id: number;
  name: string;
}

export interface HouseRole {
  id: number;
  name: string;
  permissions: HousePermission[];
}

export interface HouseMember {
  id: number;
  name: string;
  email: string;
  roles: string[];
  permissions: string[];
}

export type HouseInput = Omit<
  House,
  "id" | "logo_url" | "banner_url" | "members_count" | "roles_count"
> & {
  logo?: File;
  banner?: File;
  remove_logo?: boolean;
  remove_banner?: boolean;
};

export interface HouseOption {
  id: string;
  name: string;
  code: string;
  is_active: boolean;
}

export interface HouseListMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  from: number | null;
  to: number | null;
}

export interface HouseListCounts {
  total: number;
  active: number;
  inactive: number;
}

export interface HouseListFilters {
  regions: string[];
  districts: string[];
  clusters: string[];
}

export interface HouseListResponse {
  houses: House[];
  meta: HouseListMeta;
  counts: HouseListCounts;
  filters: HouseListFilters;
}

export interface HouseListParams {
  search?: string;
  status?: "all" | "active" | "inactive";
  region?: string;
  district?: string;
  cluster?: string;
  sort?: string;
  direction?: "asc" | "desc";
  page?: number;
  per_page?: number;
}

export interface HouseActivityEntry {
  id: number;
  event: string;
  actor: { id: number; name: string } | null;
  old_values: Record<string, unknown>;
  new_values: Record<string, unknown>;
  created_at: string | null;
}

function adminUrl(path: string): string {
  return `${apiBaseUrl()}/api/admin/${path}`;
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) {
    throw new Error(message);
  }

  return value;
}

function nullableString(
  record: Record<string, unknown>,
  field: string,
  message: string,
): string | null {
  const value = record[field];
  if (value !== null && typeof value !== "string") {
    throw new Error(message);
  }

  return value;
}

function parseHouse(value: unknown): House {
  const house = requireRecord(value, "The House service returned an invalid House.");
  const invalidMessage = "The House service returned an invalid House.";

  if (
    typeof house.id !== "string" ||
    typeof house.code !== "string" ||
    typeof house.name !== "string" ||
    typeof house.is_active !== "boolean" ||
    typeof house.members_count !== "number" ||
    typeof house.roles_count !== "number"
  ) {
    throw new Error(invalidMessage);
  }

  return {
    id: house.id,
    code: house.code,
    name: house.name,
    is_active: house.is_active,
    cluster: nullableString(house, "cluster", invalidMessage),
    region: nullableString(house, "region", invalidMessage),
    wh_region: nullableString(house, "wh_region", invalidMessage),
    district: nullableString(house, "district", invalidMessage),
    email: nullableString(house, "email", invalidMessage),
    address: nullableString(house, "address", invalidMessage),
    lifting_date: nullableString(house, "lifting_date", invalidMessage),
    latitude: nullableString(house, "latitude", invalidMessage),
    longitude: nullableString(house, "longitude", invalidMessage),
    bts_id: nullableString(house, "bts_id", invalidMessage),
    logo_url: nullableString(house, "logo_url", invalidMessage),
    banner_url: nullableString(house, "banner_url", invalidMessage),
    members_count: house.members_count,
    roles_count: house.roles_count,
  };
}

function parseHouseOption(value: unknown): Pick<House, "id" | "name"> {
  const house = requireRecord(value, "The House service returned an invalid House list.");
  if (typeof house.id !== "string" || typeof house.name !== "string") {
    throw new Error("The House service returned an invalid House list.");
  }

  return { id: house.id, name: house.name };
}

function parsePermission(value: unknown): HousePermission {
  const permission = requireRecord(value, "The permission service returned an invalid permission.");
  if (typeof permission.id !== "number" || typeof permission.name !== "string") {
    throw new Error("The permission service returned an invalid permission.");
  }

  return { id: permission.id, name: permission.name };
}

function parseRole(value: unknown): HouseRole {
  const role = requireRecord(value, "The role service returned an invalid role.");
  if (
    typeof role.id !== "number" ||
    typeof role.name !== "string" ||
    !Array.isArray(role.permissions)
  ) {
    throw new Error("The role service returned an invalid role.");
  }

  return {
    id: role.id,
    name: role.name,
    permissions: role.permissions.map(parsePermission),
  };
}

function parseMember(value: unknown): HouseMember {
  const member = requireRecord(value, "The member service returned an invalid member.");
  if (
    typeof member.id !== "number" ||
    typeof member.name !== "string" ||
    typeof member.email !== "string" ||
    !Array.isArray(member.roles) ||
    !member.roles.every((role) => typeof role === "string") ||
    !Array.isArray(member.permissions) ||
    !member.permissions.every((permission) => typeof permission === "string")
  ) {
    throw new Error("The member service returned an invalid member.");
  }

  return {
    id: member.id,
    name: member.name,
    email: member.email,
    roles: member.roles,
    permissions: member.permissions,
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

async function mutateMultipart(url: string, input: FormData): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method: "POST",
    headers: {
      "X-XSRF-TOKEN": token,
    },
    body: input,
  });
}

export async function getHouseContext(): Promise<HouseContext> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/context`),
    "The House service returned an invalid context.",
  );
  if (!Array.isArray(body.houses)) {
    throw new Error("The House service returned an invalid context.");
  }

  return {
    house: body.house === null ? null : parseHouseOption(body.house),
    houses: body.houses.map(parseHouseOption),
  };
}

export async function updateHouseContext(houseId: string): Promise<HouseContext["house"]> {
  const body = requireRecord(
    await mutate(`${apiBaseUrl()}/api/house/context`, "PUT", { house_id: houseId }),
    "The House service returned an invalid context.",
  );

  return parseHouseOption(body.house);
}

function parseHouseListResponse(body: unknown): HouseListResponse {
  const record = requireRecord(body, "Invalid House list response.");
  if (
    !Array.isArray(record.houses) ||
    !isRecord(record.meta) ||
    !isRecord(record.counts) ||
    !isRecord(record.filters)
  ) {
    throw new Error("Invalid House list response.");
  }

  const meta = record.meta;
  const counts = record.counts;
  const filters = record.filters;
  if (
    typeof meta.current_page !== "number" ||
    typeof meta.per_page !== "number" ||
    typeof meta.total !== "number" ||
    typeof meta.last_page !== "number" ||
    (meta.from !== null && typeof meta.from !== "number") ||
    (meta.to !== null && typeof meta.to !== "number") ||
    typeof counts.total !== "number" ||
    typeof counts.active !== "number" ||
    typeof counts.inactive !== "number" ||
    !Array.isArray(filters.regions) ||
    !filters.regions.every((value) => typeof value === "string") ||
    !Array.isArray(filters.districts) ||
    !filters.districts.every((value) => typeof value === "string") ||
    !Array.isArray(filters.clusters) ||
    !filters.clusters.every((value) => typeof value === "string")
  ) {
    throw new Error("Invalid House list response.");
  }

  return {
    houses: record.houses.map(parseHouse),
    meta: {
      current_page: meta.current_page,
      per_page: meta.per_page,
      total: meta.total,
      last_page: meta.last_page,
      from: meta.from,
      to: meta.to,
    },
    counts: {
      total: counts.total,
      active: counts.active,
      inactive: counts.inactive,
    },
    filters: {
      regions: filters.regions,
      districts: filters.districts,
      clusters: filters.clusters,
    },
  };
}

function parseHouseOptions(body: unknown): HouseOption[] {
  const record = requireRecord(body, "Invalid House option response.");
  if (!Array.isArray(record.houses)) throw new Error("Invalid House option response.");

  return record.houses.map((value) => {
    const house = requireRecord(value, "Invalid House option response.");
    if (
      typeof house.id !== "string" ||
      typeof house.name !== "string" ||
      typeof house.code !== "string" ||
      typeof house.is_active !== "boolean"
    ) {
      throw new Error("Invalid House option response.");
    }

    return {
      id: house.id,
      name: house.name,
      code: house.code,
      is_active: house.is_active,
    };
  });
}

function parseActivityEntry(value: unknown): HouseActivityEntry {
  const entry = requireRecord(value, "Invalid House activity response.");
  if (
    typeof entry.id !== "number" ||
    typeof entry.event !== "string" ||
    (entry.actor !== null &&
      (!isRecord(entry.actor) ||
        typeof entry.actor.id !== "number" ||
        typeof entry.actor.name !== "string")) ||
    !isRecord(entry.old_values) ||
    !isRecord(entry.new_values) ||
    (entry.created_at !== null && typeof entry.created_at !== "string")
  ) {
    throw new Error("Invalid House activity response.");
  }

  return {
    id: entry.id,
    event: entry.event,
    actor:
      entry.actor === null
        ? null
        : { id: entry.actor.id as number, name: entry.actor.name as string },
    old_values: entry.old_values,
    new_values: entry.new_values,
    created_at: entry.created_at,
  };
}

export async function getAdminHouses(params: HouseListParams = {}): Promise<HouseListResponse> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === "" || value === "all") continue;
    query.set(key, String(value));
  }
  const suffix = query.size > 0 ? `?${query.toString()}` : "";
  return parseHouseListResponse(await request(adminUrl(`houses${suffix}`)));
}

export async function getHouseOptions(): Promise<HouseOption[]> {
  return parseHouseOptions(await request(adminUrl("houses/options")));
}

export async function getHouse(houseId: string): Promise<House> {
  const body = requireRecord(
    await request(adminUrl(`houses/${encodeURIComponent(houseId)}`)),
    "Invalid House response.",
  );
  return parseHouse(body.house);
}

export async function saveHouse(input: HouseInput, houseId?: string): Promise<House> {
  const formData = new FormData();
  for (const [key, value] of Object.entries(input)) {
    if (value === undefined) continue;
    if ((key === "logo" || key === "banner") && value instanceof File) {
      formData.append(key, value);
    } else if (typeof value === "boolean") {
      formData.append(key, value ? "1" : "0");
    } else {
      formData.append(key, value === null ? "" : String(value));
    }
  }
  if (houseId) formData.append("_method", "PATCH");

  const body = requireRecord(
    await mutateMultipart(
      adminUrl(houseId ? `houses/${encodeURIComponent(houseId)}` : "houses"),
      formData,
    ),
    "Invalid House response.",
  );
  return parseHouse(body.house);
}

export function houseToInput(house: House, overrides: Partial<HouseInput> = {}): HouseInput {
  return {
    cluster: house.cluster,
    region: house.region,
    wh_region: house.wh_region,
    code: house.code,
    name: house.name,
    district: house.district,
    email: house.email,
    address: house.address,
    lifting_date: house.lifting_date,
    latitude: house.latitude,
    longitude: house.longitude,
    bts_id: house.bts_id,
    is_active: house.is_active,
    ...overrides,
  };
}

export async function archiveHouse(houseId: string): Promise<void> {
  const token = await csrfToken();
  await request(adminUrl(`houses/${encodeURIComponent(houseId)}`), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function getHouseActivity(houseId: string): Promise<HouseActivityEntry[]> {
  const body = requireRecord(
    await request(adminUrl(`houses/${encodeURIComponent(houseId)}/activity`)),
    "Invalid House activity response.",
  );
  if (!Array.isArray(body.activity)) throw new Error("Invalid House activity response.");
  return body.activity.map(parseActivityEntry);
}

export async function getHouseMembers(houseId: string): Promise<HouseMember[]> {
  const body = requireRecord(
    await request(adminUrl(`houses/${houseId}/members`)),
    "Invalid House member list response.",
  );
  if (!Array.isArray(body.members)) throw new Error("Invalid House member list response.");
  return body.members.map(parseMember);
}

export async function assignHouseMember(houseId: string, userId: number): Promise<HouseMember> {
  const body = requireRecord(
    await mutate(adminUrl(`houses/${houseId}/members/${userId}`), "PUT", {}),
    "Invalid House member response.",
  );
  return parseMember(body.member);
}

export async function removeHouseMember(houseId: string, userId: number): Promise<void> {
  const token = await csrfToken();
  await request(adminUrl(`houses/${houseId}/members/${userId}`), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function syncMemberAccess(
  houseId: string,
  memberId: number,
  roleIds: number[],
  permissionIds: number[],
): Promise<HouseMember> {
  const body = requireRecord(
    await mutate(
      adminUrl(`houses/${houseId}/members/${memberId}/access`),
      "PUT",
      { role_ids: roleIds, permission_ids: permissionIds },
    ),
    "Invalid House member response.",
  );
  return parseMember(body.member);
}

export async function getHouseRoles(houseId: string): Promise<HouseRole[]> {
  const body = requireRecord(
    await request(adminUrl(`houses/${houseId}/roles`)),
    "Invalid House role list response.",
  );
  if (!Array.isArray(body.roles)) throw new Error("Invalid House role list response.");
  return body.roles.map(parseRole);
}

export async function saveHouseRole(
  houseId: string,
  input: { name: string; permission_ids?: number[] },
  roleId?: number,
): Promise<HouseRole> {
  const body = requireRecord(
    await mutate(
      adminUrl(`houses/${houseId}/roles${roleId ? `/${roleId}` : ""}`),
      roleId ? "PATCH" : "POST",
      input,
    ),
    "Invalid House role response.",
  );
  return parseRole(body.role);
}

export async function syncHouseRolePermissions(
  houseId: string,
  roleId: number,
  permissionIds: number[],
): Promise<HouseRole> {
  const body = requireRecord(
    await mutate(
      adminUrl(`houses/${houseId}/roles/${roleId}/permissions`),
      "PUT",
      { permission_ids: permissionIds },
    ),
    "Invalid House role response.",
  );
  return parseRole(body.role);
}

export async function deleteHouseRole(houseId: string, roleId: number): Promise<void> {
  const token = await csrfToken();
  await request(adminUrl(`houses/${houseId}/roles/${roleId}`), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function getPermissions(): Promise<HousePermission[]> {
  const body = requireRecord(await request(adminUrl("permissions")), "Invalid permission list response.");
  if (!Array.isArray(body.permissions)) throw new Error("Invalid permission list response.");
  return body.permissions.map(parsePermission);
}

export async function savePermission(name: string, permissionId?: number): Promise<HousePermission> {
  const body = requireRecord(
    await mutate(
      adminUrl(permissionId ? `permissions/${permissionId}` : "permissions"),
      permissionId ? "PATCH" : "POST",
      { name },
    ),
    "Invalid permission response.",
  );
  return parsePermission(body.permission);
}

export async function deletePermission(permissionId: number): Promise<void> {
  const token = await csrfToken();
  await request(adminUrl(`permissions/${permissionId}`), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });
}
