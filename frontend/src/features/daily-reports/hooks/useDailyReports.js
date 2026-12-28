import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useAuth } from "../../auth/context/AuthContext";
import { hasRole } from "../../auth/permissions";
import { dailyReportsApi } from "../api/dailyReportsApi";

export function useDailyReportKeys() {
  const { user } = useAuth();
  const root = ["daily-reports", user?.company?.id, user?.id];
  return {
    root,
    collection: (params) => [...root, "collection", params],
    project: (projectId) => [...root, "project", String(projectId)],
    list: (projectId, params) => [
      ...root,
      "project",
      String(projectId),
      "list",
      params,
    ],
    detail: (projectId, reportId) => [
      ...root,
      "project",
      String(projectId),
      "detail",
      String(reportId),
    ],
    history: (projectId, reportId, params) => [
      ...root,
      "project",
      String(projectId),
      "history",
      String(reportId),
      params,
    ],
  };
}

export function useDailyReports(projectId, params, enabled = true) {
  const keys = useDailyReportKeys();
  return useQuery({
    queryKey: keys.list(projectId, params),
    queryFn: ({ signal }) => dailyReportsApi.list(projectId, params, signal),
    enabled: !!projectId && enabled,
    retry: false,
  });
}

export function useDailyReportMutation(action, workflowScope) {
  const client = useQueryClient();
  const keys = useDailyReportKeys();
  return useMutation({
    mutationFn: action,
    retry: false,
    networkMode: "always",
    onSuccess: (report) => {
      if (workflowScope) {
        const { projectId, reportId } = workflowScope;
        const detail = keys.detail(projectId, reportId);
        if (report?.id) client.setQueryData(detail, report);
        return Promise.all([
          client.invalidateQueries({
            queryKey: keys.collection().slice(0, -1),
          }),
          client.invalidateQueries({
            queryKey: keys.list(projectId).slice(0, -1),
          }),
          client.invalidateQueries({ queryKey: detail, exact: true }),
          client.invalidateQueries({
            queryKey: keys.history(projectId, reportId).slice(0, -1),
          }),
          client.invalidateQueries({
            queryKey: [
              "site-photos",
              ...keys.root.slice(1),
              "project",
              String(projectId),
              "report",
              String(reportId),
            ],
            exact: true,
          }),
        ]);
      }
      client.invalidateQueries({ queryKey: keys.root });
      client.invalidateQueries({
        queryKey: ["site-photos", ...keys.root.slice(1)],
      });
      client.invalidateQueries({
        queryKey: ["projects", ...keys.root.slice(1)],
      });
      client.invalidateQueries({
        queryKey: ["dashboard", ...keys.root.slice(1)],
      });
      if (report?.id && report?.project?.id)
        client.setQueryData(keys.detail(report.project.id, report.id), report);
    },
  });
}

export function useDailyReportCollection(
  params,
  enabled = true,
  { retainPage = false } = {},
) {
  const keys = useDailyReportKeys();
  return useQuery({
    queryKey: keys.collection(params),
    queryFn: ({ signal }) => dailyReportsApi.collection(params, signal),
    placeholderData:
      retainPage && enabled
        ? (previous, query) =>
            keys.root.every((part, index) => query?.queryKey[index] === part)
              ? previous
              : undefined
        : undefined,
    enabled,
    retry: false,
  });
}

export function useDailyReportHistory(
  projectId,
  reportId,
  params,
  enabled = true,
) {
  const keys = useDailyReportKeys();
  const { user, can } = useAuth();
  return useQuery({
    queryKey: keys.history(projectId, reportId, params),
    queryFn: ({ signal }) =>
      dailyReportsApi.history(projectId, reportId, params, signal),
    enabled:
      enabled &&
      !!projectId &&
      !!reportId &&
      !hasRole(user, "client") &&
      can("daily_reports.view"),
    retry: false,
  });
}

export function useDailyReportPdf(projectId, reportId) {
  return useMutation({
    mutationFn: (signal) => dailyReportsApi.pdf(projectId, reportId, signal),
    retry: false,
    gcTime: 0,
  });
}
