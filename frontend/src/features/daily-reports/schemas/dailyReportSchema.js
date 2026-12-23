import { z } from "zod";

export const REPORT_STATUSES = ["draft", "submitted", "approved", "changes_required"];
export const WORKER_TYPES = ["mason", "helper", "electrician", "plumber", "carpenter", "painter", "steel_fixer", "operator", "other"];
const optionalText = (max) => z.string().max(max).nullish();
const decimal = (scale, min, max) => z.union([z.string(), z.number()])
  .transform(decimalInput)
  .refine((value) => value === null || (
    new RegExp(`^-?\\d+(?:\\.\\d{1,${scale}})?$`).test(value)
    && Number(value) >= min && Number(value) <= max
  ), `Enter a value from ${min} to ${max} with at most ${scale} decimal places.`);
const positiveId = z.union([z.number().int().positive(), z.string().regex(/^[1-9]\d*$/)]);
function uniqueRows(schema, key, limit, message) {
  return z.array(schema).max(limit).superRefine((rows, context) => {
    const seen = new Set();
    rows.forEach((row, index) => {
      if (row[key] == null) return;
      const value = String(row[key]);
      if (seen.has(value)) context.addIssue({ code: "custom", path: [index, key], message });
      seen.add(value);
    });
  });
}
const activity = z.object({
  id: positiveId.optional(),
  phase_id: positiveId.nullish(),
  task_id: positiveId.nullish(),
  description: z.string().trim().min(1).max(2000),
  quantity: decimal(3, 0, 999999999.999).nullish(),
  unit: optionalText(50),
  progress_percentage: decimal(2, 0, 100).nullish(),
}).refine((row) => (row.quantity != null) === Boolean(row.unit?.trim()), {
  path: ["unit"], message: "Enter quantity and unit together.",
});
const material = z.object({
  material_id: positiveId,
  quantity: decimal(3, 0.001, 99999999999.999).refine((value) => value !== null, "Quantity is required."),
  notes: optionalText(255),
});

export const dailyReportSchema = z.object({
  project_id: z.string().min(1, "Project is required."),
  report_date: z.string().min(1, "Report date is required."),
  title: z.string().trim().min(1, "Title is required.").max(255),
  work_completed: z.string().trim().min(1, "Completed work is required.").max(10000),
  work_in_progress: optionalText(10000), issues: optionalText(10000), delays: optionalText(10000),
  delay_reason: optionalText(5000), weather_conditions: optionalText(255), general_notes: optionalText(10000),
  temperature: decimal(1, -80, 65).nullish(),
  safety_notes: optionalText(5000),
  visitor_notes: optionalText(5000),
  progress_percentage: z.union([z.literal(""), z.coerce.number().int().min(0).max(100)]).nullish(),
  workers: uniqueRows(z.object({
    worker_type: z.enum(WORKER_TYPES),
    workers_present: z.preprocess((value) => (
      value == null || (typeof value === "string" && !value.trim()) ? undefined : value
    ), z.union([z.string(), z.number()]).pipe(z.coerce.number().int().min(0, "Worker count cannot be negative."))),
    hours: decimal(2, 0, 24).nullish(),
  }), "worker_type", 50, "Choose each trade only once."),
  activities: uniqueRows(activity, "id", 100, "This activity is already included.").optional(),
  materials: uniqueRows(material, "material_id", 100, "Choose each material only once.").optional(),
});

export function reportPayload(values) {
  const payload = pickDefined(values, [
    "report_date", "title", "work_completed", "work_in_progress", "issues", "delays",
    "delay_reason", "weather_conditions", "temperature", "general_notes", "safety_notes",
    "visitor_notes", "progress_percentage",
  ]);
  if (Object.hasOwn(payload, "progress_percentage")) {
    const progress = payload.progress_percentage;
    payload.progress_percentage = progress === "" || progress === null ? null : Number(progress);
  }
  if (Object.hasOwn(payload, "temperature")) payload.temperature = decimalInput(payload.temperature);
  for (const field of ["work_in_progress", "issues", "delays", "delay_reason", "weather_conditions", "general_notes", "safety_notes", "visitor_notes"]) {
    if (payload[field] === "") payload[field] = null;
  }
  if (values.workers !== undefined) {
    payload.workers = values.workers.map((row) => {
      const worker = { worker_type: row.worker_type, workers_present: Number(row.workers_present) };
      if (row.hours !== undefined) worker.hours = decimalInput(row.hours);
      return worker;
    });
  }
  if (values.activities !== undefined) {
    payload.activities = values.activities.map((row) => {
      const activity = pickDefined(row, ["id", "description", "unit", "quantity", "progress_percentage"]);
      for (const reference of ["phase_id", "task_id"]) {
        if (row[reference] !== undefined && row[reference] !== "") activity[reference] = row[reference];
      }
      for (const field of ["quantity", "progress_percentage"]) {
        if (Object.hasOwn(activity, field)) activity[field] = decimalInput(activity[field]);
      }
      return activity;
    });
  }
  if (values.materials !== undefined) {
    payload.materials = values.materials.map((row) => ({
      ...pickDefined(row, ["material_id", "notes"]),
      quantity: decimalInput(row.quantity),
    }));
  }
  return payload;
}

function pickDefined(record, keys) {
  return Object.fromEntries(keys.filter((key) => record[key] !== undefined).map((key) => [key, record[key]]));
}

function decimalInput(value) {
  if (value == null) return value;
  const decimal = String(value).trim();
  return decimal === "" ? null : decimal;
}

export function normalizeReportForm(report) {
  const values = { ...report };
  for (const collection of ["workers", "activities", "materials"]) {
    if (Array.isArray(report[collection])) {
      values[collection] = report[collection].map((row) => ({ ...row }));
    }
  }
  // Historical null references can carry snapshots. Leave them omitted in edit values.
  for (const activity of values.activities ?? []) {
    if (activity.phase_id === null) delete activity.phase_id;
    if (activity.task_id === null) delete activity.task_id;
  }
  return values;
}

export function reportFormChanges(values, original, dirtyFields, permissions) {
  const changed = original?.id
    ? Object.fromEntries(Object.entries(values).filter(([field]) => dirtyFields[field]))
    : { ...values };
  if (!permissions.materials) delete changed.materials;
  if (original?.id && changed.workers) {
    const originalTrades = new Map((original.workers ?? []).map((row) => [row.worker_type, row]));
    changed.workers = changed.workers.map((row) => {
      const saved = originalTrades.get(row.worker_type);
      if (!saved || Object.hasOwn(saved, "hours") || decimalInput(row.hours) != null) return row;
      return pickDefined(row, ["worker_type", "workers_present"]);
    });
  }
  if (changed.activities) {
    const savedById = new Map((original?.activities ?? []).map((row) => [String(row.id), row]));
    changed.activities = changed.activities.map((row) => {
      const activity = { ...row };
      const saved = savedById.get(String(row.id));
      for (const [field, snapshot, allowed] of [
        ["phase_id", "phase_name_snapshot", permissions.phases],
        ["task_id", "task_title_snapshot", permissions.tasks],
      ]) {
        const same = saved && String(saved[field] ?? "") === String(row[field] ?? "");
        if (!allowed || (same && !(row[field] === null && saved[snapshot]))) delete activity[field];
      }
      return activity;
    });
  }
  return reportPayload(changed);
}
