"use client";

import { Button, cn } from "@heroui/react";
import { JSX, useState } from "react";
import { MdCloudOff, MdErrorOutline, MdRefresh } from "react-icons/md";

/**
 * What a visitor sees instead of the content when the backend (and so the
 * database) cannot be reached, or when the page failed for another reason
 * (`isUnexpected`). The retry reloads the page unless `onRetry` says better.
 */
export default function BackendUnavailable({
  onRetry,
  isUnexpected = false,
  isCompact = false,
  className,
}: {
  onRetry?: () => void;
  isUnexpected?: boolean;
  isCompact?: boolean;
  className?: string;
}): JSX.Element {
  const [isRetrying, setIsRetrying] = useState(false);
  const Icon = isUnexpected ? MdErrorOutline : MdCloudOff;

  const retry = () => {
    if (onRetry) {
      onRetry();

      return;
    }

    // Until the page goes away.
    setIsRetrying(true);
    window.location.reload();
  };

  return (
    <div
      role="alert"
      data-testid="backend-unavailable"
      className={cn(
        "w-full flex flex-col items-center justify-center text-center gap-4",
        isCompact ? "py-6 px-4" : "py-16 px-6 sm:py-24",
        className,
      )}
    >
      <div
        className={cn(
          "flex items-center justify-center rounded-full bg-primary-50 text-primary dark:bg-primary-900/30 dark:text-primary-400",
          isCompact ? "h-12 w-12" : "h-20 w-20",
        )}
      >
        <Icon className={isCompact ? "text-2xl" : "text-4xl"} aria-hidden />
      </div>
      <div className="flex flex-col gap-2 max-w-xl">
        <h2
          className={cn(
            "font-bold text-foreground",
            isCompact ? "text-lg" : "text-2xl",
          )}
        >
          {isUnexpected
            ? "Something went wrong"
            : "The database is not reachable right now"}
        </h2>
        <p className="text-foreground-600">
          {isUnexpected
            ? "This page could not be shown. Please try again in a moment."
            : "MolMeDB cannot load its data at the moment. This is usually temporary, please try again later."}
        </p>
      </div>
      <Button
        color="primary"
        variant="flat"
        startContent={isRetrying ? null : <MdRefresh className="text-xl" />}
        isLoading={isRetrying}
        onPress={retry}
      >
        Try again
      </Button>
    </div>
  );
}
