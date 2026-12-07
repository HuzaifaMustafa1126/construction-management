import api from "./axiosClient";

const unwrap = (response, key) => {
  const body = response?.data ?? response;
  const value =
    key && body?.[key] !== undefined ? body[key] : (body?.data ?? body);
  return value;
};

export const authApi = {
  registerCompany: (payload) =>
    api.post("/v1/register-company", payload).then((r) => unwrap(r)),
  verifyEmail: (pathAndQuery) => api.get(pathAndQuery).then((r) => unwrap(r)),
  resendVerification: (payload) =>
    api.post("/v1/resend-verification", payload).then((r) => unwrap(r)),
  login: (payload) => api.post("/v1/login", payload).then((r) => unwrap(r)),
  forgotPassword: (payload) =>
    api.post("/v1/forgot-password", payload).then((r) => unwrap(r)),
  resetPassword: (payload) =>
    api.post("/v1/reset-password", payload).then((r) => unwrap(r)),
  setupAdministratorPassword: (payload) =>
    api
      .post("/v1/administrator/password/setup", payload)
      .then((r) => unwrap(r)),
  logout: () => api.post("/v1/logout").then((r) => unwrap(r)),
  me: () => api.get("/v1/me").then((r) => unwrap(r, "user")),
  updateMe: (payload) =>
    api.put("/v1/me", payload).then((r) => unwrap(r, "user")),
  updatePassword: (payload) =>
    api.put("/v1/me/password", payload).then((r) => unwrap(r)),
};

export const companyApi = {
  get: () => api.get("/v1/company").then((r) => unwrap(r, "company")),
  update: (payload) =>
    api.put("/v1/company", payload).then((r) => unwrap(r, "company")),
};
export const platformApi = {
  dashboard: () => api.get("/v1/platform/dashboard").then((r) => unwrap(r)),
  companies: (params) =>
    api.get("/v1/platform/companies", { params }).then((r) => r.data),
  company: (id) =>
    api.get(`/v1/platform/companies/${id}`).then((r) => unwrap(r)),
  createCompany: (payload) =>
    api.post("/v1/platform/companies", payload).then((r) => unwrap(r)),
  updateCompany: (id, payload) =>
    api.patch(`/v1/platform/companies/${id}`, payload).then((r) => unwrap(r)),
  status: (id, status) =>
    api
      .patch(`/v1/platform/companies/${id}/status`, { status })
      .then((r) => unwrap(r)),
  administratorStatus: (companyId, userId, status) =>
    api
      .patch(
        `/v1/platform/companies/${companyId}/administrators/${userId}/status`,
        { status },
      )
      .then((r) => unwrap(r)),
};

const crud = (path, key) => ({
  list: (params) => api.get(path, { params }).then((r) => unwrap(r, key)),
  get: (id) =>
    api.get(`${path}/${id}`).then((r) => unwrap(r, key?.replace(/s$/, ""))),
  create: (payload) =>
    api.post(path, payload).then((r) => unwrap(r, key?.replace(/s$/, ""))),
  update: (id, payload) =>
    api
      .put(`${path}/${id}`, payload)
      .then((r) => unwrap(r, key?.replace(/s$/, ""))),
  remove: (id) => api.delete(`${path}/${id}`).then((r) => unwrap(r)),
});

