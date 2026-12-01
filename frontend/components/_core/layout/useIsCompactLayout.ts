"use client";

import { useSyncExternalStore } from "react";

/**
 * Below Tailwind's `lg`: the layout of a phone or a small tablet, with the
 * bottom bar (MobileBottomNav) in place of the menu at the top.
 */
const COMPACT_LAYOUT_QUERY = "(width < 64rem)";

function subscribe(onChange: () => void): () => void {
  const query = window.matchMedia(COMPACT_LAYOUT_QUERY);
  query.addEventListener("change", onChange);

  return () => query.removeEventListener("change", onChange);
}

/**
 * Whether the screen has the compact layout; false while rendering on the
 * server, where the screen is not known.
 */
export function useIsCompactLayout(): boolean {
  return useSyncExternalStore(
    subscribe,
    () => window.matchMedia(COMPACT_LAYOUT_QUERY).matches,
    () => false,
  );
}
