import axios from "axios";

const accountRestrictionMessages = new Set([
  "Account access is unavailable.",
  "A company assignment is required.",
  "A valid company assignment is required.",
  "Company access is suspended.",
]);

export function isAccountRestriction(error) {
  return (
    error?.status === 403 && accountRestrictionMessages.has(error?.message)
  );
}

const apiClient = axios.create({
  baseURL:
    import.meta.env.VITE_API_BASE_URL ||
    import.meta.env.VITE_API_URL ||
    "http://127.0.0.1:8000/api/v1",
  headers: { Accept: "application/json" },
  timeout: 20000,
});
apiClient.interceptors.request.use((config) => {
  if (
    String(config.baseURL).endsWith("/v1") &&
    String(config.url).startsWith("/v1/")
  )
    config.url = String(config.url).slice(3);
  const token = sessionStorage.getItem("auth_token");
  if (token) config.headers.Authorization = `Bearer ${token}`;
  return config;
});
apiClient.interceptors.response.use(
  (r) => r,
  async (error) => {
    const e = error;
    const data = e.response?.data;
    if (data instanceof Blob && /json/i.test(data.type)) {
      try {
        e.response.data = JSON.parse(await data.text());
      } catch {
        // Keep the standard error fallback for malformed responses.
      }
    }
    const normalized = normalizeApiError(e);
    if (
      e.response?.status === 401 &&
      !String(e.config?.url).endsWith("/login")
    ) {
      sessionStorage.removeItem("auth_token");
      window.dispatchEvent(new Event("auth-expired"));
    }
    if (isAccountRestriction(normalized)) {
      sessionStorage.removeItem("auth_token");
      window.dispatchEvent(
        new CustomEvent("account-restricted", {
          detail: { message: "Company or account access is currently unavailable." },
        }),
      );
    }
    return Promise.reject(normalized);
  },
);
export function normalizeApiError(error) {
  const status = error.response?.status ?? null;
  const data = error.response?.data;
  const kind =
    status === 422
      ? "validation"
      : status === 401
        ? "unauthenticated"
        : status === 403
          ? "forbidden"
          : status === 404
            ? "not-found"
            : status === 409
              ? "conflict"
              : !error.response
                ? "network"
                : "server";
  return {
    status,
    message:
      typeof data?.message === "string"
        ? data.message
        : kind === "network"
          ? "Cannot connect to the server."
          : "The request could not be completed.",
    fieldErrors: data?.errors || {},
    kind,
  };
}
export function cancellableConfig(signal) {
  return { signal };
}
export default apiClient;
