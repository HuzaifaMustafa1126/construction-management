/* eslint-disable react/prop-types */
import { useEffect, useRef, useState } from "react";
import { Link, Navigate } from "react-router-dom";
import {
  AppButton,
  AppIcon,
  ConfirmDialog,
  PageHeader,
  SectionCard,
} from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useCompany } from "../../auth/context/AuthContext";
import {
  reportType,
  useDocumentAccess,
  useCompanyLogo,
  useDocumentSettings,
  useTemplateChange,
} from "../documents/branding";
import {
  completeSettings,
  validateTemplate,
} from "../documents/reportTemplate";
import TemplateFields from "../documents/TemplateFields";
import PdfPreview from "../documents/PdfPreview";
import "../documents/documents.css";

function useLeaveWarning(dirty) {
  useEffect(() => {
    if (!dirty) return;
    const message = "Discard unsaved document template changes?";
    function unload(event) {
      event.preventDefault();
      event.returnValue = "";
    }
    function linkClick(event) {
      const link = event.target.closest?.("a[href]");
      if (
        !link ||
        link.target ||
        event.button ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        event.altKey ||
        event.defaultPrevented ||
        link.pathname === location.pathname
      )
        return;
      if (!window.confirm(message)) {
        event.preventDefault();
        event.stopPropagation();
      }
    }
    // BrowserRouter uses the browser history index, not a data router blocker.
    const start = window.history.state?.idx;
    let restoring = false;
    function back(event) {
      if (restoring) {
        restoring = false;
        event.stopImmediatePropagation();
        return;
      }
      const target = event.state?.idx;
      if (
        Number.isInteger(start) &&
        Number.isInteger(target) &&
        start !== target &&
        !window.confirm(message)
      ) {
        event.stopImmediatePropagation();
        restoring = true;
        window.history.go(start - target);
      }
    }
    window.addEventListener("beforeunload", unload);
    window.addEventListener("popstate", back, true);
    document.addEventListener("click", linkClick, true);
    return () => {
      window.removeEventListener("beforeunload", unload);
      window.removeEventListener("popstate", back, true);
      document.removeEventListener("click", linkClick, true);
    };
  }, [dirty]);
}

