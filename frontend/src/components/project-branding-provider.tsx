"use client";

import { createContext, useContext, useEffect, useState, type ReactNode } from "react";
import { getProjectBranding } from "@/lib/project-branding";

type ProjectBrandingContextValue = {
  logoUrl: string | null;
  loadError: string;
  setLogoUrl: (logoUrl: string | null) => void;
};

const ProjectBrandingContext = createContext<ProjectBrandingContextValue | null>(null);

export function ProjectBrandingProvider({ children }: { children: ReactNode }) {
  const [logoUrl, setLogoUrl] = useState<string | null>(null);
  const [loadError, setLoadError] = useState("");

  useEffect(() => {
    let active = true;

    getProjectBranding()
      .then(({ logoUrl }) => {
        if (active) setLogoUrl(logoUrl);
      })
      .catch((error: unknown) => {
        if (active) {
          setLoadError(
            error instanceof Error ? error.message : "Unable to load project branding.",
          );
        }
      });

    return () => {
      active = false;
    };
  }, []);

  return (
    <ProjectBrandingContext.Provider value={{ logoUrl, loadError, setLogoUrl }}>
      {children}
    </ProjectBrandingContext.Provider>
  );
}

export function useProjectBranding(): ProjectBrandingContextValue {
  const context = useContext(ProjectBrandingContext);

  if (!context) {
    throw new Error("ProjectBrandingProvider is required to use project branding.");
  }

  return context;
}
