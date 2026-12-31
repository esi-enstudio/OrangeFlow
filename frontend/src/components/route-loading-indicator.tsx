"use client";

import { usePathname } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

const PROGRAMMATIC_VISIBLE_MS = 180;
const NAVIGATION_TIMEOUT_MS = 15_000;
const EXIT_TRANSITION_MS = 150;

export function RouteLoadingIndicator() {
  const pathname = usePathname();
  const [mounted, setMounted] = useState(false);
  const [visible, setVisible] = useState(false);
  const started = useRef(false);
  const hideTimeout = useRef<ReturnType<typeof setTimeout> | null>(null);
  const fallbackTimeout = useRef<ReturnType<typeof setTimeout> | null>(null);
  const previousPathname = useRef(pathname);

  const clearTimeouts = useCallback(() => {
    if (hideTimeout.current) clearTimeout(hideTimeout.current);
    if (fallbackTimeout.current) clearTimeout(fallbackTimeout.current);
    hideTimeout.current = null;
    fallbackTimeout.current = null;
  }, []);

  const finish = useCallback(() => {
    if (!started.current) return;

    started.current = false;
    setVisible(false);
    if (fallbackTimeout.current) clearTimeout(fallbackTimeout.current);
    fallbackTimeout.current = null;
    if (hideTimeout.current) clearTimeout(hideTimeout.current);
    hideTimeout.current = setTimeout(() => {
      setMounted(false);
      hideTimeout.current = null;
    }, EXIT_TRANSITION_MS);
  }, []);

  const start = useCallback(() => {
    if (hideTimeout.current) {
      clearTimeout(hideTimeout.current);
      hideTimeout.current = null;
    }
    if (started.current) return;

    started.current = true;
    setMounted(true);
    setVisible(true);
    fallbackTimeout.current = setTimeout(() => {
      fallbackTimeout.current = null;
      finish();
    }, NAVIGATION_TIMEOUT_MS);
  }, [finish]);

  useEffect(() => {
    const handlePopState = () => {
      start();
      hideTimeout.current = setTimeout(() => {
        hideTimeout.current = null;
        finish();
      }, PROGRAMMATIC_VISIBLE_MS);
    };

    const handleClick = (event: MouseEvent) => {
      if (
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      ) {
        return;
      }

      if (!(event.target instanceof Element)) return;

      const link = event.target.closest<HTMLAnchorElement>("a[href]");
      if (!link || link.target === "_blank" || link.hasAttribute("download")) return;

      const destination = new URL(link.href, window.location.href);
      if (
        destination.origin !== window.location.origin ||
        destination.pathname === window.location.pathname
      ) {
        return;
      }

      start();
    };

    window.addEventListener("click", handleClick);
    window.addEventListener("popstate", handlePopState);

    return () => {
      window.removeEventListener("click", handleClick);
      window.removeEventListener("popstate", handlePopState);
      clearTimeouts();
    };
  }, [clearTimeouts, finish, start]);

  useEffect(() => {
    if (previousPathname.current === pathname) return;

    previousPathname.current = pathname;
    if (started.current) {
      finish();
      return;
    }

    start();
    hideTimeout.current = setTimeout(() => {
      hideTimeout.current = null;
      finish();
    }, PROGRAMMATIC_VISIBLE_MS);
  }, [finish, pathname, start]);

  if (!mounted) return null;

  return (
    <div
      role="status"
      aria-label="Loading page"
      aria-hidden={!visible}
      className={`pointer-events-none fixed inset-x-0 top-0 z-[100] h-0.5 overflow-hidden bg-orange-100 transition-opacity duration-150 ease-out dark:bg-orange-950/50 ${
        visible ? "opacity-100" : "opacity-0"
      }`}
    >
      <span
        aria-hidden="true"
        className="block h-full w-1/3 bg-orange-600 motion-safe:animate-[route-progress_1.2s_ease-in-out_infinite] motion-reduce:w-full"
      />
      <span className="sr-only">Loading page</span>
    </div>
  );
}
