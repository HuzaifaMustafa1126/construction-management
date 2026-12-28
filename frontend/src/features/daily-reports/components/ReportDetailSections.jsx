/* eslint-disable react/prop-types */
import { DataTable } from "../../../components/tables/DataTable";
import { SectionCard } from "../../../components/ui/AppUI";
import { humanize } from "../utils/reportFormatters";

const progress = (value) => (
  <span className="report-detail-progress">
    <progress max={100} value={Number(value)} aria-label="Progress" />
    {value}%
  </span>
);

export function ReportField({ label, children }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd className="report-copy">{children ?? "Not recorded"}</dd>
    </div>
  );
}

function ReportTable({ rows, fields, emptyTitle, label }) {
  const columns = fields
    .filter(([key]) => rows.some((row) => Object.hasOwn(row, key)))
    .map(([key, header, format]) => ({
      accessorKey: key,
      header,
      cell: ({ getValue }) => {
        const value = getValue();
        return (
          <span className="report-copy">
            {value == null || value === ""
              ? "Not recorded"
              : format
                ? format(value)
                : value}
          </span>
        );
      },
    }));
  return (
    <div
      className="report-detail-table"
      role="region"
      aria-label={label}
      tabIndex={0}
    >
      <DataTable
        data={rows}
        columns={columns}
        searchable={false}
        sortable={false}
        paginated={false}
        emptyTitle={emptyTitle}
      />
    </div>
  );
}

export default function ReportDetailSections({ report, client, formatDate }) {
  const overview = [
    ["weather_conditions", "Weather"],
    ["temperature", "Temperature", (value) => `${value} °C`],
    ["progress_percentage", "Overall progress", progress],
    ["work_completed", "Work completed"],
    ["work_in_progress", "Work in progress"],
    ...(!client
      ? [
          ["issues", "Issues"],
          ["delays", "Delays"],
          ["delay_reason", "Delay reason"],
          ["general_notes", "General notes"],
          ["safety_notes", "Safety notes"],
          ["visitor_notes", "Visitor notes"],
        ]
      : []),
  ];
  const workers = report.workers ?? [];
  return (
    <>
      <SectionCard title="Overview">
        <dl className="project-overview">
          <ReportField label="Project">{report.project?.name}</ReportField>
          <ReportField label="Report date">
            {formatDate(report.report_date)}
          </ReportField>
          {overview
            .filter(([key]) => Object.hasOwn(report, key))
            .map(([key, label, format]) => (
              <ReportField key={key} label={label}>
                {report[key] == null || report[key] === ""
                  ? null
                  : format
                    ? format(report[key])
                    : report[key]}
              </ReportField>
            ))}
        </dl>
      </SectionCard>
      {Array.isArray(report.workers) && (
        <SectionCard title="Workforce">
          <dl className="project-overview">
            {Object.hasOwn(report, "total_workers_present") && (
              <ReportField label="Total workers">
                {report.total_workers_present}
              </ReportField>
            )}
            {!client && Object.hasOwn(report, "total_man_hours") && (
              <ReportField label="Total man-hours">
                {report.total_man_hours ?? "Unknown"}
              </ReportField>
            )}
          </dl>
          <ReportTable
            rows={workers}
            label="Workforce breakdown"
            emptyTitle="No workforce categories recorded"
            fields={[
              ["worker_type", "Trade", humanize],
              ["workers_present", "Workers"],
              ...(!client
                ? [
                    ["hours", "Average hours per worker"],
                    ["man_hours", "Man-hours"],
                  ]
                : []),
            ]}
          />
        </SectionCard>
      )}
      {!client && Array.isArray(report.activities) && (
        <SectionCard title="Work activities">
          <ReportTable
            rows={report.activities}
            label="Work activities"
            emptyTitle="No activities recorded"
            fields={[
              ["description", "Description"],
              ["phase_name_snapshot", "Captured phase"],
              ["task_title_snapshot", "Captured task"],
              ["quantity", "Quantity"],
              ["unit", "Unit"],
              ["progress_percentage", "Activity progress", progress],
            ]}
          />
        </SectionCard>
      )}
      {!client && Array.isArray(report.materials) && (
        <SectionCard title="Reported materials">
          <ReportTable
            rows={report.materials}
            label="Reported materials"
            emptyTitle="No materials recorded"
            fields={[
              ["material_name_snapshot", "Material"],
              ["quantity", "Quantity"],
              ["unit_snapshot", "Unit"],
              ["notes", "Notes"],
            ]}
          />
        </SectionCard>
      )}
    </>
  );
}
