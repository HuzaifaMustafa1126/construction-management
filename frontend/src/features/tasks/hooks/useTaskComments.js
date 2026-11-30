import {
  useIsMutating,
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import {
  createTaskComment,
  deleteTaskComment,
  listTaskComments,
  updateTaskComment,
} from "../api/tasksApi";

const perPage = 15;

export function useTaskComments(taskId, page) {
  const { user, can } = useAuth();
  const companyId = user?.company?.id;
  const userId = user?.id;
  const prefix = [
    "tasks",
    companyId,
    userId,
    "drawer",
    String(taskId),
    "comments",
  ];
  const client = useQueryClient();
  const saving = useIsMutating({ mutationKey: prefix, exact: true }) > 0;
  const query = useQuery({
    queryKey: [...prefix, page, perPage],
    queryFn: ({ signal }) =>
      listTaskComments(taskId, { page, per_page: perPage }, signal),
    enabled: Boolean(taskId && companyId && userId && can("tasks.view")),
    staleTime: 30_000,
    refetchOnMount: "always",
    retry: false,
    networkMode: "always",
  });
  const mutation = useMutation({
    mutationKey: prefix,
    mutationFn: ({ action, id, comment }) => {
      if (action === "delete") return deleteTaskComment(taskId, id);
      if (action === "edit") return updateTaskComment(taskId, id, { comment });
      return createTaskComment(taskId, { comment });
    },
    onMutate: () => client.cancelQueries({ queryKey: prefix }),
    onSuccess: (result, { action, id }) => {
      if (action !== "create") {
        client.setQueriesData({ queryKey: prefix }, (cached) => {
          if (!cached?.data.some((entry) => entry.id === id)) return cached;
          return {
            ...cached,
            data:
              action === "delete"
                ? cached.data.filter((entry) => entry.id !== id)
                : cached.data.map((entry) =>
                    entry.id === id ? result : entry,
                  ),
          };
        });
      }
    },
    onSettled: (_, error) => {
      if (!error || error.status === 404) {
        return client.invalidateQueries({ queryKey: prefix });
      }
    },
    networkMode: "always",
    retry: false,
  });
  return { query, mutation, saving };
}
