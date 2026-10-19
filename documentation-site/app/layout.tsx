import type { Metadata } from "next";
import { DM_Mono, DM_Sans } from "next/font/google";
import { headers } from "next/headers";
import "./globals.css";

const dmSans = DM_Sans({
  variable: "--font-dm-sans",
  subsets: ["latin"],
  display: "swap",
});

const dmMono = DM_Mono({
  variable: "--font-dm-mono",
  subsets: ["latin"],
  weight: ["400", "500"],
  display: "swap",
});

export async function generateMetadata(): Promise<Metadata> {
  const requestHeaders = await headers();
  const host = requestHeaders.get("x-forwarded-host") || requestHeaders.get("host") || "docs.avatawork.com";
  const protocol = requestHeaders.get("x-forwarded-proto") || (host.startsWith("localhost") ? "http" : "https");
  const origin = `${protocol}://${host}`;
  const title = "Documentation Avatawork 4.1.1";
  const description = "Guide complet en français pour utiliser, administrer, installer et développer Avatawork.";

  return {
    title,
    description,
    openGraph: {
      type: "website",
      url: origin,
      siteName: "Documentation Avatawork",
      title,
      description,
      locale: "fr_FR",
      images: [{ url: `${origin}/og.png`, width: 1732, height: 908, alt: "Documentation Avatawork — Guide complet version 4.1.1" }],
    },
    twitter: {
      card: "summary_large_image",
      title,
      description,
      images: [`${origin}/og.png`],
    },
  };
}

export default function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return (
    <html lang="fr" data-theme="light" suppressHydrationWarning>
      <body className={`${dmSans.variable} ${dmMono.variable}`}>{children}</body>
    </html>
  );
}