function TemplateEditor({ access, type, companyName }) {
  const query = useDocumentSettings(access, type);
  const logo = useCompanyLogo(access);
  const change = useTemplateChange(access, type);
  const [draft, setDraft] = useState(null);
  const [message, setMessage] = useState("");
  const [problem, setProblem] = useState("");
  const [errors, setErrors] = useState({});
  const [conflict, setConflict] = useState(false);
  const [resetting, setResetting] = useState(false);
  const fields = useRef(null);
  const previous = draft?.base ?? query.data;
  const settings = draft?.values ?? previous?.settings;
  const dirty = !!draft;
  const stale =
    conflict ||
    (dirty && !change.isPending && query.data?.revision !== previous.revision);
  const denied = query.error?.status === 403 || change.error?.status === 403;
  const unavailable =
    query.error?.status === 503 || change.error?.status === 503;
  const locked =
    change.isPending || (query.isFetching && (stale || unavailable));

  useLeaveWarning(dirty);
  if (query.isPending)
    return <div role="status">Loading document settings...</div>;
  if (denied)
    return (
      <AppAlert tone="danger">
        Document settings access is unavailable.
      </AppAlert>
    );
  if (!previous || (!dirty && query.isError))
    return (
      <div>
        <AppAlert tone="danger">
          {unavailable
            ? "Document settings are unavailable. Ask your administrator to check the settings database migration."
            : "Unable to load document settings."}
        </AppAlert>
        <AppButton
          variant="secondary"
          onClick={() => query.refetch()}
          busy={query.isFetching}
        >
          Retry
        </AppButton>
      </div>
    );
  if (
    previous.document_type !== type ||
    !previous.settings ||
    !previous.defaults ||
    !previous.options ||
    !previous.template_id ||
    !Number.isSafeInteger(previous.revision) ||
    previous.revision < 0 ||
    !previous.mandatory_sections ||
    !previous.optional_sections ||
    previous.schema_version !== 1
  ) {
    return (
      <AppAlert tone="danger">
        The current template schema is unavailable in this editor.
      </AppAlert>
    );
  }

  function edit(path, value) {
    if (!access.writable || locked) return;
    const [group, field] = path.split(".");
    const next = {
      ...settings,
      [group]: field ? { ...settings[group], [field]: value } : value,
    };
    setDraft(
      JSON.stringify(next) === JSON.stringify(previous.settings)
        ? null
        : { base: previous, values: next },
    );
    setMessage("");
    setProblem("");
    setErrors((old) =>
      Object.fromEntries(
        Object.entries(old).filter(
          ([key]) => key !== path && !key.startsWith(path + "."),
        ),
      ),
    );
  }

  function showErrors(issues) {
    setErrors(issues);
    setProblem("Check the highlighted settings and try again.");
    const first = Object.keys(issues)[0];
    const control = fields.current?.elements.namedItem(first);
    if (control?.closest) {
      const block = control.closest("details");
      if (block) block.open = true;
      control.focus();
    }
  }

  function write(reset) {
    if (!access.writable || locked || stale || (!reset && !dirty)) return;
    setResetting(false);
    setMessage("");
    setProblem("");
    if (!reset) {
      const issues = validateTemplate(previous, settings);
      if (Object.keys(issues).length) return showErrors(issues);
    }
    setErrors({});
    change.mutate(
      { previous, settings: reset ? null : completeSettings(settings) },
      {
        onSuccess() {
          setDraft(null);
          setConflict(false);
          setMessage(
            reset ? "Template reset to defaults." : "Template changes saved.",
          );
        },
        onError(error) {
          if (error.status === 412) {
            if (!draft) setDraft({ base: previous, values: settings });
            setConflict(true);
          } else if (error.status === 422) {
            const issues = Object.entries(error.fieldErrors || {}).map(
              ([path, messages]) => [
                path.replace(/^settings\./, ""),
                Array.isArray(messages) ? messages[0] : messages,
              ],
            );
            if (issues.length) showErrors(Object.fromEntries(issues));
            else setProblem("The server could not validate this template.");
          } else
            setProblem(
              "Could not update the template. Your changes are still here.",
            );
        },
      },
    );
  }

  async function reload() {
    const result = await query.refetch({ cancelRefetch: true });
    if (result.isError) {
      setProblem("Unable to reload. Your edits are still here.");
      return;
    }
    change.reset();
    setDraft(null);
    setConflict(false);
    setErrors({});
    setProblem("");
    setMessage("Latest settings loaded. Review them before editing.");
  }

  return (
    <>
      <PageHeader
        title="Document Templates"
        description="Changes apply to the next PDF download, even for previously approved reports."
        action={
          access.writable && (
            <div className="button-group">
              <AppButton
                variant="secondary"
                disabled={locked || stale || unavailable}
                onClick={() => setResetting(true)}
              >
                Reset to defaults
              </AppButton>
              <AppButton
                busy={change.isPending}
                disabled={!dirty || locked || stale || unavailable}
                onClick={() => write(false)}
              >
                Save changes
              </AppButton>
            </div>
          )
        }
      />
      {!access.writable && (
        <AppAlert>
          Read-only access. You can review the current template.
        </AppAlert>
      )}
      {previous.stored_settings_valid === false && (
        <AppAlert tone="warning">
          Saved settings could not be applied. The server is using defaults.
        </AppAlert>
      )}
      {(stale || unavailable) && (
        <AppAlert tone="warning">
          {unavailable
            ? "Document settings are unavailable. Check the settings migration."
            : "Another administrator changed this template. Your draft is preserved. Reloading will discard it."}
          <AppButton
            variant="secondary"
            busy={query.isFetching}
            onClick={reload}
          >
            Reload and review
          </AppButton>
        </AppAlert>
      )}
      {problem && <AppAlert tone="danger">{problem}</AppAlert>}
      {message && <AppAlert tone="success">{message}</AppAlert>}
      <div className="template-layout">
        <div>
          <SectionCard
            title="Premium Daily Site Report"
            action={
              <small role="status">
                {dirty
                  ? "Unsaved changes"
                  : previous.using_defaults
                    ? "Using defaults"
                    : "Saved"}
              </small>
            }
          >
            <div className="template-name">
              <AppIcon name="reports" />
              <small>
                Revision {previous.revision} &middot; Schema{" "}
                {previous.schema_version}
              </small>
            </div>
            <p className="template-policy">
              Custom headings, subtitles, footer text and private contacts are
              internal only. Client PDFs can include your company logo.
            </p>
            {Object.entries(errors)
              .filter(
                ([field]) =>
                  field.startsWith("sections") || !field.includes("."),
              )
              .map(([field, value]) => (
                <p role="alert" key={field}>
                  {value}
                </p>
              ))}
            <fieldset
              className="template-controls"
              ref={fields}
              disabled={!access.writable || locked}
            >
              <legend className="visually-hidden">
                Daily Site Report template settings
              </legend>
              <TemplateFields
                settings={settings}
                definition={previous}
                readOnly={!access.writable}
                onChange={edit}
                errors={errors}
                logo={logo}
              />
            </fieldset>
          </SectionCard>
        </div>
        <PdfPreview
          disabled={locked || stale || unavailable}
          settings={settings}
          definition={previous}
          logo={logo}
          companyName={companyName}
        />
      </div>
      {access.writable && (
        <ConfirmDialog
          open={resetting}
          title="Restore the default template?"
          message="This replaces the saved template with server defaults and discards any local edits. The company logo file will be kept."
          confirmLabel="Reset to defaults"
          onClose={() => setResetting(false)}
          onConfirm={() => write(true)}
        />
      )}
    </>
  );
}

export default function DocumentTemplatesPage() {
  const access = useDocumentAccess();
  const { company } = useCompany();
  if (!access) return <Navigate to="/settings" replace />;
  return (
    <div className="template-page">
      <div className="template-links">
        <Link className="template-back" to="/settings">
          <AppIcon name="back" /> Settings
        </Link>
        <a className="template-back template-skip" href="#template-preview">
          Design preview <AppIcon name="dropdown" />
        </a>
      </div>
      <TemplateEditor
        key={access.scope}
        type={reportType}
        access={access}
        companyName={company.name}
      />
    </div>
  );
}
