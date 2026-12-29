/* eslint-disable react/prop-types */
import { AppIcon } from "../../../components/ui/AppUI";
import { useLogoUrl } from "./branding";
import { isHex, sampleLayout, sectionNames } from "./reportTemplate";

const examples = {
  site_conditions: "Clear skies  /  26 °C",
  workforce: "Carpenters   8    ·    Steel fixers   6    ·    Helpers   4",
  work_activities: "Level 2 slab formwork  /  85 m²",
  materials: "Reinforcement steel  /  2.50 t",
  issues_and_delays: "East gate deliveries delayed by one hour.",
  safety_notes: "Edge protection inspected before the shift.",
  visitor_notes: "Structural engineer on site at 10:30.",
  general_notes: "Concrete placement scheduled for tomorrow.",
  review_information: "Approved by Alex Morgan, site manager",
};

function Content({ id, settings }) {
  const { photographs, formatting } = settings;
  if (id === "work_summary")
    return (
      <>
        <b>Work completed</b>
        <p>
          Installed formwork and inspected reinforcement for the north
          stairwell.
        </p>
        <b>Work in progress</b>
        <p>Preparing the second-floor slab for concrete placement.</p>
      </>
    );
  if (id === "site_photographs")
    return (
      <div
        className="sample-images"
        style={{
          gridTemplateColumns:
            "repeat(" + photographs.columns + ", minmax(0, 1fr))",
        }}
      >
        {["North stairwell", "Level 2 formwork"].map((caption) => (
          <div key={caption}>
            <div>
              <AppIcon name="photos" />
            </div>
            {photographs.show_captions && <small>{caption}</small>}
          </div>
        ))}
      </div>
    );
  if (id === "reported_progress")
    return (
      <>
        <strong>65%</strong>
        {formatting.progress === "bar" && (
          <div className="sample-track">
            <div />
          </div>
        )}
      </>
    );
  return <p>{examples[id]}</p>;
}

function contrastingText(hex) {
  const channel = (index) => {
    const value = parseInt(hex.slice(index, index + 2), 16) / 255;
    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5) > 0.179
    ? "var(--sample-black)"
    : "var(--sample-white)";
}

export default function ReportPreview({
  definition,
  settings,
  logo,
  companyName,
  children,
  viewing,
}) {
  const { branding, header, footer, formatting, sections } = settings;
  const url = useLogoUrl(header.show_logo && !logo.isError ? logo.data : null);
  const defaults = definition.defaults.branding;
  const primary = isHex(branding.primary_color)
    ? branding.primary_color
    : defaults.primary_color;
  const accent = isHex(branding.accent_color)
    ? branding.accent_color
    : defaults.accent_color;
  const name = companyName || "Riverside Construction";
  return (
    <aside
      aria-label="Document preview"
      className="template-proof"
      id="template-preview"
    >
      {children}
      <div hidden={viewing}>
        <header>
          <strong>Design preview</strong>
          <small>Approximate · Sample data</small>
        </header>
        <div
          className="sample-frame"
          tabIndex={0}
          role="region"
          aria-label="Scrollable sample report"
        >
          <article
            className="sample-sheet"
            data-spacing={formatting.spacing}
            data-style={formatting.header_style}
            data-sections={formatting.section_heading}
            style={{
              "--sample-primary": primary,
              "--sample-accent": accent,
              "--sample-bg": branding.background_color,
              "--sample-on-primary": contrastingText(primary),
            }}
          >
            <div className="sample-meta">
              <b>Daily Site Report</b>
              <span>
                {header.report_number === "compact" ? "#" : "Report "}42 /{" "}
                {header.report_date === "long"
                  ? "21 December 2026"
                  : "2026-12-21"}
              </span>
            </div>
            <div className="sample-brand">
              <div>
                <b>{name}</b>
                <div className="sample-title">{header.heading}</div>
                {header.subtitle && <p>{header.subtitle}</p>}
                {header.show_company_information && (
                  <small>12 River Road, Bristol</small>
                )}
              </div>
              {url && <img src={url} alt="Company logo in sample" />}
            </div>
            <h3>Foundation and structural works</h3>
            <p>Report status · Approved</p>
            <div className="sample-project">
              Project information
              <br />
              <b>Northbank Offices</b> &nbsp; / &nbsp; NB-014
            </div>
            {sampleLayout(sections, definition.optional_sections).map((id) => (
              <section key={id}>
                <h4>{sectionNames[id]}</h4>
                <Content id={id} settings={settings} />
              </section>
            ))}
            <footer>
              <div>{footer.text || name}</div>
              {footer.show_company_contacts && (
                <div>office@example.test · 020 7946 0123</div>
              )}
              {footer.page_numbering === "page_of_total" && (
                <div>Page 1 of 1</div>
              )}
            </footer>
          </article>
        </div>
        <small>
          Internal example only. Final pagination and visible content depend on
          the report and recipient.
        </small>
      </div>
    </aside>
  );
}
