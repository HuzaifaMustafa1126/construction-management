/* eslint-disable react/prop-types */
import { useId, useState } from "react";
import {
  AppBadge,
  AppButton,
  AppModal,
} from "../../../components/ui/AppUI";
import { AppAlert, TabNavigation } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import {
  useProject,
  useProjectTeam,
} from "../../projects/hooks/useProjects";
import {
  useProjectMilestone,
  useProjectPhases,
} from "../../projects/hooks/useProjectSchedule";
import { useTaskDetail } from "../hooks/useTasks";
import { taskPriorities, taskStatuses } from "../taskLabels";
import TaskChecklistPanel from "./TaskChecklistPanel";
import TaskCommentsPanel from "./TaskCommentsPanel";
import TaskAttachmentsPanel from "./TaskAttachmentsPanel";
import TaskActivityPanel from "./TaskActivityPanel";
import "./taskDetailDrawer.css";

const unavailable = "—";
const sections = ["Overview", "Checklist", "Comments", "Attachments", "Activity"];
const timestampFormatter = new Intl.DateTimeFormat(undefined, {
  dateStyle: "medium",
  timeStyle: "short",
});
const errorMessages = {
  unauthenticated: "Your session has expired.",
  forbidden: "You do not have permission to view this task.",
  "not-found": "This task was removed or is no longer accessible.",
  network: "Could not connect to the server.",
};

export default function TaskDetailDrawer({ taskId, projectId, projectName, onClose }) {
  const [section, setSection] = useState("Overview");
  const [commentPage, setCommentPage] = useState(1);
  const [attachmentPage, setAttachmentPage] = useState(1);
  const [activityPage, setActivityPage] = useState(1);
  const tabId = useId();
  const query = useTaskDetail(taskId);
  const task = query.isSuccess && query.isFetchedAfterMount ? query.data : null;
  const matches =
    task && String(task.id) === String(taskId) &&
    String(task.project_id) === String(projectId);
  const errorKind = query.error?.kind;

  return (
    <AppModal
      open
      title={matches ? task.title : "Task details"}
      onClose={onClose}
      className="task-detail-drawer"
    >
      {matches && (
        <div className="task-detail-drawer__badges">
          {taskBadge(taskStatuses, task.status, "Unknown status")}
          {taskBadge(taskPriorities, task.priority, "Unknown priority")}
        </div>
      )}
      {matches && (
        <div className="task-detail-drawer__tabs">
          <TabNavigation
            items={sections}
            active={section}
            onChange={setSection}
            idPrefix={tabId}
            label="Task details sections"
          />
        </div>
      )}
      <div
        className="task-detail-drawer__scroll"
        role="region"
        aria-label={matches ? `Task ${section.toLowerCase()}` : "Task details"}
        tabIndex={0}
      >
        {query.isError ? (
          <AppAlert tone="danger">
            {errorMessages[errorKind] ?? "Could not load task details."}{" "}
            {!["unauthenticated", "forbidden", "not-found"].includes(errorKind) && (
              <AppButton
                variant="secondary"
                type="button"
                disabled={query.isFetching}
                onClick={() => query.refetch()}
              >
                Retry
              </AppButton>
            )}
          </AppAlert>
        ) : matches ? (
          sections.map((name) => (
            <div
              key={name}
              id={`${tabId}-panel-${name}`}
              aria-labelledby={`${tabId}-tab-${name}`}
              role="tabpanel"
              hidden={section !== name}
            >
              {section === name && name === "Overview" && (
                <TaskOverview task={task} projectName={projectName} />
              )}
              {section === name && name === "Checklist" && (
                <TaskChecklistPanel key={task.id} taskId={task.id} />
              )}
              {section === name && name === "Comments" && (
                <TaskCommentsPanel
                  key={task.id}
                  taskId={task.id}
                  projectId={task.project_id}
                  page={commentPage}
                  setPage={setCommentPage}
                />
              )}
              {section === name && name === "Attachments" && (
                <TaskAttachmentsPanel
                  key={task.id}
                  taskId={task.id}
                  projectId={task.project_id}
                  page={attachmentPage}
                  setPage={setAttachmentPage}
                />
              )}
              {section === name && name === "Activity" && (
                <TaskActivityPanel
                  key={task.id}
                  taskId={task.id}
                  page={activityPage}
                  setPage={setActivityPage}
                />
              )}
            </div>
          ))
        ) : task ? (
          <AppAlert tone="danger">{errorMessages["not-found"]}</AppAlert>
        ) : (
          <p role="status">Loading task details…</p>
        )}
      </div>
    </AppModal>
  );
}

