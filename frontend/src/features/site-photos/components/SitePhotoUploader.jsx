/* eslint-disable react/prop-types */
import { zodResolver } from "@hookform/resolvers/zod";
import { useEffect, useRef, useState } from "react";
import { useForm, useWatch } from "react-hook-form";
import { AppButton, AppInput, AppSelect } from "../../../components/ui/AppUI";
import { AppAlert, AppTextarea } from "../../../components/ui/Controls";
import { SearchableSelect } from "../../../components/ui/SearchableSelect";
import { apiMessage, applyServerErrors } from "../../../api/endpoints";
import { useReportProjectOptions } from "../../daily-reports/hooks/useReportProjectOptions";
import {
  ACCEPTED_PHOTO_TYPES, MAX_PHOTO_FILES, PHOTO_PERIODS, photoFileError,
  photoFormData, sitePhotoUploadSchema, validatePhotoFiles,
} from "../schemas/sitePhotoSchema";
import { formatFileSize, humanizePhotoValue } from "../utils/photoFormatters";
import SitePhotoReportPicker from "./SitePhotoReportPicker";
import "./sitePhotoUpload.css";

const fields = new Set(Object.keys(sitePhotoUploadSchema.shape));
const projectOption = (project) => ({ value: String(project.id), label: project.name });

