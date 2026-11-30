/* eslint-disable react/prop-types */
import { useEffect, useId, useRef, useState } from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { applyServerErrors } from "../../../api/endpoints";
import { AppButton, AppInput, ConfirmDialog, EmptyState } from "../../../components/ui/AppUI";
import { AppAlert, AppCheckbox } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { useTaskChecklist } from "../hooks/useTaskChecklist";
import { taskChecklistSchema } from "../schemas/taskChecklistSchema";

const accessErrors = {
  401: "Your session has expired.",
  403: "You do not have permission to perform this checklist action.",
  404: "The task or checklist item is no longer available.",
};

function errorMessage(error, fallback) {
  return accessErrors[error?.status] ?? (error?.kind === "network"
    ? "Could not connect to the server."
    : fallback);
}

export default function TaskChecklistPanel({ taskId }) {
  const { can } = useAuth();
  const canEdit = can("projects.edit");
  const canToggle = canEdit || can("tasks.complete");
  const { query, mutation, saving } = useTaskChecklist(taskId);
  const [editing, setEditing] = useState(null);
  const [deleting, setDeleting] = useState(null);
  const [actionError, setActionError] = useState("");
  const heading = useRef(null);
  const renamePrefix = useId();
  const submitting = useRef(false);
  const items = [...(query.data ?? [])].sort(
    (a, b) => a.position - b.position || a.id - b.id,
  );
  const completed = items.filter(({ is_done }) => is_done).length;
  const blocked = saving || query.isFetching;
  const readDenied = Boolean(accessErrors[query.error?.status]);
  const focusHeading = () => requestAnimationFrame(() => heading.current?.focus());

  async function write(variables) {
    if (submitting.current || blocked) return false;
    submitting.current = true;
    setActionError("");
    try {
      await mutation.mutateAsync(variables);
      return true;
    } finally {
      submitting.current = false;
    }
  }

  async function runAction(variables, fallback) {
    try {
      return await write(variables);
    } catch (error) {
      setActionError(variables.action === "reorder" && error.status === 422
        ? "The checklist changed. Review the refreshed order and try again."
        : errorMessage(error, fallback));
      return false;
    }
  }

  function closeRename() {
    setEditing(null);
    requestAnimationFrame(() => {
      const trigger = document.getElementById(`${renamePrefix}-${editing}`);
      (trigger ?? heading.current)?.focus();
    });
  }

  function moveItem(index, offset) {
    const ids = items.map(({ id }) => id);
    const destination = index + offset;
    [ids[index], ids[destination]] = [ids[destination], ids[index]];
    return runAction(
      { action: "reorder", payload: ids },
      "Could not move the checklist item.",
    );
  }

  return (
    <section className="task-checklist">
      <h3 ref={heading} tabIndex={-1}>Task Checklist</h3>
      {query.isPending && <p role="status">Loading checklist…</p>}
      {query.isError && (
        <AppAlert tone="danger">
          {errorMessage(query.error, "Could not load the checklist.")}{" "}
          {!readDenied && (
            <AppButton type="button" variant="secondary" disabled={blocked} onClick={() => query.refetch()}>
              Retry
            </AppButton>
          )}
        </AppAlert>
      )}
      {actionError && !deleting && <AppAlert tone="danger">{actionError}</AppAlert>}
      {query.data && !readDenied && (
        <>
          <p role="status">{completed} of {items.length} completed</p>
          {items.length === 0 ? (
            <EmptyState title="No checklist items yet" />
          ) : (
            <ul className="task-checklist__items">
              {items.map((item, index) => (
                <li key={item.id}>
                  <AppCheckbox
                    label={item.title}
                    checked={item.is_done}
                    disabled={!canToggle || blocked}
                    aria-busy={mutation.isPending && mutation.variables?.itemId === item.id || undefined}
                    onChange={(event) => runAction(
                      { action: "update", itemId: item.id, payload: { is_done: event.target.checked } },
                      "Could not update checklist completion.",
                    )}
                  />
                  {canEdit && (
                    editing === item.id ? (
                      <ChecklistTitleForm
                        initialTitle={item.title}
                        disabled={blocked}
                        onCancel={closeRename}
                        onSave={async (title) => {
                          if (title === item.title || await write({
                            action: "update", itemId: item.id, payload: { title },
                          })) closeRename();
                        }}
                      />
                    ) : (
                      <div className="button-group">
                        <AppButton type="button" variant="secondary" disabled={blocked}
                          id={`${renamePrefix}-${item.id}`}
                          aria-label={`Rename ${item.title}`}
                          onClick={() => setEditing(item.id)}>
                          Rename
                        </AppButton>
                        <AppButton type="button" variant="secondary" disabled={blocked}
                          aria-label={`Delete ${item.title}`}
                          onClick={() => {
                            setActionError("");
                            setDeleting(item);
                          }}>
                          Delete
                        </AppButton>
                        <AppButton type="button" variant="secondary"
                          disabled={blocked || query.isError || index === 0}
                          aria-label={`Move ${item.title} up`} onClick={() => moveItem(index, -1)}>
                          Move up
                        </AppButton>
                        <AppButton type="button" variant="secondary"
                          disabled={blocked || query.isError || index === items.length - 1}
                          aria-label={`Move ${item.title} down`} onClick={() => moveItem(index, 1)}>
                          Move down
                        </AppButton>
                      </div>
                    )
                  )}
                </li>
              ))}
            </ul>
          )}
          {canEdit && (
            <ChecklistTitleForm
              disabled={blocked}
              onSave={(title) => write({ action: "create", payload: { title } })}
            />
          )}
        </>
      )}
      {deleting && (
        <ConfirmDialog
          open
          title="Delete checklist item"
          message={
            <>
              Delete “{deleting.title}”?
              {actionError && <span className="task-checklist__delete-error" role="alert">{actionError}</span>}
            </>
          }
          busy={mutation.isPending}
          confirmLabel="Delete"
          onClose={() => {
            if (submitting.current) return;
            setDeleting(null);
            setActionError("");
          }}
          onConfirm={async () => {
            if (await runAction({ action: "delete", itemId: deleting.id }, "Could not delete the checklist item.")) {
              setDeleting(null);
              focusHeading();
            }
          }}
        />
      )}
    </section>
  );
}

