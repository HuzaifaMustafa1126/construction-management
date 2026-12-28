import {
  useLocation,
  useNavigate,
  useParams,
  useSearchParams,
} from "react-router-dom";
import { toast } from "react-toastify";
import { useEffect, useState } from "react";
import { PageHeader } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useAuth } from "../../auth/context/AuthContext";
import { hasRole } from "../../auth/permissions";
import { dailyReportsApi } from "../api/dailyReportsApi";
import DailyReportForm from "../components/DailyReportForm";
import { useDailyReportDetails } from "../hooks/useDailyReportDetails";
import { useDailyReportMutation } from "../hooks/useDailyReports";
import { reportActions } from "../utils/reportWorkflow";

export default function EditDailyReportPage() {
  const { user, can } = useAuth();
  const { id } = useParams();
  const [params] = useSearchParams();
  const projectId = params.get("project");
  const navigate = useNavigate();
  const location = useLocation();
  const detailPath = `/daily-reports/${id}?project=${encodeURIComponent(projectId)}`;
  const detailState =
    typeof location.state?.reportSearch === "string"
      ? { reportSearch: location.state.reportSearch }
      : undefined;
  const query = useDailyReportDetails(projectId, id);
  const scope = { projectId, reportId: id };
  const mutation = useDailyReportMutation(
    ({ payload }) => dailyReportsApi.update(projectId, id, payload),
    scope,
  );
  const submitMutation = useDailyReportMutation(
    (reportId) => dailyReportsApi.submit(projectId, reportId),
    scope,
  );
  const actions = reportActions({
    user,
    can,
    report: query.data,
    hasProjectAccess: true,
  });
  const editable = actions.edit && ![403, 404].includes(query.error?.status);
  const [opened, setOpened] = useState(null);
  const recordKey = `${user?.company?.id}:${user?.id}:${projectId}:${id}`;
  useEffect(() => {
    if (editable) setOpened(recordKey);
  }, [editable, recordKey]);
  if (!projectId)
    return (
      <AppAlert tone="danger">
        A project reference is required to load this report.
      </AppAlert>
    );
  if (hasRole(user, "client"))
    return (
      <AppAlert tone="danger">
        You are not allowed to edit this report.
      </AppAlert>
    );
  if (query.isLoading) return <div role="status">Loading daily report…</div>;
  if (query.error && !query.data)
    return (
      <AppAlert tone="danger">
        {apiMessage(
          query.error,
          query.error?.status === 403
            ? "You are not allowed to edit this report."
            : "Daily report could not be loaded.",
        )}
      </AppAlert>
    );
  if (!editable && opened !== recordKey) {
    return (
      <AppAlert tone="danger">
        You are not allowed to edit this report.
      </AppAlert>
    );
  }
  return (
    <div className="phase2-page create-daily-report-page">
      <PageHeader
        title="Edit Daily Report"
        description={`${query.data.project?.name || "Project"} · ${query.data.report_date}`}
      />
      <DailyReportForm
        key={recordKey}
        initialValues={query.data}
        fixedProjectId={projectId}
        serverEditable={editable}
        submitLabel="Save changes"
        onSubmit={(_projectId, payload) => mutation.mutateAsync({ payload })}
        onSaved={() => toast.success("Daily report updated.")}
        openSubmission={location.state?.submitForReview === true}
        onSubmitForReview={
          editable && (actions.submit || actions.resubmit)
            ? submitMutation.mutateAsync
            : undefined
        }
        onSubmitted={() => {
          toast.success(
            actions.resubmit
              ? "Report resubmitted for review."
              : "Report submitted for review.",
          );
          navigate(detailPath, { replace: true, state: detailState });
        }}
        onWorkflowError={() => {
          void query.refetch();
        }}
        onCancel={() => navigate(detailPath, { state: detailState })}
      />
    </div>
  );
}
