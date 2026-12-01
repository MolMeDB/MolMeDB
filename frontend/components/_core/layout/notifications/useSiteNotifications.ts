"use client";

import { usePathname } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

export type UserNotification = {
  id: number;
  state: "new" | "read";
  title: string;
  body: string;
  created_at?: string | null;
  read_at?: string | null;
};

type NotificationsResponse = {
  data?: UserNotification[];
  meta?: {
    unread_count?: number;
  };
};

export type SiteNotifications = {
  notifications: UserNotification[];
  unreadCount: number;
  isLoading: boolean;
  isClearing: boolean;
  clearAll: () => Promise<void>;
  markAsRead: () => Promise<void>;
  reload: () => Promise<void>;
};

/**
 * The notifications of the signed-in user, loaded once for the whole menu so
 * the bell on a desktop and the bottom bar on a phone share one request.
 */
export function useSiteNotifications(isEnabled: boolean): SiteNotifications {
  const [notifications, setNotifications] = useState<UserNotification[]>([]);
  const [unreadCount, setUnreadCount] = useState(0);
  const [isLoading, setIsLoading] = useState(false);
  const [isClearing, setIsClearing] = useState(false);

  // Only the answer to the latest request counts: an earlier one arriving
  // late, or one sent before the notifications were marked as read or
  // cleared, would show an outdated count.
  const latestRequest = useRef(0);
  // A change (clear all, mark as read) is taken back when it fails, unless
  // a newer change or a successful load has shown other notifications since.
  const latestChange = useRef(0);
  const successfulLoads = useRef(0);

  const loadNotifications = useCallback(async () => {
    const request = ++latestRequest.current;
    setIsLoading(true);

    try {
      const response = await fetch("/api/notifications", {
        headers: {
          Accept: "application/json",
        },
      });

      if (!response.ok) {
        return;
      }

      const json = (await response.json()) as NotificationsResponse;

      if (request === latestRequest.current) {
        successfulLoads.current++;
        setNotifications(json.data ?? []);
        setUnreadCount(json.meta?.unread_count ?? 0);
      }
    } catch {
      // Offline or an unreadable answer: the count shown so far stays.
    } finally {
      if (request === latestRequest.current) {
        setIsLoading(false);
      }
    }
  }, []);

  useEffect(() => {
    if (isEnabled) {
      loadNotifications();
    }
  }, [isEnabled, loadNotifications]);

  // The menu outlives the navigation between pages: a notification opened
  // (and so read) on its page is counted again on the way out of it.
  const pathname = usePathname();
  const previousPathname = useRef(pathname);

  useEffect(() => {
    const leftNotifications =
      previousPathname.current?.startsWith("/account/notifications") &&
      previousPathname.current !== pathname;
    previousPathname.current = pathname;

    if (isEnabled && leftNotifications) {
      loadNotifications();
    }
  }, [pathname, isEnabled, loadNotifications]);

  /**
   * Shows the change at once and takes it back when the backend did not
   * make it (unreachable, or the phone offline).
   */
  async function changeOptimistically(
    request: () => Promise<Response>,
  ): Promise<void> {
    const previousNotifications = notifications;
    const previousUnreadCount = unreadCount;
    const change = ++latestChange.current;
    const loadsBefore = successfulLoads.current;
    // A load sent before the change would answer with the old state.
    latestRequest.current++;
    let isDone = false;

    try {
      isDone = (await request()).ok;
    } catch {
      isDone = false;
    }

    if (
      !isDone &&
      change === latestChange.current &&
      loadsBefore === successfulLoads.current
    ) {
      setNotifications(previousNotifications);
      setUnreadCount(previousUnreadCount);
    }
  }

  async function clearAll() {
    setIsLoading(false);
    setIsClearing(true);
    setNotifications([]);
    setUnreadCount(0);

    try {
      await changeOptimistically(() =>
        fetch("/api/notifications/clear", { method: "DELETE" }),
      );
    } finally {
      setIsClearing(false);
    }
  }

  async function markAsRead() {
    if (unreadCount === 0) {
      return;
    }

    setIsLoading(false);
    setUnreadCount(0);
    setNotifications((current) =>
      current.map((notification) => ({
        ...notification,
        state: "read",
      })),
    );

    await changeOptimistically(() =>
      fetch("/api/notifications/read", {
        method: "POST",
        headers: {
          Accept: "application/json",
        },
      }),
    );
  }

  return {
    notifications,
    unreadCount,
    isLoading,
    isClearing,
    clearAll,
    markAsRead,
    reload: loadNotifications,
  };
}