export const usersApi = {
  ...crud("/v1/users", "users"),
  list: (params) => api.get("/v1/users", { params }).then((r) => r.data),
  status: (id, status) =>
    api.patch(`/v1/users/${id}/status`, { status }).then((r) => unwrap(r)),
  roles: (id, roles) =>
    api.put(`/v1/users/${id}/roles`, { roles }).then((r) => unwrap(r)),
  department: (id, department_id) =>
    api
      .put(`/v1/users/${id}/department`, { department_id })
      .then((r) => unwrap(r)),
};
export const staffInvitationsApi = {
  list: () => api.get("/v1/staff-invitations").then((r) => unwrap(r)),
  create: (payload) =>
    api.post("/v1/staff-invitations", payload).then((r) => unwrap(r)),
  resend: (id) =>
    api.post(`/v1/staff-invitations/${id}/resend`).then((r) => unwrap(r)),
  cancel: (id) =>
    api.post(`/v1/staff-invitations/${id}/cancel`).then((r) => unwrap(r)),
  inspect: (token) =>
    api.post("/v1/staff-invitations/inspect", { token }).then((r) => unwrap(r)),
  accept: (payload) =>
    api.post("/v1/staff-invitations/accept", payload).then((r) => unwrap(r)),
};
export const rolesApi = crud("/v1/roles", "roles");
export const permissionsApi = {
  list: () => api.get("/v1/permissions").then((r) => unwrap(r, "permissions")),
};
export const departmentsApi = {
  ...crud("/v1/departments", "departments"),
  list: (params) => api.get("/v1/departments", { params }).then((r) => r.data),
  status: (id, status) =>
    api
      .patch(`/v1/departments/${id}/status`, { status })
      .then((r) => unwrap(r)),
  users: (id, params) =>
    api.get(`/v1/departments/${id}/users`, { params }).then((r) => r.data),
};
export const clientsApi = {
  directory: (params, { signal } = {}) =>
    api.get("/v1/clients/directory", { params, signal }).then((r) => r.data),
  accountOptions: ({ signal } = {}) =>
    api.get("/v1/clients/account-options", { signal }).then((r) => unwrap(r)),
  createAccount: (id, payload) =>
    api.post(`/v1/clients/${id}/account`, payload).then((r) => unwrap(r)),
  accounts: (params, { signal } = {}) =>
    api.get("/v1/clients/accounts", { params, signal }).then((r) => r.data),
  list: (params, { signal } = {}) =>
    api.get("/v1/clients", { params, signal }).then((r) => r.data),
  lookup: (params, { signal } = {}) =>
    api.get("/v1/clients/lookup", { params, signal }).then((r) => unwrap(r)),
  get: (id) => api.get(`/v1/clients/${id}`).then((r) => unwrap(r)),
  create: (payload) => api.post("/v1/clients", payload).then((r) => unwrap(r)),
  update: (id, payload) =>
    api.patch(`/v1/clients/${id}`, payload).then((r) => unwrap(r)),
  remove: (id) => api.delete(`/v1/clients/${id}`).then((r) => unwrap(r)),
};
export const tasksApi = {
  list: (params, signal) =>
    api.get("/v1/tasks", { params, signal }).then((r) => r.data),
  projectList: (id, params, signal) =>
    api.get(`/v1/projects/${id}/tasks`, { params, signal }).then((r) => r.data),
  create: (id, payload) =>
    api.post(`/v1/projects/${id}/tasks`, payload).then((r) => unwrap(r)),
  get: (id, signal) =>
    api.get(`/v1/tasks/${id}`, { signal }).then((r) => unwrap(r)),
  update: (id, payload) =>
    api.patch(`/v1/tasks/${id}`, payload).then((r) => unwrap(r)),
  status: (id, status) =>
    api.patch(`/v1/tasks/${id}/status`, { status }).then((r) => unwrap(r)),
  remove: (id) => api.delete(`/v1/tasks/${id}`).then(() => undefined),
  checklist: (id, signal) =>
    api.get(`/v1/tasks/${id}/checklist`, { signal }).then((r) => unwrap(r)),
  createChecklistItem: (id, payload) =>
    api.post(`/v1/tasks/${id}/checklist`, payload).then((r) => unwrap(r)),
  updateChecklistItem: (id, itemId, payload) =>
    api
      .patch(`/v1/tasks/${id}/checklist/${itemId}`, payload)
      .then((r) => unwrap(r)),
  deleteChecklistItem: (id, itemId) =>
    api.delete(`/v1/tasks/${id}/checklist/${itemId}`).then(() => undefined),
  reorderChecklist: (id, itemIds) =>
    api
      .patch(`/v1/tasks/${id}/checklist/reorder`, { item_ids: itemIds })
      .then((r) => unwrap(r)),
  comments: (id, params, signal) =>
    api.get(`/v1/tasks/${id}/comments`, { params, signal }).then((r) => r.data),
  createComment: (id, payload) =>
    api.post(`/v1/tasks/${id}/comments`, payload).then((r) => unwrap(r)),
  updateComment: (id, commentId, payload) =>
    api
      .patch(`/v1/tasks/${id}/comments/${commentId}`, payload)
      .then((r) => unwrap(r)),
  deleteComment: (id, commentId) =>
    api.delete(`/v1/tasks/${id}/comments/${commentId}`).then(() => undefined),
  attachments: (id, params, signal) =>
    api
      .get(`/v1/tasks/${id}/attachments`, { params, signal })
      .then((r) => r.data),
  uploadAttachment: (id, formData, config) =>
    api
      .post(`/v1/tasks/${id}/attachments`, formData, config)
      .then((r) => unwrap(r)),
  attachment: (id, attachmentId, signal) =>
    api
      .get(`/v1/tasks/${id}/attachments/${attachmentId}`, { signal })
      .then((r) => unwrap(r)),
  previewAttachment: (id, attachmentId, signal) =>
    api
      .get(`/v1/tasks/${id}/attachments/${attachmentId}/preview`, {
        signal,
        responseType: "blob",
      })
      .then((r) => r.data),
  downloadAttachment: (id, attachmentId, signal) =>
    api
      .get(`/v1/tasks/${id}/attachments/${attachmentId}/download`, {
        signal,
        responseType: "blob",
      })
      .then((r) => r.data),
  deleteAttachment: (id, attachmentId) =>
    api
      .delete(`/v1/tasks/${id}/attachments/${attachmentId}`)
      .then(() => undefined),
  activity: (id, params, signal) =>
    api.get(`/v1/tasks/${id}/activity`, { params, signal }).then((r) => r.data),
};