function ChecklistTitleForm({ initialTitle = "", disabled, onSave, onCancel }) {
  const inputId = useId();
  const { register, handleSubmit, reset, setError, setFocus, formState } = useForm({
    resolver: zodResolver(taskChecklistSchema),
    defaultValues: { title: initialTitle },
  });
  const editing = Boolean(onCancel);
  useEffect(() => {
    if (editing) setFocus("title");
  }, [editing, setFocus]);
  const { errors, isSubmitting } = formState;
  const submit = handleSubmit(async ({ title }) => {
    try {
      if (await onSave(title) && !onCancel) reset();
    } catch (error) {
      applyServerErrors(error, setError);
      if (!error.fieldErrors?.title) {
        setError("root", { message: errorMessage(error, "Could not save the checklist item.") });
      }
    }
  });
  return (
    <form className="task-checklist__form" onSubmit={submit} noValidate>
      {errors.root && <AppAlert tone="danger">{errors.root.message}</AppAlert>}
      <AppInput
        {...register("title")}
        id={inputId}
        label={onCancel ? "Rename checklist item" : "New checklist item"}
        error={errors.title?.message}
        readOnly={isSubmitting}
        required
      />
      <div className="button-group">
        <AppButton type="submit" disabled={disabled} busy={isSubmitting}>
          {onCancel ? "Save" : "Add item"}
        </AppButton>
        {onCancel && (
          <AppButton type="button" variant="secondary" disabled={isSubmitting} onClick={onCancel}>
            Cancel
          </AppButton>
        )}
      </div>
    </form>
  );
}
