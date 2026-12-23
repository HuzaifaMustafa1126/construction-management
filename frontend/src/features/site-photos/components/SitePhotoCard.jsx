/* eslint-disable react/prop-types */
import { AppBadge } from "../../../components/ui/AppUI";
import { Link, useNavigate } from "react-router-dom";
import { AppDropdown } from "../../../components/ui/Controls";
import { photoActions } from "../utils/photoWorkflow";
import ProtectedPhoto from "./ProtectedPhoto";
import PhotoPeriodBadge from "./PhotoPeriodBadge";
import { formatPhotoDate, humanizePhotoValue } from "../utils/photoFormatters";
export default function SitePhotoCard({ photo, projectId, preview = false, showWorkflow = false, directory }) {
  const navigate = useNavigate();
  const route = `/site-photos/${photo.id}?project=${encodeURIComponent(projectId)}`;
  const returnState = directory ? { gallerySearch: directory.returnSearch } : undefined;
  const open = () => navigate(route, { state: returnState });
  if (directory) {
    const { user, can, inProject, projectName } = directory;
    const actions = photoActions({ user, can, photo, hasProjectAccess: true });
    const edit = inProject && actions.edit;
    const remove = inProject && actions.remove;
    const caption = photo.caption || "Untitled site photo";
    return <article className="site-photo-card">
      <Link className="photo-card-image" to={route} state={returnState} aria-label={`View ${caption}`}>
        <ProtectedPhoto fallbackOnError variant="thumbnail" projectId={projectId} photoId={photo.id} alt={caption} />
      </Link>
      <div className="photo-card-body">
        <div className="photo-card-heading"><h3 title={caption}>{caption}</h3>{photo.time_category && <PhotoPeriodBadge period={photo.time_category} />}</div>
        <small>{[photo.project?.name || projectName, formatPhotoDate(photo.photo_date)].filter(Boolean).join(" · ")}</small>
        <div className="photo-directory-badges">
          {showWorkflow && photo.approval_status && <AppBadge tone={{ approved: "success", rejected: "danger", pending: "warning" }[photo.approval_status] || "neutral"}>{humanizePhotoValue(photo.approval_status)}</AppBadge>}
          {showWorkflow && typeof photo.is_client_visible === "boolean" && <AppBadge tone="neutral">{photo.is_client_visible ? "Published" : "Internal"}</AppBadge>}
          {!actions.client && photo.daily_site_report_id && <small>Linked to a daily report</small>}
        </div>
        {edit || remove ? <AppDropdown label={<>Actions<span className="sr-only"> for {caption}</span></>}>
          <Link to={route} state={returnState}>View photo</Link>
          {edit && <Link to={route} state={{ ...returnState, photoAction: "edit" }}>Edit metadata</Link>}
          {remove && <Link to={route} state={{ ...returnState, photoAction: "delete" }}>Delete photo</Link>}
        </AppDropdown> : <Link className="text-action" to={route} state={returnState}>View details</Link>}
      </div>
    </article>;
  }
  return <article className="site-photo-card"><button type="button" className="photo-card-image" onClick={open} aria-label={`View ${photo.caption || "site photo"}`}><ProtectedPhoto fallbackOnError variant="thumbnail" projectId={projectId} photoId={photo.id} alt={photo.caption || "Construction site photo"}/></button><div className="photo-card-body"><div className="photo-card-heading">{preview ? <h3>{photo.caption || "Untitled site photo"}</h3> : <strong>{photo.caption || "Untitled site photo"}</strong>}{(!preview || photo.time_category) && <PhotoPeriodBadge period={photo.time_category}/>}</div><small>{formatPhotoDate(photo.photo_date)} · {photo.uploader?.name || "—"}</small>{showWorkflow && <div className="button-group">{photo.approval_status && <AppBadge tone={photo.approval_status === "approved" ? "success" : "neutral"}>{humanizePhotoValue(photo.approval_status)}</AppBadge>}{typeof photo.is_client_visible === "boolean" && <AppBadge tone="neutral">{photo.is_client_visible ? "Published" : "Internal"}</AppBadge>}</div>}{photo.description && <p>{photo.description.length > 120 ? `${photo.description.slice(0, 120)}…` : photo.description}</p>}<button type="button" className="text-action" onClick={open}>View details</button></div></article>;
}
