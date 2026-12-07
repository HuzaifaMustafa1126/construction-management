/* eslint-disable react/prop-types */
import { useRef, useState } from "react";
import { createPortal } from "react-dom";
import {
  DndContext,
  DragOverlay,
  KeyboardSensor,
  MouseSensor,
  TouchSensor,
  pointerWithin,
  rectIntersection,
  useSensor,
  useSensors,
} from "@dnd-kit/core";
import { useProjectTeam } from "../../projects/hooks/useProjects";
import { AppAlert } from "../../../components/ui/Controls";
import { usePendingTaskStatuses, useUpdateTaskStatus } from "../hooks/useTasks";
import { taskStatuses } from "../taskLabels";
import KanbanColumn from "./KanbanColumn";
import "./tasksKanban.css";

const columns = [
  ["todo", "To Do"],
  ["in_progress", "In Progress"],
  ["blocked", "Blocked"],
  ["completed", "Completed"],
];

const columnId = (status) => `status:${status}`;

function keyboardCoordinates(event, { currentCoordinates, context }) {
  if (event.code.startsWith("Arrow")) event.preventDefault();
  if (event.code !== "ArrowLeft" && event.code !== "ArrowRight") return;
  const { active, over, collisionRect, droppableRects } = context;
  const currentId = over?.id ?? columnId(active?.data.current?.status);
  const index = columns.findIndex(([status]) => columnId(status) === currentId);
  const next = columns[index + (event.code === "ArrowLeft" ? -1 : 1)];
  const target = next && droppableRects.get(columnId(next[0]));
  if (!target || !collisionRect) return;
  return {
    x:
      currentCoordinates.x +
      target.left -
      collisionRect.left +
      (target.width - collisionRect.width) / 2,
    y:
      currentCoordinates.y +
      target.top -
      collisionRect.top -
      Math.max(0, (collisionRect.height - target.height) / 2),
  };
}

const statusLabel = (over) => taskStatuses[over?.data.current?.status]?.[0];
const accessibility = {
  screenReaderInstructions: {
    draggable:
      "Press Space or Enter to pick up a task. Use Left and Right to choose a column. Press Space or Enter to submit the move. Escape or Tab cancels the move.",
  },
  announcements: {
    onDragStart: ({ active }) => `Picked up ${active.data.current?.title}.`,
    onDragOver: ({ active, over }) => {
      const label = statusLabel(over);
      if (!label)
        return "Outside the status columns. Choose a status column to move the task.";
      return over.data.current.status === active.data.current?.status
        ? `${label}, current status.`
        : `Move to ${label}.`;
    },
    onDragEnd: () => "",
    onDragCancel: () => "Move cancelled.",
  },
};

function moveError(error) {
  if (error.kind === "network") {
    return "Could not confirm the status change. Check the refreshed board before retrying.";
  }
  if (error.status === 422) {
    return (
      Object.values(error.fieldErrors ?? {}).flat()[0] ??
      error.message ??
      "The status change was rejected."
    );
  }
  return (
    {
      401: "Your session has expired.",
      403: "You do not have permission to move this task.",
      404: "This task is no longer available.",
    }[error.status] ?? "Could not change task status. Try again."
  );
}

