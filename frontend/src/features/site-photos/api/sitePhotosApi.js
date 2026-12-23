import api from "../../../api/axiosClient";
import { dailyReportsApi } from "../../daily-reports/api/dailyReportsApi";

const base = (projectId) => `/v1/projects/${projectId}/photos`;
const unwrap = (response) => response?.data?.data ?? response?.data;
export const sitePhotosApi = {
  collection: (params, signal) => api.get("/v1/site-photos", { params, signal }).then((r) => r.data),
  list: (projectId, params, signal) => api.get(base(projectId), { params, signal }).then((r) => r.data),
  get: (projectId, photoId, signal) => api.get(`${base(projectId)}/${photoId}`, { signal }).then(unwrap),
  file: (projectId, photoId, signal, variant = "original") => {
    if (!["original", "thumbnail", "preview"].includes(variant)) {
      throw new RangeError("Unsupported site photo variant.");
    }
    const suffix = variant === "original" ? "" : `/${variant}`;
    return api.get(`${base(projectId)}/${photoId}/file${suffix}`, { responseType: "blob", signal }).then((r) => r.data);
  },
  upload: (projectId, formData, onUploadProgress) => api.post(base(projectId), formData, { onUploadProgress }).then(unwrap),
  uploadBatch: (projectId, formData, onUploadProgress) => api.post(`${base(projectId)}/batch`, formData, { onUploadProgress }).then(unwrap),
  update: (projectId, photoId, payload) => api.patch(`${base(projectId)}/${photoId}`, payload).then(unwrap),
  review: (projectId, photoId, payload) => api.post(`${base(projectId)}/${photoId}/review`, payload).then(unwrap),
  resubmit: (projectId, photoId) => api.post(`${base(projectId)}/${photoId}/resubmit`).then(unwrap),
  visibility: (projectId, photoId, is_client_visible) => api.patch(`${base(projectId)}/${photoId}/visibility`, { is_client_visible }).then(unwrap),
  remove: (projectId, photoId) => api.delete(`${base(projectId)}/${photoId}`).then((r) => r.data),
  reportPhotos: dailyReportsApi.photos,
};
