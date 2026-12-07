/* eslint-disable react/prop-types */
import { useEffect, useId, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import {
  AppButton, AppInput, AppModal, ConfirmDialog, EmptyState,
} from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { useProjectKeys } from "../../projects/hooks/useProjects";
import { downloadTaskAttachment, previewTaskAttachment } from "../api/tasksApi";
import { useTaskAttachments } from "../hooks/useTaskAttachments";

const imageTypes = new Set(["image/jpeg", "image/png", "image/webp"]);
const extensions = ["jpg", "jpeg", "png", "webp", "pdf", "doc", "docx", "xls", "xlsx"];
const maxSize = 10 * 1024 * 1024;
const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: "medium" });
const numberFormat = new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 });
const accessErrors = {
  401: "Your session has expired.",
  403: "You do not have permission for this attachment request.",
  404: "The task or attachment is no longer available.",
};
const requestErrors = {
  ...accessErrors,
  413: "The file is too large. The maximum size is 10 MB.",
  415: "This file type is unsupported for this action.",
  503: "Attachment storage is temporarily unavailable. Try again.",
};

function errorMessage(error, fallback) {
  return requestErrors[error?.status] ?? (error?.kind === "network"
    ? "Could not connect to the server."
    : fallback);
}

function fileSize(bytes) {
  if (bytes == null) return null;
  if (bytes >= 1024 ** 2) return `${numberFormat.format(bytes / 1024 ** 2)} MB`;
  if (bytes >= 1024) return `${numberFormat.format(bytes / 1024)} KB`;
  return `${numberFormat.format(bytes)} B`;
}

