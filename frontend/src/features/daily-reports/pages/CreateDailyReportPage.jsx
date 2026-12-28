import { useNavigate, useSearchParams } from "react-router-dom";
import { toast } from "react-toastify";
import { useEffect, useState } from "react";
import { PageHeader } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useAuth } from "../../auth/context/AuthContext";
import { dailyReportsApi } from "../api/dailyReportsApi";
import DailyReportForm from "../components/DailyReportForm";
import { useDailyReportMutation } from "../hooks/useDailyReports";
import { reportActions } from "../utils/reportWorkflow";

export default function CreateDailyReportPage() {
  const { user, can } = useAuth();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [draftId] = useState(() =>
    /^[a-z0-9-]{1,80}$/i.test(params.get("draft") || "")
      ? params.get("draft")
      : crypto.randomUUID(),
  );
  const preselected = params.get("project") || "";
  const mutation = useDailyReportMutation(({ projectId, payload }) =>
    dailyReportsApi.create(projectId, payload),
  );
  const actions = reportActions({ user, can, hasProjectAccess: true });
  useEffect(() => {
    if (!actions.create || params.get("draft") === draftId) return;
    const next = new URLSearchParams(params);
    next.set("draft", draftId);
    setParams(next, { replace: true });
  }, [actions.create, draftId, params, setParams]);
  if (!actions.create)
    return (
      <AppAlert tone="danger">
        You are not allowed to create daily reports.
      </AppAlert>
    );
  const created = (report, projectId) => {
    toast.success("Daily report created as a draft.");
    const path =
      can("site_reports.update") && can("daily_reports.view")
        ? `/daily-reports/${report.id}/edit`
        : can("daily_reports.view")
          ? `/daily-reports/${report.id}`
          : "/daily-reports";
    navigate(`${path}?project=${encodeURIComponent(projectId)}`, {
      replace: true,
    });
  };
  return (
    <div className="phase2-page create-daily-report-page">
      <PageHeader
        title="Create Daily Report"
        description="Record daily work, workforce, issues, and delays."
      />
      <DailyReportForm
        draftId={draftId}
        fixedProjectId={preselected || undefined}
        onSubmit={(projectId, payload) =>
          mutation.mutateAsync({ projectId, payload })
        }
        onCreated={created}
        onCancel={() =>
          navigate(
            preselected
              ? `/daily-reports?project=${preselected}`
              : "/daily-reports",
          )
        }
      />
    </div>
  );
}
