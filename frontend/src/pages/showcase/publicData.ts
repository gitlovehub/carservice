// Hook đọc dữ liệu công khai (không cần đăng nhập) dùng chung cho các trang khách.
import { useCallback, useEffect, useRef, useState } from "react";
import { ApiClientError, apiClient } from "../../services/api";
import { userErrorMessage } from "../../services/apiError";

type PublicDataState<T> = {
  status: "loading" | "success" | "error";
  data: T | null;
  error: string | null;
  reload: () => Promise<void>;
};

type CachedState<T> = Omit<PublicDataState<T>, "reload"> & { path: string };
type PublicRequest<T> = (path: string, config: { signal: AbortSignal; timeout: number }) => Promise<{ data: T }>;

const successfulResponses = new Map<string, unknown>();
const retryDelays = [250, 750];
const retryableErrors = new Set(["network", "offline", "timeout", "server", "unavailable"]);

function isRetryable(error: unknown): boolean {
  return error instanceof ApiClientError && retryableErrors.has(error.kind);
}

function waitForRetry(delay: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const timer = globalThis.setTimeout(() => {
      signal.removeEventListener("abort", abort);
      resolve();
    }, delay);
    const abort = () => {
      globalThis.clearTimeout(timer);
      signal.removeEventListener("abort", abort);
      reject(new ApiClientError("Request canceled", 0, null, "canceled"));
    };
    signal.addEventListener("abort", abort, { once: true });
    if (signal.aborted) abort();
  });
}

export async function loadPublicData<T>(
  path: string,
  signal: AbortSignal,
  force = false,
  request: PublicRequest<T> = (url, config) => apiClient.get<T>(url, config),
): Promise<T> {
  if (!force && successfulResponses.has(path)) return successfulResponses.get(path) as T;

  for (let attempt = 0; ; attempt++) {
    if (signal.aborted) throw new ApiClientError("Request canceled", 0, null, "canceled");
    try {
      const response = await request(path, { signal, timeout: 20_000 });
      successfulResponses.set(path, response.data);
      return response.data;
    } catch (error) {
      if (signal.aborted || !isRetryable(error) || attempt >= retryDelays.length) throw error;
      await waitForRetry(retryDelays[attempt], signal);
    }
  }
}

/** GET một API công khai; lỗi được giữ riêng cho từng vùng và có thể thử lại. */
export function useApi<T>(path: string): PublicDataState<T> {
  const [state, setState] = useState<CachedState<T>>(() => successfulResponses.has(path)
    ? { path, status: "success", data: successfulResponses.get(path) as T | null, error: null }
    : { path, status: "loading", data: null, error: null });
  const controller = useRef<AbortController | null>(null);

  const run = useCallback(async (force: boolean) => {
    controller.current?.abort();
    const requestController = new AbortController();
    controller.current = requestController;
    const cachedData = successfulResponses.has(path) ? successfulResponses.get(path) as T | null : null;
    setState(previous => ({
      path,
      status: "loading",
      data: previous.path === path ? previous.data : cachedData,
      error: null,
    }));

    try {
      const data = await loadPublicData<T>(path, requestController.signal, force);
      if (!requestController.signal.aborted) setState({ path, status: "success", data, error: null });
    } catch (error) {
      if (requestController.signal.aborted || (error instanceof ApiClientError && error.kind === "canceled")) return;
      setState(previous => ({
        path,
        status: "error",
        data: previous.path === path ? previous.data : cachedData,
        error: userErrorMessage(error, "Không tải được dữ liệu. Vui lòng thử lại."),
      }));
    }
  }, [path]);

  useEffect(() => {
    if (successfulResponses.has(path)) return;
    void run(false);
    return () => controller.current?.abort();
  }, [path, run]);

  const reload = useCallback(() => run(true), [run]);
  const visibleState = state.path === path
    ? state
    : successfulResponses.has(path)
      ? { path, status: "success" as const, data: successfulResponses.get(path) as T | null, error: null }
      : { path, status: "loading" as const, data: null, error: null };

  return { ...visibleState, reload };
}

export type GarageSettings = {
  name: string; phone: string | null; email: string | null; address_line: string | null;
  ward: string | null; district: string | null; province: string | null; latitude: number | null; longitude: number | null;
};

/** Thông tin gara từ Admin → Thông tin gara. */
export function useGarage(): PublicDataState<GarageSettings | null> {
  const resource = useApi<{ data: GarageSettings | null }>("/garage-settings");
  return { ...resource, data: resource.data?.data ?? null };
}
