"use client";

import { useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  AuthError,
  getSessionUser,
  peekSessionUser,
  type AuthUser,
} from "@/lib/auth";

export function useSuperAdminSession() {
  const router = useRouter();
  const [user, setUser] = useState<AuthUser | null>(() => peekSessionUser() ?? null);
  const [authState, setAuthState] = useState<"checking" | "ready" | "error">(
    () => (peekSessionUser() ? "ready" : "checking"),
  );
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    getSessionUser()
      .then((sessionUser) => {
        if (!active) return;
        if (!sessionUser) {
          router.replace("/login");
          return;
        }
        if (sessionUser.role !== "super_admin") {
          router.replace("/dashboard");
          return;
        }
        setUser(sessionUser);
        setAuthState("ready");
      })
      .catch((err: unknown) => {
        if (!active) return;
        if (err instanceof AuthError && err.status === 401) {
          router.replace("/login");
          return;
        }
        setError(err instanceof Error ? err.message : "Unable to verify your session.");
        setAuthState("error");
      });

    return () => {
      active = false;
    };
  }, [router]);

  return { user, authState, error };
}
