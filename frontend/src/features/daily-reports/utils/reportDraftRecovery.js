const prefix = "daily-report-recovery:v1:";
let handoff = null;

export function stashReportHandoff(scope, record) {
  handoff = { scope, record };
}

export function takeReportHandoff(scope) {
  if (!scope || handoff?.scope !== scope) return null;
  const { record } = handoff;
  handoff = null;
  return record;
}

export const reportDraftTiming = Object.freeze({
  serverDelay: 3000,
  localDelay: 500,
  expiresAfter: 7 * 24 * 60 * 60 * 1000,
});

export function reportDraftScope(user, reportId, draftId) {
  if (!user?.company?.id || !user?.id || (!reportId && !draftId)) return null;
  return `${prefix}${user.company.id}:${user.id}:${reportId ? `report-${reportId}` : `new-${draftId}`}:`;
}

function keys(scope) {
  return Object.keys(window.localStorage).filter((key) => key.startsWith(scope));
}

export function readReportRecovery(scope, fixedProjectId) {
  if (!scope) return null;
  try {
    const candidates = [];
    for (const key of keys(scope)) {
      let record;
      try { record = JSON.parse(window.localStorage.getItem(key)); } catch { /* Drop malformed records. */ }
      if (!record?.values || !Number.isFinite(record.savedAt) || Date.now() - record.savedAt > reportDraftTiming.expiresAfter) {
        window.localStorage.removeItem(key);
      } else if (!fixedProjectId || String(record.values.project_id) === String(fixedProjectId)) {
        candidates.push(record);
      }
    }
    return candidates.sort((a, b) => b.savedAt - a.savedAt)[0] ?? null;
  } catch {
    return null;
  }
}

export function writeReportRecovery(scope, record) {
  if (!scope) return false;
  try {
    const key = `${scope}${record.values.project_id || "unselected"}`;
    window.localStorage.setItem(key, JSON.stringify(record));
    for (const other of keys(scope)) if (other !== key) window.localStorage.removeItem(other);
    return true;
  } catch {
    return false;
  }
}

export function clearReportRecovery(scope = prefix) {
  if (!scope) return;
  if (handoff?.scope.startsWith(scope)) handoff = null;
  try {
    for (const key of keys(scope)) window.localStorage.removeItem(key);
  } catch { /* Storage can be unavailable. */ }
}

export function retainAccountReportRecovery(user) {
  const account = `${prefix}${user?.company?.id}:${user?.id}:`;
  try {
    for (const key of keys(prefix)) {
      if (!key.startsWith(account)) {
        window.localStorage.removeItem(key);
        continue;
      }
      let savedAt;
      try { savedAt = JSON.parse(window.localStorage.getItem(key))?.savedAt; } catch { /* Drop malformed records. */ }
      if (!Number.isFinite(savedAt) || Date.now() - savedAt > reportDraftTiming.expiresAfter) window.localStorage.removeItem(key);
    }
  } catch { /* Storage can be unavailable. */ }
}

const scalarFields = [
  "project_id", "report_date", "title", "weather_conditions", "temperature", "work_completed",
  "work_in_progress", "issues", "delays", "delay_reason", "general_notes", "safety_notes", "visitor_notes", "progress_percentage",
];
const collections = {
  workers: ["worker_type", "workers_present", "hours"],
  activities: ["id", "client_key", "phase_id", "task_id", "description", "quantity", "unit", "progress_percentage"],
  materials: ["material_id", "quantity", "notes"],
};
function pick(record, fields) {
  return Object.fromEntries(fields.filter((field) => record[field] === null
    || ["string", "number"].includes(typeof record[field])).map((field) => [field, record[field]]));
}

export function editableReportDraft(values, permissions) {
  const draft = pick(values, scalarFields);
  for (const [name, fields] of Object.entries(collections)) {
    if (!Array.isArray(values[name]) || (name === "materials" && !permissions.materials)) continue;
    draft[name] = values[name].map((row) => pick(row, fields.filter((field) =>
      (field !== "phase_id" || permissions.phases) && (field !== "task_id" || permissions.tasks))));
  }
  return draft;
}

export function diffReportDraft(values, baseline) {
  return Object.fromEntries(Object.entries(values)
    .filter(([field, value]) => !(Array.isArray(value) && !value.length && baseline[field] === undefined)
      && JSON.stringify(value) !== JSON.stringify(baseline[field]))
    .map(([field]) => [field, true]));
}

export function reconcileActivityIds(current, sent, payload, server) {
  if (!payload.activities) return current;
  if (!Array.isArray(server.activities)) return payload.activities.length ? null : current;
  const retained = new Set(payload.activities.filter((row) => row.id != null).map((row) => String(row.id)));
  const assigned = server.activities.filter((row) => !retained.has(String(row.id)));
  const created = (sent.activities ?? []).filter((row) => row.id == null);
  const keys = new Set(created.map((row) => row.client_key));
  if (assigned.length !== created.length || keys.has(undefined) || keys.size !== created.length) return null;
  const ids = new Map(created.map((row, index) => [row.client_key, assigned[index].id]));
  return {
    ...current,
    activities: (current.activities ?? []).map((row) =>
      row.id == null && ids.has(row.client_key) ? { ...row, id: ids.get(row.client_key) } : row),
  };
}
