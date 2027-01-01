import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";

test("notification client and workspace bell are present", async () => {
  const client = await readFile(
    new URL("../src/lib/notifications.ts", import.meta.url),
    "utf8",
  );
  const workspace = await readFile(
    new URL("../src/components/workspace-layout.tsx", import.meta.url),
    "utf8",
  );

  assert.match(client, /getHouseNotifications/);
  assert.match(client, /markNotificationRead/);
  assert.match(client, /markAllNotificationsRead/);
  assert.match(workspace, /notifications/);
});
