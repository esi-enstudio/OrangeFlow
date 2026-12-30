import type { Metadata } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import Script from "next/script";
import { PageTitle } from "@/components/page-title";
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
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html
      lang="en"
      suppressHydrationWarning
      className={`${geistSans.variable} ${geistMono.variable} h-full antialiased`}
    >
      <body className="min-h-full flex flex-col">
        <Script id="appearance-init" strategy="beforeInteractive">
          {`${themeInitScript}\n${fontPreferenceInitScript}`}
        </Script>
        <PageTitle />
        {children}
      </body>
    </html>
  );
}
