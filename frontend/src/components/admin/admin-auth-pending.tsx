"use client";

import { Logo } from "@/components/logo";
import { SessionCheckingScreen } from "@/components/session-checking-screen";
import { Button, Card } from "@/components/ui";

export function AdminAuthPending({
  state,
  error,
}: {
  state: "checking" | "ready" | "error";
  error?: string;
}) {
  if (state === "checking") return <SessionCheckingScreen />;

  return (
    <main className="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 dark:bg-zinc-950">
      <Card className="w-full max-w-[420px] p-6 text-center">
        <Logo />
        <p role="alert" className="mt-5 text-[1rem] text-red-600 dark:text-red-400">
          {error || "Unable to verify your session."}
        </p>
        <Button
          variant="secondary"
          type="button"
          onClick={() => window.location.reload()}
          className="mt-4"
        >
          Try again
        </Button>
      </Card>
    </main>
  );
}
