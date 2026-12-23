/* eslint-disable react/prop-types */
import { AppIcon } from "../../../components/ui/AppUI";
import SitePhotoCard from "./SitePhotoCard";
export default function SitePhotoGallery({ photos, projectId, loading, showWorkflow = false, emptyTitle, directory }) {
  if (loading) return <div className="photo-gallery" role="status" aria-label="Loading photo gallery">
    {Array.from({ length: 6 }, (_, index) => <div className="photo-gallery-skeleton" key={index} />)}
  </div>;
  if (!photos.length) return <div className="empty-state">
    <AppIcon name="photos" size="xl" />
    <strong>{emptyTitle || "No site photos found"}</strong>
    {!emptyTitle && <p>No photos match the selected project and filters.</p>}
  </div>;
  return <div className="photo-gallery">{photos.map((photo) => {
    const photoProject = directory ? photo.project?.id ?? photo.project_id ?? projectId : projectId;
    return <SitePhotoCard key={`${photoProject}:${photo.id}`} photo={photo} projectId={photoProject}
      showWorkflow={showWorkflow} directory={directory} />;
  })}</div>;
}
