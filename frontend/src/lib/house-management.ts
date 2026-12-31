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
  is_active: boolean;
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

export type HouseInput = Omit<House, "id">;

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
    typeof house.is_active !== "boolean"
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

export async function getAdminHouses(): Promise<House[]> {
  const body = requireRecord(await request(adminUrl("houses")), "Invalid House list response.");
  if (!Array.isArray(body.houses)) throw new Error("Invalid House list response.");
  return body.houses.map(parseHouse);
}

export async function saveHouse(input: HouseInput, houseId?: string): Promise<House> {
  const body = requireRecord(
    await mutate(adminUrl(houseId ? `houses/${houseId}` : "houses"), houseId ? "PATCH" : "POST", input),
    "Invalid House response.",
  );
  return parseHouse(body.house);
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
