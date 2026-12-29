/* eslint-disable react/prop-types */
import { useEffect, useRef, useState } from "react";
import { AppButton, AppIcon, ConfirmDialog, SectionCard } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useCompanyLogo, useLogoChange, useLogoUrl } from "../../settings/documents/branding";
import "./companyLogo.css";

const formats = ["image/jpeg", "image/png", "image/webp"];

export default function CompanyLogo({ access, companyName }) {
  const query = useCompanyLogo(access);
  const change = useLogoChange(access);
  const saved = useLogoUrl(query.isError ? null : query.data);
  const [file, setFile] = useState(null);
  const preview = useLogoUrl(file);
  const [ready, setReady] = useState(false);
  const [problem, setProblem] = useState("");
  const [notice, setNotice] = useState("");
  const [confirm, setConfirm] = useState(false);
  const input = useRef(null);
  const busy = change.isPending;
  const initials = companyName?.trim().split(/\s+/).slice(0, 2).map((s) => s[0]).join("").toUpperCase();

  useEffect(() => {
    if (!preview) return;
    const image = new Image();
    image.onload = () => {
      const { naturalWidth: w, naturalHeight: h } = image;
      if (!w || !h || w > 2048 || h > 2048 || w * h > 4194304) {
        setProblem("Choose an image no larger than 2048 × 2048 pixels.");
        setFile(null);
      } else setReady(true);
    };
    image.onerror = () => {
      setProblem("This image could not be read. Choose a PNG, JPEG or WebP.");
      setFile(null);
    };
    image.src = preview;
    return () => { image.onload = image.onerror = null; };
  }, [preview]);

  function choose(files) {
    if (!access.writable || busy) return;
    setReady(false);
    setFile(null);
    setNotice("");
    setProblem("");
    const selected = files?.[0];
    if (!selected || files.length !== 1 || !formats.includes(selected.type)) {
      setProblem("Choose one PNG, JPEG or WebP image.");
    } else if (!selected.size || selected.size > 2 * 1024 * 1024) {
      setProblem("Choose a non-empty image up to 2 MiB.");
    } else setFile(selected);
  }

  function submit(upload) {
    if (!access.writable || busy) return;
    setConfirm(false);
    setProblem("");
    setNotice("");
    change.mutate(upload, {
      onSuccess() {
        setFile(null);
        setNotice(upload ? "Company logo saved." : "Company logo removed.");
      },
      onError(error) {
        setFile(null);
        setProblem(error.fieldErrors?.logo?.[0] || (error.status === 403
          ? "You no longer have permission to change the company logo."
          : "Could not change the logo. Check the image and try again."));
      },
    });
  }

  return (
    <SectionCard title="Company logo">
      <div className="company-logo-editor">
        <div className="company-logo-current">
          {saved ? <img src={saved} alt="Current company logo" /> : <strong>{initials || companyName || "Company"}</strong>}
          <small>{query.isPending ? "Loading logo…" : saved ? "Current logo" : "Company name"}</small>
        </div>
        {query.isError ? (
          <div>
            <AppAlert tone="danger">Unable to load the company logo.</AppAlert>
            <AppButton variant="secondary" onClick={() => query.refetch()}>Retry</AppButton>
          </div>
        ) : access.writable && !query.isPending ? (
          <div className="company-logo-actions">
            <div className="company-logo-drop"
              onDragOver={(e) => e.preventDefault()}
              onDrop={(e) => { e.preventDefault(); choose(e.dataTransfer.files); }}>
              <input type="file" hidden aria-label="Company logo file" ref={input} accept={formats.join(",")}
                disabled={busy} onChange={(e) => { choose(e.target.files); e.target.value = ""; }} />
              <AppButton variant="secondary" disabled={busy} onClick={() => input.current.click()}>
                <AppIcon name="photos" /> Browse files
              </AppButton>
              <div>or drop an image here
                <small>PNG, JPEG or WebP · 2 MiB maximum · Up to 2048 × 2048 px</small>
              </div>
            </div>
            {file && (
              <div className="button-group">
                {ready && preview ? <img src={preview} alt="Selected logo preview" /> : <span role="status">Checking image…</span>}
                <AppButton busy={busy} disabled={!ready} onClick={() => submit(file)}>
                  {saved ? "Replace logo" : "Upload logo"}
                </AppButton>
                <AppButton variant="secondary" disabled={busy} onClick={() => setFile(null)}>Cancel</AppButton>
              </div>
            )}
            {saved && !file && (
              <AppButton variant="ghost" disabled={busy} onClick={() => setConfirm(true)}>
                <AppIcon name="delete" /> Remove logo
              </AppButton>
            )}
            <ConfirmDialog open={confirm} title="Remove company logo?"
              message="Future PDFs will use the company name. Your template preferences will be kept."
              confirmLabel="Remove logo" onClose={() => setConfirm(false)} onConfirm={() => submit(null)} />
          </div>
        ) : null}
      </div>
      {problem && <AppAlert tone="danger">{problem}</AppAlert>}
      {notice && <AppAlert tone="success">{notice}</AppAlert>}
    </SectionCard>
  );
}
