export const sectionNames = {
  report_identity: "Report identity",
  project_information: "Project information",
  work_summary: "Work summary",
  site_conditions: "Site conditions",
  reported_progress: "Reported progress",
  workforce: "Workforce",
  work_activities: "Work activities",
  materials: "Materials",
  site_photographs: "Site photographs",
  issues_and_delays: "Issues and delays",
  safety_notes: "Safety notes",
  visitor_notes: "Visitor notes",
  general_notes: "General notes",
  review_information: "Review information",
};

export const optionsText = {
  a4_portrait: "A4 portrait",
  dejavu_sans: "DejaVu Sans",
  iso: "ISO (2026-12-21)",
  long: "Long (21 December 2026)",
  labelled: "Labelled (Report 42)",
  compact: "Compact",
  page_of_total: "Page 1 of 3",
  none: "None",
  1: "One column",
  2: "Two columns",
};

export const isHex = (value) => /^#[a-f0-9]{6}$/i.test(value);
const forbidden =
  /[<>\x00-\x1f\x7f]|(?:https?|file|javascript|data):|(?:^|\s)(?:[a-z]:[\\/]|[\\/]{2})/i; // eslint-disable-line no-control-regex

// The v1 resource supplies enums and defaults. Text constraints live in its request validator.
export const limits = {
  "header.heading": 80,
  "header.subtitle": 120,
  "footer.text": 160,
};
export const readField = (settings, path) => {
  const [group, name] = path.split(".");
  return settings[group][name];
};

export function validateTemplate(definition, settings) {
  const errors = {};
  for (const path of Object.keys(limits)) {
    const value = readField(settings, path) ?? "";
    if (path === "header.heading" && !value.trim())
      errors[path] = "Enter a heading.";
    else if (Array.from(value).length > limits[path])
      errors[path] = "Use at most " + limits[path] + " characters.";
    else if (forbidden.test(value))
      errors[path] = "Use plain text without markup, links or paths.";
  }
  for (const path of ["branding.primary_color", "branding.accent_color"]) {
    if (!isHex(readField(settings, path)))
      errors[path] = "Use a six-digit color such as #18344A.";
  }
  for (const [path, options] of Object.entries(definition.options)) {
    if (!options.includes(readField(settings, path)))
      errors[path] = "Choose a supported value.";
  }
  const ids = new Set(settings.sections.map((item) => item.id));
  if (
    ids.size !== definition.optional_sections.length ||
    settings.sections.length !== ids.size ||
    !definition.optional_sections.every((id) => ids.has(id)) ||
    settings.sections.some((item) => typeof item.visible !== "boolean")
  ) {
    errors.sections = "Reload the template to review its sections.";
  }
  return errors;
}

export function moveSection(sections, index, direction) {
  const copy = [...sections];
  const [row] = copy.splice(index, 1);
  copy.splice(index + direction, 0, row);
  return copy;
}

export function completeSettings(settings) {
  return {
    ...settings,
    header: {
      ...settings.header,
      heading: settings.header.heading.trim(),
      subtitle: settings.header.subtitle?.trim() || null,
    },
    footer: { ...settings.footer, text: settings.footer.text?.trim() || null },
  };
}

export function sampleLayout(sections, order) {
  const visible = sections.filter((row) => row.visible).map((row) => row.id);
  const standard = sections.every((row, index) => row.id === order[index]);
  const position = standard
    ? visible.filter((id) =>
        ["site_conditions", "reported_progress"].includes(id),
      ).length
    : 0;
  visible.splice(position, 0, "work_summary");
  return visible;
}