export default function SitePhotoUploader({ fixedProjectId, canViewReports, onUpload, onComplete, onCancel, renderGalleryRefresh }) {
  const form = useForm({
    resolver: zodResolver(sitePhotoUploadSchema),
    defaultValues: { project_id: fixedProjectId, caption: "", description: "", photo_date: "", time_category: "", daily_site_report_id: "" },
  });
  const { errors, isSubmitting } = form.formState;
  const projectId = useWatch({ control: form.control, name: "project_id" });
  const validProjectId = /^[1-9]\d*$/.test(projectId) ? projectId : "";
  const { query, selected, setSearch, pending: projectsPending } = useReportProjectOptions(validProjectId);
  const project = !selected.error && String(selected.data?.id) === validProjectId ? selected.data : null;
  const [files, setFiles] = useState([]);
  const [selectionError, setSelectionError] = useState("");
  const [fileErrors, setFileErrors] = useState({});
  const [progress, setProgress] = useState(null);
  const [uncertainProject, setUncertainProject] = useState("");
  const urls = useRef(new Map()).current;
  const nextId = useRef(0);
  const mounted = useRef(false);
  const sending = useRef(false);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      urls.forEach((url) => URL.revokeObjectURL(url));
      urls.clear();
    };
  }, [urls]);

  const clearFiles = () => {
    urls.forEach((url) => URL.revokeObjectURL(url));
    urls.clear();
    setFiles([]);
    setFileErrors({});
    setSelectionError("");
  };

  const addFiles = (incoming) => {
    if (sending.current || !incoming.length) return;
    if (files.length + incoming.length > MAX_PHOTO_FILES) {
      setSelectionError("Select no more than 10 photos. Remove photos or choose fewer files.");
      return;
    }
    const entries = Array.from(incoming, (file) => {
      const id = ++nextId.current;
      const error = photoFileError(file);
      if (!error && typeof URL.createObjectURL === "function") urls.set(id, URL.createObjectURL(file));
      return { file, id, error, url: urls.get(id) };
    });
    setFiles([...files, ...entries]);
    setSelectionError("");
    setFileErrors({});
  };

  const removeFile = (id) => {
    if (urls.has(id)) URL.revokeObjectURL(urls.get(id));
    urls.delete(id);
    setFiles(files.filter((entry) => entry.id !== id));
    setSelectionError("");
    setFileErrors({});
  };

  const submit = form.handleSubmit(async (values) => {
    if (sending.current) return;
    if (!project || String(project.id) !== values.project_id) {
      form.setError("project_id", { message: "Select a project you can access." });
      return;
    }
    const originals = files.map(({ file }) => file);
    const validation = validatePhotoFiles(originals);
    if (validation) {
      setSelectionError(files.some(({ error }) => error) ? "Remove the invalid photos before uploading." : validation);
      return;
    }
    sending.current = true;
    setUncertainProject("");
    setSelectionError("");
    setFileErrors({});
    setProgress({ loaded: 0 });
    try {
      await onUpload({
        projectId: values.project_id,
        body: photoFormData({ ...values, daily_site_report_id: canViewReports ? values.daily_site_report_id : "" }, originals),
        batch: originals.length > 1,
        onProgress: ({ loaded, total }) => {
          if (mounted.current && sending.current) setProgress({ loaded, total });
        },
      });
      if (mounted.current) {
        clearFiles();
        onComplete(values.project_id, originals.length);
      }
    } catch (error) {
      if (!mounted.current) return;
      const indexed = {};
      applyServerErrors(error, (field, detail) => {
        const match = /^photos\.(\d+)$/.exec(field);
        const entry = field === "photo" ? files[0] : match && files[Number(match[1])];
        if (entry) indexed[entry.id] = detail.message;
        else if (field === "photos") setSelectionError(detail.message);
        else if (fields.has(field)) form.setError(field, detail);
      });
      setFileErrors(indexed);
      const status = error.status ?? error.response?.status;
      const uncertain = !status || status === 408 || status >= 500;
      if (uncertain) setUncertainProject(values.project_id);
      const message = uncertain ? "The server did not confirm the upload. Check a refreshed gallery before retrying to avoid duplicates."
        : status === 413 ? "The server rejected the total upload size. Try fewer photos per upload."
        : status === 415 ? "The server rejected the file type."
        : apiMessage(error, "Photos could not be uploaded.");
      form.setError("root", { message });
    } finally {
      sending.current = false;
      if (mounted.current) setProgress(null);
    }
  });

  const projectError = errors.project_id?.message || (selected.error && apiMessage(selected.error, "This project is unavailable."))
    || (fixedProjectId && !validProjectId ? "This project is unavailable." : "");
  const total = progress?.total > 0 ? progress.total : undefined;
  const loaded = progress?.loaded || 0;
  const transferred = total && loaded >= total;

  return (
    <form className="app-form project-form site-photo-upload" onSubmit={submit} noValidate>
      {fixedProjectId ? (
        <AppInput label="Project" value={project?.name || ""} placeholder={selected.isLoading ? "Loading project…" : ""} readOnly error={projectError} />
      ) : (
        <SearchableSelect
          label="Project" required value={projectId} selectedOption={project && projectOption(project)}
          options={(query.data?.data || []).map(projectOption)} filterOptions={false}
          loading={query.isFetching || projectsPending}
          requestError={query.error && apiMessage(query.error, "Authorized projects could not be loaded.")}
          placeholder="Search authorized projects" onSearchChange={setSearch}
          menuMessage={query.data?.meta?.last_page > 1 ? "Search by name or code for more projects." : undefined}
          disabled={isSubmitting} error={projectError}
          onChange={(value) => {
            if (value !== projectId) {
              form.setValue("daily_site_report_id", "");
              form.clearErrors("daily_site_report_id");
            }
            form.setValue("project_id", value, { shouldValidate: true });
          }}
        />
      )}
      <AppInput label="Photo date" type="date" required disabled={isSubmitting} {...form.register("photo_date")} error={errors.photo_date?.message} />
      <AppSelect label="Period" required disabled={isSubmitting} {...form.register("time_category")} error={errors.time_category?.message}>
        <option value="">Select a period</option>
        {PHOTO_PERIODS.map((period) => <option key={period} value={period}>{humanizePhotoValue(period)}</option>)}
      </AppSelect>
      <AppInput label="Caption" maxLength={255} disabled={isSubmitting} {...form.register("caption")} error={errors.caption?.message} />
      <div className="full">
        <AppTextarea label="Description" rows={4} maxLength={5000} disabled={isSubmitting} {...form.register("description")} error={errors.description?.message} />
      </div>
      {project && canViewReports && <div className="full"><SitePhotoReportPicker key={projectId} projectId={projectId} form={form} disabled={isSubmitting} /></div>}
      <div
        className="site-photo-drop full"
        onDragOver={(event) => event.preventDefault()}
        onDrop={(event) => {
          event.preventDefault();
          if (!isSubmitting) addFiles(event.dataTransfer.files);
        }}
      >
        <AppInput
          label="Select photos" type="file" multiple accept={ACCEPTED_PHOTO_TYPES.join(",")}
          disabled={isSubmitting} aria-required="true"
          description="Browse or drop up to 10 JPEG, PNG, or WebP photos, 10 MB each. All photos in this upload share the same details."
          error={selectionError}
          onChange={(event) => {
            addFiles(event.target.files);
            event.target.value = "";
          }}
        />
      </div>
      {files.length > 0 && (
        <div className="full">
          <div className="site-photo-upload-pagination">
            <span>{files.length} of {MAX_PHOTO_FILES} photos selected</span>
            <AppButton type="button" variant="secondary" disabled={isSubmitting} onClick={clearFiles}>Clear selection</AppButton>
          </div>
          <div className="upload-previews">
            {files.map(({ file, id, url, error }) => (
              <article key={id}>
                {url && <img src={url} alt="" onError={(event) => { event.currentTarget.hidden = true; }} />}
                <div>
                  <strong>{file.name}</strong>
                  <small>{formatFileSize(file.size)}</small>
                  {error || fileErrors[id] ? <small role="alert">{error || fileErrors[id]}</small> : <small>Ready to upload</small>}
                  <AppButton type="button" variant="secondary" aria-label={`Remove ${file.name}`} disabled={isSubmitting} onClick={() => removeFile(id)}>Remove</AppButton>
                </div>
              </article>
            ))}
          </div>
        </div>
      )}
      {progress && (
        <div className="full" role="status">
          <progress aria-label="Photo upload transfer" value={total ? Math.min(loaded, total) : undefined} max={total} />
          <div>{transferred ? "Transfer complete. Waiting for the server…" : total ? `Uploading ${loaded.toLocaleString()} of ${total.toLocaleString()} bytes…` : "Uploading photos…"}</div>
        </div>
      )}
      {errors.root && <div className="full"><AppAlert tone="danger">{errors.root.message}</AppAlert></div>}
      {uncertainProject && renderGalleryRefresh?.(uncertainProject)}
      <div className="form-actions full">
        <AppButton type="button" variant="secondary" disabled={isSubmitting} onClick={onCancel}>Cancel</AppButton>
        <AppButton type="submit" busy={isSubmitting} disabled={!!fixedProjectId && !project}>Upload {files.length > 1 ? "Photos" : "Photo"}</AppButton>
      </div>
    </form>
  );
}
