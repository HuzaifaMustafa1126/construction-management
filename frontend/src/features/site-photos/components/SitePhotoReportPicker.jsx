/* eslint-disable react/prop-types */
import { useState } from "react";
import { useWatch } from "react-hook-form";
import { AppButton, AppSelect } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useDailyReports } from "../../daily-reports/hooks/useDailyReports";

export default function SitePhotoReportPicker({ projectId, form, disabled, linkedOption }) {
  const [page, setPage] = useState(1);
  const [chosen, setChosen] = useState(null);
  const reportId = useWatch({ control: form.control, name: "daily_site_report_id" });
  const reports = useDailyReports(projectId, {
    page, per_page: 15, sort: "report_date", direction: "desc",
  });
  const meta = reports.data?.meta;
  const options = (reports.data?.data || []).map((report) => ({
    value: String(report.id),
    label: `${report.report_date} - ${report.title}`,
  }));
  const selected = chosen?.value === reportId ? chosen : linkedOption;
  if (selected && !options.some(({ value }) => value === selected.value)) options.unshift(selected);
  return (
    <div>
      <AppSelect
        label="Daily report (optional)"
        value={reportId}
        onChange={(event) => {
          const { value } = event.target;
          setChosen(options.find((option) => option.value === value) || null);
          form.setValue("daily_site_report_id", value, { shouldDirty: true, shouldValidate: true });
        }}
        description={reports.isFetching ? "Loading daily reports…" : undefined}
        disabled={disabled || reports.isFetching}
        error={form.formState.errors.daily_site_report_id?.message}
      >
        <option value="">No daily report</option>
        {options.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
      </AppSelect>
      {reports.error && <AppAlert tone="danger">{apiMessage(reports.error, "Daily reports could not be loaded.")} <AppButton type="button" variant="secondary" disabled={disabled} onClick={() => reports.refetch()}>Reload reports</AppButton></AppAlert>}
      {(page > 1 || meta?.last_page > 1) && (
        <div className="button-group" aria-label="Daily report pages">
          <AppButton type="button" variant="secondary" disabled={disabled || reports.isFetching || page <= 1} onClick={() => setPage(page - 1)}>Previous</AppButton>
          <span>{meta ? `Page ${page} of ${meta.last_page}` : `Page ${page}`}</span>
          <AppButton type="button" variant="secondary" disabled={disabled || reports.isFetching || !meta || page >= meta.last_page} onClick={() => setPage(page + 1)}>Next</AppButton>
        </div>
      )}
    </div>
  );
}
