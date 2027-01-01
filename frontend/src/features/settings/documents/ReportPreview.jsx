/* eslint-disable react/prop-types */
import { AppIcon } from "../../../components/ui/AppUI";
import { useLogoUrl } from "./branding";
import { isHex, sampleLayout, sectionNames } from "./reportTemplate";
import frame from "../../../../../backend/resources/report-samples/site-0.jpg";
import steel from "../../../../../backend/resources/report-samples/site-1.jpg";

const sectionIcons = {
  work_summary: "reports",
  workforce: "users",
  work_activities: "projects",
  materials: "materials",
  site_photographs: "photos",
  issues_and_delays: "warning",
  safety_notes: "roles",
  visitor_notes: "user",
  general_notes: "reports",
  review_information: "check",
};

const notes = {
  issues_and_delays: "Access restricted at the east gate. Delivery delayed by one hour.",
  safety_notes: "Edge protection checked before work started.",
  visitor_notes: "Structural engineer inspected the slab at 10:30.",
  general_notes: "Confirm pump booking before the morning shift.",
};

const tables = {
  workforce: [
    ["Trade", "Workers", "Avg hours", "Man-hours"],
    ["Carpenters", "8", "8", "64"],
    ["Steel fixers", "6", "8", "48"],
    ["Total", "14", "—", "112"],
  ],
  work_activities: [
    ["Activity description", "Quantity", "Unit", "Progress"],
    ["Install slab formwork", "85", "sq m", "90%"],
  ],
  materials: [
    ["Material", "Quantity", "Unit", "Notes"],
    ["Reinforcement steel", "2.5", "t", "North bay"],
  ],
};

function SampleSection({ id, settings }) {
  const { formatting, photographs } = settings;
  if (id === "reported_progress")
    return (
      <div className="proof-progress">
        <AppIcon name="chart" /><strong>Report progress</strong>
        {formatting.progress === "bar" ? <div><b>65%</b></div> : "65%"}
      </div>
    );
  if (id === "review_information")
    return (
      <section className="proof-review">
        <strong><AppIcon name="check" /> Approved</strong>
        <div className="proof-pair">
          <div><small>Prepared / submitted by</small><b>Jordan Lee</b>16 Sep 2026, 16:00 UTC</div>
          <div><small>Reviewed by</small><b>Alex Morgan</b>16 Sep 2026, 17:00 UTC</div>
        </div>
        <p><b>Review notes:</b> Reinforcement inspection accepted.</p>
      </section>
    );
  const rows = tables[id];
  return (
    <section>
      <h4><AppIcon name={sectionIcons[id]} />{sectionNames[id]}</h4>
      {id === "work_summary" && (
        <div className="proof-pair">
          <div><strong><AppIcon name="check" />Work completed</strong>Completed the north stair core and checked the slab levels against the approved drawings.</div>
          <div><strong><AppIcon name="clock" />Work in progress</strong>Fixing steel around the service openings ahead of the next concrete pour.</div>
        </div>
      )}
      {rows && (
        <table>
          <thead><tr>{rows[0].map((title) => <th key={title}>{title}</th>)}</tr></thead>
          <tbody>
            {rows.slice(1).map((row) => (
              <tr key={row[0]}>{row.map((value, i) => <td key={rows[0][i]}>{value}</td>)}</tr>
            ))}
          </tbody>
        </table>
      )}
      {id === "site_photographs" && (
        <div className="proof-photos" style={{ gridTemplateColumns: "repeat(" + photographs.columns + ", minmax(0, 1fr))" }}>
          {["North wing structural frame", "Slab reinforcement detail"].map((caption, i) => (
            <figure key={caption}>
              <img src={i ? steel : frame} alt="" />
              <figcaption>
                {photographs.show_captions && <b>{caption}</b>}
                <small>Photograph {i + 1} &middot; 16 Sep 2026</small>
              </figcaption>
            </figure>
          ))}
        </div>
      )}
    </section>
  );
}

