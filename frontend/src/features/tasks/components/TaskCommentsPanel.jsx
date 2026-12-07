/* eslint-disable react/prop-types */
import { useEffect, useId, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { applyServerErrors } from "../../../api/endpoints";
import { AppButton, ConfirmDialog, EmptyState } from "../../../components/ui/AppUI";
import { AppAlert, AppTextarea } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { useProjectKeys } from "../../projects/hooks/useProjects";
import { useTaskComments } from "../hooks/useTaskComments";
import { taskCommentSchema } from "../schemas/taskCommentSchema";

const timestamp = new Intl.DateTimeFormat(undefined, {
  dateStyle: "medium",
  timeStyle: "short",
});
const accessErrors = {
  401: "Your session has expired.",
  403: "You do not have permission for this comment request.",
  404: "The task or comment is no longer available.",
};

function errorMessage(error, fallback) {
  return accessErrors[error?.status] ?? (error?.kind === "network"
    ? "Could not connect to the server."
    : fallback);
}

export default function TaskCommentsPanel({ taskId, projectId, page, setPage }) {
  const { user, can } = useAuth();
  const canEdit = can("projects.edit");
  const canParticipate = canEdit || can("tasks.complete") || can("tasks.create");
  const projectKeys = useProjectKeys();
  const client = useQueryClient();
  const team = can("projects.view")
    ? client.getQueryData(projectKeys.team(projectId))?.data
    : undefined;
  const names = new Map(team?.map(({ id, name }) => [String(id), name]));
  const { query, mutation, saving } = useTaskComments(taskId, page);
  const heading = useRef(null);
  const editPrefix = useId();
  const submitting = useRef(false);
  const [editing, setEditing] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [deleteError, setDeleteError] = useState("");
  const readDenied = Boolean(accessErrors[query.error?.status]);
  const meta = readDenied ? undefined : query.data?.meta;
  const outOfRange = page > meta?.last_page;
  const recoverPage = outOfRange && !saving && query.isSuccess && query.isFetchedAfterMount &&
    query.fetchStatus === "idle" && !query.isStale && !query.isPlaceholderData;

  useEffect(() => {
    if (recoverPage) setPage(meta.last_page);
  }, [recoverPage, meta?.last_page, setPage]);

  function authorName(id) {
    if (id == null) return "Unknown author";
    return (String(id) === String(user.id) && user.name) ||
      names.get(String(id)) || `User #${id}`;
  }

  async function write(variables) {
    if (saving || submitting.current) return false;
    submitting.current = true;
    try {
      await mutation.mutateAsync(variables);
      return true;
    } finally {
      submitting.current = false;
    }
  }

  function closeEdit() {
    setEditing(null);
    requestAnimationFrame(() => {
      const opener = document.getElementById(`${editPrefix}-${editing}`);
      (opener ?? heading.current)?.focus();
    });
  }

  function navigate(nextPage) {
    setEditing(null);
    heading.current?.focus();
    setPage(nextPage);
  }

  return (
    <section className="task-comments">
      <h3 ref={heading} tabIndex={-1}>Comments</h3>
      {(query.isPending || recoverPage) && <p role="status">Loading comments…</p>}
      {query.isError && (
        <AppAlert tone="danger">
          {errorMessage(query.error, "Could not load this page of comments.")}{" "}
          {!readDenied && (
            <AppButton type="button" variant="secondary" disabled={query.isFetching}
              onClick={() => query.refetch()}>
              Retry
            </AppButton>
          )}
        </AppAlert>
      )}
      {meta && !outOfRange && (
        query.data.data.length ? (
          <ol className="task-comments__list">
            {query.data.data.map((entry) => {
              const author = authorName(entry.user_id);
              const date = entry.created_at
                ? timestamp.format(new Date(entry.created_at))
                : null;
              const canManage = canEdit || (canParticipate && String(entry.user_id) === String(user.id));
              return (
                <li key={entry.id}>
                  <div className="task-comments__meta">
                    <strong>{author}</strong>
                    {date && <time dateTime={entry.created_at}>{date}</time>}
                    {entry.updated_at && entry.updated_at !== entry.created_at && <span>Edited</span>}
                  </div>
                  {canManage && editing === entry.id ? (
                    <CommentForm
                      initialComment={entry.comment}
                      disabled={saving}
                      onCancel={closeEdit}
                      onSave={async (comment) => {
                        if (comment === entry.comment || await write({ action: "edit", id: entry.id, comment })) {
                          closeEdit();
                        }
                      }}
                    />
                  ) : (
                    <>
                      <p className="task-comments__body">{entry.comment}</p>
                      {canManage && (
                        <div className="button-group">
                          <AppButton type="button" variant="secondary" disabled={saving}
                            id={`${editPrefix}-${entry.id}`}
                            aria-label={`Edit comment #${entry.id} by ${author}`}
                            onClick={() => setEditing(entry.id)}>
                            Edit
                          </AppButton>
                          <AppButton type="button" variant="secondary" disabled={saving}
                            aria-label={`Delete comment #${entry.id} by ${author}`}
                            onClick={(event) => {
                              event.currentTarget.focus();
                              setDeleteError("");
                              setDeleting({ id: entry.id, author, date, comment: entry.comment });
                            }}>
                            Delete
                          </AppButton>
                        </div>
                      )}
                    </>
                  )}
                </li>
              );
            })}
          </ol>
        ) : <EmptyState title="No comments yet" />
      )}
      {!readDenied && page > 1 && !meta && query.isError && (
        <AppButton type="button" variant="secondary" onClick={() => navigate(page - 1)}>
          Previous page
        </AppButton>
      )}
      {meta && (meta.total > 0 || page > 1) && (
        <nav className="table-pagination" aria-label="Comments pagination">
          <span aria-live="polite">
            {outOfRange
              ? `Page ${page} is unavailable`
              : `Page ${meta.current_page} of ${meta.last_page} · ${meta.total} ${meta.total === 1 ? "comment" : "comments"}`}
          </span>
          <div className="button-group">
            <AppButton type="button" variant="secondary" disabled={page <= 1 || saving || query.isFetching}
              onClick={() => navigate(page - 1)}>
              Previous page
            </AppButton>
            <AppButton type="button" variant="secondary" disabled={page >= meta.last_page || saving || query.isFetching}
              onClick={() => navigate(page + 1)}>
              Next page
            </AppButton>
          </div>
        </nav>
      )}
      {canParticipate && !readDenied && (
        <CommentForm
          disabled={saving}
          onSave={(comment) => write({ action: "create", comment })}
        />
      )}
      {deleting && (
        <ConfirmDialog
          open
          title="Delete comment"
          message={
            <>
              Delete the comment by {deleting.author}{deleting.date ? ` from ${deleting.date}` : ""}?
              <span className="task-comments__excerpt">{deleting.comment.slice(0, 160)}{deleting.comment.length > 160 ? "…" : ""}</span>
              {deleteError && <span className="task-comments__delete-error" role="alert">{deleteError}</span>}
            </>
          }
          busy={saving}
          confirmLabel="Delete"
          onClose={() => {
            if (!submitting.current) setDeleting(null);
          }}
          onConfirm={async () => {
            setDeleteError("");
            try {
              if (await write({ action: "delete", id: deleting.id })) {
                setDeleting(null);
                requestAnimationFrame(() => heading.current?.focus());
              }
            } catch (error) {
              setDeleteError(errorMessage(error, "Could not delete the comment."));
            }
          }}
        />
      )}
    </section>
  );
}

function CommentForm({ initialComment = "", disabled, onSave, onCancel }) {
  const inputId = useId();
  const editing = Boolean(onCancel);
  const { register, handleSubmit, reset, setError, setFocus, formState } = useForm({
    resolver: zodResolver(taskCommentSchema),
    defaultValues: { comment: initialComment },
  });
  useEffect(() => {
    if (editing) setFocus("comment");
  }, [editing, setFocus]);

  const { errors, isSubmitting } = formState;
  const submit = handleSubmit(async ({ comment }) => {
    try {
      if (await onSave(comment) && !editing) reset();
    } catch (error) {
      applyServerErrors(error, setError);
      if (!error.fieldErrors?.comment) {
        setError("root", { message: errorMessage(error, "Could not save the comment.") });
      }
    }
  });
  return (
    <form className="task-comments__form" onSubmit={submit} noValidate>
      {errors.root && <AppAlert tone="danger">{errors.root.message}</AppAlert>}
      <AppTextarea
        {...register("comment")}
        id={inputId}
        label={editing ? "Edit comment" : "New comment"}
        description="Maximum 5,000 characters."
        error={errors.comment?.message}
        rows={4}
        readOnly={isSubmitting}
        required
      />
      <div className="button-group">
        <AppButton type="submit" disabled={disabled} busy={isSubmitting}>
          {editing ? "Save" : "Add comment"}
        </AppButton>
        {editing && (
          <AppButton type="button" variant="secondary" disabled={isSubmitting} onClick={onCancel}>
            Cancel
          </AppButton>
        )}
      </div>
    </form>
  );
}
