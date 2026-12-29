/* eslint-disable react/prop-types */
import { useEffect, useRef, useState } from "react";
import { AppButton, AppIcon } from "../../../components/ui/AppUI";
import { renderSample, useLogoUrl } from "./branding";
import { completeSettings, validateTemplate } from "./reportTemplate";
import ReportPreview from "./ReportPreview";

const failures = {
  401: "Your session expired. Sign in again.",
  403: "Your access changed. Check your permissions and reload the template.",
  409: "Branding or settings changed during rendering. Review the template and retry.",
  422: "Check the template fields and image limits before retrying.",
  429: "The renderer is busy or the request limit was reached. Wait a minute and retry.",
  503: "PDF generation is unavailable. Check the settings migration and verified PDF worker, then retry.",
  504: "Rendering timed out. Please retry.",
};

export default function PdfPreview({
  definition,
  settings,
  logo,
  companyName,
  disabled,
}) {
  const [audience, setAudience] = useState("internal");
  const [sample, setSample] = useState(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);
  const active = useRef(null);
  const url = useLogoUrl(sample?.blob);
  const fingerprint = JSON.stringify([
    settings,
    definition.revision,
    logo.dataUpdatedAt,
    companyName,
  ]);
  const outdated = sample && sample.fingerprint !== fingerprint;

  function close() {
    active.current?.abort();
    active.current = null;
    setLoading(false);
    setSample(null);
    setError("");
  }

  useEffect(() => {
    window.addEventListener("tenant-cache-clear", close);
    return () => {
      window.removeEventListener("tenant-cache-clear", close);
      active.current?.abort();
    };
  }, []);

  async function generate() {
    if (active.current || disabled) return;
    const issues = validateTemplate(definition, settings);
    if (Object.keys(issues).length) {
      setError(Object.values(issues)[0]);
      return;
    }
    const controller = new AbortController();
    active.current = controller;
    setLoading(true);
    setError("");
    setSample(null);
    try {
      const { template_id, schema_version } = definition;
      const blob = await renderSample(
        {
          template_id,
          schema_version,
          audience,
          settings: completeSettings(settings),
        },
        controller.signal,
      );
      if (!controller.signal.aborted) setSample({ blob, fingerprint });
    } catch (problem) {
      if (!controller.signal.aborted) {
        setError(
          failures[problem.status] ||
            (problem.status
              ? "PDF rendering failed. Retry or use the design preview."
              : "No valid PDF received. Check your connection or retry after a timeout."),
        );
      }
    } finally {
      if (active.current === controller) {
        active.current = null;
        setLoading(false);
      }
    }
  }

  return (
    <ReportPreview
      definition={definition}
      settings={settings}
      logo={logo}
      companyName={companyName}
      viewing={!!url}
    >
      <div className="pdf-actions">
        <label>
          Preview audience
          <select
            value={audience}
            onChange={(event) => {
              close();
              setAudience(event.target.value);
            }}
          >
            <option value="internal">Internal</option>
            <option value="client">Client</option>
          </select>
        </label>
        <AppButton
          type="button"
          disabled={disabled || loading}
          aria-busy={loading}
          onClick={generate}
        >
          <AppIcon name="reports" />
          {loading
            ? "Generating PDF..."
            : error
              ? "Retry PDF preview"
              : sample
                ? "Refresh PDF preview"
                : "Generate PDF preview"}
        </AppButton>
        {(loading || sample) && (
          <AppButton type="button" variant="secondary" onClick={close}>
            {loading ? "Cancel" : "Close preview"}
          </AppButton>
        )}
      </div>
      {audience === "client" && !url && (
        <small>The design sketch is internal. Generate the client PDF to review what clients can see.</small>
      )}
      {error && <div role="alert">{error}</div>}
      {outdated && (
        <strong role="status">
          Outdated PDF. Refresh to include your latest changes.
        </strong>
      )}
      {url && (
        <>
          <div className="pdf-actions">
            <a href={url} target="_blank" rel="noopener noreferrer">
              Open PDF
            </a>
            {!outdated && (
              <a
                href={url}
                download={"daily-site-report-" + audience + "-sample.pdf"}
              >
                Download sample PDF
              </a>
            )}
          </div>
          {navigator.pdfViewerEnabled !== false && (
            <iframe title="Daily Site Report sample PDF" src={url} />
          )}
        </>
      )}
    </ReportPreview>
  );
}
