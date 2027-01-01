import { apiBaseUrl, csrfToken, isRecord, request } from "@/lib/auth";

export interface AppNotification {
  id: string;
  type: string;
  title: string;
  message: string;
  data: Record<string, unknown>;
  read_at: string | null;
  created_at: string | null;
}

function requireRecord(value: unknown, message: string): Record<string, unknown> {
  if (!isRecord(value)) throw new Error(message);
  return value;
}

function parseNotification(value: unknown): AppNotification {
  const message = "The notification service returned an invalid notification.";
  const notification = requireRecord(value, message);

  if (typeof notification.id !== "string") {
    throw new Error(message);
  }

  return {
    id: notification.id,
    type: typeof notification.type === "string" ? notification.type : "notification",
    title: typeof notification.title === "string" ? notification.title : "Notification",
    message: typeof notification.message === "string" ? notification.message : "",
    data: requireRecord(notification.data ?? {}, message),
    read_at: typeof notification.read_at === "string" ? notification.read_at : null,
    created_at: typeof notification.created_at === "string" ? notification.created_at : null,
  };
}

export async function getHouseNotifications(): Promise<{
  notifications: AppNotification[];
  unreadCount: number;
}> {
  const body = requireRecord(
    await request(`${apiBaseUrl()}/api/house/notifications`),
    "The notification service returned an invalid response.",
  );

  if (!Array.isArray(body.notifications)) {
    throw new Error("The notification service returned an invalid notification list.");
  }

  return {
    notifications: body.notifications.map(parseNotification),
    unreadCount: typeof body.unread_count === "number" ? body.unread_count : 0,
  };
}

async function mutate(url: string): Promise<unknown> {
  const token = await csrfToken();
  return request(url, {
    method: "POST",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function markNotificationRead(notificationId: string): Promise<void> {
  const token = await csrfToken();
  await request(`${apiBaseUrl()}/api/house/notifications/${notificationId}/read`, {
    method: "PATCH",
    headers: { "X-XSRF-TOKEN": token },
  });
}

export async function markAllNotificationsRead(): Promise<void> {
  await mutate(`${apiBaseUrl()}/api/house/notifications/read-all`);
}
