import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface AdminUserHouse {
  id: string;
  name: string;
}

export interface AdminUser {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  avatarUrl: string | null;
  isActive: boolean;
  houses: AdminUserHouse[];
  createdAt: string | null;
}

export interface CreateAdminUserInput {
  name: string;
  email: string;
  phone?: string;
  password: string;
  password_confirmation: string;
  house_id?: string;
  role_id?: number;
}

export interface UpdateAdminUserInput {
  name: string;
  email: string;
  phone?: string;
  password?: string;
  password_confirmation?: string;
}

function usersUrl(): string {
  return `${apiBaseUrl()}/api/admin/users`;
}

function userUrl(userId: number): string {
  return `${usersUrl()}/${userId}`;
}

function userAvatarUrl(userId: number): string {
  return `${userUrl(userId)}/avatar`;
}

function parseHouse(value: unknown): AdminUserHouse {
  if (!isRecord(value) || typeof value.id !== "string" || typeof value.name !== "string") {
    throw new Error("The user service returned an invalid House membership.");
  }

  return { id: value.id, name: value.name };
}

function parseUser(value: unknown): AdminUser {
  if (
    !isRecord(value) ||
    typeof value.id !== "number" ||
    typeof value.name !== "string" ||
    typeof value.email !== "string" ||
    (value.phone !== null && value.phone !== undefined && typeof value.phone !== "string") ||
    (value.avatar_url !== null && typeof value.avatar_url !== "string") ||
    typeof value.is_active !== "boolean" ||
    !Array.isArray(value.houses) ||
    (value.created_at !== null && typeof value.created_at !== "string")
  ) {
    throw new Error("The user service returned an invalid user.");
  }

  return {
    id: value.id,
    name: value.name,
    email: value.email,
    phone: typeof value.phone === "string" ? value.phone : null,
    avatarUrl: value.avatar_url,
    isActive: value.is_active,
    houses: value.houses.map(parseHouse),
    createdAt: value.created_at,
  };
}

export async function getAdminUsers(): Promise<AdminUser[]> {
  const body = await request(usersUrl());
  if (!isRecord(body) || !Array.isArray(body.users)) {
    throw new Error("The user service returned an invalid user list.");
  }

  return body.users.map(parseUser);
}

export async function createAdminUser(input: CreateAdminUserInput): Promise<AdminUser> {
  const token = await csrfToken();
  const body = await request(usersUrl(), {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ ...input, phone: input.phone?.trim() || null }),
  });

  if (!isRecord(body)) {
    throw new Error("The user service returned an invalid user.");
  }

  return parseUser(body.user);
}

export async function updateAdminUser(
  userId: number,
  input: UpdateAdminUserInput,
): Promise<AdminUser> {
  const token = await csrfToken();
  const payload: Record<string, string | null> = {
    name: input.name,
    email: input.email,
    phone: input.phone?.trim() || null,
  };

  if (input.password) {
    payload.password = input.password;
    payload.password_confirmation = input.password_confirmation ?? "";
  }

  const body = await request(userUrl(userId), {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(payload),
  });

  if (!isRecord(body)) {
    throw new Error("The user service returned an invalid user.");
  }

  return parseUser(body.user);
}

export async function updateAdminUserStatus(
  userId: number,
  isActive: boolean,
): Promise<AdminUser> {
  const token = await csrfToken();
  const body = await request(userUrl(userId), {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify({ is_active: isActive }),
  });

  if (!isRecord(body)) {
    throw new Error("The user service returned an invalid user.");
  }

  return parseUser(body.user);
}

export async function uploadAdminUserAvatar(
  userId: number,
  file: File,
): Promise<AdminUser> {
  const token = await csrfToken();
  const formData = new FormData();
  formData.append("avatar", file);

  const body = await request(userAvatarUrl(userId), {
    method: "POST",
    headers: { "X-XSRF-TOKEN": token },
    body: formData,
  });

  if (!isRecord(body)) {
    throw new Error("The user service returned an invalid user.");
  }

  return parseUser(body.user);
}

export async function removeAdminUserAvatar(userId: number): Promise<AdminUser> {
  const token = await csrfToken();
  const body = await request(userAvatarUrl(userId), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });

  if (!isRecord(body)) {
    throw new Error("The user service returned an invalid user.");
  }

  return parseUser(body.user);
}

export async function deleteAdminUser(userId: number): Promise<void> {
  const token = await csrfToken();
  await request(userUrl(userId), {
    method: "DELETE",
    headers: {
      "X-XSRF-TOKEN": token,
    },
  });
}