export default function TaskAttachmentsPanel({ taskId, projectId, page, setPage }) {
  const { user, can } = useAuth();
  const canUpload = can("projects.edit");
  const canParticipate = canUpload || can("tasks.create") || can("tasks.complete");
  const client = useQueryClient();
  const projectKeys = useProjectKeys();
  const team = can("projects.view") ? client.getQueryData(projectKeys.team(projectId))?.data : undefined;
  const names = new Map(team?.map(({ id, name }) => [String(id), name]));
  const { query, mutation, saving } = useTaskAttachments(taskId, page);
  const [preview, setPreview] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [deleteError, setDeleteError] = useState("");
  const [downloadError, setDownloadError] = useState("");
  const [downloading, setDownloading] = useState(new Set());
  const downloads = useRef(new Map());
  const downloadUrls = useRef(new Map());
  const writing = useRef(false);
  const heading = useRef(null);

  const readDenied = Boolean(accessErrors[query.error?.status]);
  const meta = readDenied ? undefined : query.data?.meta;
  const lastPage = meta?.last_page;
  const outOfRange = page > lastPage;
  const recoverPage = outOfRange && !saving && query.isSuccess && query.isFetchedAfterMount &&
    query.fetchStatus === "idle" && !query.isStale && !query.isPlaceholderData;

  useEffect(() => {
    if (recoverPage) setPage(lastPage);
  }, [recoverPage, lastPage, setPage]);

  useEffect(() => {
    const pending = downloads.current;
    const urls = downloadUrls.current;
    return () => {
      for (const controller of pending.values()) controller.abort();
      pending.clear();
      for (const [url, timer] of urls) {
        clearTimeout(timer);
        URL.revokeObjectURL(url);
      }
      urls.clear();
    };
  }, []);

  async function write(variables) {
    if (saving || writing.current) return false;
    writing.current = true;
    try {
      await mutation.mutateAsync(variables);
      return true;
    } finally {
      mutation.reset();
      writing.current = false;
    }
  }

  async function download({ id, file_name: filename }) {
    if (downloads.current.has(id)) return;
    const controller = new AbortController();
    downloads.current.set(id, controller);
    setDownloading(new Set(downloads.current.keys()));
    setDownloadError("");
    try {
      const blob = await downloadTaskAttachment(taskId, id, controller.signal);
      if (controller.signal.aborted) return;
      const url = URL.createObjectURL(blob);
      const timer = setTimeout(() => {
        URL.revokeObjectURL(url);
        downloadUrls.current.delete(url);
      }, 1000);
      downloadUrls.current.set(url, timer);
      const link = document.createElement("a");
      link.href = url;
      link.download = filename;
      document.body.append(link);
      try {
        link.click();
      } finally {
        link.remove();
      }
    } catch (error) {
      if (!controller.signal.aborted) {
        setDownloadError(errorMessage(error, "Could not download the attachment."));
      }
    } finally {
      if (!controller.signal.aborted) {
        downloads.current.delete(id);
        setDownloading(new Set(downloads.current.keys()));
      }
    }
  }

  function navigate(nextPage) {
    heading.current?.focus();
    setDownloadError("");
    setPage(nextPage);
  }

  return (
    <section className="task-attachments">
      <h3 ref={heading} tabIndex={-1}>Attachments</h3>
      {(query.isPending || recoverPage) && <p role="status">Loading attachments…</p>}
      {query.isError && (
        <AppAlert tone="danger">
          {errorMessage(query.error, "Could not load this page of attachments.")}{" "}
          {!readDenied && (
            <AppButton type="button" variant="secondary" disabled={query.isFetching}
              onClick={() => query.refetch()}>Retry</AppButton>
          )}
        </AppAlert>
      )}
      {downloadError && <AppAlert tone="danger">{downloadError}</AppAlert>}
      {meta && !outOfRange && (
        query.data.data.length ? (
          <ul className="task-attachments__list">
            {query.data.data.map((item) => {
              const uploader = item.uploaded_by;
              const ownsFile = uploader != null && String(uploader) === String(user.id);
              const uploaderName = uploader != null && (
                (ownsFile && user.name) || names.get(String(uploader)) || `User #${uploader}`
              );
              const filename = item.file_name;
              const canPreview = imageTypes.has(item.mime_type);
              const pendingDownload = downloading.has(item.id);
              return (
                <li key={item.id}>
                  <div>
                    <strong>{filename}</strong>
                    <div className="task-attachments__meta">
                      <span>{filename.split(".").pop().toUpperCase()}</span>
                      {item.file_size != null && <span>{fileSize(item.file_size)}</span>}
                      {item.created_at && (
                        <time dateTime={item.created_at}>{dateFormat.format(new Date(item.created_at))}</time>
                      )}
                      {uploaderName && <span>{uploaderName}</span>}
                      {item.category && <span>{item.category}</span>}
                    </div>
                  </div>
                  <div className="button-group task-attachments__actions">
                    {canPreview && (
                      <AppButton type="button" variant="secondary" aria-label={`Preview ${filename}`}
                        onClick={(event) => {
                          event.currentTarget.focus();
                          setPreview(item);
                        }}>Preview</AppButton>
                    )}
                    <AppButton type="button" variant="secondary" disabled={pendingDownload}
                      aria-busy={pendingDownload || undefined} aria-label={`Download ${filename}`}
                      onClick={() => download(item)}>
                      {pendingDownload ? "Downloading…" : "Download"}
                    </AppButton>
                    {(canUpload || (canParticipate && ownsFile)) && (
                      <AppButton type="button" variant="secondary" disabled={saving}
                        aria-label={`Delete ${filename}`} onClick={(event) => {
                          event.currentTarget.focus();
                          setDeleteError("");
                          setDeleting(item);
                        }}>Delete</AppButton>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        ) : <EmptyState title="No attachments yet" />
      )}
      {!readDenied && page > 1 && !meta && query.isError && (
        <AppButton type="button" variant="secondary" onClick={() => navigate(page - 1)}>Previous page</AppButton>
      )}
      {meta && (meta.total > 0 || page > 1) && (
        <nav className="table-pagination" aria-label="Attachments pagination">
          <span aria-live="polite">
            {outOfRange
              ? `Page ${page} is unavailable`
              : `Page ${meta.current_page} of ${lastPage} · ${meta.total} ${meta.total === 1 ? "attachment" : "attachments"}`}
          </span>
          <div className="button-group">
            <AppButton type="button" variant="secondary" disabled={page <= 1 || saving || query.isFetching}
              onClick={() => navigate(page - 1)}>Previous page</AppButton>
            <AppButton type="button" variant="secondary" disabled={page >= lastPage || saving || query.isFetching}
              onClick={() => navigate(page + 1)}>Next page</AppButton>
          </div>
        </nav>
      )}
      {canUpload && !readDenied && <UploadForm saving={saving} onUpload={write} />}
      {preview && !readDenied && (
        <AttachmentPreview taskId={taskId} item={preview} onClose={() => setPreview(null)} />
      )}
      {deleting && (
        <ConfirmDialog
          open
          title="Delete attachment"
          message={
            <>
              Delete “{deleting.file_name}”?
              {deleteError && <span className="task-attachments__delete-error" role="alert">{deleteError}</span>}
            </>
          }
          busy={saving}
          confirmLabel="Delete"
          onClose={() => {
            if (!writing.current) setDeleting(null);
          }}
          onConfirm={async () => {
            setDeleteError("");
            try {
              if (await write({ id: deleting.id })) {
                if (preview?.id === deleting.id) setPreview(null);
                setDeleting(null);
                requestAnimationFrame(() => heading.current?.focus());
              }
            } catch (error) {
              setDeleteError(errorMessage(error, "Could not delete the attachment."));
            }
          }}
        />
      )}
    </section>
  );
}

function UploadForm({ saving, onUpload }) {
  const inputId = useId();
  const input = useRef(null);
  const pending = useRef(null);
  const [filename, setFilename] = useState("");
  const [category, setCategory] = useState("");
  const [errors, setErrors] = useState({});
  const [progress, setProgress] = useState(null);
  useEffect(() => () => pending.current?.abort(), []);

  async function submit(event) {
    event.preventDefault();
    if (saving || pending.current) return;
    const file = input.current.files[0];
    if (!file) return setErrors({ file: "Choose a file." });
    if (file.size > maxSize) return setErrors({ file: "The maximum file size is 10 MB." });
    if (!extensions.includes(file.name.split(".").pop().toLowerCase()) || !file.name.includes(".")) {
      return setErrors({ file: "Choose a supported file type." });
    }
    const label = category.trim();
    if (Array.from(label).length > 50) return setErrors({ category: "Use 50 characters or fewer." });
    const formData = new FormData();
    formData.append("file", file);
    if (label) formData.append("category", label);
    const controller = new AbortController();
    pending.current = controller;
    setErrors({});
    setProgress(null);
    try {
      const saved = await onUpload({
        formData,
        config: {
          signal: controller.signal,
          onUploadProgress: ({ loaded, total }) => {
            if (total && !controller.signal.aborted) setProgress(Math.round(loaded / total * 100));
          },
        },
      });
      if (saved && !controller.signal.aborted) {
        input.current.value = "";
        setFilename("");
        setCategory("");
      }
    } catch (error) {
      if (!controller.signal.aborted) {
        const fileError = error.fieldErrors?.file?.[0];
        const categoryError = error.fieldErrors?.category?.[0];
        setErrors({
          file: fileError,
          category: categoryError,
          root: !fileError && !categoryError && errorMessage(error,
            error.status === 422 ? "The server rejected this file or category." : "Could not upload the attachment."),
        });
      }
    } finally {
      pending.current = null;
      if (!controller.signal.aborted) setProgress(null);
    }
  }

  return (
    <form className="task-attachments__form" onSubmit={submit} noValidate>
      {errors.root && <AppAlert tone="danger">{errors.root}</AppAlert>}
      <AppInput
        ref={input}
        id={inputId}
        type="file"
        label="Attachment file"
        accept={extensions.map((extension) => `.${extension}`).join(",")}
        description="JPEG, PNG, WebP, PDF, Word or Excel. Maximum 10 MB."
        error={errors.file}
        onChange={(event) => {
          setFilename(event.target.files[0]?.name ?? "");
          setErrors({});
        }}
        disabled={saving}
        required
      />
      {filename && <small>Selected file: {filename}</small>}
      <AppInput label="Category (optional)" value={category} error={errors.category}
        onChange={(event) => setCategory(event.target.value)} disabled={saving} />
      <div className="button-group">
        <AppButton type="submit" disabled={saving} busy={Boolean(saving && pending.current)}>Upload</AppButton>
      </div>
      {saving && pending.current && (
        <p role="status">{progress == null ? "Uploading…" : `Upload progress ${progress}%`}</p>
      )}
    </form>
  );
}

function AttachmentPreview({ taskId, item, onClose }) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState(null);
  useEffect(() => {
    const controller = new AbortController();
    let url;
    previewTaskAttachment(taskId, item.id, controller.signal).then((blob) => {
      if (controller.signal.aborted) return;
      if (!imageTypes.has(blob.type)) {
        setResult({ error: requestErrors[415] });
        return;
      }
      url = URL.createObjectURL(blob);
      setResult({ url });
    }).catch((error) => {
      if (!controller.signal.aborted) {
        setResult({ error: errorMessage(error, "Could not load the preview.") });
      }
    });
    return () => {
      controller.abort();
      if (url) URL.revokeObjectURL(url);
    };
  }, [attempt, taskId, item.id]);

  return (
    <AppModal open title={item.file_name} onClose={onClose} className="task-attachment-preview">
      {!result && <p role="status">Loading preview…</p>}
      {result?.error && (
        <AppAlert tone="danger">
          {result.error}{" "}
          <AppButton variant="secondary" type="button" onClick={() => {
            setResult(null);
            setAttempt((current) => current + 1);
          }}>Retry</AppButton>
        </AppAlert>
      )}
      {result?.url && (
        <img src={result.url} alt={`Preview of ${item.file_name}`}
          onError={() => setResult({ error: "This image could not be displayed." })} />
      )}
    </AppModal>
  );
}