export default function TasksKanbanBoard({
  projectId,
  selected,
  canLookup,
  canDrag,
  filters,
  debouncing,
  renderActions,
  pages,
  onPageChange,
}) {
  const [activeTask, setActiveTask] = useState(null);
  const gesture = useRef(null);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const pendingTasks = usePendingTaskStatuses();
  const { submitStatus } = useUpdateTaskStatus();
  const [dragContextKey, setDragContextKey] = useState(0);
  const board = useRef(null);
  const sensors = useSensors(
    useSensor(MouseSensor, { activationConstraint: { distance: 6 } }),
    useSensor(TouchSensor, {
      activationConstraint: { delay: 225, tolerance: 6 },
    }),
    useSensor(KeyboardSensor, {
      coordinateGetter: keyboardCoordinates,
      keyboardCodes: {
        start: ["Space", "Enter"],
        end: ["Space", "Enter"],
        cancel: ["Escape", "Tab"],
      },
      scrollBehavior: "auto",
    }),
  );
  const lookupId = canLookup ? projectId || selected?.value : undefined;
  const team = useProjectTeam(lookupId);
  const assigneeNames = new Map(
    (team.isSuccess ? team.data : []).map(({ id, name }) => [String(id), name]),
  );
  const filtered = Boolean(
    filters.search ||
    selected ||
    filters.priority ||
    filters.date_from ||
    filters.date_to,
  );

  function changePage(status, page) {
    if (activeTask && page !== (pages[status] ?? 1)) {
      gesture.current = null;
      setActiveTask(null);
      setDragContextKey((key) => key + 1);
      setNotice("Move cancelled.");
    }
    onPageChange(status, page);
  }

  function handleFor(taskId) {
    return Array.from(
      board.current?.querySelectorAll("[data-kanban-task-id]") ?? [],
    ).find((element) => element.dataset.kanbanTaskId === String(taskId));
  }

  function restoreFocus(task, status, origin) {
    requestAnimationFrame(() => {
      const region = board.current;
      if (!region || ![origin, document.body].includes(document.activeElement))
        return;
      const handle = handleFor(task.id);
      const column = Array.from(
        region.querySelectorAll("[data-kanban-status]"),
      ).find((element) => element.dataset.kanbanStatus === status);
      (column?.contains(handle) && !handle.disabled
        ? handle
        : column?.querySelector("h3")
      )?.focus();
    });
  }

  async function finishDrag({ active, over }) {
    const task = gesture.current;
    gesture.current = null;
    if (!board.current) return;
    setActiveTask(null);
    const status = over?.data.current?.status;
    if (!task || !canDrag || debouncing) return;
    const origin = handleFor(task.id);
    if (
      !task.id ||
      !task.projectId ||
      active.data.current?.id !== task.id ||
      active.data.current?.projectId !== task.projectId ||
      active.data.current?.status !== task.status ||
      origin?.closest("[data-kanban-status]")?.dataset.kanbanStatus !==
        task.status ||
      (projectId && String(task.projectId) !== String(projectId))
    ) {
      setNotice("Move cancelled.");
      return;
    }
    if (
      !Object.hasOwn(taskStatuses, status) ||
      over.id !== columnId(status) ||
      over.disabled
    ) {
      setNotice("Move cancelled.");
      return;
    }
    if (status === task.status) {
      setNotice("Task status unchanged.");
      return;
    }

    const label = taskStatuses[status][0];
    const shouldRestoreFocus = origin === document.activeElement;
    const request = submitStatus({
      taskId: task.id,
      projectId: task.projectId,
      payload: { status },
    });
    if (!request) {
      setNotice("A status change is already being saved for this task.");
      return;
    }
    setError("");
    setNotice(`Saving status change to ${label}.`);
    try {
      await request;
      if (!board.current) return;
      setNotice(`${task.title} moved to ${label}.`);
      if (shouldRestoreFocus) restoreFocus(task, status, origin);
    } catch (failure) {
      if (!board.current) return;
      setNotice("");
      setError(
        `Unable to move ${task.title} to ${label}. ${moveError(failure)}`,
      );
      if (shouldRestoreFocus) restoreFocus(task, task.status, origin);
    }
  }

  return (
    <>
      {error && <AppAlert tone="danger">{error}</AppAlert>}
      <p className="sr-only" role="status">
        {notice}
      </p>
      <div
        ref={board}
        className="tasks-kanban"
        role="region"
        aria-label="Tasks Kanban board"
        tabIndex={0}
        onKeyDownCapture={(event) => {
          if (
            gesture.current &&
            event.repeat &&
            ["Space", "Enter"].includes(event.code)
          ) {
            event.preventDefault();
            event.stopPropagation();
          }
        }}
      >
        <DndContext
          key={dragContextKey}
          sensors={sensors}
          accessibility={accessibility}
          collisionDetection={(args) => {
            const pointer = args.pointerCoordinates;
            if (!pointer) return rectIntersection(args);
            const region = board.current;
            if (!region) return [];
            // Column rectangles can extend beyond the board's visible scrollport.
            const { left, top } = region.getBoundingClientRect();
            if (
              pointer.x < left ||
              pointer.x >= left + region.clientWidth ||
              pointer.y < top ||
              pointer.y >= top + region.clientHeight
            )
              return [];
            return pointerWithin(args);
          }}
          autoScroll={{ canScroll: (element) => element === board.current }}
          onDragStart={({ active }) => {
            gesture.current = active.data.current;
            setNotice("");
            setActiveTask(gesture.current);
          }}
          onDragEnd={finishDrag}
          onDragCancel={() => {
            const task = gesture.current;
            gesture.current = null;
            setActiveTask(null);
            const origin = task && handleFor(task.id);
            if (origin && document.activeElement === document.body) {
              origin.focus({ preventScroll: true });
            }
          }}
        >
          {columns.map(([status, title]) => (
            <KanbanColumn
              key={status}
              status={status}
              title={title}
              dropId={columnId(status)}
              canDrag={canDrag && !debouncing}
              sourceStatus={activeTask?.status}
              pendingTasks={pendingTasks}
              projectId={projectId}
              selected={selected}
              lookupId={lookupId}
              assigneeNames={assigneeNames}
              filters={filters}
              filtered={filtered}
              debouncing={debouncing}
              renderActions={renderActions}
              page={pages[status] ?? 1}
              onPageChange={changePage}
            />
          ))}
          {createPortal(
            <DragOverlay
              dropAnimation={null}
              className="tasks-kanban-drag-overlay"
            >
              {activeTask && (
                <div className="tasks-kanban-card" aria-hidden="true">
                  <strong>{activeTask.title}</strong>
                  <span>{taskStatuses[activeTask.status]?.[0]}</span>
                </div>
              )}
            </DragOverlay>,
            document.body,
          )}
        </DndContext>
      </div>
    </>
  );
}
