/* eslint-disable react/prop-types */
import { Link } from "react-router-dom";
import { AppButton, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { useSitePhotoCollection } from "../../site-photos/hooks/useSitePhotos";
import ProtectedPhoto from "../../site-photos/components/ProtectedPhoto";
import { photoGallerySearch } from "../../site-photos/utils/photoGalleryFilters";
import {
  formatPhotoDate,
  humanizePhotoValue,
} from "../../site-photos/utils/photoFormatters";
import "./dashboardPhotos.css";

export default function DashboardRecentSitePhotos({
  projectId,
  projectName,
  period,
  dateFrom,
  dateTo,
}) {
  const { user } = useAuth();
  const scope = JSON.stringify([
    user?.company?.id,
    user?.id,
    projectId,
    period,
    dateFrom,
    dateTo,
  ]);
  return (
    <PhotoCollectionPage
      key={scope}
      projectId={projectId}
      projectName={projectName}
      period={period}
      dateFrom={dateFrom}
      dateTo={dateTo}
    />
  );
}

function PhotoCollectionPage({
  projectId,
  projectName,
  period,
  dateFrom,
  dateTo,
}) {
  const { user, can } = useAuth();
  const allowed = can("photos.view");
  const allTime = period === "all";
  const validRange = allTime || (!!dateFrom && !!dateTo && dateFrom <= dateTo);
  const photos = useSitePhotoCollection(
    {
      ...(projectId ? { project_id: projectId } : {}),
      ...(!allTime ? { date_from: dateFrom, date_to: dateTo } : {}),
      page: 1,
      per_page: 3,
    },
    allowed && !!user?.id && !!user?.company?.id && validRange,
  );
  const denied = !allowed || photos.error?.status === 403;
  const rows = (photos.data?.data || []).filter((photo) => photo.id && photo.project?.id);
  const gallerySearch = photoGallerySearch({ projectId, ...(!allTime && { date_from: dateFrom, date_to: dateTo }) }).toString();
  const periodLabel = allTime
    ? "All time"
    : period === "month"
      ? "This month"
      : validRange
        ? `${formatPhotoDate(dateFrom)} – ${formatPhotoDate(dateTo)}`
        : "Custom period";
  let content;

  if (denied) {
    content = (
      <AppAlert tone="info">
        You do not have access to these site photos.
      </AppAlert>
    );
  } else if (!validRange) {
    content = (
      <p className="dashboard-photos-message">
        Choose a valid start and end date to view site photos.
      </p>
    );
  } else if (photos.isError) {
    content = (
      <AppAlert tone="danger">
        Site photos could not be loaded.{" "}
        <AppButton variant="secondary" onClick={() => photos.refetch()}>Retry</AppButton>
      </AppAlert>
    );
  } else if (!photos.isSuccess) {
    content = (
      <p className="dashboard-photos-message" role="status">
        Loading site photos...
      </p>
    );
  } else {
    content = (
      <>
        {!rows.length ? (
          <p className="dashboard-photos-message">
            No site photos match the selected filters.
          </p>
        ) : (
          <div className="dashboard-photos-grid">
            {rows.map((photo) => {
              const caption = photo.caption || "Site photo";
              const metadata = [
                photo.time_category && humanizePhotoValue(photo.time_category),
                photo.photo_date && formatPhotoDate(photo.photo_date),
              ].filter(Boolean).join(" · ");
              const photoProjectId = photo.project?.id;
              const name = photo.project.name || projectName || "Project";
              return (
                <figure
                  className="dashboard-photos-item"
                  key={`${user?.company?.id}:${user?.id}:${photoProjectId}:${photo.id}`}
                >
                  <Link
                    className="dashboard-photo-link"
                    to={`/site-photos/${photo.id}?project=${encodeURIComponent(photoProjectId)}`}
                    state={{ gallerySearch }}
                    aria-label={`View ${caption}: ${name}`}
                  >
                    <span className="dashboard-photo-frame">
                      <ProtectedPhoto
                        variant="thumbnail"
                        fallbackOnError
                        projectId={photoProjectId}
                        photoId={photo.id}
                        alt={photo.caption || "Construction site photo"}
                      />
                    </span>
                    <span className="dashboard-photo-project">
                      {name}
                    </span>
                    <span className="dashboard-photo-caption">{[caption, metadata].filter(Boolean).join(" · ")}</span>
                  </Link>
                </figure>
              );
            })}
          </div>
        )}
      </>
    );
  }

  return (
    <SectionCard
      title="Recent Site Photos"
      action={
        allowed && validRange && !denied ? (
          <Link
            className="dashboard-photos-link"
            to={gallerySearch ? `/site-photos?${gallerySearch}` : "/site-photos"}
          >
            View all
          </Link>
        ) : null
      }
    >
      <div className="dashboard-photos">
        {allowed && !denied && (
          <p className="dashboard-photos-scope">
            {projectId ? projectName || "Selected project" : "All projects"} ·{" "}
            {periodLabel}
          </p>
        )}
        {content}
      </div>
    </SectionCard>
  );
}
