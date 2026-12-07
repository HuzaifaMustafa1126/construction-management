import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { projectsApi } from "../api/projectsApi";
import { useAuth } from "../../auth/context/AuthContext";

export function useProjectKeys() {
  const { user, permissions } = useAuth();
  return {
    root: ["projects", user?.company?.id, user?.id],
    list: (params) => ["projects", user?.company?.id, user?.id, "list", params],
    archived: (params) => [
      "projects",
      user?.company?.id,
      user?.id,
      "archived",
      params,
    ],
    managers: ["projects", user?.company?.id, user?.id, "managers"],
    detail: (id) => [
      "projects",
      user?.company?.id,
      user?.id,
      "detail",
      String(id),
    ],
    team: (id) => [
      "projects", user?.company?.id, user?.id, "team", String(id),
      [...(user?.roles ?? [])].map((role) => role.name ?? role).sort(),
      [...(permissions ?? [])].sort(),
    ],
  };
}
export function useProjects(params, options = {}) {
  const keys = useProjectKeys();
  const archived = options.archived === true;
  return useQuery({
    queryKey: archived ? keys.archived(params) : keys.list(params),
    queryFn: ({ signal }) =>
      archived ? projectsApi.archived(params) : projectsApi.list(params, signal),
    enabled: options.enabled ?? true,
  });
}
export function useProject(id) {
  const keys = useProjectKeys();
  return useQuery({
    queryKey: keys.detail(id),
    queryFn: () => projectsApi.get(id),
    enabled: !!id,
  });
}
const selectTeamMembers = (response) => response.data;

export function useProjectTeam(id, enabled = true, includeMetadata = false) {
  const keys = useProjectKeys();
  return useQuery({
    queryKey: keys.team(id),
    queryFn: ({ signal }) => projectsApi.team(id, signal),
    select: includeMetadata ? undefined : selectTeamMembers,
    enabled: !!id && enabled,
    retry: false,
  });
}
export function useProjectMutation(action) {
  const client = useQueryClient();
  const keys = useProjectKeys();
  return useMutation({
    mutationFn: action,
    onSuccess: (project) => {
      client.invalidateQueries({ queryKey: keys.root });
      client.invalidateQueries({ queryKey: ["dashboard"] });
      if (project?.id) client.setQueryData(keys.detail(project.id), project);
    },
  });
}