function TaskOverview({ task, projectName }) {
  const { can } = useAuth();
  const lookupId = can("projects.view") ? task.project_id : undefined;
  const project = useProject(!projectName ? lookupId : undefined);
  const phases = useProjectPhases(task.phase_id != null ? lookupId : undefined);
  const milestone = useProjectMilestone(lookupId, task.milestone_id);
  const team = useProjectTeam(lookupId, task.assigned_to != null || task.created_by != null);
  const phase = phases.isSuccess
    ? phases.data.find(({ id }) => String(id) === String(task.phase_id))
    : undefined;
  const userName = (id) =>
    (team.isSuccess && team.data.find((member) => String(member.id) === String(id))?.name) ||
    `User #${id}`;

  return (
    <>
      <h3>Overview</h3>
      <section>
        <h4>Description</h4>
        <p className="task-detail-drawer__description">{task.description || "No description"}</p>
        <dl>
          <Detail label="Progress">{task.progress_percentage == null ? unavailable : `${task.progress_percentage}%`}</Detail>
        </dl>
      </section>
      <section>
        <h4>Relationships</h4>
        <dl>
          <Detail label="Project">{projectName || (project.isSuccess && project.data.name) || `Project #${task.project_id}`}</Detail>
          <Detail label="Phase">{task.phase_id == null ? "No Phase" : phase?.name || `Phase #${task.phase_id}`}</Detail>
          <Detail label="Milestone">
            {task.milestone_id == null
              ? "No Milestone"
              : (milestone.isSuccess && milestone.data.name) || `Milestone #${task.milestone_id}`}
          </Detail>
          <Detail label="Assigned to">{task.assigned_to == null ? "Unassigned" : userName(task.assigned_to)}</Detail>
          <Detail label="Created by">{task.created_by == null ? unavailable : userName(task.created_by)}</Detail>
        </dl>
      </section>
      <section>
        <h4>Scheduling</h4>
        <dl>
          <Detail label="Start date"><TaskDate value={task.start_date} dateOnly /></Detail>
          <Detail label="Due date"><TaskDate value={task.due_date} dateOnly /></Detail>
          <Detail label="Completion date"><TaskDate value={task.completed_at} /></Detail>
        </dl>
      </section>
      <section>
        <h4>Hours</h4>
        <dl>
          <Detail label="Estimated hours">{task.estimated_hours ?? unavailable}</Detail>
          <Detail label="Actual hours">{task.actual_hours ?? unavailable}</Detail>
        </dl>
      </section>
      <section>
        <h4>Additional information</h4>
        <dl>
          <Detail label="Created"><TaskDate value={task.created_at} /></Detail>
          <Detail label="Last updated"><TaskDate value={task.updated_at} /></Detail>
        </dl>
      </section>
    </>
  );
}

function Detail({ label, children }) {
  return <div><dt>{label}</dt><dd>{children}</dd></div>;
}

function TaskDate({ value, dateOnly = false }) {
  if (!value) return unavailable;
  return <time dateTime={value}>{dateOnly ? value : timestampFormatter.format(new Date(value))}</time>;
}

function taskBadge(labels, value, fallback) {
  const [label, tone] = labels[value] ?? [fallback, "neutral"];
  return <AppBadge tone={tone}>{label}</AppBadge>;
}
