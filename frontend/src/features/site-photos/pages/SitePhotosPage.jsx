import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { AppButton, AppIcon, PageHeader, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useAuth } from "../../auth/context/AuthContext";
import { hasRole } from "../../auth/permissions";
import { useProject, useProjects } from "../../projects/hooks/useProjects";
import SitePhotoFilters from "../components/SitePhotoFilters";
import SitePhotoGallery from "../components/SitePhotoGallery";
import { useSitePhotoCollection, useSitePhotos } from "../hooks/useSitePhotos";
import { photoGalleryRequest, photoGallerySearch, readPhotoGalleryFilters } from "../utils/photoGalleryFilters";
import { photoActions } from "../utils/photoWorkflow";
import "./sitePhotosDirectory.css";

export default function SitePhotosPage() {
  const { can, user } = useAuth();
  const client = hasRole(user, "client");
  const allowed = can("photos.view") && !!user?.company?.id && !!user?.id;
  const [searchParams, setSearchParams] = useSearchParams();
  const filters = useMemo(() => readPhotoGalleryFilters(searchParams, client), [searchParams, client]);
  const [draft, setDraft] = useState(filters.search);
  const [projectSearch, setProjectSearch] = useState("");
  const [projectTerm, setProjectTerm] = useState("");
  const inProject = !!filters.projectId;
  const dateError = filters.date_from && filters.date_to && filters.date_from > filters.date_to
    ? "Start date must be on or before the end date."
    : inProject && filters.date_to && !filters.date_from ? "Choose a start date for this project range." : "";
  const commit = useCallback((next, replace = false) =>
    setSearchParams(photoGallerySearch(next), { replace }), [setSearchParams]);
  useEffect(() => { setDraft(filters.search); }, [filters.search, filters.projectId]);
  useEffect(() => {
    if (!inProject || dateError || filters.search === draft.trim()) return undefined;
    const timer = setTimeout(() => commit({ ...filters, search: draft.trim(), page: 1 }, true), 300);
    return () => clearTimeout(timer);
  }, [commit, dateError, draft, filters, inProject]);
  useEffect(() => {
    const timer = setTimeout(() => setProjectTerm(projectSearch.trim()), 250);
    return () => clearTimeout(timer);
  }, [projectSearch]);

  const params = photoGalleryRequest(filters);
  const galleryOptions = { retainPage: !client };
  const projectPhotos = useSitePhotos(filters.projectId, params, allowed && inProject && !dateError, galleryOptions);
  const collection = useSitePhotoCollection(params, allowed && !inProject && !dateError, galleryOptions);
  const photos = inProject ? projectPhotos : collection;
  const canSeeProjects = allowed && can("projects.view");
  const projects = useProjects({ page: 1, per_page: 50, sort: "name", direction: "asc", search: projectTerm || undefined }, { enabled: canSeeProjects });
  const selected = useProject(canSeeProjects ? filters.projectId : undefined);
  const projectRows = canSeeProjects ? projects.data?.data ?? [] : [];
  const projectName = selected.data?.name || projectRows.find((project) => String(project.id) === filters.projectId)?.name;
  const eligible = canSeeProjects && (!inProject || (!!projectName && !selected.error));
  const upload = eligible && photoActions({ user, can, hasProjectAccess: eligible }).upload;
  const meta = photos.data?.meta;
  const filtered = !!(filters.search || filters.time_category || filters.approval_status || filters.date_from || filters.date_to);
  const returnSearch = photoGallerySearch(filters).toString();
  const change = (field, value) => commit({
    ...filters, search: draft.trim(), [field]: value, page: 1,
  });
  return <div className="phase2-page site-photos-directory">
    <PageHeader title="Site Photos" action={<div className="button-group">
      {upload && <Link className="app-button primary" to={`/site-photos/upload${inProject ? `?project=${filters.projectId}` : ""}`} state={{ gallerySearch: returnSearch }}><AppIcon name="add"/>Upload Photos</Link>}
      <AppButton variant="secondary" disabled={!allowed || !!dateError || photos.isFetching} onClick={() => photos.refetch()}>Refresh</AppButton>
    </div>}/>
    <SectionCard title="Photo gallery">
      <SitePhotoFilters projects={projectRows} projectName={projectName}
        projectLoading={canSeeProjects && (projects.isFetching || projectSearch.trim() !== projectTerm)}
        projectError={projects.error ? "Projects could not be loaded." : ""}
        onProjectSearch={setProjectSearch} moreProjects={projects.data?.meta?.last_page > 1}
        filters={filters} draft={draft} onDraft={setDraft} onChange={change}
        showStatus={!client} dateError={dateError}
        onClear={() => { setDraft(""); commit({ page: 1 }); }}
        clearDisabled={!inProject && !filtered && !draft && filters.page === 1}
        onSearch={(event) => { event.preventDefault(); if (!dateError && inProject) change("search", draft.trim()); }} />
      {dateError ? <AppAlert tone="warning">{dateError}</AppAlert>
        : !allowed ? <AppAlert>You do not have permission to view these photos.</AppAlert>
          : photos.error ? <AppAlert tone="danger">{apiMessage(photos.error, "Site photos could not be loaded.")}
            <AppButton variant="secondary" onClick={() => photos.refetch()}>Retry</AppButton></AppAlert>
            : <>
              {photos.isFetching && !photos.isLoading && <small role="status">Refreshing photos…</small>}
              <SitePhotoGallery photos={photos.data?.data ?? []} projectId={filters.projectId}
                loading={photos.isLoading} showWorkflow={!client && inProject}
                emptyTitle={filtered ? "No photos match these filters" : "No site photos available"}
                directory={{ projectName, returnSearch, inProject, user, can }} />
              {meta && <nav className="server-pagination" aria-label="Site photos pagination">
                <span aria-live="polite">{photos.isPlaceholderData ? "Updating pagination…" : `Page ${meta.current_page} of ${meta.last_page} · ${meta.total} photos`}</span>
                <div className="button-group">
                  <AppButton variant="secondary" disabled={photos.isFetching || meta.current_page <= 1} onClick={() => commit({ ...filters, page: Math.max(1, Math.min(meta.current_page - 1, meta.last_page)) })}>Previous</AppButton>
                  <AppButton variant="secondary" disabled={photos.isFetching || meta.current_page >= meta.last_page} onClick={() => commit({ ...filters, page: meta.current_page + 1 })}>Next</AppButton>
                </div>
              </nav>}
            </>}
    </SectionCard>
  </div>;
}
