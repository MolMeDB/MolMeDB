import { get } from "@/lib/api/admin";
import {
  BACKEND_UNAVAILABLE_STATUS,
  isBackendUnavailableError,
} from "@/lib/api/backendAvailability";

export async function GET(request: Request) {
  const path = request.headers?.get("Forward-To");

  if (!path) {
    throw new Error("No path provided.");
  }

  const { searchParams } = new URL(request.url);
  // console.log(searchParams.toString());
  // var queryParams: {
  //   [key: string]: any;
  // } = Object.fromEntries(searchParams.entries());

  // for (const key in queryParams) {
  //   if (key.endsWith("[]")) {
  //     queryParams[key] = queryParams[key].split(",");
  //   }
  // }

  console.log("Request To", path, searchParams.toString());

  try {
    return await get(
      `/api${path.startsWith("/") ? path : "/" + path}`,
      searchParams.toString()
    );
  } catch (e) {
    if (!isBackendUnavailableError(e)) {
      throw e;
    }

    return Response.json(
      { message: "The database is not available right now." },
      { status: BACKEND_UNAVAILABLE_STATUS },
    );
  }
}
