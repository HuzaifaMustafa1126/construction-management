import { useMutation, useMutationState, useQuery, useQueryClient } from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import {
  createTask,
  deleteTask,
  getTask,
  listTasks,
  updateTask,
  updateTaskStatus,
} from "../api/tasksApi";
import { useProjectKeys } from "../../projects/hooks/useProjects";
import { taskActivityKey, taskDrawerKey } from "./useTaskActivity";

export function useTasks(projectId, filters, enabled) {
  const { user, can } = useAuth();
  const params = {
    page: filters.page,
    per_page: 15,
    sort: filters.sort,
    direction: filters.direction,
  };
  for (const field of [
    "search",
    "status",
    "priority",
    "date_from",
    "date_to",
  ]) {
    if (filters[field]) params[field] = filters[field];
  }
  if (!projectId && filters.project_id) params.project_id = filters.project_id;

  return useQuery({
    queryKey: [
      "tasks",
      user?.company?.id,
      user?.id,
      "list",
      projectId ? ["project", String(projectId)] : ["global"],
      params,
    ],
    queryFn: ({ signal }) => listTasks(projectId, params, signal),
    enabled: Boolean(
      enabled && user?.company?.id && user?.id && can("tasks.view"),
    ),
    networkMode: "always",
    retry: false,
  });
}

const detailKey = (user, taskId) => [
  "tasks",
  user?.company?.id,
  user?.id,
  "detail",
  String(taskId),
];

export function useTaskDetail(taskId) {
  const { user, can } = useAuth();
  return useQuery({
    queryKey: detailKey(user, taskId),
    queryFn: ({ signal }) => getTask(taskId, signal),
    enabled: Boolean(
      taskId && user?.company?.id && user?.id && can("tasks.view"),
    ),
    refetchOnMount: "always",
    refetchOnWindowFocus: false,
    refetchOnReconnect: false,
    networkMode: "always",
    retry: false,
  });
}

const taskStatusKey = (user) => ["tasks", user?.company?.id, user?.id, "status"];

export function usePendingTaskStatuses() {
  const { user } = useAuth();
  return useMutationState({
    filters: { mutationKey: taskStatusKey(user), exact: true, status: "pending" },
    select: (mutation) => String(mutation.state.variables.taskId),
  });
}

function useTaskMutation(mutationFn, { remove = false, statusChange = false } = {}) {
  const { user } = useAuth();
  const client = useQueryClient();
  const projects = useProjectKeys();
  function refresh(task, { projectId, taskId, payload }) {
    const id = String(projectId);
    const tasks = ["tasks", user.company.id, user.id, "list"];
    const dashboard = [
      "dashboard",
      user.company.id,
      user.id,
      "progress-preview",
    ];
    const keys = [
      [...tasks, ["global"]],
      [...tasks, ["project", id]],
    ];
    if (taskId) {
      const queryKey = detailKey(user, taskId);
      if (remove) {
        client.removeQueries({ queryKey, exact: true });
        client.removeQueries({ queryKey: taskDrawerKey(user, taskId) });
      } else keys.push(queryKey);
    }
    const affectedTaskId = taskId ?? task?.id;
    if (affectedTaskId && !remove) {
      keys.push(taskActivityKey(user, affectedTaskId));
    }
    if (
      !taskId ||
      remove ||
      ["phase_id", "status", "progress_percentage"].some((key) =>
        Object.hasOwn(payload, key),
      )
    ) {
      keys.push(
        projects.detail(id),
        [...projects.root, "phases", id],
        [...projects.root, "list"],
        [...projects.root, "dashboard-active", id],
        [...projects.root, "dashboard-active", "all"],
        [...dashboard, id],
        [...dashboard, "all"],
      );
    }
    return Promise.all(keys.map((queryKey) => client.invalidateQueries({ queryKey })));
  }
  return useMutation({
    mutationFn,
    mutationKey: statusChange ? taskStatusKey(user) : undefined,
    networkMode: "always",
    retry: false,
    onSuccess: (task, variables) => {
      const refreshed = refresh(task, variables);
      if (statusChange) return refreshed;
    },
    onError: (error, variables) => {
      if (!statusChange || (error.status !== 404 && error.kind !== "network")) return;
      return refresh(undefined, variables);
    },
  });
}

export function useCreateTask() {
  return useTaskMutation(({ projectId, payload }) =>
    createTask(projectId, payload),
  );
}

export function useUpdateTask() {
  return useTaskMutation(({ taskId, payload }) => updateTask(taskId, payload));
}

export function useUpdateTaskStatus() {
  const { user } = useAuth();
  const client = useQueryClient();
  const mutation = useTaskMutation(
    ({ taskId, payload }) => updateTaskStatus(taskId, payload.status),
    { statusChange: true },
  );
  function submitStatus(variables) {
    if (client.isMutating({
      mutationKey: taskStatusKey(user),
      exact: true,
      predicate: ({ state }) => String(state.variables?.taskId) === String(variables.taskId),
    })) return;
    return mutation.mutateAsync(variables);
  }
  return { submitStatus, isPending: mutation.isPending };
}

export function useDeleteTask() {
  return useTaskMutation(({ taskId }) => deleteTask(taskId), { remove: true });
}
