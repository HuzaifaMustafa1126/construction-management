import { useEffect, useRef, useState } from "react";
import {
  Link,
  useLocation,
  useNavigate,
  useParams,
  useSearchParams,
} from "react-router-dom";
import { toast } from "react-toastify";
import {
  AppButton,
  AppIcon,
  AppModal,
  ConfirmDialog,
  PageHeader,
  SectionCard,
} from "../../../components/ui/AppUI";
import {
  AppAlert,
  AppSwitch,
  AppTextarea,
} from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useAuth } from "../../auth/context/AuthContext";
import { dailyReportsApi } from "../api/dailyReportsApi";
import ReportStatusBadge from "../components/ReportStatusBadge";
import { useDailyReportDetails } from "../hooks/useDailyReportDetails";
import { useDailyReportMutation } from "../hooks/useDailyReports";
import { formatDateTime, formatReportDate } from "../utils/reportFormatters";
import { useReportPhotos } from "../../site-photos/hooks/useSitePhotos";
import SitePhotoGallery from "../../site-photos/components/SitePhotoGallery";
import ReportDetailSections, {
  ReportField,
} from "../components/ReportDetailSections";
import ReportHistory from "../components/ReportHistory";
import ReportPdfDownload from "../components/ReportPdfDownload";
import "./dailyReportDetails.css";

