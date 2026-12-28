/* eslint-disable react/prop-types */
import { zodResolver } from "@hookform/resolvers/zod";
import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import {
  AppButton,
  AppModal,
  ConfirmDialog,
} from "../../../components/ui/AppUI";
import { useForm } from "react-hook-form";
import { AppAlert } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { useReportAutosave } from "../hooks/useReportAutosave";
import {
  dailyReportSchema,
  normalizeReportForm,
} from "../schemas/dailyReportSchema";
import DailyReportCreateSections from "./DailyReportCreateSections";
import "../pages/createDailyReport.css";

const defaults = {
  project_id: "",
  report_date: "",
  title: "",
  work_completed: "",
  work_in_progress: "",
  issues: "",
  delays: "",
  delay_reason: "",
  weather_conditions: "",
  general_notes: "",
  progress_percentage: "",
  workers: [],
};
function formDefaults(report, fixedProjectId) {
  const values = { ...defaults, ...normalizeReportForm(report ?? {}) };
  values.project_id = String(fixedProjectId || report?.project?.id || "");
  for (const field of [
    "temperature",
    "progress_percentage",
    "work_in_progress",
    "issues",
    "delay_reason",
    "general_notes",
    "safety_notes",
    "visitor_notes",
  ]) {
    values[field] ??= "";
  }
  for (const worker of values.workers ?? []) worker.hours ??= "";
  for (const row of values.activities ?? []) {
    row.quantity ??= "";
    row.unit ??= "";
    row.progress_percentage ??= "";
  }
  for (const row of values.materials ?? []) row.notes ??= "";
  return values;
}

