/* @vitest-environment jsdom */
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  cleanup,
  fireEvent,
  render,
  screen,
  waitFor,
  within,
} from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter, Route, Routes } from "react-router-dom";
const state = vi.hoisted(() => ({
  rights: [],
  user: {
    email: "platform@example.test",
    status: "Active",
    is_platform_admin: true,
  },
}));
vi.mock("../../auth/context/AuthContext", () => ({
  useAuth: () => ({
    user: state.user,
    can: (name) => state.rights.includes(name),
  }),
  useCompany: () => ({ company: state.user.company }),
}));
vi.mock("../../../api/axiosClient", () => ({
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));
import api from "../../../api/axiosClient";
import DocumentTemplatesPage from "./DocumentTemplatesPage";
import SettingsPage from "./SettingsPage";
afterEach(() => cleanup());
describe("global UI settings", () => {
  it("persists appearance and navigation preferences and uses the platform security route", async () => {
    render(
      <MemoryRouter>
        <SettingsPage />
      </MemoryRouter>,
    );
    await userEvent.click(screen.getByLabelText("Dark"));
    await userEvent.click(screen.getByLabelText("Green"));
    await userEvent.click(screen.getByLabelText("Compact"));
    await userEvent.click(screen.getByLabelText("Collapse desktop sidebar"));
    expect(localStorage.getItem("ui.mode")).toBe('"dark"');
    expect(localStorage.getItem("ui.accent")).toBe('"green"');
    expect(localStorage.getItem("ui.density")).toBe('"compact"');
    expect(localStorage.getItem("ui.sidebarCollapsed")).toBe("true");
    expect(
      screen
        .getByRole("link", { name: /change password/i })
        .getAttribute("href"),
    ).toBe("/platform/profile/security");
  });
});

// Registry v1 fixture. Preserve primitive types and complete settings on writes.
const registry = {
  template_id: "daily_site_report_premium",
  schema_version: 1,
  mandatory_sections: [
    "report_identity",
    "project_information",
    "work_summary",
  ],
  section_order: [
    "site_conditions",
    "reported_progress",
    "workforce",
    "work_activities",
    "materials",
    "site_photographs",
    "issues_and_delays",
    "safety_notes",
    "visitor_notes",
    "general_notes",
    "review_information",
  ],
  defaults: {
    branding: {
      primary_color: "#18344A",
      accent_color: "#C2410C",
      background_color: "#FFFFFF",
    },
    header: {
      heading: "Daily Site Report",
      subtitle: null,
      show_logo: false,
      show_company_information: true,
      report_number: "labelled",
      report_date: "iso",
    },
    footer: {
      text: null,
      show_company_contacts: false,
      page_numbering: "page_of_total",
    },
    formatting: {
      paper: "a4_portrait",
      typography: "dejavu_sans",
      spacing: "comfortable",
      header_style: "rule",
      section_heading: "professional",
      progress: "bar",
    },
    photographs: {
      columns: 2,
      show_captions: true,
    },
  },
  options: {
    "branding.background_color": ["#FFFFFF"],
    "header.show_logo": [false, true],
    "header.report_number": ["labelled", "compact"],
    "header.report_date": ["iso", "long"],
    "footer.page_numbering": ["none", "page_of_total"],
    "formatting.paper": ["a4_portrait"],
    "formatting.typography": ["dejavu_sans"],
    "formatting.spacing": ["compact", "comfortable"],
    "formatting.header_style": ["rule", "panel"],
    "formatting.section_heading": ["professional", "plain"],
    "formatting.progress": ["text", "bar"],
    "photographs.columns": [1, 2],
  },
};
const record = (revision = 0) => {
  const defaults = {
    ...registry.defaults,
    sections: registry.section_order.map((id) => ({ id, visible: true })),
  };
  return {
    document_type: "daily_site_report",
    template_id: registry.template_id,
    schema_version: registry.schema_version,
    revision,
    using_defaults: revision === 0,
    stored_settings_valid: true,
    defaults,
    options: registry.options,
    mandatory_sections: registry.mandatory_sections,
    optional_sections: registry.section_order,
    settings: defaults,
  };
};

const url = "/v1/company/document-settings/daily_site_report";
const logoUrl = "/v1/company/logo";
function admin(id = 10, companyId = 3) {
  return {
    id,
    status: "Active",
    company: { id: companyId, status: "active", name: "Sample Ltd" },
    roles: ["company_admin"],
  };
}
function editor() {
  const cache = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const content = () => (
    <MemoryRouter initialEntries={["/settings/document-templates"]}>
      <QueryClientProvider client={cache}>
        <Routes>
          <Route path="/settings" element={<span>Preferences</span>} />
          <Route
            path="/settings/document-templates"
            element={<DocumentTemplatesPage />}
          />
        </Routes>
      </QueryClientProvider>
    </MemoryRouter>
  );
  return { ...render(content()), cache, content };
}

const byButton = (name) => screen.getByRole("button", { name });
const getSettings = (record) =>
  api.get.mockImplementation((path) =>
    path === logoUrl
      ? Promise.reject({ status: 404 })
      : Promise.resolve({ data: { data: record } }),
  );

describe("company document templates", () => {
  beforeEach(() => {
    state.user = admin();
    state.rights = ["company.view", "company.update"];
    getSettings(record());
  });
  afterEach(() => vi.resetAllMocks());

  it("cancels requests and keeps the draft on temporary failure", async () => {
    api.post
      .mockReturnValueOnce(new Promise(() => {}))
      .mockRejectedValueOnce({ status: 503 });
    const view = editor();
    const heading = await screen.findByLabelText(/Report heading/);
    fireEvent.change(heading, { target: { value: "Keep local" } });
    fireEvent.click(byButton("Generate PDF preview"));
    const { signal } = api.post.mock.calls[0][2];
    fireEvent.click(byButton("Cancel"));
    expect(signal.aborted).toBe(true);
    fireEvent.click(byButton("Generate PDF preview"));
    expect((await screen.findByRole("alert")).textContent).toMatch(
      /unavailable/,
    );
    expect(heading.value).toBe("Keep local");
    expect(
      within(screen.getByRole("complementary")).getByText("Design preview"),
    ).toBeTruthy();
    view.unmount();
  });

  it("generates an explicit draft PDF, marks changes and clears private URLs", async () => {
    const revoke = vi.fn();
    vi.stubGlobal(
      "URL",
      class extends URL {
        static createObjectURL() {
          return "blob:sample";
        }
        static revokeObjectURL = revoke;
      },
    );
    try {
      let finish;
      api.post.mockReturnValue(
        new Promise((resolve) => {
          finish = resolve;
        }),
      );
      const view = editor();
      const heading = await screen.findByLabelText(/Report heading/);
      fireEvent.change(heading, { target: { value: "Draft report" } });
      expect(api.post).not.toHaveBeenCalled();
      fireEvent.click(byButton("Generate PDF preview"));
      expect(byButton("Generating PDF...").disabled).toBe(true);
      expect(api.post).toHaveBeenCalledWith(
        url + "/preview",
        {
          template_id: registry.template_id,
          schema_version: registry.schema_version,
          audience: "internal",
          settings: {
            ...record().settings,
            header: { ...record().settings.header, heading: "Draft report" },
          },
        },
        expect.objectContaining({ responseType: "blob" }),
      );
      finish({ data: { type: "application/pdf" } });
      await screen.findByRole("alert");
      expect(heading.value).toBe("Draft report");
      const pdf = new Blob(["%PDF-1.7\n%%EOF"], { type: "application/pdf" });
      pdf.slice = (start, end) => ({
        text: async () => "%PDF-1.7\n%%EOF".slice(start, end),
      });
      api.post.mockResolvedValue({ data: pdf });
      fireEvent.click(byButton("Retry PDF preview"));
      const download = await screen.findByText("Download sample PDF");
      expect(download.download).toBe("daily-site-report-internal-sample.pdf");
      fireEvent.change(heading, { target: { value: "New draft" } });
      expect(screen.getByText(/Outdated PDF/)).toBeTruthy();
      fireEvent.change(screen.getByLabelText("Preview audience"), {
        target: { value: "client" },
      });
      expect(revoke).toHaveBeenCalledWith("blob:sample");
      expect(screen.queryByTitle(/sample PDF/)).toBeNull();
      fireEvent.click(byButton("Generate PDF preview"));
      await screen.findByText("Download sample PDF");
      expect(api.post.mock.calls.at(-1)[1].audience).toBe("client");
      view.unmount();
      expect(revoke).toHaveBeenCalledTimes(2);
      expect(api.put).not.toHaveBeenCalled();
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it("restricts navigation and direct access including mixed-role clients", async () => {
    const allowed = render(
      <MemoryRouter>
        <SettingsPage />
      </MemoryRouter>,
    );
    expect(
      screen
        .getByRole("link", { name: "Document Templates" })
        .getAttribute("href"),
    ).toBe("/settings/document-templates");
    allowed.unmount();
    for (const user of [
      { ...admin(), roles: ["client"] },
      { ...admin(), roles: ["company_admin", { name: "client" }] },
      { ...admin(), status: "Inactive" },
      { ...admin(), roles: ["employee"] },
      { ...admin(), company: { id: 3, status: "suspended" } },
    ]) {
      state.user = user;
      const link = render(
        <MemoryRouter>
          <SettingsPage />
        </MemoryRouter>,
      );
      expect(
        screen.queryByRole("link", { name: "Document Templates" }),
      ).toBeNull();
      link.unmount();
      const blocked = editor();
      expect(await screen.findByText("Preferences")).toBeTruthy();
      blocked.unmount();
    }
    state.user = admin();
    state.rights = [];
    editor();
    expect(await screen.findByText("Preferences")).toBeTruthy();
    expect(api.get).not.toHaveBeenCalled();
  });

  it("keeps read-only settings, logos and drafts scoped to the authenticated identity", async () => {
    state.rights = ["company.view"];
    const view = editor();
    const heading = await screen.findByLabelText(/Report heading/);
    expect(heading.matches(":disabled")).toBe(true);
    expect(screen.queryByText("Save changes")).toBeNull();
    expect(screen.queryByText("Reset to defaults")).toBeNull();
    expect(
      view.cache.getQueryData([
        "company-documents",
        3,
        10,
        "settings",
        "daily_site_report",
      ]),
    ).toBeTruthy();
    state.user = admin(11, 4);
    const next = record(3);
    next.settings = {
      ...next.settings,
      header: { ...next.settings.header, heading: "Second company report" },
    };
    getSettings(next);
    view.rerender(view.content());
    expect(screen.queryByDisplayValue("Daily Site Report")).toBeNull();
    expect(
      await screen.findByDisplayValue("Second company report"),
    ).toBeTruthy();
    expect(
      view.cache.getQueryData([
        "company-documents",
        4,
        11,
        "settings",
        "daily_site_report",
      ]).revision,
    ).toBe(3);
  });

  it("sends a complete typed document with a quoted revision, preserving mandatory sections", async () => {
    const user = userEvent;
    const base = record();
    const next = record(1);
    api.put.mockImplementation(async (_, body) => ({
      data: { data: { ...next, settings: body.settings } },
    }));
    api.delete.mockResolvedValue({ data: { data: record(2) } });
    editor();
    const heading = await screen.findByLabelText(/Report heading/);
    expect(byButton("Save changes").disabled).toBe(true);
    fireEvent.change(heading, { target: { value: "New internal heading" } });
    const event = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    expect(event.defaultPrevented).toBe(true);
    await user.click(screen.getByText("Report sections"));
    await user.click(byButton("Move Site conditions down"));
    await user.click(screen.getByRole("switch", { name: "Workforce" }));
    const preview = screen.getByRole("complementary");
    expect(preview.textContent).toContain("Work summary");
    expect(preview.textContent).not.toContain("Workforce");
    await user.click(
      screen.getByText("Site photographs", { selector: "summary" }),
    );
    await user.selectOptions(screen.getByLabelText("Photo layout"), "1");
    await user.click(byButton("Save changes"));
    await screen.findByText(/Revision 1/);
    const sections = base.settings.sections.slice();
    [sections[0], sections[1]] = [sections[1], sections[0]];
    sections[2] = { ...sections[2], visible: false };
    expect(api.put).toHaveBeenCalledWith(
      url,
      {
        template_id: base.template_id,
        schema_version: base.schema_version,
        settings: {
          ...base.settings,
          header: { ...base.settings.header, heading: "New internal heading" },
          photographs: { ...base.settings.photographs, columns: 1 },
          sections,
        },
      },
      { headers: { "If-Match": '"0"' } },
    );
    expect(byButton("Save changes").disabled).toBe(true);
    await user.click(byButton("Reset to defaults"));
    expect(api.delete).not.toHaveBeenCalled();
    await user.click(
      within(screen.getByRole("dialog")).getByRole("button", {
        name: "Reset to defaults",
      }),
    );
    await screen.findByText(/Revision 2/);
    expect(api.delete).toHaveBeenCalledWith(url, {
      headers: { "If-Match": '"1"' },
    });
    expect(heading.value).toBe(base.settings.header.heading);
  });

  it("preserves a draft through validation, network failures and a stale revision until explicit reload", async () => {
    const user = userEvent;
    const confirm = vi.spyOn(window, "confirm").mockReturnValue(false);
    api.put
      .mockRejectedValueOnce({
        status: 422,
        fieldErrors: {
          "settings.header.heading": ["Use a different heading."],
        },
      })
      .mockRejectedValueOnce({ status: null })
      .mockRejectedValueOnce({ status: 412 });
    editor();
    const heading = await screen.findByLabelText(/Report heading/);
    fireEvent.change(heading, { target: { value: "<b>Invalid</b>" } });
    await user.click(byButton("Save changes"));
    expect(api.put).not.toHaveBeenCalled();
    fireEvent.change(heading, { target: { value: "Keep this draft" } });
    await user.click(screen.getByRole("link", { name: "Settings" }));
    expect(confirm).toHaveBeenCalledOnce();
    confirm.mockRestore();
    await user.click(byButton("Save changes"));
    await waitFor(() =>
      expect(heading.getAttribute("aria-invalid")).toBe("true"),
    );
    await user.click(byButton("Save changes"));
    await screen.findByText(/changes are still here/i);
    await user.click(byButton("Save changes"));
    const reload = await screen.findByRole("button", {
      name: "Reload and review",
    });
    expect(heading.value).toBe("Keep this draft");
    expect(byButton("Save changes").disabled).toBe(true);
    getSettings(record(5));
    await user.click(reload);
    await screen.findByText(/Revision 5/);
    expect(heading.value).toBe(record().settings.header.heading);
    expect(api.put).toHaveBeenCalledTimes(3);
  });

  it("handles a missing settings migration without rendering a fake editor", async () => {
    api.get.mockRejectedValue({ status: 503 });
    editor();
    expect(await screen.findByText(/migration/i)).toBeTruthy();
    expect(screen.queryByLabelText(/Report heading/)).toBeNull();
  });
});
