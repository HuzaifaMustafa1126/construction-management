import { useEffect, useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import api from "../../../api/axiosClient";
import { useAuth, useCompany } from "../../auth/context/AuthContext";
import { hasRole } from "../../auth/permissions";

export const reportType = "daily_site_report";

export function useDocumentAccess() {
  const { user, can } = useAuth();
  const { company } = useCompany();
  if (
    !user?.id ||
    user.is_platform_admin ||
    !company?.id ||
    user.status !== "Active" ||
    user.company?.status !== "active" ||
    company.id !== user.company.id ||
    (user.company_id != null && user.company_id !== company.id) ||
    (company.status && company.status !== "active") ||
    !hasRole(user, "company_admin") ||
    hasRole(user, "client") ||
    !can("company.view")
  ) {
    return null;
  }
  const root = ["company-documents", company.id, user.id];
  return {
    root,
    scope: [...root, can("company.update")].join(":"),
    writable: can("company.update"),
  };
}

const logoPath = "/v1/company/logo";
const templatePath = (type) => "/v1/company/document-settings/" + type;

export async function renderSample(payload, signal) {
  const { data } = await api.post(
    templatePath(reportType) + "/preview",
    payload,
    {
      signal,
      responseType: "blob",
      timeout: 65000,
      headers: { Accept: "application/pdf, application/json" },
    },
  );
  if (
    !(data instanceof Blob) ||
    data.type !== "application/pdf" ||
    !(await data.slice(0, 5).text()).startsWith("%PDF-") ||
    !/%%EOF\s*$/.test(await data.slice(-64).text())
  ) {
    throw new Error("Invalid PDF");
  }
  return data;
}

export function useCompanyLogo({ root }) {
  return useQuery({
    queryKey: [...root, "logo"],
    queryFn: async ({ signal }) => {
      try {
        const { data } = await api.get(logoPath, {
          signal,
          responseType: "blob",
        });
        if (data.type !== "image/png" || !data.size)
          throw new Error("Invalid logo response.");
        return data;
      } catch (error) {
        if (error.status === 404) return null;
        throw error;
      }
    },
    retry: false,
    gcTime: 0,
  });
}

export function useLogoUrl(blob) {
  const [asset, setAsset] = useState(null);
  useEffect(() => {
    if (!blob) return;
    const url = URL.createObjectURL(blob);
    setAsset({ blob, url });
    return () => URL.revokeObjectURL(url);
  }, [blob]);
  return blob && asset?.blob === blob ? asset.url : null;
}

export function useDocumentSettings({ root }, type) {
  return useQuery({
    queryKey: [...root, "settings", type],
    queryFn: async ({ signal }) => {
      const response = await api.get(templatePath(type), { signal });
      return response.data.data;
    },
    retry: false,
    gcTime: 0,
  });
}

// Each editor is keyed by identity. Never repopulate cleared caches after sign-out.
function useBrandingMutation(access, write, key) {
  const cache = useQueryClient();
  const alive = useRef(false);
  useEffect(() => {
    alive.current = true;
    const clear = () => {
      alive.current = false;
    };
    window.addEventListener("tenant-cache-clear", clear);
    return () => {
      window.removeEventListener("tenant-cache-clear", clear);
      clear();
    };
  }, []);
  return useMutation({
    gcTime: 0,
    retry: false,
    mutationFn: async (input) => {
      if (!access.writable || !alive.current)
        throw new Error("Access unavailable.");
      const response = await write(input);
      return response.data.data;
    },
    onSuccess: async (data) => {
      if (!alive.current) return;
      if (key) {
        await cache.cancelQueries({ queryKey: key });
        if (!alive.current) return;
        cache.setQueryData(key, data);
      }
      // A PUT/DELETE response is already the authoritative template. Do not
      // overwrite it with a lagging GET. Mark sibling templates stale.
      await cache.invalidateQueries({
        queryKey: [...access.root, "settings"],
        refetchType: key ? "none" : "active",
      });
      if (alive.current)
        await cache.invalidateQueries({ queryKey: [...access.root, "logo"] });
    },
  });
}

export function useLogoChange(access) {
  return useBrandingMutation(access, (file) => {
    if (!file) return api.delete(logoPath);
    const body = new FormData();
    body.append("logo", file);
    return api.post(logoPath, body);
  });
}

export function useTemplateChange(access, type) {
  return useBrandingMutation(
    access,
    ({ previous, settings }) => {
      const { template_id, schema_version, revision } = previous;
      const config = { headers: { "If-Match": '"' + revision + '"' } };
      const url = templatePath(type);
      return settings
        ? api.put(url, { template_id, schema_version, settings }, config)
        : api.delete(url, config);
    },
    [...access.root, "settings", type],
  );
}