// Keep adjacent observation cards together without moving them past other sections.
function proofSections(layout) {
  const blocks = [];
  for (const id of layout) {
    if (notes[id]) {
      if (!Array.isArray(blocks.at(-1))) blocks.push([]);
      blocks.at(-1).push(id);
    } else if (id !== "site_conditions") {
      blocks.push(id);
    }
  }
  return blocks;
}

function PageFoot({ footer, name, reference, page, total }) {
  return (
    <footer>
      <div>{footer.text || name + " | Daily Site Report"}
        {footer.show_company_contacts && <small>office@example.test &middot; 020 7946 0123</small>}
      </div>
      <span>{reference} {footer.page_numbering === "page_of_total" && <> | Page {page} of {total}</>}</span>
    </footer>
  );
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
  const layout = sampleLayout(sections, definition.optional_sections);
  const workforce = layout.includes("workforce");
  const conditions = layout.includes("site_conditions");
  const pages = layout.includes("site_photographs") ? 2 : 1;
  const ref = (header.report_number === "compact" ? "#" : "Report ") + "1042 | " +
    (header.report_date === "long" ? "16 September 2026" : "2026-09-16");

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
          <small>Approximate &middot; Sample data</small>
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
              "--sample-title": contrastingText(primary) === "var(--sample-white)" ? primary : "var(--sample-type)",
              "--sample-accent": accent,
              "--sample-bg": branding.background_color,
              "--sample-on-primary": contrastingText(primary),
              "--sample-on-accent": contrastingText(accent),
            }}
          >
            <div className="proof-brand">
              <div>{url && <img src={url} alt="Company logo in sample" />}<b>{name}</b></div>
              <div>
                <strong>{header.heading}</strong>
                <b>{ref}</b>
                <small>Sample Report — Preview Only / Internal</small>
              </div>
            </div>
            {header.subtitle && <p>{header.subtitle}</p>}
            {header.show_company_information && <small>12 River Road, Bristol</small>}
            <div className="proof-project">
              <AppIcon name="company" />
              <div>
                <strong>Project information</strong>
                <b>Riverside Business Centre</b>
                RBC-042 &nbsp; | &nbsp; North wing &middot; Level two structure
              </div>
              <span><AppIcon name="check" />Approved</span>
            </div>
            {conditions && (
              <div className="proof-metrics">
                <div><AppIcon name="themeLight"/><small>Weather</small><b>Clear</b>Light winds</div>
                <div><AppIcon name="chart"/><small>Temperature</small><b>26°C</b></div>
                {workforce && <>
                  <div><AppIcon name="users"/><small>Workers</small><b>14</b></div>
                  <div><AppIcon name="clock"/><small>Man-hours</small><b>112</b></div>
                </>}
              </div>
            )}
            {proofSections(layout).map((row) => {
              const id = Array.isArray(row) ? row[0] : row;
              return (
                <div key={id}>
                  {id === "site_photographs" && (
                    <>
                      <PageFoot footer={footer} name={name} reference={ref} page={1} total={2} />
                      <div className="proof-brand proof-running">
                        <div>{url && <img src={url} alt="" />}<b>{name}</b></div>
                        <div><b>{header.heading}</b><small>{ref} &middot; Preview only</small></div>
                      </div>
                    </>
                  )}
                  {Array.isArray(row) ? (
                    <section>
                      <h4><AppIcon name="reports" />Site observations</h4>
                      <div className="proof-notes">
                        {row.map((key) => (
                          <div key={key}>
                            <strong><AppIcon name={sectionIcons[key]} />{sectionNames[key]}</strong>
                            <p>{notes[key]}</p>
                          </div>
                        ))}
                      </div>
                    </section>
                  ) : <SampleSection id={id} settings={settings} />}
                </div>
              );
            })}
            <PageFoot footer={footer} name={name} reference={ref} page={pages} total={pages} />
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
