"use client";

import SimpleSiteHeader from "@/components/_core/layout/SimpleSiteHeader";
import SiteContent from "@/components/_core/layout/SiteContent";
import SiteFooter from "@/components/_core/layout/SiteFooter";
import { isBackendUnavailableError } from "@/lib/api/backendAvailability";
import { JSX, useEffect } from "react";
import BackendUnavailable from "./backendUnavailable";

/**
 * The content of an error.tsx boundary: the page header and footer around the
 * "database not reachable" message (or a general one for other failures),
 * so the visitor keeps the site menu and a way to try again.
 */
export default function PageErrorContent({
  error,
  retry,
}: {
  error: unknown;
  retry: () => void;
}): JSX.Element {
  const isUnexpected = !isBackendUnavailableError(error);

  useEffect(() => {
    if (isUnexpected) {
      console.error(error);
    }
  }, [error, isUnexpected]);

  return (
    <>
      <SimpleSiteHeader className="h-24 lg:h-28">
        <></>
      </SimpleSiteHeader>
      <SiteContent className="flex items-center min-h-[60vh]">
        <BackendUnavailable isUnexpected={isUnexpected} onRetry={retry} />
      </SiteContent>
      <SiteFooter />
    </>
  );
}
