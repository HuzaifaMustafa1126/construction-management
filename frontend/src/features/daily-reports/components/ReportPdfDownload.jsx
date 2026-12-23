/* eslint-disable react/prop-types */
import { useEffect, useRef } from "react";
import { toast } from "react-toastify";
import { AppButton } from "../../../components/ui/AppUI";
import { apiMessage } from "../../../api/endpoints";
import { useDailyReportPdf } from "../hooks/useDailyReports";

export default function ReportPdfDownload({ projectId, reportId, available = false }) {
  const pdf = useDailyReportPdf(projectId, reportId);
  const request = useRef(null);
  const download = useRef(null);
  useEffect(() => () => {
    request.current?.abort();
    if (download.current) {
      clearTimeout(download.current.timer);
      URL.revokeObjectURL(download.current.url);
      download.current = null;
    }
  }, [available]);

  async function savePdf() {
    if (!available || request.current) return;
    const controller = new AbortController();
    request.current = controller;
    try {
      const { blob, filename } = await pdf.mutateAsync(controller.signal);
      if (controller.signal.aborted) return;
      if (download.current) {
        clearTimeout(download.current.timer);
        URL.revokeObjectURL(download.current.url);
      }
      const url = URL.createObjectURL(blob);
      download.current = { url, timer: setTimeout(() => {
        URL.revokeObjectURL(url);
        download.current = null;
      }, 1000) };
      const anchor = document.createElement("a");
      anchor.href = url;
      anchor.download = filename;
      document.body.append(anchor);
      try { anchor.click(); } finally { anchor.remove(); }
    } catch (error) {
      if (!controller.signal.aborted) toast.error(apiMessage(error, "The PDF could not be downloaded."));
    } finally {
      request.current = null;
    }
  }

  return available
    ? <AppButton variant="secondary" busy={pdf.isPending} onClick={savePdf}>Download PDF</AppButton>
    : <small className="muted-copy">PDF export is currently unavailable.</small>;
}
