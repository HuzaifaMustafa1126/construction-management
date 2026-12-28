import api from "../../../api/axiosClient";

const base = (projectId) => `/v1/projects/${projectId}/daily-reports`;
const unwrap = (response) => response?.data?.data ?? response?.data;

export const dailyReportsApi = {
  collection: (params, signal) =>
    api.get("/v1/daily-reports", { params, signal }).then((r) => r.data),
  list: (projectId, params, signal) =>
    api.get(base(projectId), { params, signal }).then((r) => r.data),
  get: (projectId, reportId, signal) =>
    api.get(`${base(projectId)}/${reportId}`, { signal }).then(unwrap),
  create: (projectId, payload) =>
    api.post(base(projectId), payload).then(unwrap),
  update: (projectId, reportId, payload) =>
    api.patch(`${base(projectId)}/${reportId}`, payload).then(unwrap),
  remove: (projectId, reportId) =>
    api.delete(`${base(projectId)}/${reportId}`).then((r) => r.data),
  submit: (projectId, reportId) =>
    api.post(`${base(projectId)}/${reportId}/submit`).then(unwrap),
  review: (projectId, reportId, payload) =>
    api.post(`${base(projectId)}/${reportId}/review`, payload).then(unwrap),
  visibility: (projectId, reportId, is_client_visible) =>
    api
      .patch(`${base(projectId)}/${reportId}/visibility`, { is_client_visible })
      .then(unwrap),
  history: (projectId, reportId, params, signal) =>
    api
      .get(`${base(projectId)}/${reportId}/history`, { params, signal })
      .then((r) => r.data),
  photos: (projectId, reportId, signal) =>
    api.get(`${base(projectId)}/${reportId}/photos`, { signal }).then(unwrap),
  async pdf(projectId, reportId, signal) {
    const response = await api.get(`${base(projectId)}/${reportId}/pdf`, {
      responseType: "blob",
      timeout: 40000,
      signal,
    });
    if (
      response.data?.type !== "application/pdf" ||
      (await response.data.slice(0, 5).text()) !== "%PDF-"
    ) {
      throw {
        status: response.status,
        kind: "server",
        fieldErrors: {},
        message: "The server did not return a PDF.",
      };
    }
    const disposition = response.headers["content-disposition"] || "";
    const filename = disposition.match(/\bfilename="?([^";]+)"?/i)?.[1]?.trim();
    return {
      blob: response.data,
      filename:
        filename?.split(/[/\\]/).pop() || `daily-site-report-${reportId}.pdf`,
    };
  },
};
