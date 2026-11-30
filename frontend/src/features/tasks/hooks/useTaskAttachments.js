import {
  useIsMutating,
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import {
  deleteTaskAttachment,
  listTaskAttachments,
  uploadTaskAttachment,
} from "../api/tasksApi";

const perPage = 15;

export function useTaskAttachments(taskId, page) {
  const { user, can } = useAuth();
  const companyId = user?.company?.id;
  const userId = user?.id;
  const prefix = [
    "tasks",
    companyId,
    userId,
    "drawer",
    String(taskId),
    "attachments",
  ];
  const client = useQueryClient();
  const saving = useIsMutating({ mutationKey: prefix, exact: true }) > 0;
  const query = useQuery({
    queryKey: [...prefix, page, perPage],
    queryFn: ({ signal }) =>
      listTaskAttachments(taskId, { page, per_page: perPage }, signal),
    enabled: Boolean(taskId && companyId && userId && can("tasks.view")),
    staleTime: 30_000,
    refetchOnMount: "always",
    refetchOnWindowFocus: false,
    retry: false,
    networkMode: "always",
  });
  const mutation = useMutation({
    mutationKey: prefix,
    mutationFn: ({ id, formData, config }) =>
      id == null
        ? uploadTaskAttachment(taskId, formData, config)
        : deleteTaskAttachment(taskId, id),
    onMutate: () => client.cancelQueries({ queryKey: prefix }),
    onSuccess: (_, { id }) => {
      if (id != null) {
        client.setQueriesData({ queryKey: prefix }, (cached) => {
          if (!cached?.data.some((entry) => entry.id === id)) return cached;
          return {
            ...cached,
            data: cached.data.filter((entry) => entry.id !== id),
          };
        });
      }
      return client.invalidateQueries({ queryKey: prefix });
    },
    gcTime: 0,
    networkMode: "always",
    retry: false,
  });
  return { query, mutation, saving };
}