export const projectsApi = {
  list: (params, signal) =>
    api.get("/v1/projects", { params, signal }).then((r) => r.data),
  archived: (params) =>
    api.get("/v1/projects/archived", { params }).then((r) => r.data),
  managers: () => api.get("/v1/projects/managers").then((r) => unwrap(r)),
  get: (id, signal) =>
    api.get(`/v1/projects/${id}`, { signal }).then((r) => unwrap(r)),
  create: (payload) => api.post("/v1/projects", payload).then((r) => unwrap(r)),
  update: (id, payload) =>
    api.patch(`/v1/projects/${id}`, payload).then((r) => unwrap(r)),
  remove: (id) => api.delete(`/v1/projects/${id}`).then((r) => unwrap(r)),
  restore: (id) =>
    api.post(`/v1/projects/${id}/restore`).then((r) => unwrap(r)),
  status: (id, status) =>
    api.patch(`/v1/projects/${id}/status`, { status }).then((r) => unwrap(r)),
  progress: (id, progress_percentage) =>
    api
      .patch(`/v1/projects/${id}/progress`, { progress_percentage })
      .then((r) => unwrap(r)),
  team: (id, signal) =>
    api.get(`/v1/projects/${id}/team`, { signal }).then((r) => r.data),
  updateTeam: (id, members) =>
    api.put(`/v1/projects/${id}/team`, { members }).then((r) => unwrap(r)),
  overview: (id) =>
    api.get(`/v1/projects/${id}/overview`).then((r) => unwrap(r)),
  phases: (id, signal) =>
    api.get(`/v1/projects/${id}/phases`, { signal }).then((r) => unwrap(r)),
  createPhase: (id, payload) =>
    api.post(`/v1/projects/${id}/phases`, payload).then((r) => unwrap(r)),
  updatePhase: (id, phaseId, payload) =>
    api
      .patch(`/v1/projects/${id}/phases/${phaseId}`, payload)
      .then((r) => unwrap(r)),
  deletePhase: (id, phaseId) =>
    api.delete(`/v1/projects/${id}/phases/${phaseId}`).then(() => undefined),
  applyDefaultPhases: (id) =>
    api.post(`/v1/projects/${id}/phases/apply-defaults`).then((r) => unwrap(r)),
  reorderPhases: (id, phaseIds) =>
    api
      .patch(`/v1/projects/${id}/phases/reorder`, { phase_ids: phaseIds })
      .then((r) => unwrap(r)),
  milestones: (id, signal) =>
    api.get(`/v1/projects/${id}/milestones`, { signal }).then((r) => unwrap(r)),
  milestone: (id, milestoneId, signal) =>
    api
      .get(`/v1/projects/${id}/milestones/${milestoneId}`, { signal })
      .then((r) => unwrap(r)),
  createMilestone: (id, payload) =>
    api.post(`/v1/projects/${id}/milestones`, payload).then((r) => unwrap(r)),
  updateMilestone: (id, milestoneId, payload) =>
    api
      .patch(`/v1/projects/${id}/milestones/${milestoneId}`, payload)
      .then((r) => unwrap(r)),
  deleteMilestone: (id, milestoneId) =>
    api
      .delete(`/v1/projects/${id}/milestones/${milestoneId}`)
      .then(() => undefined),
};

export function pageData(value) {
  if (Array.isArray(value)) return { rows: value, meta: null };
  if (Array.isArray(value?.data)) return { rows: value.data, meta: value };
  return { rows: [], meta: null };
}

export function apiMessage(
  error,
  fallback = "Something went wrong. Please try again.",
) {
  if (error?.message && error?.kind) return error.message;
  if (!error?.response)
    return error?.request
      ? "Cannot connect to the server. Please try again."
      : fallback;
  const data = error.response.data;
  if (typeof data === "string") return fallback;
  return (
    data?.message || Object.values(data?.errors || {}).flat()[0] || fallback
  );
}

export function applyServerErrors(error, setError) {
  const errors =
    error?.status === 422
      ? error.fieldErrors
      : error?.response?.status === 422
        ? error.response.data?.errors
        : null;
  Object.entries(errors || {}).forEach(([field, messages]) =>
    setError(field, { type: "server", message: [].concat(messages)[0] }),
  );
}
