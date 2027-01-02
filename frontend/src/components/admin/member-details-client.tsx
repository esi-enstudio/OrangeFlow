"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { AdminAuthPending } from "@/components/admin/admin-auth-pending";
import { WorkspaceLayout } from "@/components/workspace-layout";
import { Alert, Badge, Card, Skeleton, buttonClassName } from "@/components/ui";
import { getAdminMember, type AdminMember } from "@/lib/member-management";
import { useSuperAdminSession } from "@/lib/use-super-admin-session";

export function MemberDetailsClient({ memberId }: { memberId: number }) {
  const router = useRouter();
  const { user, authState, error } = useSuperAdminSession();
  const [member, setMember] = useState<AdminMember | null>(null);
  const [loading, setLoading] = useState(true);
  const [pageError, setPageError] = useState("");

  useEffect(() => {
    if (authState !== "ready" || !Number.isSafeInteger(memberId) || memberId <= 0) return;
    let active = true;
    getAdminMember(memberId)
      .then((loadedMember) => {
        if (active) setMember(loadedMember);
      })
      .catch((loadError: unknown) => {
        if (active) {
          setPageError(loadError instanceof Error ? loadError.message : "Unable to load member.");
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [authState, memberId]);

  if (authState !== "ready" || !user) {
    return <AdminAuthPending state={authState} error={error} />;
  }

  return (
    <WorkspaceLayout
      user={user}
      activeNav="Members"
      onActiveNavChange={() => router.push("/dashboard")}
    >
      <div className="mx-auto w-full max-w-[1180px] space-y-5">
        {pageError && <Alert variant="error">{pageError}</Alert>}
        {loading ? (
          <Card className="space-y-3 p-5" role="status">
            <Skeleton className="h-8 w-64" />
            <Skeleton className="h-5 w-48" />
            <Skeleton className="h-32 w-full" />
          </Card>
        ) : member ? (
          <>
            <header className="flex flex-wrap items-start justify-between gap-4">
              <div>
                <div className="flex flex-wrap items-center gap-2">
                  <h1 className="text-balance text-[1.6923rem] font-semibold tracking-tight text-zinc-900 dark:text-zinc-100">
                    {member.name}
                  </h1>
                  <Badge variant={member.membership_status === "active" ? "green" : "orange"}>
                    {member.membership_status === "active" ? "Active" : "Inactive"}
                  </Badge>
                </div>
                <p className="mt-1 text-[1rem] text-zinc-500 dark:text-zinc-400">
                  {member.email}{member.phone ? ` · ${member.phone}` : ""}
                </p>
              </div>
              <Link href="/admin/members" className={buttonClassName({ variant: "secondary", size: "small" })}>
                Back to members
              </Link>
            </header>

            <div className="grid gap-3 sm:grid-cols-3">
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Global account</p>
                <p className="mt-1 font-semibold">{member.is_active ? "Active" : "Inactive"}</p>
              </Card>
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Assigned Houses</p>
                <p className="mt-1 text-[1.6923rem] font-semibold tabular-nums">{member.assigned_house_count}</p>
              </Card>
              <Card className="p-4">
                <p className="text-[0.8462rem] text-zinc-500">Membership status</p>
                <p className="mt-1 font-semibold">{member.membership_status === "active" ? "Active" : "Inactive"}</p>
              </Card>
            </div>

            <div className="space-y-4">
              {member.houses.map((house) => (
                <Card key={house.id} className="overflow-hidden">
                  <div className="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-100 p-5 dark:border-zinc-800">
                    <div>
                      <h2 className="text-[1.2308rem] font-semibold text-zinc-900 dark:text-zinc-100">{house.name}</h2>
                      <p className="text-[0.8462rem] text-zinc-500">{house.code}</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                      <Link
                        href={`/admin/houses/${house.id}/members/assign`}
                        className={buttonClassName({ variant: "secondary", size: "compact" })}
                      >
                        Assignment
                      </Link>
                      <Link
                        href={`/admin/houses/${house.id}/members/${member.id}/access`}
                        className={buttonClassName({ variant: "secondary", size: "compact" })}
                      >
                        Manage access
                      </Link>
                    </div>
                  </div>
                  <div className="grid gap-5 p-5 md:grid-cols-3">
                    <AccessBlock title="Assigned roles" values={house.roles ?? []} />
                    <AccessBlock title="Direct permissions" values={house.direct_permissions ?? []} />
                    <AccessBlock title="Effective permissions" values={house.effective_permissions ?? []} />
                  </div>
                </Card>
              ))}
            </div>

            <Card className="overflow-hidden">
              <div className="border-b border-zinc-100 p-5 dark:border-zinc-800">
                <h2 className="font-semibold">Role & membership history</h2>
              </div>
              {member.activity && member.activity.length > 0 ? (
                <ol className="divide-y divide-zinc-100 dark:divide-zinc-800">
                  {member.activity.map((entry) => (
                    <li key={entry.id} className="p-5">
                      <p className="font-medium">{formatMemberEvent(entry.event)}</p>
                      <p className="mt-1 text-[0.8462rem] text-zinc-500">
                        By {entry.actor?.name ?? "System"} · {formatDate(entry.created_at)}
                      </p>
                    </li>
                  ))}
                </ol>
              ) : (
                <p className="p-5 text-[0.9231rem] text-zinc-500">No membership activity has been recorded.</p>
              )}
            </Card>
          </>
        ) : null}
      </div>
    </WorkspaceLayout>
  );
}

function AccessBlock({ title, values }: { title: string; values: string[] }) {
  return (
    <div>
      <h3 className="text-[0.8462rem] font-medium text-zinc-500">{title}</h3>
      {values.length === 0 ? (
        <p className="mt-2 text-[0.9231rem] text-zinc-500">None</p>
      ) : (
        <div className="mt-2 flex flex-wrap gap-1.5">
          {values.map((value) => (
            <Badge key={value} variant="blue">{value}</Badge>
          ))}
        </div>
      )}
    </div>
  );
}

function formatMemberEvent(event: string): string {
  const labels: Record<string, string> = {
    "house_member.assigned": "House membership assigned",
    "house_member.access_updated": "Member access updated",
    "house_member.removed": "House membership removed",
  };
  return labels[event] ?? event;
}

function formatDate(value: string | null): string {
  if (!value) return "Unknown date";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? "Unknown date" : new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(date);
}
