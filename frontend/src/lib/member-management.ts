import { apiBaseUrl, isRecord, request } from "@/lib/auth";

export interface MemberHouse {
  id: string;
  name: string;
  code: string;
  is_active: boolean;
  membership_status?: "active" | "inactive";
  roles?: string[];
  direct_permissions?: string[];
  effective_permissions?: string[];
}

export interface MemberActivityEntry {
  id: number;
  event: string;
  actor: { id: number; name: string } | null;
  old_values: Record<string, unknown>;
  new_values: Record<string, unknown>;
  created_at: string | null;
}

export interface AdminMember {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  avatar_url: string | null;
  is_active: boolean;
  membership_status: "active" | "inactive";
  assigned_house_count: number;
  roles: string[];
  houses: MemberHouse[];
  activity?: MemberActivityEntry[];
}

export interface MemberListMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  from: number | null;
  to: number | null;
}

export interface MemberListResponse {
  members: AdminMember[];
  meta: MemberListMeta;
  counts: { total: number; active: number; inactive: number };
  filters: {
    houses: Array<{ id: string; name: string; code: string }>;
  };
}

export interface MemberListParams {
  search?: string;
  house_id?: string;
  status?: "all" | "active" | "inactive";
  page?: number;
  per_page?: number;
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function parseHouse(value: unknown): MemberHouse {
  const house = requireRecord(value, "Invalid member House response.");
  if (
    typeof house.id !== "string" ||
    typeof house.name !== "string" ||
    typeof house.code !== "string" ||
    typeof house.is_active !== "boolean"
  ) {
    throw new Error("Invalid member House response.");
  }

  return {
    id: house.id,
    name: house.name,
    code: house.code,
    is_active: house.is_active,
    membership_status:
      house.membership_status === "active" || house.membership_status === "inactive"
        ? house.membership_status
        : undefined,
    roles: Array.isArray(house.roles)
      ? house.roles.filter((role): role is string => typeof role === "string")
      : undefined,
    direct_permissions: Array.isArray(house.direct_permissions)
      ? house.direct_permissions.filter((permission): permission is string => typeof permission === "string")
      : undefined,
    effective_permissions: Array.isArray(house.effective_permissions)
      ? house.effective_permissions.filter((permission): permission is string => typeof permission === "string")
      : undefined,
  };
}

function parseMember(value: unknown): AdminMember {
  const member = requireRecord(value, "Invalid member response.");
  if (
    typeof member.id !== "number" ||
    typeof member.name !== "string" ||
    typeof member.email !== "string" ||
    (member.phone !== null && typeof member.phone !== "string") ||
    typeof member.is_active !== "boolean" ||
    (member.membership_status !== "active" && member.membership_status !== "inactive") ||
    typeof member.assigned_house_count !== "number" ||
    !Array.isArray(member.houses)
  ) {
    throw new Error("Invalid member response.");
  }

  const activity = Array.isArray(member.activity)
    ? member.activity.map((value) => {
        const entry = requireRecord(value, "Invalid member activity response.");
        return {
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
        };
      })
    : undefined;

  return {
    id: member.id,
    name: member.name,
    email: member.email,
    phone: typeof member.phone === "string" ? member.phone : null,
    avatar_url: typeof member.avatar_url === "string" ? member.avatar_url : null,
    is_active: member.is_active,
    membership_status: member.membership_status,
    assigned_house_count: member.assigned_house_count,
    roles: Array.isArray(member.roles)
      ? member.roles.filter((role): role is string => typeof role === "string")
      : [],
    houses: member.houses.map(parseHouse),
    activity,
  };
}

export async function getAdminMembers(params: MemberListParams = {}): Promise<MemberListResponse> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params)) {
    if (value === undefined || value === null || value === "" || value === "all") continue;
    query.set(key, String(value));
  }
  const suffix = query.size > 0 ? `?${query.toString()}` : "";
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/members${suffix}`),
    "Invalid member list response.",
  );

  if (
    !Array.isArray(body.members) ||
    !isRecord(body.meta) ||
    !isRecord(body.counts) ||
    !isRecord(body.filters)
  ) {
    throw new Error("Invalid member list response.");
  }

  const meta = body.meta;
  const counts = body.counts;
  const filters = body.filters;
  return {
    members: body.members.map(parseMember),
    meta: {
      current_page: typeof meta.current_page === "number" ? meta.current_page : 1,
      per_page: typeof meta.per_page === "number" ? meta.per_page : 10,
      total: typeof meta.total === "number" ? meta.total : 0,
      last_page: typeof meta.last_page === "number" ? meta.last_page : 1,
      from: typeof meta.from === "number" ? meta.from : null,
      to: typeof meta.to === "number" ? meta.to : null,
    },
    counts: {
      total: typeof counts.total === "number" ? counts.total : 0,
      active: typeof counts.active === "number" ? counts.active : 0,
      inactive: typeof counts.inactive === "number" ? counts.inactive : 0,
    },
    filters: {
      houses: Array.isArray(filters.houses)
        ? filters.houses
            .filter(isRecord)
            .map((house) => ({
              id: typeof house.id === "string" ? house.id : "",
              name: typeof house.name === "string" ? house.name : "",
              code: typeof house.code === "string" ? house.code : "",
            }))
            .filter((house) => house.id !== "")
        : [],
    },
  };
}

export async function getAdminMember(memberId: number): Promise<AdminMember> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/admin/members/${memberId}`),
    "Invalid member response.",
  );
  return parseMember(body.member);
}
