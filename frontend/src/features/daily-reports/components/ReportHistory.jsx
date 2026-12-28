/* eslint-disable react/prop-types */
import { useState } from "react";
import { AppButton, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { apiMessage } from "../../../api/endpoints";
import { useDailyReportHistory } from "../hooks/useDailyReports";
import { formatDateTime, humanize } from "../utils/reportFormatters";

const status = (value) =>
  value === "changes_required" ? "Changes requested" : humanize(value);
const visibility = (value) => (value ? "Published" : "Internal");

export default function ReportHistory({ projectId, reportId }) {
  const [open, setOpen] = useState(false);
  const [page, setPage] = useState(1);
  const history = useDailyReportHistory(projectId, reportId, { page }, open);
  const events = history.data?.data ?? [];
  const meta = history.data?.meta;
  return (
    <SectionCard
      title="Report history"
      action={
        <AppButton
          type="button"
          variant="secondary"
          aria-expanded={open}
          onClick={() => setOpen(!open)}
        >
          {open ? "Hide history" : "Show history"}
        </AppButton>
      }
    >
      {open && (
        <>
          <p className="muted-copy">
            Only retained report events are shown. Newest events appear first.
          </p>
          {history.isError ? (
            <AppAlert tone="danger">
              {apiMessage(history.error, "Report history could not be loaded.")}{" "}
              <AppButton variant="secondary" onClick={() => history.refetch()}>
                Retry
              </AppButton>
            </AppAlert>
          ) : history.isLoading ? (
            <div role="status">Loading report history…</div>
          ) : events.length ? (
            <ol className="report-history-list">
              {events.map((event) => (
                <li key={event.id}>
                  <strong>{event.label}</strong>
                  <p className="muted-copy">
                    {formatDateTime(event.created_at)} ·{" "}
                    {event.actor?.name || "Actor unavailable"}
                  </p>
                  {event.new_status && (
                    <p>
                      {event.previous_status
                        ? `${status(event.previous_status)} → `
                        : ""}
                      {status(event.new_status)}
                    </p>
                  )}
                  {typeof event.new_visibility === "boolean" && (
                    <p>
                      Visibility{" "}
                      {typeof event.previous_visibility === "boolean"
                        ? `${visibility(event.previous_visibility)} → `
                        : ""}
                      {visibility(event.new_visibility)}
                    </p>
                  )}
                  {event.review_notes && (
                    <p className="report-copy">{event.review_notes}</p>
                  )}
                </li>
              ))}
            </ol>
          ) : (
            <p>No retained events found.</p>
          )}
          {meta && (
            <nav
              className="server-pagination"
              aria-label="Report history pagination"
            >
              <span>
                Page {meta.current_page} of {meta.last_page}
              </span>
              <div className="button-group">
                <AppButton
                  variant="secondary"
                  disabled={history.isFetching || page <= 1}
                  onClick={() => setPage(Math.min(page - 1, meta.last_page))}
                >
                  Previous
                </AppButton>
                <AppButton
                  variant="secondary"
                  disabled={history.isFetching || page >= meta.last_page}
                  onClick={() => setPage(page + 1)}
                >
                  Next
                </AppButton>
              </div>
            </nav>
          )}
        </>
      )}
    </SectionCard>
  );
}
