import type { AdminUser } from "@/lib/user-management";

export type UserStatusFilter = "all" | "active" | "inactive";

export interface AdminUserFilters {
  search: string;
  status: UserStatusFilter;
  houseId: string;
}

export function filterAdminUsers(
  users: AdminUser[],
  filters: AdminUserFilters,
): AdminUser[] {
  const search = filters.search.trim().toLocaleLowerCase();

  return users.filter((user) => {
    if (filters.status === "active" && !user.isActive) return false;
    if (filters.status === "inactive" && user.isActive) return false;
    if (
      filters.houseId !== "all" &&
      !user.houses.some((house) => house.id === filters.houseId)
    ) {
      return false;
    }
    if (!search) return true;

    return (
      user.name.toLocaleLowerCase().includes(search) ||
      user.email.toLocaleLowerCase().includes(search) ||
      (user.phone?.toLocaleLowerCase().includes(search) ?? false)
    );
  });
}
