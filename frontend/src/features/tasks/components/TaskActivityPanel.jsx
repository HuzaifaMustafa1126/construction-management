/* eslint-disable react/prop-types */
import { useEffect, useRef } from "react";
import { AppBadge, AppButton, EmptyState } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useTaskActivity } from "../hooks/useTaskActivity";
import { taskPriorities, taskStatuses } from "../taskLabels";

const eventLabels = new Map([
  ["task.created", "Task created"],
  ["task.updated", "Task updated"],
  ["task.status_changed", "Status changed"],
  ["task.assigned", "Task assigned"],
  ["task.reassigned", "Task reassigned"],
  ["task.unassigned", "Task unassigned"],
  ["task.progress_changed", "Progress changed"],
  ["task.priority_changed", "Priority changed"],
  ["task.schedule_changed", "Schedule changed"],
  ["task.deleted", "Task deleted"],
]);
const timestamp = new Intl.DateTimeFormat(undefined, {
  dateStyle: "medium",
  timeStyle: "short",
});
const civilDate = new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeZone: "UTC" });
const number = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 });
const accessErrors = {
  401: "Your session has expired.",
  403: "You do not have permission to view this activity.",
  404: "The task is no longer available.",
};

function formatDateOnly(value) {
  if (typeof value !== "string" || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
  const date = new Date(`${value}T00:00:00Z`);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value
    ? civilDate.format(date)
    : null;
}

function formatNumber(value, suffix = "") {
  const numeric = typeof value === "number" ||
    (typeof value === "string" && /^\d+(\.\d+)?$/.test(value));
  return numeric && Number.isFinite(Number(value))
    ? `${number.format(Number(value))}${suffix}`
    : null;
}

const fields = [
  ["status", "Status", (value) => typeof value === "string" && Object.hasOwn(taskStatuses, value) ? taskStatuses[value][0] : null],
  ["priority", "Priority", (value) => typeof value === "string" && Object.hasOwn(taskPriorities, value) ? taskPriorities[value][0] : null],
  ["start_date", "Start date", formatDateOnly],
  ["due_date", "Due date", formatDateOnly],
  ["progress_percentage", "Progress", (value) => formatNumber(value, "%")],
  ["estimated_hours", "Estimated hours", formatNumber],
  ["actual_hours", "Actual hours", formatNumber],
];

function ActivityChanges({ entry }) {
  if (entry.event === "task.created" || !Array.isArray(entry.changed_fields)) return null;
  const changes = fields.flatMap(([key, label, format]) => {
    if (!entry.changed_fields.includes(key)) return [];
    const before = format(entry.old_values?.[key]);
    const after = format(entry.new_values?.[key]);
    return before === after ? [] : [{ key, label, before, after }];
  });
  if (!changes.length) return null;
  return (
    <dl className="task-activity__changes">
      {changes.map(({ key, label, before, after }) => (
        <div key={key}>
          <dt>{label}</dt>
          <dd>{before ?? "Not set"} <span aria-label="changed to" role="img">→</span> {after ?? "Not set"}</dd>
        </div>
      ))}
    </dl>
  );
}

function ActivityEntry({ entry }) {
  const label = eventLabels.get(entry.event) ?? "Task activity";
  const description = entry.description?.trim() || label;
  const actor = entry.actor_name?.trim() || (entry.actor_id == null ? "System" : `User #${entry.actor_id}`);
  const date = typeof entry.created_at === "string" ? new Date(entry.created_at) : null;
  const validDate = date && Number.isFinite(date.getTime());
  return (
    <li>
      <h4>{description}</h4>
      <div className="task-activity__meta">
        {!eventLabels.has(entry.event) && description !== label && <AppBadge>{label}</AppBadge>}
        <span>Performed by {actor}</span>
        {validDate ? (
          <time dateTime={entry.created_at} title={date.toISOString()}>{timestamp.format(date)}</time>
        ) : <span>Time unavailable</span>}
      </div>
      <ActivityChanges entry={entry} />
    </li>
  );
}

export default function TaskActivityPanel({ taskId, page, setPage }) {
  const query = useTaskActivity(taskId, page);
  const heading = useRef(null);
  const denial = accessErrors[query.error?.status];
  const meta = denial ? undefined : query.data?.meta;
  const lastPage = meta?.last_page;
  const outOfRange = page > lastPage;
  const recoverPage = outOfRange && query.isSuccess && query.isFetchedAfterMount &&
    query.fetchStatus === "idle" && !query.isStale && !query.isPlaceholderData;

  useEffect(() => {
    if (recoverPage) setPage(lastPage);
  }, [recoverPage, lastPage, setPage]);

  function navigate(nextPage) {
    heading.current?.focus();
    setPage(nextPage);
  }

  return (
    <section className="task-activity">
      <h3 ref={heading} tabIndex={-1}>Activity</h3>
      {(query.isPending || recoverPage) && <p role="status">Loading activity…</p>}
      {query.isError && (
        <AppAlert tone="danger">
          {denial || (query.error?.kind === "network"
            ? "Could not connect to the server."
            : "Could not load this page of activity.")}{" "}
          {!denial && (
            <AppButton type="button" variant="secondary" disabled={query.isFetching}
              onClick={() => query.refetch()}>Retry</AppButton>
          )}
        </AppAlert>
      )}
      {meta && !outOfRange && (
        query.data.data.length ? (
          <ol className="task-activity__timeline" role="list">
            {query.data.data.map((entry) => <ActivityEntry key={entry.id} entry={entry} />)}
          </ol>
        ) : !query.isError && <EmptyState title="No activity recorded yet" />
      )}
      {!denial && page > 1 && !meta && query.isError && (
        <AppButton type="button" variant="secondary" onClick={() => navigate(page - 1)}>Previous page</AppButton>
      )}
      {meta && (meta.total > 0 || page > 1) && (
        <nav className="table-pagination" aria-label="Activity pagination">
          <span aria-live="polite">
            {outOfRange
              ? `Page ${page} is unavailable`
              : `Page ${meta.current_page} of ${lastPage} · ${meta.total} ${meta.total === 1 ? "event" : "events"}`}
          </span>
          <div className="button-group">
            <AppButton type="button" variant="secondary" disabled={page <= 1 || query.isFetching}
              onClick={() => navigate(page - 1)}>Previous page</AppButton>
            <AppButton type="button" variant="secondary" disabled={page >= lastPage || query.isFetching}
              onClick={() => navigate(page + 1)}>Next page</AppButton>
          </div>
        </nav>
      )}
    </section>
  );
}
