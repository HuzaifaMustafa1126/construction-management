import { z } from "zod";
export const PHOTO_PERIODS = ["morning", "afternoon", "evening"];
export const PHOTO_STATUSES = ["pending", "approved", "rejected"];
export const MAX_PHOTO_BYTES = 10 * 1024 * 1024;
export const MAX_PHOTO_FILES = 10;
export const ACCEPTED_PHOTO_TYPES = ["image/jpeg", "image/png", "image/webp"];
export const sitePhotoMetadataSchema = z.object({ project_id: z.string().min(1, "Project is required."), caption: z.string().max(255).optional(), description: z.string().max(5000).optional(), photo_date: z.string().min(1, "Photo date is required."), time_category: z.enum(PHOTO_PERIODS), daily_site_report_id: z.string().optional() });
export function photoFileError(file) {
  if (file.size === 0) return "This file is empty.";
  const supported = file.type
    ? ACCEPTED_PHOTO_TYPES.includes(file.type.toLowerCase())
    : /\.(jpe?g|png|webp)$/i.test(file.name || "");
  if (!supported) return "Only JPEG, PNG, and WebP images are supported.";
  if (file.size > MAX_PHOTO_BYTES) return "Each photo must be 10 MB or smaller.";
  return "";
}

export function validatePhotoFiles(files) {
  if (!files.length) return "Select at least one photo.";
  if (files.length > MAX_PHOTO_FILES) return "Select no more than 10 photos.";
  return files.map(photoFileError).find(Boolean) || "";
}

export const sitePhotoUploadSchema = sitePhotoMetadataSchema.extend({
  photo_date: z.string().refine((value) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value) || value.startsWith("0000")) return false;
    const date = new Date(value);
    return Number.isFinite(date.getTime()) && date.toISOString().startsWith(value);
  }, "Enter a valid photo date."),
});
export const sitePhotoEditSchema = sitePhotoUploadSchema.omit({ project_id: true });
export const MAX_PHOTO_REVIEW_NOTES = 5000;
export function photoReviewPayload(action, notes) {
  const reviewNotes = notes.trim();
  if (action === "reject" && !reviewNotes) {
    throw new Error("Enter rejection feedback.");
  }
  if ([...reviewNotes].length > MAX_PHOTO_REVIEW_NOTES) {
    throw new Error("Review notes must be 5,000 characters or fewer.");
  }
  return { action, review_notes: reviewNotes || null };
}
export function metadataPayload(values) {
  const fields = ["caption", "description", "photo_date", "time_category"];
  const payload = Object.fromEntries(fields.filter((field) => values[field] !== undefined).map((field) => [field, values[field]]));
  if (values.daily_site_report_id !== undefined) {
    payload.daily_site_report_id = values.daily_site_report_id ? Number(values.daily_site_report_id) : null;
  }
  return payload;
}
export function photoFormData(values, files) { const data = new FormData(); const metadata = metadataPayload(values); Object.entries(metadata).forEach(([key, value]) => { if (value !== null && value !== "") data.append(key, value); }); if (files.length === 1) data.append("photo", files[0]); else files.forEach((file) => data.append("photos[]", file)); return data; }
