import { useEffect, useMemo, useRef, useState } from "react";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import { DataTable } from "../../../components/tables/DataTable";
import {
  AppButton,
  AppIcon,
  ConfirmDialog,
  PageHeader,
  SectionCard,
} from "../../../components/ui/AppUI";
import { AppAlert, IconButton } from "../../../components/ui/Controls";
import { useCallback } from "react";
import { hasRole } from "../../auth/permissions";
import { reportActions } from "../utils/reportWorkflow";
import { apiMessage } from "../../../api/endpoints";
import { useAuth } from "../../auth/context/AuthContext";
import { dailyReportsApi } from "../api/dailyReportsApi";
import DailyReportFilters from "../components/DailyReportFilters";
import ReportStatusBadge from "../components/ReportStatusBadge";
import ReportPdfDownload from "../components/ReportPdfDownload";
import {
  useDailyReportMutation,
  useDailyReportCollection,
} from "../hooks/useDailyReports";
import { formatReportDate } from "../utils/reportFormatters";
import {
  buildReportListSearch,
  currentReportMonth,
  readReportListFilters,
  reportRangeError,
} from "../utils/reportListFilters";
import "./dailyReportsList.css";

export default function DailyReportsPage() {
  const { can, user } = useAuth();
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const [filters, setFilters] = useState(() =>
    readReportListFilters(searchParams),
  );
  const [draft, setDraft] = useState(filters.search);
  const [deleting, setDeleting] = useState(null);
  const knownUrl = useRef(searchParams.toString());
  useEffect(() => {
    const url = searchParams.toString();
    if (url !== knownUrl.current) {
      const restored = readReportListFilters(searchParams);
      knownUrl.current = url;
      setFilters(restored);
      setDraft(restored.search);
    }
  }, [searchParams]);
  const commit = useCallback(
    (next, replace = false) => {
      const params = buildReportListSearch(next);
      knownUrl.current = params.toString();
      setFilters(next);
      setSearchParams(params, { replace });
    },
    [setSearchParams],
  );
  const change = (key, value) => {
    const next = { ...filters, [key]: value, page: 1 };
    if (key === "period") {
      if (value === "all") Object.assign(next, { date_from: "", date_to: "" });
      else if (value === "month" || !filters.date_from || !filters.date_to)
        Object.assign(next, currentReportMonth());
    }
    commit(next);
  };
  const dateError = reportRangeError(filters);
  const search = draft.trim();
  useEffect(() => {
    if (dateError || search === filters.search) return undefined;
    const timer = setTimeout(
      () => commit({ ...filters, search, page: 1 }, true),
      300,
    );
    return () => clearTimeout(timer);
  }, [commit, dateError, filters, search]);
  const clearFilters = () => {
    setDraft("");
    commit(readReportListFilters(new URLSearchParams()));
  };
  const isClient = hasRole(user, "client");
  const status = isClient ? "" : filters.status;
  const filtered = !!(
    filters.project_id ||
    filters.search ||
    status ||
    filters.period !== "all"
  );
  const allowed = can("daily_reports.view");
  const params = useMemo(
    () => ({
      ...(filters.project_id ? { project_id: filters.project_id } : {}),
      ...(filters.search ? { search: filters.search } : {}),
      ...(status ? { status } : {}),
      ...(filters.period !== "all"
        ? { date_from: filters.date_from, date_to: filters.date_to }
        : {}),
      page: filters.page,
      per_page: filters.per_page,
    }),
    [filters, status],
  );
  const query = useDailyReportCollection(
    params,
    allowed && !!user?.id && !!user?.company?.id && !dateError,
    { retainPage: !isClient },
  );
  const remove = useDailyReportMutation(({ projectId, reportId }) =>
    dailyReportsApi.remove(projectId, reportId),
  );
  const rows = query.data?.data || [];
  const meta = query.data?.meta;
  const denied = !allowed || query.error?.status === 403;
  const pageUnavailable =
    query.isSuccess &&
    !query.isPlaceholderData &&
    meta?.current_page > meta?.last_page;
  const selectedProject = rows.find(
    (row) => String(row.project?.id) === filters.project_id,
  )?.project;
  const reportSearch = buildReportListSearch({ ...filters, status }).toString();
  const routesFor = useCallback(
    (report) => {
      if (query.isPlaceholderData || !report.project?.id) return null;
      const base = `/daily-reports/${report.id}`;
      const project = `?project=${encodeURIComponent(report.project.id)}`;
      return {
        detail: base + project,
        edit: `${base}/edit${project}`,
        state: { reportSearch },
      };
    },
    [query.isPlaceholderData, reportSearch],
  );
  const columns = useMemo(
    () => [
      {
        id: "report",
        header: "Report",
        cell: ({ row }) => {
          const report = row.original;
          const routes = routesFor(report);
          return (
            <div className="daily-report-title">
              {routes ? (
                <Link to={routes.detail} state={routes.state}>
                  {report.title}
                </Link>
              ) : (
                <strong>{report.title}</strong>
              )}
              {report.summary && (
                <small className="daily-report-summary">{report.summary}</small>
              )}
            </div>
          );
        },
      },
      {
        id: "project",
        header: "Project",
        cell: ({ row }) => row.original.project?.name || "Unavailable",
      },
      {
        accessorKey: "report_date",
        header: "Report date",
        cell: ({ getValue }) => formatReportDate(getValue()),
      },
      {
        accessorKey: "total_workers_present",
        header: "Workers",
        cell: ({ getValue }) => getValue() ?? "Unavailable",
      },
      ...(!isClient
        ? [
            {
              accessorKey: "status",
              header: "Status",
              cell: ({ getValue }) =>
                getValue() && <ReportStatusBadge status={getValue()} />,
            },
          ]
        : []),
      ...(!isClient
        ? [
            {
              id: "author",
              header: "Created by",
              cell: ({ row }) => row.original.creator?.name || "Unavailable",
            },
          ]
        : []),
    ],
    [isClient, routesFor],
  );
  const actions = (report) => {
    const routes = routesFor(report);
    if (!routes) return null;
    const permissions = reportActions({
      user,
      can,
      report,
      hasProjectAccess: true,
    });
    return (
      <div className="table-actions daily-report-actions">
        <IconButton
          type="button"
          icon="view"
          label={`View ${report.title}`}
          onClick={() => navigate(routes.detail, { state: routes.state })}
        />
        {report.pdf_download_available === true && (
          <ReportPdfDownload
            key={`${report.project.id}:${report.id}`}
            projectId={report.project.id}
            reportId={report.id}
            available
            compact
          />
        )}
        {permissions.edit && (
          <IconButton
            type="button"
            icon="edit"
            label={`Edit ${report.title}`}
            onClick={() => navigate(routes.edit, { state: routes.state })}
          />
        )}
        {permissions.review && (
          <IconButton
            type="button"
            icon="review"
            label={`Review ${report.title}`}
            onClick={() =>
              navigate(routes.detail, {
                state: { ...routes.state, openReview: true },
              })
            }
          />
        )}
        {permissions.remove && (
          <IconButton
            type="button"
            className="icon-button daily-report-action-delete"
            icon="delete"
            label={`Delete ${report.title}`}
            onClick={() => setDeleting(report)}
          />
        )}
      </div>
    );
  };
  const getRowProps = (report) => {
    const routes = routesFor(report);
    if (!routes) return undefined;
    return {
      className: "daily-report-clickable-row",
      onClick: (event) => {
        if (
          event.defaultPrevented ||
          event.target.closest(
            "a, button, input, select, textarea, label, [role='button']",
          )
        )
          return;
        navigate(routes.detail, { state: routes.state });
      },
    };
  };
  const confirmDelete = async () => {
    try {
      await remove.mutateAsync({
        projectId: deleting.project.id,
        reportId: deleting.id,
      });
      toast.success("Daily report deleted.");
      setDeleting(null);
    } catch (error) {
      toast.error(apiMessage(error));
    }
  };
  return (
    <div className="phase2-page daily-reports-list">
      <PageHeader
        title="Daily Site Reports"
        description={
          isClient
            ? "Browse published reports by project and date."
            : "Browse authorized site reports by project, status and report date."
        }
        action={
          <div className="button-group">
            {can("daily_reports.create") && !isClient && (
              <Link
                className="app-button primary"
                to={`/daily-reports/new${filters.project_id ? `?project=${filters.project_id}` : ""}`}
              >
                <AppIcon name="add" />
                New Report
              </Link>
            )}
            <AppButton
              variant="secondary"
              disabled={!allowed || !!dateError || query.isFetching}
              onClick={() => query.refetch()}
            >
              Refresh
            </AppButton>
          </div>
        }
      />
      <SectionCard title="Site reports">
        <DailyReportFilters
          filters={filters}
          isClient={isClient}
          selectedProject={selectedProject}
          draft={draft}
          onDraft={setDraft}
          onChange={change}
          dateError={dateError}
          onClear={clearFilters}
          hasFilters={filtered || draft !== "" || filters.page > 1}
          onSearch={(event) => {
            event.preventDefault();
            if (!dateError && search !== filters.search)
              commit({ ...filters, search, page: 1 });
          }}
        />
        {dateError ? (
          <AppAlert tone="warning">{dateError}</AppAlert>
        ) : denied ? (
          <AppAlert tone="info">
            You do not have permission to view these reports.
          </AppAlert>
        ) : query.isError ? (
          <AppAlert tone="danger">
            {apiMessage(query.error, "Daily reports could not be loaded.")}{" "}
            <AppButton
              variant="secondary"
              onClick={() => query.refetch()}
              disabled={query.isFetching}
            >
              Retry
            </AppButton>
          </AppAlert>
        ) : (
          <>
            <div
              className="daily-reports-scroll"
              role="region"
              aria-label="Daily site reports table"
              aria-busy={!!query.isFetching}
              tabIndex={0}
            >
              <DataTable
                data={rows}
                columns={columns}
                actions={actions}
                getRowProps={getRowProps}
                loading={!query.isSuccess}
                searchable={false}
                sortable={false}
                paginated={false}
                emptyTitle={
                  pageUnavailable
                    ? "This page is no longer available. Use Previous to return to available reports."
                    : query.isPlaceholderData
                      ? "Updating reports…"
                      : filtered
                        ? "No reports match the selected filters."
                        : "No daily site reports available."
                }
              />
            </div>
            {query.isSuccess && meta && (
              <nav
                className="daily-reports-pagination"
                aria-label="Daily reports pagination"
              >
                <span aria-live="polite">
                  {query.isFetching
                    ? "Updating reports…"
                    : `${meta.total} reports · ${pageUnavailable ? "Page no longer available" : `Page ${meta.current_page} of ${meta.last_page}`}`}
                </span>
                <div className="button-group">
                  <AppButton
                    variant="secondary"
                    disabled={
                      query.isFetching ||
                      query.isPlaceholderData ||
                      meta.current_page <= 1
                    }
                    onClick={() =>
                      commit({
                        ...filters,
                        page: Math.max(
                          1,
                          Math.min(meta.current_page - 1, meta.last_page),
                        ),
                      })
                    }
                  >
                    Previous
                  </AppButton>
                  <AppButton
                    variant="secondary"
                    disabled={
                      query.isFetching ||
                      query.isPlaceholderData ||
                      meta.current_page >= meta.last_page
                    }
                    onClick={() =>
                      commit({ ...filters, page: meta.current_page + 1 })
                    }
                  >
                    Next
                  </AppButton>
                </div>
              </nav>
            )}
          </>
        )}
      </SectionCard>
      <ConfirmDialog
        open={!!deleting}
        title="Delete daily report"
        message={`Delete ${deleting?.title}? This removes the active report from normal access.`}
        busy={remove.isPending}
        onClose={() => setDeleting(null)}
        onConfirm={confirmDelete}
      />
    </div>
  );
}
