"use client";

import PageErrorContent from "@/components/errors/pageErrorContent";

/**
 * A page of the site that failed, most often because the backend cannot be
 * reached. Shown inside the layout of the site, under its menu.
 */
export default function SitePageError({
  error,
  unstable_retry: retry,
}: {
  error: unknown;
  /** Fetches the failed page again and renders it anew. */
  unstable_retry: () => void;
}) {
  return <PageErrorContent error={error} retry={retry} />;
}
