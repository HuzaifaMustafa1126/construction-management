/* eslint-disable react/prop-types */
import { AppInput, AppSelect, AppIcon } from "../../../components/ui/AppUI";
import { Link } from "react-router-dom";
import { AppSwitch } from "../../../components/ui/Controls";
import {
  isHex,
  limits,
  moveSection,
  optionsText,
  readField,
  sectionNames,
} from "./reportTemplate";

function Block({ title, initial, children }) {
  return (
    <details open={initial} className="template-block">
      <summary>
        <AppIcon name="dropdown" />
        {title}
      </summary>
      <div className="template-fields">{children}</div>
    </details>
  );
}

function Sections({ definition, rows, update, readOnly }) {
  return (
    <>
      <div className="template-required">
        <strong>Always included</strong>
        <p>
          {definition.mandatory_sections
            .map((id) => sectionNames[id])
            .join(", ")}
        </p>
      </div>
      <ol className="template-order">
        {rows.map((row, index) => (
          <li key={row.id}>
            <AppSwitch
              name={"sections." + index + ".visible"}
              checked={row.visible}
              label={sectionNames[row.id]}
              onChange={() =>
                update(
                  rows.map((item) =>
                    item.id === row.id
                      ? { ...item, visible: !item.visible }
                      : item,
                  ),
                )
              }
            />
            {!readOnly &&
              [-1, 1].map((step) => {
                const label =
                  "Move " + sectionNames[row.id] + (step < 0 ? " up" : " down");
                return (
                  <button
                    type="button"
                    key={step}
                    className="icon-button"
                    title={label}
                    aria-label={label}
                    disabled={!rows[index + step]}
                    onClick={() => update(moveSection(rows, index, step))}
                  >
                    <AppIcon
                      name="dropdown"
                      className={step < 0 ? "template-up" : ""}
                    />
                  </button>
                );
              })}
          </li>
        ))}
      </ol>
      <small>
        Visibility only applies to content the recipient can already access.
      </small>
    </>
  );
}

export default function TemplateFields({
  definition,
  settings,
  onChange,
  errors,
  readOnly,
  logo,
}) {
  const value = (path) => readField(settings, path);
  const error = (path) => errors[path];
  const input = (path, label) => (
    <AppInput
      label={label}
      name={path}
      value={value(path) ?? ""}
      maxLength={limits[path]}
      required={path === "header.heading"}
      error={error(path)}
      onChange={(event) => onChange(path, event.target.value || null)}
    />
  );
  const toggle = (path, label, disabled = false) => (
    <div>
      <AppSwitch
        label={label}
        name={path}
        checked={value(path)}
        disabled={readOnly || disabled}
        onChange={(event) => onChange(path, event.target.checked)}
      />
      {error(path) && <small role="alert">{error(path)}</small>}
    </div>
  );
  const select = (path, label) => {
    const choices = definition.options[path];
    const caption = (item) =>
      optionsText[item] ||
      String(item)
        .replaceAll("_", " ")
        .replace(/^./, (s) => s.toUpperCase());
    if (choices.length === 1)
      return (
        <div className="profile-item">
          <small>{label}</small>
          <strong>{caption(choices[0])}</strong>
        </div>
      );
    return (
      <AppSelect
        label={label}
        name={path}
        value={value(path)}
        error={error(path)}
        onChange={(e) => onChange(path, choices[e.target.selectedIndex])}
      >
        {choices.map((choice) => (
          <option key={choice} value={choice}>
            {caption(choice)}
          </option>
        ))}
      </AppSelect>
    );
  };
  const color = (path, label) => (
    <div className="template-color">
      {!readOnly && (
        <input
          type="color"
          aria-label={label + " picker"}
          value={
            isHex(value(path))
              ? value(path)
              : readField(definition.defaults, path)
          }
          onChange={(e) => onChange(path, e.target.value.toUpperCase())}
        />
      )}
      <AppInput
        label={label}
        value={value(path)}
        name={path}
        maxLength={7}
        error={error(path)}
        spellCheck={false}
        onChange={(e) => onChange(path, e.target.value.toUpperCase())}
      />
    </div>
  );
  return (
    <>
      <Block title="Branding" initial>
        <div className="form-grid">
          {color("branding.primary_color", "Primary color")}
          {color("branding.accent_color", "Accent color")}
        </div>
        {toggle("header.show_company_information", "Show company information")}
        {toggle(
          "header.show_logo",
          "Show company logo",
          definition.options["header.show_logo"].length < 2,
        )}
        <small>
          {logo.isPending
            ? "Loading logo..."
            : logo.isError
              ? "Logo unavailable."
              : logo.data
                ? "Company logo available."
                : "No logo saved. The company name will appear."}{" "}
          <Link to="/company">
            {readOnly ? "Company Profile" : "Manage logo"}
          </Link>
        </small>
      </Block>
      <Block title="Header" initial>
        {input("header.heading", "Report heading")}
        {input("header.subtitle", "Subtitle")}
        <div className="form-grid">
          {select("header.report_number", "Report number")}
          {select("header.report_date", "Date format")}
          {select("formatting.header_style", "Header style")}
        </div>
      </Block>
      <Block title="Report sections">
        <Sections
          rows={settings.sections}
          definition={definition}
          readOnly={readOnly}
          update={(rows) => onChange("sections", rows)}
        />
      </Block>
      <Block title="Document formatting">
        <div className="form-grid">
          {select("formatting.typography", "Font")}
          {select("formatting.paper", "Page layout")}
          {select("formatting.spacing", "Spacing")}
          {select("formatting.section_heading", "Section headings")}
          {select("formatting.progress", "Progress presentation")}
        </div>
      </Block>
      <Block title="Site photographs">
        {select("photographs.columns", "Photo layout")}
        {toggle("photographs.show_captions", "Show photo captions")}
      </Block>
      <Block title="Footer">
        {input("footer.text", "Footer text")}
        {select("footer.page_numbering", "Page numbering")}
        {toggle("footer.show_company_contacts", "Show company contacts")}
      </Block>
    </>
  );
}
