"use client";

import { Drawer, DrawerBody, DrawerContent, DrawerHeader } from "@heroui/react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import type { ReactNode } from "react";
import {
  LuBell,
  LuBookOpen,
  LuChartColumn,
  LuFlaskConical,
  LuLayoutGrid,
  LuLogIn,
  LuLogOut,
  LuMenu,
  LuSearch,
  LuSettings,
} from "react-icons/lu";
import { UserSession } from "@/lib/api/admin/interfaces/User";

export type MobileNavLink = {
  key: string;
  href: string;
  title: string;
  icon: ReactNode;
};

type OpenSheet = "browse" | "more" | null;

/**
 * The menu of a phone: a bar at the bottom of the screen within reach of the
 * thumb. The pages that are not on the bar sit in sheets sliding up from it.
 */
export default function MobileBottomNav(props: {
  user?: UserSession;
  browseLinks: MobileNavLink[];
  unreadNotificationsCount: number;
  /** The search is open: a screen of its own under the bar. */
  isSearchOpen: boolean;
  onSearch: () => void;
  /** Another tab is chosen while the search is open. */
  onLeaveSearch: () => void;
  /** The sheet with the notifications opens: their count is refreshed. */
  onOpenMore?: () => void;
}) {
  const pathname = usePathname() ?? "";
  const [openSheet, setOpenSheet] = useState<OpenSheet>(null);
  const isSignedIn = Boolean(props.user?.id);

  /** The page belongs to a tab; the open search takes the place of the page. */
  function isWithin(prefixes: string[]): boolean {
    if (props.isSearchOpen) {
      return false;
    }

    return prefixes.some(
      (prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`),
    );
  }

  function closeSheet() {
    setOpenSheet(null);
  }

  // A sheet left open when the screen widens past the bar (a tablet turned
  // round) would leave its backdrop over the desktop layout.
  useEffect(() => {
    const desktop = window.matchMedia("(min-width: 64rem)");

    function closeOnDesktop(event: MediaQueryListEvent) {
      if (event.matches) {
        setOpenSheet(null);
      }
    }

    desktop.addEventListener("change", closeOnDesktop);

    return () => desktop.removeEventListener("change", closeOnDesktop);
  }, []);

  return (
    <>
      <nav
        aria-label="Main menu"
        data-mobile-bottom-nav
        // The open search hides the rest of the page from a screen reader;
        // the bar stays in reach (react-aria's top layer).
        data-react-aria-top-layer={props.isSearchOpen ? true : undefined}
        className="fixed z-40 rounded-2xl border border-default-200 bg-white/95 p-1.5 shadow-lg backdrop-blur-md lg:hidden dark:border-default-100 dark:bg-background-menu-dark/95"
        style={{
          bottom: "max(0.75rem, env(safe-area-inset-bottom))",
          left: "max(0.75rem, env(safe-area-inset-left))",
          right: "max(0.75rem, env(safe-area-inset-right))",
        }}
      >
        <ul className="grid h-14 grid-cols-5 gap-1">
          <li>
            <BarButton
              title="Browse"
              icon={<LuLayoutGrid size={22} />}
              isActive={openSheet === "browse" || isWithin(["/browse"])}
              opensDialog
              isExpanded={openSheet === "browse"}
              onPress={() => {
                props.onLeaveSearch();
                setOpenSheet("browse");
              }}
            />
          </li>
          <li>
            <BarButton
              title="Search"
              icon={<LuSearch size={22} />}
              isActive={props.isSearchOpen}
              opensDialog
              isExpanded={props.isSearchOpen}
              onPress={props.onSearch}
            />
          </li>
          <li>
            <BarLink
              href="/lab"
              title="Lab"
              icon={<LuFlaskConical size={22} />}
              isActive={isWithin(["/lab"])}
              onNavigate={props.onLeaveSearch}
            />
          </li>
          <li>
            <BarLink
              href="/stats"
              title="Stats"
              icon={<LuChartColumn size={22} />}
              isActive={isWithin(["/stats"])}
              onNavigate={props.onLeaveSearch}
            />
          </li>
          <li>
            <BarButton
              title="More"
              icon={<LuMenu size={22} />}
              isActive={openSheet === "more" || isWithin(["/docs", "/account"])}
              badge={props.unreadNotificationsCount}
              opensDialog
              isExpanded={openSheet === "more"}
              onPress={() => {
                props.onLeaveSearch();
                setOpenSheet("more");
                props.onOpenMore?.();
              }}
            />
          </li>
        </ul>
      </nav>

      {/*
        The dimmed page behind an open sheet, faded by the browser: the
        backdrop of HeroUI flashes for a frame as framer-motion ends its fade.
      */}
      <div
        aria-hidden
        data-sheet-backdrop
        className={`fixed inset-0 z-[45] bg-overlay/50 transition-opacity duration-200 motion-reduce:transition-none lg:hidden ${openSheet ? "opacity-100" : "pointer-events-none opacity-0"}`}
      />

      <Sheet
        title="Browse"
        isOpen={openSheet === "browse"}
        onClose={closeSheet}
      >
        {props.browseLinks.map((link) => (
          <SheetLink
            key={link.key}
            href={link.href}
            title={link.title}
            icon={link.icon}
            isActive={isWithin([link.href])}
            onNavigate={closeSheet}
          />
        ))}
      </Sheet>

      <Sheet title="More" isOpen={openSheet === "more"} onClose={closeSheet}>
        <SheetLink
          href="/docs"
          title="Documentation"
          icon={<LuBookOpen size={22} />}
          isActive={isWithin(["/docs"])}
          onNavigate={closeSheet}
        />
        {isSignedIn ? (
          <>
            <SheetLink
              href="/account/notifications"
              title="Notifications"
              icon={<LuBell size={22} />}
              isActive={isWithin(["/account/notifications"])}
              badge={props.unreadNotificationsCount}
              onNavigate={closeSheet}
            />
            <SheetLink
              href="/account/settings"
              title="Account settings"
              icon={<LuSettings size={22} />}
              isActive={isWithin(["/account/settings"])}
              onNavigate={closeSheet}
            />
            <SheetLink
              plainAnchor
              href="/api/logout"
              title="Log out"
              icon={<LuLogOut size={22} />}
              color="danger"
              onNavigate={closeSheet}
            />
          </>
        ) : (
          <SheetLink
            href="/login"
            title="Login"
            icon={<LuLogIn size={22} />}
            color="primary"
            onNavigate={closeSheet}
          />
        )}
      </Sheet>
    </>
  );
}

const barItemClassName =
  "relative flex h-full w-full flex-col items-center justify-center gap-0.5 rounded-xl text-xs font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-secondary";

function barItemStateClassName(isActive: boolean): string {
  return isActive
    ? "bg-secondary/10 text-secondary"
    : "text-foreground-600 active:bg-default-100";
}

function BarLink(props: {
  href: string;
  title: string;
  icon: ReactNode;
  isActive: boolean;
  onNavigate: () => void;
}) {
  return (
    <Link
      href={props.href}
      onClick={props.onNavigate}
      aria-current={props.isActive ? "page" : undefined}
      className={`${barItemClassName} ${barItemStateClassName(props.isActive)}`}
    >
      {props.icon}
      <span>{props.title}</span>
    </Link>
  );
}

function BarButton(props: {
  title: string;
  icon: ReactNode;
  isActive?: boolean;
  badge?: number;
  opensDialog?: boolean;
  isExpanded?: boolean;
  onPress: () => void;
}) {
  return (
    <button
      type="button"
      aria-haspopup={props.opensDialog ? "dialog" : undefined}
      aria-expanded={props.isExpanded}
      onClick={props.onPress}
      className={`${barItemClassName} ${barItemStateClassName(Boolean(props.isActive))}`}
    >
      <span className="relative">
        {props.icon}
        <CountBadge count={props.badge} className="absolute -right-3 -top-2" />
      </span>
      <span>{props.title}</span>
      <UnreadText count={props.badge} />
    </button>
  );
}

/**
 * The number of unread notifications as a red badge; a screen reader hears it
 * after the name of its control (UnreadText).
 */
function CountBadge(props: { count?: number; className?: string }) {
  if (!props.count) {
    return null;
  }

  return (
    <span
      aria-hidden
      className={`flex h-5 min-w-5 items-center justify-center rounded-full bg-danger px-1 text-[10px] font-bold leading-none text-white ${props.className ?? ""}`}
    >
      {props.count > 99 ? "99+" : props.count}
    </span>
  );
}

function UnreadText(props: { count?: number }) {
  if (!props.count) {
    return null;
  }

  return <span className="sr-only">, {props.count} unread</span>;
}

function Sheet(props: {
  title: string;
  isOpen: boolean;
  onClose: () => void;
  children: ReactNode;
}) {
  return (
    <Drawer
      isOpen={props.isOpen}
      onClose={props.onClose}
      placement="bottom"
      backdrop="transparent"
      size="sm"
      classNames={{
        base: "rounded-t-2xl dark:bg-background-menu-dark lg:hidden",
      }}
    >
      <DrawerContent>
        <DrawerHeader className="text-base font-bold">
          {props.title}
        </DrawerHeader>
        <DrawerBody
          className="gap-1 px-3 pt-0"
          style={{
            paddingBottom: "max(1rem, env(safe-area-inset-bottom))",
          }}
        >
          <ul className="flex flex-col gap-1">{props.children}</ul>
        </DrawerBody>
      </DrawerContent>
    </Drawer>
  );
}

function SheetLink(props: {
  href: string;
  title: string;
  icon: ReactNode;
  isActive?: boolean;
  badge?: number;
  color?: "primary" | "danger";
  /**
   * For an address that does something when requested (the logout): the
   * router would request the target of a next/link in advance.
   */
  plainAnchor?: boolean;
  onNavigate: () => void;
}) {
  const Anchor = props.plainAnchor ? "a" : Link;
  const colorClassName =
    props.color === "danger"
      ? "text-danger"
      : props.color === "primary"
        ? "text-primary"
        : props.isActive
          ? "bg-secondary/10 text-secondary"
          : "text-foreground";

  return (
    <li>
      <Anchor
        href={props.href}
        aria-current={props.isActive ? "page" : undefined}
        onClick={props.onNavigate}
        className={`flex h-12 w-full items-center gap-3 rounded-xl px-3 text-base font-semibold outline-none transition-colors active:bg-default-100 focus-visible:ring-2 focus-visible:ring-secondary ${colorClassName}`}
      >
        <span className="shrink-0">{props.icon}</span>
        <span className="flex-1">{props.title}</span>
        <CountBadge count={props.badge} />
        <UnreadText count={props.badge} />
      </Anchor>
    </li>
  );
}
