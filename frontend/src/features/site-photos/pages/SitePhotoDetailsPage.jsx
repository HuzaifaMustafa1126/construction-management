/* eslint-disable react/prop-types */
import { useEffect, useRef, useState } from "react";
import { Link, useLocation, useNavigate, useParams, useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import { AppBadge, AppButton, AppModal, ConfirmDialog, PageHeader, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert, AppTextarea } from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useAuth } from "../../auth/context/AuthContext";
import { hasRole } from "../../auth/permissions";
import { useDailyReportDetails } from "../../daily-reports/hooks/useDailyReportDetails";
import { useProject } from "../../projects/hooks/useProjects";
import { sitePhotosApi } from "../api/sitePhotosApi";
import PhotoPeriodBadge from "../components/PhotoPeriodBadge";
import ProtectedPhoto from "../components/ProtectedPhoto";
import SitePhotoMetadataForm from "../components/SitePhotoMetadataForm";
import { useSitePhoto, useSitePhotoMutation } from "../hooks/useSitePhotos";
import { MAX_PHOTO_REVIEW_NOTES, photoReviewPayload } from "../schemas/sitePhotoSchema";
import { formatFileSize, formatPhotoDate, formatPhotoDateTime, humanizePhotoValue } from "../utils/photoFormatters";
import { photoActions } from "../utils/photoWorkflow";

const Field = ({ label, children }) => <div><dt>{label}</dt><dd>{children ?? "—"}</dd></div>;
const statusTones = { approved: "success", rejected: "danger", pending: "warning" };
const confirmations = {
  resubmit: {
    title: "Resubmit for review",
    message: "Send this photo back to the review queue. Its original image and saved metadata will be kept.",
    success: "Photo resubmitted for review.",
  },
  publish: {
    title: "Publish to clients",
    message: "Assigned clients with permission to view photos will be able to see this approved photo.",
    success: "Photo published to clients.",
  },
  unpublish: {
    title: "Unpublish from clients",
    message: "Assigned clients will lose access to this photo. Its approval will be kept.",
    success: "Photo unpublished.",
  },
  delete: {
    title: "Delete photo",
    message: "Remove this photo from galleries and linked reports. The original file is retained privately.",
    success: "Site photo deleted.",
  },
};

function PhotoReviewForm({ action, busy, onCancel, onReview }) {
  const rejecting = action === "reject";
  const [notes, setNotes] = useState("");
  const [fieldError, setFieldError] = useState("");
  const [requestError, setRequestError] = useState("");

  const submit = async (event) => {
    event.preventDefault();
    if (busy) return;
    let payload;
    setFieldError("");
    setRequestError("");
    try {
      payload = photoReviewPayload(action, notes);
    } catch (error) {
      setFieldError(error.message);
      return;
    }
    try {
      await onReview(payload);
    } catch (error) {
      const feedback = error.fieldErrors?.review_notes ?? error.response?.data?.errors?.review_notes;
      if (feedback) setFieldError([].concat(feedback)[0]);
      else setRequestError(apiMessage(error, "The photo could not be reviewed."));
    }
  };

  return (
    <form className="photo-edit-form" onSubmit={submit} noValidate>
      {!rejecting && <p>Approve the photo for internal use. You can publish it separately.</p>}
      {requestError && <AppAlert tone="danger">{requestError}</AppAlert>}
      <AppTextarea
        label={rejecting ? "Rejection feedback" : "Approval notes (optional)"}
        required={rejecting} rows={4} maxLength={MAX_PHOTO_REVIEW_NOTES} disabled={busy}
        value={notes} error={fieldError} onChange={(event) => { setNotes(event.target.value); setFieldError(""); }}
      />
      <div className="modal-actions">
        <AppButton type="button" variant="secondary" disabled={busy} onClick={onCancel}>Cancel</AppButton>
        <AppButton type="submit" variant={rejecting ? "danger" : "primary"} busy={busy}>
          {rejecting ? "Reject photo" : "Approve photo"}
        </AppButton>
      </div>
    </form>
  );
}

export default function SitePhotoDetailsPage() {
  const { id } = useParams();
  const [params] = useSearchParams();
  const projectId = params.get("project");
  if (!projectId) return <AppAlert tone="danger">A project reference is required to load this photo.</AppAlert>;
  return <PhotoDetails key={JSON.stringify([projectId, id])} projectId={projectId} id={id} />;
}