export default function DailyReportForm({
  initialValues,
  fixedProjectId,
  draftId,
  serverEditable = true,
  submitLabel = "Save draft",
  onSubmit,
  onCancel,
  onCreated,
  onSaved,
  onSubmitForReview,
  onSubmitted,
  onWorkflowError,
  openSubmission = false,
}) {
  const { user, can } = useAuth();
  const [showRecovery, setShowRecovery] = useState(true);
  const [confirmSubmission, setConfirmSubmission] = useState(openSubmission);
  const permissions = {
    phases: can("projects.view"),
    tasks: can("tasks.view"),
    materials: can("materials.view"),
  };
  const defaults = formDefaults(initialValues, fixedProjectId);
  const form = useForm({
    resolver: zodResolver(dailyReportSchema),
    defaultValues: defaults,
  });
  const draft = useReportAutosave({
    form,
    user,
    draftId,
    permissions,
    initialReport: initialValues,
    initialValues: defaults,
    fixedProjectId,
    toForm: formDefaults,
    enabled: serverEditable,
    onSave: onSubmit,
    onCreated,
    onSaved,
    onSubmitForReview,
    onSubmitted,
    onWorkflowError,
  });
  const status = draft.submitting
    ? "Submitting for review…"
    : draft.stopped
      ? "Editing no longer available"
      : draft.saving
        ? "Saving draft…"
        : !draft.online
          ? draft.local
            ? "Offline · saved locally"
            : "Offline"
          : draft.problem
            ? draft.local
              ? "Unable to save · saved locally"
              : "Unable to save"
            : draft.dirty
              ? draft.local
                ? "Saved locally"
                : "Unsaved changes"
              : draft.acknowledged
                ? "All changes saved"
                : "";
  const canSubmit = !!onSubmitForReview && !draft.stopped && !draft.recovery;
  useEffect(() => {
    if (!onSubmitForReview || draft.stopped) setConfirmSubmission(false);
  }, [onSubmitForReview, draft.stopped]);
  const reviewLabel =
    initialValues?.status === "changes_required"
      ? "Resubmit for review"
      : "Submit for review";
  return (
    <form
      className="daily-report-sectioned-form"
      onSubmit={(event) => {
        event.preventDefault();
        void draft.save(true);
      }}
      noValidate
    >
      {status && (
        <div className="daily-report-save-status" role="status">
          {status}
        </div>
      )}
      {draft.problem && (
        <AppAlert tone={draft.stopped ? "danger" : "warning"}>
          {draft.problem}
        </AppAlert>
      )}
      {initialValues?.status === "changes_required" &&
        initialValues.review_notes && (
          <AppAlert tone="warning">
            <strong>Changes requested</strong>
            <p>{initialValues.review_notes}</p>
          </AppAlert>
        )}
      {draft.dirty && draft.local === false && (
        <AppAlert tone="warning">
          Local storage is unavailable. Unsaved changes are retained only in
          this form.
        </AppAlert>
      )}
      {draft.recovery && !showRecovery && (
        <AppAlert tone="info">
          A local draft is available.{" "}
          <AppButton
            type="button"
            variant="secondary"
            onClick={() => setShowRecovery(true)}
          >
            Review recovered draft
          </AppButton>
        </AppAlert>
      )}
      {draft.uncertain && (
        <AppAlert tone="warning">
          <p>{draft.uncertain.message}</p>
          {draft.uncertain.matchId && (
            <Link
              to={`/daily-reports/${draft.uncertain.matchId}?project=${encodeURIComponent(draft.uncertain.projectId)}`}
            >
              View existing report
            </Link>
          )}
          <AppButton
            type="button"
            variant="secondary"
            busy={draft.reconciling}
            disabled={!draft.online}
            onClick={draft.reconcile}
          >
            Check existing reports
          </AppButton>
          {draft.canSeparate && (
            <AppButton
              type="button"
              variant="secondary"
              onClick={draft.separate}
            >
              Keep as a separate draft
            </AppButton>
          )}
        </AppAlert>
      )}
      <DailyReportCreateSections
        form={form}
        fixedProjectId={fixedProjectId}
        initialValues={draft.report}
        permissions={permissions}
        submitLabel={submitLabel}
        saving={draft.saving || draft.submitting}
        saveDisabled={draft.stopped || !!draft.uncertain || !!draft.recovery}
        readOnly={draft.stopped || draft.submitting}
        reviewAction={
          canSubmit ? (
            <AppButton
              type="button"
              variant="secondary"
              disabled={draft.submitting}
              onClick={() => setConfirmSubmission(true)}
            >
              {reviewLabel}
            </AppButton>
          ) : null
        }
        onCancel={() => draft.leave(onCancel)}
      />
      <ConfirmDialog
        open={confirmSubmission && canSubmit}
        title={reviewLabel}
        message="Your changes will be saved before the report is sent for review. Editing is locked while the report is submitted."
        confirmLabel={reviewLabel}
        confirmVariant="primary"
        busy={draft.submitting}
        onClose={() => {
          if (!draft.submitting) setConfirmSubmission(false);
        }}
        onConfirm={async () => {
          await draft.submitForReview();
          setConfirmSubmission(false);
        }}
      />
      <AppModal
        open={!!draft.recovery && showRecovery}
        title={draft.conflict ? "Draft recovery conflict" : "Recover draft"}
        onClose={() => setShowRecovery(false)}
      >
        {draft.recovery && (
          <>
            <p>
              Unsynchronized changes were saved on this device on{" "}
              {new Date(draft.recovery.savedAt).toLocaleString()}.
            </p>
            {draft.conflict && (
              <AppAlert tone="warning">
                The server report has changed since this draft was saved.
                Restore the local values for review and save explicitly to apply
                them.
              </AppAlert>
            )}
            <div className="button-group">
              <AppButton
                type="button"
                variant="secondary"
                onClick={draft.discard}
              >
                Discard draft
              </AppButton>
              <AppButton
                type="button"
                onClick={() => draft.restore(draft.conflict)}
              >
                {draft.conflict ? "Restore for review" : "Restore draft"}
              </AppButton>
            </div>
          </>
        )}
      </AppModal>
    </form>
  );
}
