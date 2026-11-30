import {
  useIsMutating,
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import {
  createTaskChecklistItem,
  deleteTaskChecklistItem,
  listTaskChecklist,
  reorderTaskChecklist,
  updateTaskChecklistItem,
} from "../api/tasksApi";

export function useTaskChecklist(taskId) {
  const { user, can } = useAuth();
  const companyId = user?.company?.id;
  const userId = user?.id;
  const queryKey = [
    "tasks",
    companyId,
    userId,
    "drawer",
    String(taskId),
    "checklist",
  ];
  const client = useQueryClient();
  const saving = useIsMutating({ mutationKey: queryKey, exact: true }) > 0;
  const query = useQuery({
    queryKey,
    queryFn: ({ signal }) => listTaskChecklist(taskId, signal),
    enabled: Boolean(taskId && companyId && userId && can("tasks.view")),
    retry: false,
    networkMode: "always",
  });
  const mutation = useMutation({
    mutationKey: queryKey,
    mutationFn: ({ action, itemId, payload }) => {
      switch (action) {
        case "create":
          return createTaskChecklistItem(taskId, payload);
        case "update":
          return updateTaskChecklistItem(taskId, itemId, payload);
        case "delete":
          return deleteTaskChecklistItem(taskId, itemId);
        case "reorder":
          return reorderTaskChecklist(taskId, payload);
        default:
          throw new Error("Unsupported checklist action.");
      }
    },
    retry: false,
    networkMode: "always",
    onMutate: () => client.cancelQueries({ queryKey, exact: true }),
    onSuccess: (result, { action, itemId }) => {
      client.setQueryData(queryKey, (items) => {
        if (!items) return undefined;
        if (action === "reorder") return result;
        if (action === "create")
          return [...items.filter(({ id }) => id !== result.id), result];
        if (action === "delete") return items.filter(({ id }) => id !== itemId);
        return items.map((item) => (item.id === itemId ? result : item));
      });
    },
    onSettled: (_, error, { action }) => {
      if (
        !error ||
        error.status === 404 ||
        (action === "reorder" && error.status === 422)
      ) {
        return client.invalidateQueries({ queryKey, exact: true });
      }
    },
  });

  return { query, mutation, saving };
}
