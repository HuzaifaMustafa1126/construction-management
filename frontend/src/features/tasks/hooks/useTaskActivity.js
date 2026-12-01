import { useQuery } from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import { listTaskActivity } from "../api/tasksApi";

const perPage = 15;

export function taskDrawerKey(user, taskId) {
  return [
    "tasks",
    user?.company?.id,
    user?.id,
    "drawer",
    String(taskId),
  ];
}

export function taskActivityKey(user, taskId) {
  return [...taskDrawerKey(user, taskId), "activity"];
}

export function useTaskActivity(taskId, page) {
  const { user, can } = useAuth();
  return useQuery({
    queryKey: [...taskActivityKey(user, taskId), page, perPage],
    queryFn: ({ signal }) =>
      listTaskActivity(taskId, { page, per_page: perPage }, signal),
    enabled: Boolean(
      taskId && user?.company?.id && user?.id && can("tasks.view"),
    ),
    staleTime: 30_000,
    refetchOnMount: "always",
    retry: false,
    networkMode: "always",
  });
}
