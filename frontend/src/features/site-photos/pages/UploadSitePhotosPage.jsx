import { useLocation, useNavigate, useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import { AppButton, PageHeader, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { sitePhotosApi } from "../api/sitePhotosApi";
import SitePhotoGallery from "../components/SitePhotoGallery";
import SitePhotoUploader from "../components/SitePhotoUploader";
import { useSitePhotoMutation, useSitePhotos } from "../hooks/useSitePhotos";
import { photoActions } from "../utils/photoWorkflow";

function galleryPath(search, projectId) {
  const params = new URLSearchParams(search);
  if (projectId) params.set("project", projectId);
  return `/site-photos${params.size ? `?${params}` : ""}`;
}

// eslint-disable-next-line react/prop-types
function GalleryRefresh({ projectId }) {
  const gallery = useSitePhotos(projectId, { page: 1, per_page: 10, sort: "created_at", direction: "desc" }, false);
  return (
    <div className="full">
      <AppButton type="button" variant="secondary" busy={gallery.isFetching} onClick={() => gallery.refetch()}>
        Refresh recent project photos
      </AppButton>
      {gallery.error && <AppAlert tone="danger">Recent project photos could not be refreshed.</AppAlert>}
      {gallery.isFetchedAfterMount && !gallery.error && !gallery.isFetching && (
        <SitePhotoGallery projectId={projectId} photos={gallery.data?.data || []} emptyTitle="No recent site photos" showWorkflow />
      )}
    </div>
  );
}

export default function UploadSitePhotosPage() {
  const { user, can } = useAuth();
  const navigate = useNavigate();
  const { state } = useLocation();
  const [params] = useSearchParams();
  const projectId = params.get("project") || "";
  const fromGallery = typeof state?.gallerySearch === "string";
  const search = fromGallery ? state.gallerySearch : "";
  const access = photoActions({ user, can, hasProjectAccess: true });

  const mutation = useSitePhotoMutation(async ({ projectId, body, batch, onProgress }) => {
    const result = batch
      ? await sitePhotosApi.uploadBatch(projectId, body, onProgress)
      : await sitePhotosApi.upload(projectId, body, onProgress);
    const acknowledged = batch
      ? Array.isArray(result) && result.length === body.getAll("photos[]").length && result.every((photo) => photo?.id)
      : !!result?.id;
    if (!acknowledged) throw new Error("The server returned an unexpected photo upload response.");
    return result;
  });

  if (!access.upload || !can("projects.view")) {
    return <AppAlert tone="danger">{access.client ? "Clients have read-only access to approved, client-visible site photos." : "You do not have access to upload site photos."}</AppAlert>;
  }

  const complete = (id, count) => {
    toast.success(count === 1 ? "Site photo uploaded." : `${count} site photos uploaded.`);
    navigate(galleryPath(search, fromGallery ? "" : id));
  };

  return (
    <div className="phase2-page">
      <PageHeader title="Upload Site Photos" />
      <SectionCard title="Photo upload">
        <SitePhotoUploader
          key={projectId}
          fixedProjectId={projectId}
          canViewReports={can("daily_reports.view")}
          onUpload={mutation.mutateAsync}
          onComplete={complete}
          onCancel={() => navigate(galleryPath(search, fromGallery ? "" : projectId))}
          renderGalleryRefresh={can("photos.view") ? (id) => (
            <GalleryRefresh key={id} projectId={id} />
          ) : undefined}
        />
      </SectionCard>
    </div>
  );
}
