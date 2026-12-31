import assert from "node:assert/strict";
import { test } from "node:test";
import { filterAdminUsers } from "../src/lib/user-filters.ts";

const users = [
  {
    id: 1,
    name: "Alice Adams",
    email: "alice@example.test",
    avatarUrl: null,
    isActive: true,
    houses: [{ id: "north", name: "North House" }],
    createdAt: null,
  },
  {
    id: 2,
    name: "Bob Brown",
    email: "bob@example.test",
    avatarUrl: null,
    isActive: true,
    houses: [{ id: "south", name: "South House" }],
    createdAt: null,
  },
  {
    id: 3,
    name: "Carol Clark",
    email: "carol@example.test",
    avatarUrl: null,
    isActive: false,
    houses: [{ id: "north", name: "North House" }],
    createdAt: null,
  },
];

test("user search matches names and email addresses case-insensitively", () => {
  const byName = filterAdminUsers(users, {
    search: "  aLiCe ",
    status: "all",
    houseId: "all",
  });
  const byEmail = filterAdminUsers(users, {
    search: "BOB@EXAMPLE.TEST",
    status: "all",
    houseId: "all",
  });

  assert.deepEqual(byName.map((user) => user.id), [1]);
  assert.deepEqual(byEmail.map((user) => user.id), [2]);
});

test("user status and House filters are applied together", () => {
  const activeUsers = filterAdminUsers(users, {
    search: "",
    status: "active",
    houseId: "north",
  });
  const inactiveUsers = filterAdminUsers(users, {
    search: "",
    status: "inactive",
    houseId: "north",
  });

  assert.deepEqual(activeUsers.map((user) => user.id), [1]);
  assert.deepEqual(inactiveUsers.map((user) => user.id), [3]);
});
