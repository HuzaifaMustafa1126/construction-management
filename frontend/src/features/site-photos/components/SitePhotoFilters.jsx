/* eslint-disable react/prop-types */
import { AppButton, AppInput, AppSelect, SearchableSelect } from "../../../components/ui/AppUI";
import { FilterBar } from "../../../components/ui/Controls";
import { PHOTO_PERIODS, PHOTO_STATUSES } from "../schemas/sitePhotoSchema";
import { humanizePhotoValue } from "../utils/photoFormatters";

export default function SitePhotoFilters({
  projects, projectName, projectLoading, projectError, onProjectSearch, moreProjects,
  filters, draft, onDraft, onChange, onSearch, onClear, clearDisabled, showStatus, dateError,
}) {
  const inProject = !!filters.projectId;
  return <form onSubmit={onSearch}>
    <FilterBar layout="grid">
      <SearchableSelect label="Project" value={filters.projectId} onChange={(value) => onChange("projectId", value)}
        selectedOption={inProject ? { value: filters.projectId, label: projectName || "Selected project" } : undefined}
        options={[{ value: "", label: "All projects" }, ...projects.map((project) => ({
          value: String(project.id), label: project.code ? `${project.name} (${project.code})` : project.name,
        }))]}
        onSearchChange={onProjectSearch} filterOptions={false} maxLength={255}
        loading={projectLoading} description={projectError || undefined}
        menuMessage={moreProjects ? "Search to find more projects." : undefined} />
      {inProject && <>
        <AppInput label="Search caption" value={draft} maxLength={255} onChange={(event) => onDraft(event.target.value)} />
        <AppSelect label="Period" value={filters.time_category} onChange={(event) => onChange("time_category", event.target.value)}>
          <option value="">All periods</option>
          {PHOTO_PERIODS.map((period) => <option key={period} value={period}>{humanizePhotoValue(period)}</option>)}
        </AppSelect>
        {showStatus && <AppSelect label="Approval" value={filters.approval_status} onChange={(event) => onChange("approval_status", event.target.value)}>
          <option value="">All statuses</option>
          {PHOTO_STATUSES.map((status) => <option key={status} value={status}>{humanizePhotoValue(status)}</option>)}
        </AppSelect>}
      </>}
      <AppInput label="From" type="date" value={filters.date_from} max={filters.date_to || undefined} onChange={(event) => onChange("date_from", event.target.value)} />
      <AppInput label="To" type="date" value={filters.date_to} min={filters.date_from || undefined} onChange={(event) => onChange("date_to", event.target.value)} />
      <div className="button-group site-photo-filter-actions">
        {inProject && <AppButton type="submit" disabled={!!dateError}>Search</AppButton>}
        <AppButton type="button" variant="secondary" disabled={clearDisabled} onClick={onClear}>Clear filters</AppButton>
      </div>
    </FilterBar>
  </form>;
}
