"use client";

import PageErrorContent from "@/components/errors/pageErrorContent";

/**
 * A page of the site that failed, most often because the backend cannot be
 * reached. Shown inside the layout of the site, under its menu.
 */
export default function SitePageError({
  error,
  retry,
}: {
  error: unknown;
  retry: () => void;
}) {
  return <PageErrorContent error={error} retry={retry} />;
}
