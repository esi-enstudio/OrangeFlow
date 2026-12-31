import type { Metadata } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import { PageTitle } from "@/components/page-title";
import { ProjectBrandingProvider } from "@/components/project-branding-provider";
import { RouteLoadingIndicator } from "@/components/route-loading-indicator";
import { fontPreferenceInitScript } from "@/lib/font-preference";
import { themeInitScript } from "@/lib/theme";
import "./globals.css";

const geistSans = Geist({
  variable: "--font-geist-sans",
  subsets: ["latin"],
});

const geistMono = Geist_Mono({
  variable: "--font-geist-mono",
  subsets: ["latin"],
});

export const metadata: Metadata = {
  description: "OrangeFlow workspace — projects, tasks and team updates in one place.",
  appleWebApp: {
    title: "OrangeFlow",
  },
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html
      lang="en"
      suppressHydrationWarning
      className={`${geistSans.variable} ${geistMono.variable} h-full antialiased`}
    >
      <head>
        <script
          id="appearance-init"
          dangerouslySetInnerHTML={{
            __html: `${themeInitScript}\n${fontPreferenceInitScript}`,
          }}
        />
      </head>
      <body className="min-h-full flex flex-col">
        <ProjectBrandingProvider>
          <PageTitle />
          <RouteLoadingIndicator />
          {children}
        </ProjectBrandingProvider>
      </body>
    </html>
  );
}
