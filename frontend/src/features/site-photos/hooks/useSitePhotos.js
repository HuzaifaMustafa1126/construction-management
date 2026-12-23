import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import { sitePhotosApi } from "../api/sitePhotosApi";

export function useSitePhotoKeys() {
  const { user } = useAuth();
  const root = ["site-photos", user?.company?.id, user?.id];
  return {
    root,
    collection: (params) => [...root, "collection", params],
    project: (id) => [...root, "project", String(id)],
    list: (id, params) => [...root, "project", String(id), "list", params],
    detail: (id, photoId) => [...root, "project", String(id), "detail", String(photoId)],
    report: (id, reportId) => [...root, "project", String(id), "report", String(reportId)],
  };
}

function retainGalleryPage(enabled, key) {
  if (!enabled) return undefined;
  const scope = key.slice(0, -1);
  return (previous, query) => scope.every((part, index) => query?.queryKey[index] === part) ? previous : undefined;
}

export function useSitePhotos(projectId, params, enabled = true, { retainPage = false } = {}) {
  const keys = useSitePhotoKeys();
  const queryKey = keys.list(projectId, params);
  return useQuery({
    queryKey,
    queryFn: ({ signal }) => sitePhotosApi.list(projectId, params, signal),
    enabled: !!projectId && enabled,
    placeholderData: retainGalleryPage(retainPage && enabled, queryKey),
    retry: false,
  });
}

export function useSitePhoto(projectId, photoId) {
  const keys = useSitePhotoKeys();
  return useQuery({
    queryKey: keys.detail(projectId, photoId),
    queryFn: ({ signal }) => sitePhotosApi.get(projectId, photoId, signal),
    enabled: !!projectId && !!photoId,
    retry: false,
  });
}

export function useReportPhotos(projectId, reportId, enabled = true) {
  const keys = useSitePhotoKeys();
  return useQuery({
    queryKey: keys.report(projectId, reportId),
    queryFn: ({ signal }) => sitePhotosApi.reportPhotos(projectId, reportId, signal),
    enabled: !!projectId && !!reportId && enabled,
    retry: false,
  });
}

export function useSitePhotoMutation(action) {
  const client = useQueryClient();
  const keys = useSitePhotoKeys();
  return useMutation({
    mutationFn: action,
    retry: false,
    networkMode: "always",
    onSuccess: (photo) => {
      if (photo?.id && photo?.project_id) {
        client.setQueryData(keys.detail(photo.project_id, photo.id), photo);
      }
      client.invalidateQueries({ queryKey: keys.root });
      client.invalidateQueries({ queryKey: ["projects", ...keys.root.slice(1)] });
      client.invalidateQueries({ queryKey: ["daily-reports", ...keys.root.slice(1)] });
      client.invalidateQueries({ queryKey: ["dashboard", ...keys.root.slice(1)] });
    },
  });
}

export function useSitePhotoCollection(params, enabled = true, { retainPage = false } = {}) {
  const keys = useSitePhotoKeys();
  const queryKey = keys.collection(params);
  return useQuery({
    queryKey,
    queryFn: ({ signal }) => sitePhotosApi.collection(params, signal),
    enabled,
    placeholderData: retainGalleryPage(retainPage && enabled, queryKey),
    retry: false,
  });
}
