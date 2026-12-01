/* eslint-disable react/prop-types */
import { useDraggable } from "@dnd-kit/core";
import { AppBadge, AppIcon } from "../../../components/ui/AppUI";
import { taskPriorities } from "../taskLabels";

export default function KanbanTaskCard({
  task,
  canDrag,
  statusPending,
  projectId,
  selected,
  lookupId,
  assigneeNames,
  renderActions,
}) {
  const { attributes, listeners, setNodeRef, setActivatorNodeRef, isDragging } =
    useDraggable({
      id: `task:${task.id}`,
      data: { id: task.id, projectId: task.project_id, status: task.status, title: task.title },
      disabled: !canDrag || statusPending,
    });
  const rowProjectId = String(task.project_id);
  const projectName =
    rowProjectId === selected?.value
      ? selected.label
      : `Project #${rowProjectId}`;
  const assigneeName =
    rowProjectId === String(lookupId) &&
    assigneeNames.get(String(task.assigned_to));
  const assignee =
    task.assigned_to == null
      ? "Unassigned"
      : assigneeName || `User #${task.assigned_to}`;
  const [priority, tone] = taskPriorities[task.priority] ?? [
    "Unknown",
    "neutral",
  ];

  return (
    <article ref={setNodeRef} className="tasks-kanban-card" aria-busy={statusPending || undefined}>
      {canDrag ? (
        <div className="tasks-kanban-card-heading">
          <h4>{task.title}</h4>
          <button
            ref={setActivatorNodeRef}
            type="button"
            className="icon-button tasks-kanban-drag-handle"
            aria-label={`Drag ${task.title}`}
            title={`Drag ${task.title}`}
            data-kanban-task-id={task.id}
            data-dragging={isDragging || undefined}
            {...attributes}
            {...listeners}
            disabled={statusPending}
          >
            <AppIcon name="menu" />
          </button>
        </div>
      ) : (
        <h4>{task.title}</h4>
      )}
      {statusPending && <span className="tasks-kanban-saving">Saving status…</span>}
      {!projectId && <p>{projectName}</p>}
      <div className="tasks-kanban-card-actions">
        <AppBadge tone={tone}>{priority}</AppBadge>
        {(!projectId || String(projectId) === rowProjectId) &&
          renderActions?.(task)}
      </div>
      <dl>
        <div>
          <dt>Assigned to</dt>
          <dd>{assignee}</dd>
        </div>
        <div>
          <dt>Due date</dt>
          <dd>
            {task.due_date ? (
              <time dateTime={task.due_date}>{task.due_date}</time>
            ) : (
              "—"
            )}
          </dd>
        </div>
      </dl>
      <span className="tasks-list-progress">
        <progress
          max={100}
          value={Number(task.progress_percentage)}
          aria-label={`${task.title} progress`}
        />
        <span>{task.progress_percentage}%</span>
      </span>
    </article>
  );
}
