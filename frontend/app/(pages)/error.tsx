"use client";

import { SiteMenu } from "@/components/_core/layout/SiteMenu";
import Site from "@/components/_core/layout/Site";
import PageErrorContent from "@/components/errors/pageErrorContent";

/**
 * A page outside the layout of the site (the home page, the login and the
 * like) that failed. These pages draw the menu themselves, so it is drawn
 * here too; who is signed in is not known here, so it offers the login.
 */
export default function PageError({
  error,
  retry,
}: {
  error: unknown;
  retry: () => void;
}) {
  return (
    <Site>
      <SiteMenu isLogoClickable />
      <PageErrorContent error={error} retry={retry} />
    </Site>
  );
}
