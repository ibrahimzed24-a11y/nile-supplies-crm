import type { Metadata } from "next";
import type { ReactNode } from "react";
import { Inter, Plus_Jakarta_Sans, Playfair_Display } from "next/font/google";
import "./globals.css";

const inter = Inter({ subsets: ["latin"], variable: "--font-inter" });
const jakarta = Plus_Jakarta_Sans({ subsets: ["latin"], weight: ["700", "800"], variable: "--font-jakarta" });
const playfair = Playfair_Display({ subsets: ["latin"], variable: "--font-playfair" });

export const metadata: Metadata = {
  title: { default: "Nile Supplies CRM", template: "%s · Nile Supplies CRM" },
  description: "Internal CRM and admin dashboard for Nile Supplies.",
  robots: { index: false, follow: false },
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return (
    <html lang="en" className={[inter.variable, playfair.variable, jakarta.variable].join(" ")}>
      <body className="min-h-screen bg-[#F7F5F0] font-sans text-stone-800 antialiased">{children}</body>
    </html>
  );
}
