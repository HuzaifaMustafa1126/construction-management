import { useEffect, useMemo, useState } from "react";
import { useAuth } from "../../auth/context/AuthContext";
import { sitePhotosApi } from "../api/sitePhotosApi";

export function useProtectedPhoto(projectId, photoId, variant = "original") {
  const { user } = useAuth();
  const request = useMemo(() => ({ user, projectId, photoId, variant }), [user, projectId, photoId, variant]);
  const [result, setResult] = useState(null);
  const enabled = !!user?.id && !!projectId && !!photoId;

  useEffect(() => {
    if (!enabled) return undefined;
    const controller = new AbortController();
    let objectUrl = "";
    async function load() {
      try {
        const blob = await sitePhotosApi.file(request.projectId, request.photoId, controller.signal, request.variant);
        if (controller.signal.aborted) return;
        objectUrl = URL.createObjectURL(blob);
        setResult({ request, url: objectUrl, loading: false, error: null });
      } catch (error) {
        if (!controller.signal.aborted) setResult({ request, url: "", loading: false, error });
      }
    }
    load();
    return () => {
      controller.abort();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  }, [enabled, request]);

  return enabled && result?.request === request ? result : { url: "", loading: enabled, error: null };
}