import {
  REPORT_REVIEW_NOTES_MAX,
  reportActions,
  reportReviewPayload,
} from "../utils/reportWorkflow";
export default function DailyReportDetailsPage() {
  const { id } = useParams();
  const [params] = useSearchParams();
  const projectId = params.get("project");
  const navigate = useNavigate();
  const { can, user } = useAuth();
  const { state } = useLocation();
  const reportSearch =
    typeof state?.reportSearch === "string"
      ? new URLSearchParams(state.reportSearch).toString()
      : new URLSearchParams(projectId ? { project: projectId } : {}).toString();
  const listPath = reportSearch
    ? `/daily-reports?${reportSearch}`
    : "/daily-reports";
  const query = useDailyReportDetails(projectId, id);
  const mutate = useDailyReportMutation(
    ({ action, payload }) => action(payload),
    { projectId, reportId: id },
  );
  const photos = useReportPhotos(
    projectId,
    id,
    !!query.data && !query.error && can("photos.view"),
  );
  const [dialog, setDialog] = useState(() =>
    state?.openReview === true
      ? { kind: "review", record: `${projectId}:${id}` }
      : null,
  );
  const [reviewAction, setReviewAction] = useState("approve");
  const [publishToClients, setPublishToClients] = useState(false);
  const [notes, setNotes] = useState("");
  const [notesError, setNotesError] = useState("");
  const request = useRef(false);
  const r = query.data;
  const actions = reportActions({
    user,
    can,
    report: r,
    hasProjectAccess: !!r,
  });
  const { client } = actions;
  const dialogAvailable =
    !!dialog &&
    dialog.record === `${projectId}:${id}` &&
    actions[dialog.kind] &&
    !query.error;

  useEffect(() => {
    if (!dialog || dialogAvailable || query.isLoading || request.current)
      return;
    setDialog(null);
    toast.info("The report changed. This action is no longer available.");
  }, [dialog, dialogAvailable, query.isLoading]);
  useEffect(() => {
    if (!actions.publishOnApproval) setPublishToClients(false);
  }, [actions.publishOnApproval]);

  function openDialog(kind) {
    setReviewAction("approve");
    setPublishToClients(false);
    setNotes("");
    setNotesError("");
    setDialog({ kind, record: `${projectId}:${id}` });
  }

  function closeDialog() {
    if (request.current) return;
    setDialog(null);
    setPublishToClients(false);
  }

  async function run(action, success, payload) {
    if (request.current || !dialogAvailable) return false;
    request.current = true;
    try {
      await mutate.mutateAsync({ action, payload });
      setDialog(null);
      setPublishToClients(false);
      toast.success(success);
      return true;
    } catch (error) {
      const feedback =
        error?.status === 422 && error.fieldErrors?.review_notes?.[0];
      if (feedback) setNotesError(feedback);
      else setDialog(null);
      toast.error(
        apiMessage(error, "The report action could not be completed."),
      );
      if (!feedback) void query.refetch();
      return false;
    } finally {
      request.current = false;
    }
  }

  const wantsChanges = reviewAction === "request_changes";
  const combined =
    !wantsChanges && actions.publishOnApproval && publishToClients;
  function chooseReviewAction(action) {
    setReviewAction(action);
    setPublishToClients(false);
    setNotesError("");
  }
  function review() {
    if (wantsChanges && !notes.trim()) {
      setNotesError("Enter feedback explaining the changes needed.");
      return;
    }
    if (Array.from(notes.trim()).length > REPORT_REVIEW_NOTES_MAX) {
      setNotesError(
        `Use no more than ${REPORT_REVIEW_NOTES_MAX.toLocaleString()} characters.`,
      );
      return;
    }
    return run(
      (payload) => dailyReportsApi.review(projectId, id, payload),
      wantsChanges
        ? "Changes requested."
        : combined
          ? "Report approved and published to assigned clients."
          : "Report approved for internal use.",
      reportReviewPayload(reviewAction, notes, actions, publishToClients),
    );
  }

  const remove = async () => {
    if (
      await run(
        () => dailyReportsApi.remove(projectId, id),
        "Daily report deleted.",
      )
    )
      navigate(listPath);
  };
  const publishing = dialog?.kind === "publish";
  const editPath = `/daily-reports/${id}/edit?project=${encodeURIComponent(projectId)}`;
  const editorState = { reportSearch };
  if (!projectId)
    return (
      <AppAlert tone="danger">
        A project reference is required to load this report.
      </AppAlert>
    );
  if (query.isLoading) return <div role="status">Loading daily report…</div>;
  if (query.error || !r)
    return (
      <AppAlert tone="danger">
        {apiMessage(
          query.error,
          query.error?.status === 404
            ? "Report not found or unavailable."
            : "Daily report could not be loaded.",
        )}
      </AppAlert>
    );
  return (
    <div className="phase2-page daily-report-details">
      <PageHeader
        title={r.title}
        description={`${r.project?.name || "Project"} · ${formatReportDate(r.report_date)}`}
        action={
          <div className="button-group">
            <Link className="app-button secondary" to={listPath}>
              Back
            </Link>
            {r.pdf_download_available === true && (
              <ReportPdfDownload
                key={`${projectId}:${id}`}
                projectId={projectId}
                reportId={id}
                available
              />
            )}
            {actions.edit && (
              <Link
                className="app-button secondary"
                to={editPath}
                state={editorState}
              >
                Edit report
              </Link>
            )}
            {(actions.submit || actions.resubmit) && (
              <Link
                className="app-button primary"
                to={editPath}
                state={{ ...editorState, submitForReview: true }}
              >
                {actions.resubmit ? "Resubmit for review" : "Submit for review"}
              </Link>
            )}
            {actions.review && (
              <AppButton onClick={() => openDialog("review")}>Review</AppButton>
            )}
            {actions.remove && (
              <AppButton variant="danger" onClick={() => openDialog("remove")}>
                Delete
              </AppButton>
            )}
          </div>
        }
      />
      {!client && (
        <div className="project-stats">
          <section className="stat-card">
            <small>Status</small>
            <strong>
              <ReportStatusBadge status={r.status} />
            </strong>
          </section>
          {typeof r.is_client_visible === "boolean" && (
            <section className="stat-card">
              <small>Client visibility</small>
              <strong>{r.is_client_visible ? "Visible" : "Internal"}</strong>
            </section>
          )}
        </div>
      )}
      {!client && r.status === "changes_required" && r.review_notes && (
        <AppAlert tone="warning">
          <strong>Changes requested</strong>
          <p>{r.review_notes}</p>
        </AppAlert>
      )}
      <ReportDetailSections
        report={r}
        client={client}
        formatDate={formatReportDate}
      />
      {!client && (
        <SectionCard title="Report metadata">
          <dl className="project-overview">
            {r.creator?.name && (
              <ReportField label="Created by">{r.creator.name}</ReportField>
            )}
            {r.created_at && (
              <ReportField label="Created">
                {formatDateTime(r.created_at)}
              </ReportField>
            )}
            {r.updated_at && (
              <ReportField label="Last updated">
                {formatDateTime(r.updated_at)}
              </ReportField>
            )}
            {r.submitted_at && (
              <ReportField label="Submitted">
                {formatDateTime(r.submitted_at)}
              </ReportField>
            )}
            {r.reviewed_at && (
              <ReportField label="Reviewed">
                {formatDateTime(r.reviewed_at)}
              </ReportField>
            )}
            {r.status !== "changes_required" && r.review_notes && (
              <ReportField label="Review notes">{r.review_notes}</ReportField>
            )}
          </dl>
          {(actions.publish || actions.unpublish) && (
            <AppButton
              variant="secondary"
              onClick={() =>
                openDialog(actions.publish ? "publish" : "unpublish")
              }
            >
              {actions.publish
                ? "Publish to clients"
                : "Unpublish from clients"}
            </AppButton>
          )}
        </SectionCard>
      )}
      {can("photos.view") && (
        <SectionCard
          title="Related site photos"
          action={
            !client && can("photos.create") ? (
              <Link
                className="app-button primary"
                to={`/site-photos/upload?project=${projectId}`}
              >
                Upload photos
              </Link>
            ) : null
          }
        >
          {photos.error ? (
            <AppAlert tone="danger">
              {apiMessage(photos.error, "Related photos could not be loaded.")}{" "}
              <AppButton variant="secondary" onClick={() => photos.refetch()}>
                Retry
              </AppButton>
            </AppAlert>
          ) : (
            <SitePhotoGallery
              showWorkflow={!client}
              photos={photos.data || []}
              projectId={projectId}
              loading={photos.isLoading}
            />
          )}
        </SectionCard>
      )}
      {actions.history && (
        <ReportHistory
          key={`${projectId}:${id}`}
          projectId={projectId}
          reportId={id}
        />
      )}
      <ConfirmDialog
        open={dialogAvailable && dialog?.kind === "remove"}
        title="Delete daily report"
        message="Delete this active daily report?"
        busy={mutate.isPending}
        onClose={closeDialog}
        onConfirm={remove}
      />
      <ConfirmDialog
        open={
          dialogAvailable && ["publish", "unpublish"].includes(dialog?.kind)
        }
        title={publishing ? "Publish to clients" : "Unpublish from clients"}
        confirmLabel={publishing ? "Publish" : "Unpublish"}
        message={
          publishing
            ? "Assigned clients will be able to view this approved report."
            : "Assigned clients will lose access to this report. The report stays approved."
        }
        busy={mutate.isPending}
        confirmVariant="primary"
        onClose={closeDialog}
        onConfirm={() =>
          run(
            (visible) => dailyReportsApi.visibility(projectId, id, visible),
            publishing
              ? "Report published to assigned clients."
              : "Report unpublished.",
            publishing,
          )
        }
      />
      <AppModal
        open={dialogAvailable && dialog?.kind === "review"}
        className="daily-report-review-modal"
        title={
          <span className="daily-report-review-heading">
            <AppIcon name="review" />
            Review daily report
          </span>
        }
        onClose={closeDialog}
      >
        <div className="daily-report-review-body">
          <p className="daily-report-review-context">
            <strong>{r.title}</strong>
            {r.project?.name && <span>{r.project.name}</span>}
          </p>
          <fieldset
            className="daily-report-review-options"
            disabled={mutate.isPending}
          >
            <legend className="sr-only">Review decision</legend>
            <label
              className="daily-report-review-option"
              data-decision="approve"
            >
              <AppIcon name="check" />
              <span>Approve report</span>
              <input
                type="radio"
                name="review"
                checked={!wantsChanges}
                onChange={() => chooseReviewAction("approve")}
              />
            </label>
            <label
              className="daily-report-review-option"
              data-decision="changes"
            >
              <AppIcon name="edit" />
              <span>Request changes</span>
              <input
                type="radio"
                name="review"
                checked={wantsChanges}
                onChange={() => chooseReviewAction("request_changes")}
              />
            </label>
          </fieldset>
          {!wantsChanges && actions.publishOnApproval && (
            <AppSwitch
              checked={publishToClients}
              disabled={mutate.isPending}
              onChange={(event) => setPublishToClients(event.target.checked)}
              aria-label="Publish to clients"
              aria-describedby="daily-report-publication-description"
              label={
                <span className="daily-report-publication-copy">
                  <AppIcon name="view" />
                  <span>
                    <strong>Publish to clients</strong>
                    <small id="daily-report-publication-description">
                      Assigned clients can view the report after approval.
                    </small>
                  </span>
                </span>
              }
            />
          )}
          <AppTextarea
            label={
              wantsChanges ? "Correction feedback" : "Review notes (optional)"
            }
            value={notes}
            onChange={(event) => {
              setNotes(event.target.value);
              setNotesError("");
            }}
            rows="3"
            required={wantsChanges}
            maxLength={REPORT_REVIEW_NOTES_MAX}
            error={notesError}
            disabled={mutate.isPending}
          />
          <div className="modal-actions">
            <AppButton
              variant="secondary"
              disabled={mutate.isPending}
              onClick={closeDialog}
            >
              Cancel
            </AppButton>
            <AppButton busy={mutate.isPending} onClick={review}>
              <AppIcon
                name={wantsChanges ? "edit" : combined ? "view" : "check"}
              />
              {wantsChanges
                ? "Request Changes"
                : combined
                  ? "Approve & Publish"
                  : "Approve Report"}
            </AppButton>
          </div>
        </div>
      </AppModal>
    </div>
  );
}
