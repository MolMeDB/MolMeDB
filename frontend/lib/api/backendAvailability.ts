import HttpJsonResponse from "./admin/interfaces/http/jsonResponse";

/**
 * The digest of a BackendUnavailableError. Next.js keeps the digest of an
 * error thrown in a Server Component when it hands the error to an error.tsx
 * boundary (it strips the message in production builds), so the boundary can
 * tell an unreachable backend from any other failure.
 */
export const BACKEND_UNAVAILABLE_DIGEST = "MOLMEDB_BACKEND_UNAVAILABLE";

/** The status the API helpers answer with when the backend gave none. */
export const BACKEND_UNAVAILABLE_STATUS = 503;

/**
 * The backend could not be reached (refused connection, DNS failure, timeout)
 * or it failed with a 5xx answer.
 */
export class BackendUnavailableError extends Error {
  readonly digest = BACKEND_UNAVAILABLE_DIGEST;

  constructor(detail: string, options?: ErrorOptions) {
    super(`The backend is not available: ${detail}`, options);
    this.name = "BackendUnavailableError";
  }
}

export function isBackendUnavailableError(error: unknown): boolean {
  return (
    typeof error === "object" &&
    error !== null &&
    (error as { digest?: unknown }).digest === BACKEND_UNAVAILABLE_DIGEST
  );
}

/** No answer at all, or a 5xx one: the data is missing, not "not found". */
export function isBackendUnavailableResponse(
  response: HttpJsonResponse | null | undefined,
): boolean {
  return !response || response.code >= 500;
}

/**
 * For Server Components: stops the render with a BackendUnavailableError,
 * which the nearest error.tsx shows as "the database is not available", when
 * the backend did not answer. Any other answer (a 404 included) is left to
 * the page.
 */
export function assertBackendAnswered(
  response: HttpJsonResponse | null | undefined,
  what: string,
): asserts response is HttpJsonResponse {
  if (isBackendUnavailableResponse(response)) {
    throw new BackendUnavailableError(
      `${what} answered ${response?.code ?? "nothing"}`,
    );
  }
}
