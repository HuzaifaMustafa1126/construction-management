import { hasRole } from "../../auth/permissions";

export function reportActions({ user, can, report, hasProjectAccess }) {
  const client = hasRole(user, "client");
  const admin = !client && hasRole(user, "company_admin");
  const internalAccess = !!user?.id && !client && (admin || hasProjectAccess === true);
  const owner = !!report?.creator?.id && String(report.creator.id) === String(user?.id);
  const status = report?.status;
  const update = internalAccess && (admin || owner) && can("site_reports.update");
  const review = internalAccess && !owner && status === "submitted" && can("daily_reports.approve");
  const publication = admin && can("daily_reports.approve");
  return {
    client,
    create: internalAccess && can("daily_reports.create"),
    edit: update && ["draft", "changes_required"].includes(status),
    submit: update && status === "draft",
    resubmit: update && status === "changes_required",
    review,
    publish: publication && status === "approved" && report.is_client_visible === false,
    unpublish: publication && status === "approved" && report.is_client_visible === true,
    publishOnApproval: review && publication,
    history: internalAccess && !!report?.id && can("daily_reports.view"),
    remove: admin && !!report?.id && can("site_reports.delete"),
  };
}

export function reportReviewPayload(action, reviewNotes, { publishOnApproval = false } = {}, publish = false) {
  return {
    action,
    review_notes: reviewNotes?.trim() || null,
    ...(action === "approve" && publishOnApproval && publish === true ? { publish_to_clients: true } : {}),
  };
}

export const REPORT_REVIEW_NOTES_MAX = 5000;
