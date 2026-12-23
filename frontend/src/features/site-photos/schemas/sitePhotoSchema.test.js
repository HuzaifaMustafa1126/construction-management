import { describe, expect, it } from "vitest";
import { MAX_PHOTO_BYTES, PHOTO_PERIODS, metadataPayload, sitePhotoMetadataSchema, validatePhotoFiles } from "./sitePhotoSchema";
import { photoActions } from "../utils/photoWorkflow";
const file = (type, size = 100) => ({ type, size });
describe("site photo contract", () => {
  it("matches backend categories and removes the route-only project field", () => { expect(PHOTO_PERIODS).toEqual(["morning", "afternoon", "evening"]); const parsed = sitePhotoMetadataSchema.parse({ project_id: "7", photo_date: "2026-10-28", time_category: "morning", daily_site_report_id: "12" }); expect(metadataPayload(parsed)).toEqual(expect.objectContaining({ daily_site_report_id: 12 })); expect(metadataPayload(parsed)).not.toHaveProperty("project_id"); });
  it("accepts JPEG PNG and WebP and rejects unsafe types", () => { expect(validatePhotoFiles([file("image/jpeg"), file("image/png"), file("image/webp")])).toBe(""); expect(validatePhotoFiles([file("image/svg+xml")])).toMatch(/JPEG/); });
  it("enforces batch and per-file limits", () => {
    expect(validatePhotoFiles([])).toMatch(/at least one/);
    expect(validatePhotoFiles(Array.from({ length: 10 }, () => file("image/png", MAX_PHOTO_BYTES)))).toBe("");
    expect(validatePhotoFiles(Array.from({ length: 11 }, () => file("image/png")))).toMatch(/10 photos/);
    expect(validatePhotoFiles([file("image/png", MAX_PHOTO_BYTES + 1)])).toMatch(/10 MB/);
    expect(validatePhotoFiles([file("image/png", 0)])).toMatch(/empty/);
  });
  it("distinguishes keeping an association from explicitly unlinking it", () => {
    expect(metadataPayload({ caption: "New caption", approval_status: "approved" })).toEqual({ caption: "New caption" });
    expect(metadataPayload({ daily_site_report_id: "" })).toEqual({ daily_site_report_id: null });
  });
  it("permits an assigned uploader to resubmit a rejection and prioritizes the client role", () => {
    const photo = { id: 1, uploader: { id: 5 }, approval_status: "rejected" };
    const context = { photo, can: () => true, hasProjectAccess: true };
    expect(photoActions({ ...context, user: { id: 5, roles: ["site_supervisor"] } }))
      .toMatchObject({ edit: true, resubmit: true, review: false });
    expect(photoActions({ ...context, user: { id: 5, roles: ["company_admin", "client"] } }))
      .toMatchObject({ client: true, upload: false, edit: false, resubmit: false, remove: false });
  });
});