function PhotoDetails({ projectId, id }) {
  const location = useLocation();
  const navigate = useNavigate();
  const { can, user } = useAuth();
  const photoQuery = useSitePhoto(projectId, id);
  const photo = photoQuery.data;
  const projectQuery = useProject(can("projects.view") ? projectId : undefined);
  const canViewReports = !hasRole(user, "client") && can("daily_reports.view");
  const report = useDailyReportDetails(projectId, canViewReports ? photo?.daily_site_report_id : undefined);
  const linkedReport = canViewReports && !report.error ? report.data : null;
  const mutation = useSitePhotoMutation(({ action, payload }) => action(payload));
  const sending = useRef(false);
  const [busy, setBusy] = useState(false);
  const [dialog, setDialog] = useState(location.state?.photoAction ?? null);
  const [viewer, setViewer] = useState(false);
  const [dirty, setDirty] = useState(false);
  const [discarding, setDiscarding] = useState(false);
  const [notice, setNotice] = useState("");
  const actions = photoActions({ user, can, photo, hasProjectAccess: !!photo && !photoQuery.error });
  const allowed = {
    edit: actions.edit, approve: actions.review, reject: actions.review,
    resubmit: actions.resubmit, publish: actions.publish, unpublish: actions.unpublish, delete: actions.remove,
  };
  const dialogAllowed = allowed[dialog];
  const gallerySearch = typeof location.state?.gallerySearch === "string"
    ? new URLSearchParams(location.state.gallerySearch).toString()
    : new URLSearchParams({ project: projectId }).toString();
  const galleryPath = gallerySearch ? `/site-photos?${gallerySearch}` : "/site-photos";

  useEffect(() => {
    if (photo && dialog && !dialogAllowed && !busy) {
      setDialog(null);
      setDirty(false);
      setDiscarding(false);
      setNotice("This action is no longer available for the photo.");
    }
  }, [photo, dialog, dialogAllowed, busy]);

  const close = () => {
    setDialog(null);
    setDirty(false);
    setDiscarding(false);
  };
  const requestClose = () => {
    if (sending.current) return;
    if (dialog === "edit" && dirty) setDiscarding(true);
    else close();
  };
  const open = (next) => {
    if (sending.current || dialog) return;
    setNotice("");
    setDialog(next);
  };

  const execute = async (intent, action, success, payload) => {
    if (!allowed[intent] || sending.current) return;
    sending.current = true;
    setBusy(true);
    setNotice("");
    try {
      await mutation.mutateAsync({ action, payload, projectId });
      close();
      toast.success(success);
      if (intent === "delete") navigate(galleryPath, { replace: true });
    } catch (error) {
      const status = error.status ?? error.response?.status;
      const fields = error.fieldErrors ?? error.response?.data?.errors ?? {};
      const workflowConflict = status === 409 || !!fields.approval_status || !!fields.is_client_visible;
      const refresh = workflowConflict || status === 403 || status === 404 || !status || status >= 500;
      if (refresh) {
        setNotice(workflowConflict
          ? "The photo changed or this action is no longer available. Check its current status."
          : !status || status >= 500
            ? "The server did not confirm the change. Check the current photo details before trying again."
            : apiMessage(error, "You can no longer perform this action."));
        close();
        await photoQuery.refetch();
      } else if (["edit", "approve", "reject"].includes(intent)) {
        throw error;
      } else {
        close();
        setNotice(apiMessage(error, "The photo action could not be completed."));
      }
    } finally {
      sending.current = false;
      setBusy(false);
    }
  };

  if (photoQuery.isLoading) return <div role="status">Loading site photo…</div>;
  if (photoQuery.error || !photo) return <div className="phase2-page">
    <AppAlert tone="danger">{apiMessage(photoQuery.error, "Photo not found or unavailable.")}</AppAlert>
    <Link to={galleryPath}>Back to site photos</Link>
  </div>;

  const confirm = confirmations[dialog];
  const confirmAction = () => {
    if (dialog === "resubmit") return execute(dialog, () => sitePhotosApi.resubmit(projectId, id), confirm.success);
    if (dialog === "delete") return execute(dialog, () => sitePhotosApi.remove(projectId, id), confirm.success);
    return execute(dialog, () => sitePhotosApi.visibility(projectId, id, dialog === "publish"), confirm.success);
  };
  const projectName = can("projects.view") && !projectQuery.error ? projectQuery.data?.name : null;
  const alt = photo.caption || "Construction site photo";
  const reviewing = dialog === "approve" || dialog === "reject";
  const rejecting = dialog === "reject";

  return (
    <div className="phase2-page">
      <PageHeader
        title={photo.caption || "Site photo"}
        description={[projectName, formatPhotoDate(photo.photo_date)].filter(Boolean).join(" · ")}
        action={<div className="button-group">
          <Link className="app-button secondary" to={galleryPath}>Back</Link>
          {actions.edit && <AppButton variant="secondary" disabled={busy} onClick={() => open("edit")}>Edit metadata</AppButton>}
          {actions.resubmit && <AppButton disabled={busy || dirty} onClick={() => open("resubmit")}>Resubmit for review</AppButton>}
          {actions.review && <>
            <AppButton disabled={busy} onClick={() => open("approve")}>Approve</AppButton>
            <AppButton variant="secondary" disabled={busy} onClick={() => open("reject")}>Reject</AppButton>
          </>}
          {actions.publish && <AppButton variant="secondary" disabled={busy} onClick={() => open("publish")}>Publish to clients</AppButton>}
          {actions.unpublish && <AppButton variant="secondary" disabled={busy} onClick={() => open("unpublish")}>Unpublish from clients</AppButton>}
          {actions.remove && <AppButton variant="danger" disabled={busy} onClick={() => open("delete")}>Delete</AppButton>}
        </div>}
      />
      {notice && <AppAlert tone="warning">{notice}</AppAlert>}
      {!actions.client && photo.approval_status === "rejected" && photo.review_notes && (
        <AppAlert tone="danger"><strong>Rejection feedback</strong><p>{photo.review_notes}</p></AppAlert>
      )}
      <SectionCard title="Protected photo">
        <button className="photo-detail-image" type="button" onClick={() => setViewer(true)} aria-label="Open original photo">
          <ProtectedPhoto fallbackOnError variant="preview" projectId={projectId} photoId={id} alt={alt} />
        </button>
      </SectionCard>
      <SectionCard title="Photo details">
        <dl className="project-overview">
          <Field label="Project">{projectName}</Field>
          <Field label="Photo date">{formatPhotoDate(photo.photo_date)}</Field>
          <Field label="Period"><PhotoPeriodBadge period={photo.time_category} /></Field>
          <Field label="Uploaded by">{photo.uploader?.name}</Field>
          <Field label="Caption">{photo.caption}</Field>
          <Field label="Description">{photo.description}</Field>
          <Field label="File">{photo.mime_type} · {formatFileSize(photo.file_size)}</Field>
          <Field label="Daily report">{linkedReport
            ? <Link to={`/daily-reports/${linkedReport.id}?project=${encodeURIComponent(projectId)}`}>{linkedReport.title}</Link>
            : photo.daily_site_report_id ? "Linked to a daily report" : "No daily report"}</Field>
          {!actions.client && <>
            <Field label="Approval">{photo.approval_status && <AppBadge tone={statusTones[photo.approval_status]}>{humanizePhotoValue(photo.approval_status)}</AppBadge>}</Field>
            <Field label="Visibility">{typeof photo.is_client_visible === "boolean" ? (photo.is_client_visible ? "Published" : "Internal") : null}</Field>
            {photo.reviewed_at && <Field label="Reviewed">{formatPhotoDateTime(photo.reviewed_at)}</Field>}
            {photo.approval_status !== "rejected" && photo.review_notes && <Field label="Review notes">{photo.review_notes}</Field>}
          </>}
          <Field label="Created">{formatPhotoDateTime(photo.created_at)}</Field>
          <Field label="Updated">{formatPhotoDateTime(photo.updated_at)}</Field>
        </dl>
      </SectionCard>
      <AppModal open={viewer} title={photo.caption || "Site photo"} onClose={() => setViewer(false)}>
        <div className="photo-viewer"><ProtectedPhoto projectId={projectId} photoId={id} alt={alt} /></div>
      </AppModal>
      <AppModal open={dialog === "edit" && dialogAllowed} title="Edit photo metadata" onClose={requestClose}>
        <SitePhotoMetadataForm
          photo={photo} projectId={projectId} linkedReport={linkedReport} canViewReports={canViewReports}
          onDirtyChange={setDirty} busy={busy} onCancel={requestClose}
          onSave={(payload) => execute("edit", (values) => sitePhotosApi.update(projectId, id, values), "Photo metadata updated.", payload)}
        />
      </AppModal>
      <ConfirmDialog
        open={discarding && dialog === "edit" && dialogAllowed}
        title="Discard metadata changes?" message="Your unsaved changes will be lost."
        confirmLabel="Discard changes" onClose={() => setDiscarding(false)} onConfirm={close}
      />
      <AppModal open={reviewing && dialogAllowed} title={rejecting ? "Reject site photo" : "Approve site photo"} onClose={requestClose}>
        <PhotoReviewForm key={dialog} action={dialog} busy={busy} onCancel={requestClose}
          onReview={(payload) => execute(dialog, (values) => sitePhotosApi.review(projectId, id, values), rejecting ? "Photo rejected." : "Photo approved.", payload)}
        />
      </AppModal>
      {confirm && <ConfirmDialog
        open={dialogAllowed} title={confirm.title} message={confirm.message}
        confirmLabel={confirm.title} confirmVariant={dialog === "delete" ? "danger" : "primary"}
        busy={busy} onClose={requestClose} onConfirm={confirmAction}
      />}
    </div>
  );
}
