import { PHOTO_PERIODS, PHOTO_STATUSES } from "../schemas/sitePhotoSchema";

function dateOnly(value) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value ?? "")) return "";
  const date = new Date(`${value}T00:00:00Z`);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value ? value : "";
}

export function readPhotoGalleryFilters(params, client) {
  const project = params.get("project") ?? "";
  const projectId = /^[1-9]\d*$/.test(project) ? project : "";
  const period = params.get("time_category");
  const approval = params.get("approval_status");
  const page = Number(params.get("page") ?? 1);
  return {
    projectId,
    search: projectId ? (params.get("search") ?? "").trim().slice(0, 255) : "",
    time_category: projectId && PHOTO_PERIODS.includes(period) ? period : "",
    approval_status: projectId && !client && PHOTO_STATUSES.includes(approval) ? approval : "",
    date_from: dateOnly(params.get("date_from")),
    date_to: dateOnly(params.get("date_to")),
    page: Number.isSafeInteger(page) && page > 0 ? page : 1,
  };
}

export function photoGallerySearch(filters) {
  const params = new URLSearchParams();
  if (filters.projectId) params.set("project", filters.projectId);
  for (const field of ["date_from", "date_to"]) {
    if (filters[field]) params.set(field, filters[field]);
  }
  if (filters.projectId) {
    for (const field of ["search", "time_category", "approval_status"]) {
      if (filters[field]) params.set(field, filters[field]);
    }
  }
  if (filters.page > 1) params.set("page", String(filters.page));
  return params;
}

export function photoGalleryRequest(filters) {
  const params = { page: filters.page, per_page: 15 };
  for (const field of ["date_from", "date_to"]) {
    if (filters[field]) params[field] = filters[field];
  }
  if (filters.projectId) {
    for (const field of ["search", "time_category", "approval_status"]) {
      if (filters[field]) params[field] = filters[field];
    }
  }
  return params;
}
