import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface Profile {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  role: string;
  roles: string[];
  avatarUrl: string | null;
  createdAt: string;
}

function profileUrl(suffix = ""): string {
  return `${apiBaseUrl()}/api/profile${suffix}`;
}

function parseProfile(body: unknown): Profile {
  if (!isRecord(body) || !isRecord(body.user)) {
    throw new Error("The profile service returned an invalid response.");
  }

  const user = body.user;
  const roles = user.roles === undefined ? [] : user.roles;
  if (
    typeof user.id !== "number" ||
    typeof user.name !== "string" ||
    typeof user.email !== "string" ||
    (user.phone !== null && typeof user.phone !== "string") ||
    typeof user.role !== "string" ||
    typeof user.created_at !== "string" ||
    !Array.isArray(roles) ||
    !roles.every((role) => typeof role === "string")
  ) {
    throw new Error("The profile service returned an invalid response.");
  }

  return {
    id: user.id,
    name: user.name,
    email: user.email,
    phone: user.phone,
    role: user.role,
    roles,
    avatarUrl: typeof user.avatar_url === "string" ? user.avatar_url : null,
    createdAt: user.created_at,
  };
}

export async function getProfile(): Promise<Profile> {
  return parseProfile(await request(profileUrl()));
}

export async function updateProfile(input: {
  name: string;
  email: string;
  phone: string;
}): Promise<Profile> {
  const token = await csrfToken();

  const body = await request(profileUrl(), {
    method: "PATCH",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });

  return parseProfile(body);
}

export async function uploadAvatar(file: File): Promise<Profile> {
  const token = await csrfToken();
  const formData = new FormData();
  formData.append("avatar", file);

  const body = await request(profileUrl("/avatar"), {
    method: "POST",
    headers: { "X-XSRF-TOKEN": token },
    body: formData,
  });

  return parseProfile(body);
}

export async function removeAvatar(): Promise<Profile> {
  const token = await csrfToken();

  const body = await request(profileUrl("/avatar"), {
    method: "DELETE",
    headers: { "X-XSRF-TOKEN": token },
  });

  return parseProfile(body);
}

export async function updatePassword(input: {
  current_password: string;
  password: string;
  password_confirmation: string;
}): Promise<string> {
  const token = await csrfToken();

  const body = await request(profileUrl("/password"), {
    method: "PUT",
    headers: {
      "Content-Type": "application/json",
      "X-XSRF-TOKEN": token,
    },
    body: JSON.stringify(input),
  });

  return isRecord(body) && typeof body.message === "string"
    ? body.message
    : "Password updated.";
}
