"use client";

import { useEffect, useState } from "react";
import { Alert, Button, Card, SectionHeader, Skeleton } from "@/components/ui";
import { SlidersIcon } from "@/components/icons";
import { getHouseActivity, type HouseActivityEntry } from "@/lib/house-management";

const eventLabels: Record<string, string> = {
  "house.created": "House created",
  "house.updated": "House details updated",
  "house.activated": "House activated",
  "house.deactivated": "House deactivated",
  "house.archived": "House archived",
};

const fieldLabels: Record<string, string> = {
  code: "House code",
  name: "House name",
  cluster: "Cluster",
  region: "Region",
  wh_region: "Warehouse region",
  district: "District",
  email: "Email",
  address: "Address",
  lifting_date: "Lifting date",
  latitude: "Latitude",
  longitude: "Longitude",
  bts_id: "BTS ID",
  is_active: "Status",
  archived_at: "Archived at",
};

function formatValue(value: unknown): string {
  if (value === null || value === undefined || value === "") return "—";
  if (typeof value === "boolean") return value ? "Active" : "Inactive";
  return String(value);
}

function formatDate(value: string | null): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "—";
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: "medium",
    timeStyle: "short",
  }).format(date);
}

export function HouseActivityPanel({ houseId }: { houseId: string }) {
  const [entries, setEntries] = useState<HouseActivityEntry[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    getHouseActivity(houseId)
      .then((activity) => {
        if (!active) return;
        setEntries(activity);
      })
      .catch((err: unknown) => {
        if (!active) return;
        setError(err instanceof Error ? err.message : "Unable to load House activity.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [houseId]);

  return (
    <Card className="min-w-0 overflow-hidden">
      <SectionHeader
        icon={<SlidersIcon className="h-4 w-4" />}
        title="Activity"
        description="Audit history of House creation, information changes, status changes, and archival."
      />
      {loading ? (
        <div className="space-y-4 p-5" role="status" aria-label="Loading House activity">
          {[0, 1, 2].map((row) => (
            <div key={row} className="space-y-2">
              <Skeleton className="h-4 w-40" />
              <Skeleton className="h-3.5 w-64 max-w-full" />
            </div>
          ))}
        </div>
      ) : error ? (
        <div className="space-y-3 p-5">
          <Alert variant="error">{error}</Alert>
          <Button variant="secondary" size="small" onClick={() => window.location.reload()}>
            Try again
          </Button>
        </div>
      ) : entries.length === 0 ? (
        <div className="p-5">
          <p className="text-[0.9231rem] text-zinc-500 dark:text-zinc-400">
            No activity has been recorded for this House yet.
          </p>
        </div>
      ) : (
        <ol className="divide-y divide-zinc-100 dark:divide-zinc-800">
          {entries.map((entry) => {
            const keys = Object.keys(entry.new_values);
            const isCreated = entry.event === "house.created";
            const isArchived = entry.event === "house.archived";

            return (
              <li key={entry.id} className="space-y-2 p-5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="font-medium text-zinc-900 dark:text-zinc-100">
                    {eventLabels[entry.event] ?? entry.event}
                  </p>
                  <time
                    dateTime={entry.created_at ?? undefined}
                    className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400"
                  >
                    {formatDate(entry.created_at)}
                  </time>
                </div>
                <p className="text-[0.8462rem] text-zinc-500 dark:text-zinc-400">
                  By {entry.actor?.name ?? "System"}
                </p>
                {keys.length > 0 && (
                  <dl className="grid gap-x-4 gap-y-1 text-[0.8462rem] sm:grid-cols-2">
                    {keys.map((key) => (
                      <div key={key} className="flex flex-wrap gap-x-1">
                        <dt className="text-zinc-500 dark:text-zinc-400">
                          {fieldLabels[key] ?? key}:
                        </dt>
                        <dd className="break-words text-zinc-700 dark:text-zinc-300">
                          {isArchived && key === "archived_at"
                            ? formatDate(
                                typeof entry.new_values[key] === "string"
                                  ? entry.new_values[key]
                                  : null,
                              )
                            : isCreated
                              ? formatValue(entry.new_values[key])
                              : `${formatValue(entry.old_values[key])} → ${formatValue(entry.new_values[key])}`}
                        </dd>
                      </div>
                    ))}
                  </dl>
                )}
              </li>
            );
          })}
        </ol>
      )}
    </Card>
  );
}
