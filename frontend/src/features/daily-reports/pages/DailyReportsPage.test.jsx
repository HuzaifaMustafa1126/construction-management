/* @vitest-environment jsdom */
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes, useNavigate } from "react-router-dom";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

const state = vi.hoisted(() => ({ permissions: ["daily_reports.view"], user: { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }, projects: { data: { data: [{ id: 10, name: "Tower", code: "T-1" }] } }, reports: {}, mutateAsync: vi.fn() }));
vi.mock("../../auth/context/AuthContext", () => ({ useAuth: () => ({ user: state.user, can: (permission) => state.permissions.includes(permission) }) }));
vi.mock("../hooks/useReportProjectOptions", () => ({ useReportProjectOptions: () => ({ query: state.projects, selected: {}, enabled: true }) }));
const collection = vi.hoisted(() => vi.fn());
vi.mock("../hooks/useDailyReports", async (original) => ({
  ...(await original()),
  useDailyReportCollection: (params) => (collection(params), { isSuccess: !state.reports.error, isError: !!state.reports.error, ...state.reports }),
  useDailyReportMutation: () => ({ mutateAsync: state.mutateAsync, isPending: false }),
}));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn() } }));
const detail = vi.hoisted(() => ({ query: {}, refetch: vi.fn() }));
vi.mock("../hooks/useDailyReportDetails", () => ({ useDailyReportDetails: () => detail.query }));
import DailyReportsPage from "./DailyReportsPage";
import DailyReportDetailsPage from "./DailyReportDetailsPage";
import EditDailyReportPage from "./EditDailyReportPage";
import DailyReportForm from "../components/DailyReportForm";
import ReportPdfDownload from "../components/ReportPdfDownload";
import { dailyReportsApi } from "../api/dailyReportsApi";
import { clearReportRecovery, readReportRecovery, reportDraftScope, writeReportRecovery } from "../utils/reportDraftRecovery";

afterEach(() => { cleanup(); clearReportRecovery(); vi.restoreAllMocks(); vi.unstubAllGlobals(); vi.clearAllMocks(); state.permissions = ["daily_reports.view"]; state.user = { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }; });
const draw = (route = "/daily-reports?project=10") => render(<MemoryRouter initialEntries={[route]}><DailyReportsPage/></MemoryRouter>);
function EditorDestination() {
  const navigate = useNavigate();
  return <><h1>Editor destination</h1><button type="button" onClick={() => navigate(-1)}>Return to directory</button></>;
}
describe("structured report form", () => {
  it("submits an unchanged draft once after confirmation without sending a PATCH", async () => {
    const report = { id: 18, status: "draft", project: { id: 10 }, title: "Foundation", report_date: "2026-10-28", work_completed: "Placed concrete", workers: [] };
    let finish;
    const submit = vi.fn().mockImplementation(() => new Promise((resolve) => { finish = resolve; }));
    const save = vi.fn();
    const submitted = vi.fn();
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" onSubmit={save} onSubmitForReview={submit} onSubmitted={submitted} />
    </QueryClientProvider>);
    await userEvent.click(screen.getByRole("button", { name: "Submit for review" }));
    expect(submit).not.toHaveBeenCalled();
    const confirm = within(screen.getByRole("dialog")).getByRole("button", { name: "Submit for review" });
    fireEvent.click(confirm);
    fireEvent.click(confirm);
    await waitFor(() => expect(submit).toHaveBeenCalledExactlyOnceWith(18));
    expect(save).not.toHaveBeenCalled();
    await act(async () => finish({ ...report, status: "submitted" }));
    expect(submitted).toHaveBeenCalledExactlyOnceWith({ ...report, status: "submitted" });
  });
  it("waits for autosave and acknowledges newer corrections before resubmitting the same report", async () => {
    const report = {
      id: 18, status: "changes_required", project: { id: 10 }, title: "Foundation", report_date: "2026-10-28",
      work_completed: "Placed concrete", workers: [], review_notes: "Clarify the cure time.",
    };
    let release;
    const onSave = vi.fn()
      .mockImplementationOnce(() => new Promise((resolve) => { release = resolve; }))
      .mockImplementation((_project, patch) => Promise.resolve({ ...report, title: "Foundation revised", ...patch }));
    const submit = vi.fn().mockResolvedValue({ ...report, status: "submitted", review_notes: null });
    const submitted = vi.fn();
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes"
        onSubmit={onSave} onSubmitForReview={submit} onSubmitted={submitted} />
    </QueryClientProvider>);
    expect(screen.getByText("Clarify the cure time.")).toBeTruthy();
    fireEvent.change(screen.getByLabelText(/Report title/), { target: { value: "Foundation revised" } });
    await waitFor(() => expect(onSave).toHaveBeenCalledTimes(1), { timeout: 4500 });
    fireEvent.change(screen.getByLabelText("General notes"), { target: { value: "Cure for seven days" } });
    await userEvent.click(screen.getByRole("button", { name: "Resubmit for review" }));
    const dialog = screen.getByRole("dialog", { name: "Resubmit for review" });
    await userEvent.click(within(dialog).getByRole("button", { name: "Resubmit for review" }));
    expect(submit).not.toHaveBeenCalled();
    await act(async () => release({ ...report, title: "Foundation revised" }));
    await waitFor(() => expect(submitted).toHaveBeenCalledWith(expect.objectContaining({ status: "submitted", review_notes: null })));
    expect(onSave).toHaveBeenLastCalledWith("10", { general_notes: "Cure for seven days" });
    expect(onSave).toHaveBeenCalledTimes(2);
    expect(submit).toHaveBeenCalledExactlyOnceWith(18);
    expect(onSave.mock.invocationCallOrder[1]).toBeLessThan(submit.mock.invocationCallOrder[0]);
    expect(readReportRecovery(reportDraftScope(state.user, 18), "10")).toBeNull();
  }, 10000);
  it("blocks submission when the current form is invalid", async () => {
    const report = { id: 18, status: "draft", project: { id: 10 }, title: "Foundation", report_date: "2026-10-28", work_completed: "Placed concrete", workers: [] };
    const submit = vi.fn();
    const save = vi.fn();
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" onSubmit={save} onSubmitForReview={submit} />
    </QueryClientProvider>);
    fireEvent.change(screen.getByLabelText(/Report title/), { target: { value: "" } });
    await userEvent.click(screen.getByRole("button", { name: "Submit for review" }));
    await userEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Submit for review" }));
    expect(await screen.findByText("Title is required.")).toBeTruthy();
    expect(submit).not.toHaveBeenCalled();
    expect(save).not.toHaveBeenCalled();
  });
  it("shows draft hours and sends only changed fields without clearing restricted collections", async () => {
    const report = {
      id: 8, project: { id: 10, name: "Tower" }, report_date: "2026-10-28", title: "Foundation",
      work_completed: "Rebar installed", workers: [{ worker_type: "mason", workers_present: 3, hours: "0.20" }],
      activities: [{ id: 12, description: "Rebar" }],
    };
    const onSubmit = vi.fn().mockImplementation((_project, patch) => Promise.resolve({ ...report, ...patch }));
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes" onSubmit={onSubmit} />
    </QueryClientProvider>);
    expect(screen.getByLabelText("Man-hours").value).toBe("0.60");
    expect(screen.getByRole("button", { name: "Remove activity" }).disabled).toBe(true);
    expect(screen.queryByText("Materials used")).toBeNull();
    const hours = screen.getByLabelText("Average hours per worker");
    await userEvent.clear(hours);
    await userEvent.type(hours, "0.10");
    expect(screen.getByLabelText("Man-hours").value).toBe("0.30");
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith("10", {
      workers: [{ worker_type: "mason", workers_present: 3, hours: "0.10" }],
    }));
  });
  it("keeps an incomplete new draft local and restores it only on request", async () => {
    const onSubmit = vi.fn();
    const scope = reportDraftScope(state.user, null, "recovery-test");
    const form = () => <QueryClientProvider client={new QueryClient()}>
      <DailyReportForm draftId="recovery-test" fixedProjectId="10" onSubmit={onSubmit} />
    </QueryClientProvider>;
    const first = render(form());
    await userEvent.type(screen.getByLabelText(/Report title/), "Incomplete");
    await waitFor(() => expect(readReportRecovery(scope, "10")?.values.title).toBe("Incomplete"));
    expect(readReportRecovery(scope, "11")).toBeNull();
    first.unmount();
    render(form());
    expect(screen.getByRole("dialog", { name: "Recover draft" })).toBeTruthy();
    expect(screen.getByLabelText(/Report title/).value).toBe("");
    await userEvent.click(screen.getByRole("button", { name: "Restore draft" }));
    expect(screen.getByLabelText(/Report title/).value).toBe("Incomplete");
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));
    expect(onSubmit).not.toHaveBeenCalled();
  });
  it("applies only the latest unsaved values after an in-flight save", async () => {
    const report = {
      id: 8, updated_at: "initial", project: { id: 10 }, report_date: "2026-10-28", title: "Foundation",
      work_completed: "Rebar installed", workers: [],
    };
    let acknowledge;
    const onSubmit = vi.fn()
      .mockImplementationOnce(() => new Promise((resolve) => { acknowledge = resolve; }))
      .mockImplementation((_project, patch) => Promise.resolve({ ...report, ...patch, title: "First edit", updated_at: "second" }));
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes" onSubmit={onSubmit} />
    </QueryClientProvider>);
    const title = screen.getByLabelText(/Report title/);
    await userEvent.clear(title);
    await userEvent.type(title, "First edit");
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    await userEvent.type(screen.getByLabelText("General notes"), "Edited while saving");
    expect(onSubmit).toHaveBeenCalledTimes(1);
    await act(async () => acknowledge({ ...report, title: "First edit", updated_at: "first" }));
    expect(screen.getByLabelText("General notes").value).toBe("Edited while saving");
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(onSubmit).toHaveBeenLastCalledWith("10", { general_notes: "Edited while saving" }));
    expect(onSubmit).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(screen.getByText("All changes saved")).toBeTruthy());
  });
  it("requires a decision for stale recovery and preserves unrelated newer server fields", async () => {
    const report = {
      id: 8, project: { id: 10 }, report_date: "2026-10-28", title: "Server title",
      work_completed: "New server content", workers: [], updated_at: "new",
    };
    const scope = reportDraftScope(state.user, report.id);
    writeReportRecovery(scope, {
      values: { project_id: "10", title: "Local title", work_completed: "Old server content" },
      baseline: { project_id: "10", title: "Old title", work_completed: "Old server content" },
      updatedAt: "old", savedAt: Date.now(),
    });
    const onSubmit = vi.fn().mockImplementation((_project, patch) => Promise.resolve({ ...report, ...patch }));
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes" onSubmit={onSubmit} />
    </QueryClientProvider>);
    expect(screen.getByRole("dialog", { name: "Draft recovery conflict" })).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "Restore for review" }));
    expect(screen.getByLabelText(/Completed work/).value).toBe("New server content");
    expect(onSubmit).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith("10", { title: "Local title" }));
  });
  it("creates one valid server draft automatically and hands off the returned ID", async () => {
    const onCreated = vi.fn();
    const onSubmit = vi.fn().mockImplementation((_project, payload) => Promise.resolve({
      ...payload, id: 32, project: { id: 10 }, status: "draft",
    }));
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm draftId="automatic-create" fixedProjectId="10" onSubmit={onSubmit} onCreated={onCreated} />
    </QueryClientProvider>);
    fireEvent.change(screen.getByLabelText(/Report date/), { target: { value: "2026-12-23" } });
    await userEvent.type(screen.getByLabelText(/Report title/), "New draft");
    await userEvent.type(screen.getByLabelText(/Completed work/), "Set forms");
    await waitFor(() => expect(onCreated).toHaveBeenCalledWith(expect.objectContaining({ id: 32 }), "10"), { timeout: 5000 });
    expect(onSubmit).toHaveBeenCalledTimes(1);
    expect(onSubmit.mock.calls[0][1].workers).toEqual([]);
    expect(readReportRecovery(reportDraftScope(state.user, null, "automatic-create"), "10")).toBeNull();
  }, 10000);
  it.each([{ kind: "network" }, { status: 408, kind: "server" }])("reconciles uncertain creation %j without applying the draft to a matching report", async (error) => {
    const onCreated = vi.fn();
    const onSubmit = vi.fn().mockRejectedValue(error);
    const list = vi.spyOn(dailyReportsApi, "list").mockResolvedValue({ data: [{ id: 44 }], meta: { total: 1 } });
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}>
      <DailyReportForm draftId="uncertain-create" fixedProjectId="10" onSubmit={onSubmit} onCreated={onCreated} />
    </QueryClientProvider></MemoryRouter>);
    fireEvent.change(screen.getByLabelText(/Report date/), { target: { value: "2026-12-23" } });
    await userEvent.type(screen.getByLabelText(/Report title/), "New draft");
    await userEvent.type(screen.getByLabelText(/Completed work/), "Set forms");
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));
    const reconcile = await screen.findByRole("button", { name: "Check existing reports" });
    expect(screen.getByRole("button", { name: "Save draft" }).disabled).toBe(true);
    expect(readReportRecovery(reportDraftScope(state.user, null, "uncertain-create"), "10")).toMatchObject({
      values: { title: "New draft", work_completed: "Set forms" },
      uncertain: { projectId: "10", date: "2026-12-23" },
    });
    await userEvent.click(reconcile);
    expect(list).toHaveBeenCalledWith("10", { date: "2026-12-23", per_page: 1 });
    expect((await screen.findByRole("link", { name: "View existing report" })).getAttribute("href")).toBe("/daily-reports/44?project=10");
    expect(screen.getByRole("button", { name: "Save draft" }).disabled).toBe(true);
    expect(onSubmit).toHaveBeenCalledTimes(1);
    expect(onCreated).not.toHaveBeenCalled();
  });
  it("keeps validation feedback and avoids retrying an unchanged rejected payload", async () => {
    const report = {
      id: 8, project: { id: 10 }, report_date: "2026-10-28", title: "Foundation",
      work_completed: "Rebar installed", workers: [],
    };
    const onSubmit = vi.fn().mockRejectedValue({ status: 422, kind: "validation", fieldErrors: { report_date: ["A report already exists for this date."] } });
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes" onSubmit={onSubmit} />
    </QueryClientProvider>);
    fireEvent.change(screen.getByLabelText(/Report date/), { target: { value: "2026-12-23" } });
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("A report already exists for this date.")).toBeTruthy();
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 3100)); });
    expect(onSubmit).toHaveBeenCalledTimes(1);
    expect(screen.getByLabelText(/Report date/).value).toBe("2026-12-23");
  }, 10000);
  it("resumes eligible offline changes and stops autosaving after access is denied", async () => {
    const report = {
      id: 8, project: { id: 10 }, report_date: "2026-10-28", title: "Foundation",
      work_completed: "Rebar installed", workers: [],
    };
    const onSubmit = vi.fn().mockRejectedValue({ status: 403, kind: "forbidden" });
    render(<QueryClientProvider client={new QueryClient()}>
      <DailyReportForm initialValues={report} fixedProjectId="10" submitLabel="Save changes" onSubmit={onSubmit} />
    </QueryClientProvider>);
    act(() => window.dispatchEvent(new Event("offline")));
    await userEvent.type(screen.getByLabelText("General notes"), "Offline edit");
    await waitFor(() => expect(readReportRecovery(reportDraftScope(state.user, report.id), "10")?.values.general_notes).toBe("Offline edit"));
    expect(onSubmit).not.toHaveBeenCalled();
    act(() => window.dispatchEvent(new Event("online")));
    expect(await screen.findByText("Editing no longer available", {}, { timeout: 5000 })).toBeTruthy();
    expect(onSubmit).toHaveBeenCalledTimes(1);
    expect(screen.getByRole("button", { name: "Save changes" }).disabled).toBe(true);
    expect(screen.getByLabelText("General notes").value).toBe("Offline edit");
  }, 10000);
});
describe("daily report workflow controls", () => {
  const report = {
    id: 18, project: { id: 10, name: "Tower" }, title: "Foundation", report_date: "2026-10-28",
    work_completed: "Placed concrete", workers: [], status: "submitted", is_client_visible: false, creator: { id: 9, name: "Owner" },
  };
  const view = () => <QueryClientProvider client={new QueryClient()}>
    <MemoryRouter initialEntries={["/daily-reports/18?project=10"]}>
      <Routes><Route path="/daily-reports/:id" element={<DailyReportDetailsPage />} /></Routes>
    </MemoryRouter>
  </QueryClientProvider>;
  function openAs(roles, overrides = {}) {
    state.user = { ...state.user, roles };
    state.permissions = ["daily_reports.view", "daily_reports.approve", "site_reports.update"];
    detail.query = { data: { ...report, ...overrides }, refetch: detail.refetch };
    state.mutateAsync.mockImplementation(({ action, payload }) => action(payload));
    return render(view());
  }
  it.each([
    ["draft", "Edit report"],
    ["draft", "Submit for review"],
    ["changes_required", "Resubmit for review"],
  ])("restores directory filters for a %s report after %s", async (status, action) => {
    state.permissions = ["daily_reports.view", "site_reports.update"];
    const row = { ...report, status, creator: { id: 2, name: "Owner" } };
    detail.query = { data: row };
    state.reports = { data: { data: [row], meta: { current_page: 2, last_page: 2, total: 16 } } };
    state.mutateAsync.mockImplementation(async (input) => {
      detail.query = { data: typeof input === "object"
        ? { ...row, ...input.payload }
        : { ...row, status: "submitted" } };
      return detail.query.data;
    });
    const path = `/daily-reports?project=10&period=custom&date_from=2026-10-01&date_to=2026-10-31&search=Foundation&status=${status}&page=2`;
    render(<QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/daily-reports" element={<DailyReportsPage />} />
          <Route path="/daily-reports/:id" element={<DailyReportDetailsPage />} />
          <Route path="/daily-reports/:id/edit" element={<EditDailyReportPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>);
    await userEvent.click(screen.getByRole("link", { name: "Foundation" }));
    await userEvent.click(await screen.findByRole("link", { name: action }));
    if (action === "Edit report") {
      fireEvent.change(await screen.findByLabelText(/Report title/), { target: { value: "Foundation corrected" } });
      await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
      await waitFor(() => expect(state.mutateAsync).toHaveBeenCalledWith({ payload: { title: "Foundation corrected" } }));
      await waitFor(() => expect(screen.getByRole("button", { name: "Cancel" }).disabled).toBe(false));
      await userEvent.click(screen.getByRole("button", { name: "Cancel" }));
    } else {
      const dialog = within(await screen.findByRole("dialog", { name: action }));
      await userEvent.click(dialog.getByRole("button", { name: action }));
      await waitFor(() => expect(state.mutateAsync).toHaveBeenCalledWith(18));
    }
    const back = await screen.findByRole("link", { name: "Back" });
    expect(back.getAttribute("href")).toBe(path);
    await userEvent.click(back);
    await waitFor(() => expect(collection).toHaveBeenLastCalledWith({
      project_id: "10", search: "Foundation", status, date_from: "2026-10-01", date_to: "2026-10-31", page: 2, per_page: 15,
    }));
  });
  it("preserves zero values, unknown totals and historical material and activity values", () => {
    const pdf = vi.spyOn(dailyReportsApi, "pdf");
    openAs(["company_admin"], {
      status: "approved", temperature: "0.0", progress_percentage: 0, total_workers_present: 0, total_man_hours: null,
      workers: [{ worker_type: "mason", workers_present: 0, hours: "0.00", man_hours: null }],
      activities: [{ id: 1, description: "Pour concrete", phase_name_snapshot: "Former phase", task_name: "Current task", quantity: "0.000", progress_percentage: "0.00" }],
      materials: [{ material_id: 2, material_name_snapshot: "Retired mix", quantity: "2.100", unit_snapshot: "m³" }],
    });
    expect(screen.getByText("0.0 °C")).toBeTruthy();
    expect(screen.getByText("Unknown")).toBeTruthy();
    expect(screen.getByText("Former phase")).toBeTruthy();
    expect(screen.queryByText("Current task")).toBeNull();
    expect(screen.getByText("Retired mix")).toBeTruthy();
    expect(screen.getByText("2.100")).toBeTruthy();
    expect(screen.queryByText("PDF export is currently unavailable.")).toBeNull();
    expect(screen.queryByRole("button", { name: "Download PDF" })).toBeNull();
    expect(pdf).not.toHaveBeenCalled();
  });
  it("loads history on demand and requests the next retained page from the server", async () => {
    const history = vi.spyOn(dailyReportsApi, "history").mockImplementation((_project, _report, { page }) => Promise.resolve({
      data: [{ id: page, label: page === 1 ? "Changes requested" : "Submitted", actor: null,
        review_notes: page === 1 ? "Check formwork" : null, new_status: page === 1 ? "changes_required" : "submitted" }],
      meta: { current_page: page, last_page: 2 },
    }));
    openAs(["company_admin"]);
    expect(history).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole("button", { name: "Show history" }));
    expect(await screen.findByText("Check formwork")).toBeTruthy();
    expect(screen.getByText(/Actor unavailable/)).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "Next" }));
    expect(await screen.findByText("Page 2 of 2")).toBeTruthy();
    expect(history).toHaveBeenLastCalledWith("10", "18", { page: 2 }, expect.any(AbortSignal));
  });
  it("keeps history and internal projections hidden from mixed-role clients", () => {
    const history = vi.spyOn(dailyReportsApi, "history");
    openAs(["company_admin", "client"], {
      status: "approved", is_client_visible: true, temperature: "5.0", issues: "Internal issue",
      materials: [{ material_name_snapshot: "Internal material" }], workers: [{ worker_type: "mason", workers_present: 3, hours: "7.50" }],
    });
    expect(screen.getByText("5.0 °C")).toBeTruthy();
    expect(screen.queryByText("Internal issue")).toBeNull();
    expect(screen.queryByText("Internal material")).toBeNull();
    expect(screen.queryByText("7.50")).toBeNull();
    expect(screen.queryByRole("button", { name: "Show history" })).toBeNull();
    expect(history).not.toHaveBeenCalled();
  });
  it("uses the supplied PDF filename and releases the temporary object URL", async () => {
    const pdf = vi.spyOn(dailyReportsApi, "pdf").mockResolvedValue({ blob: new Blob(), filename: "Server-report.pdf" });
    const revoke = vi.fn();
    vi.stubGlobal("URL", class extends URL {
      static createObjectURL() { return "blob:report"; }
      static revokeObjectURL = revoke;
    });
    let filename;
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function () { filename = this.download; });
    const page = render(<QueryClientProvider client={new QueryClient()}>
      <ReportPdfDownload projectId="10" reportId="18" available />
    </QueryClientProvider>);
    await userEvent.click(screen.getByRole("button", { name: "Download PDF" }));
    await waitFor(() => expect(filename).toBe("Server-report.pdf"));
    expect(pdf).toHaveBeenCalledExactlyOnceWith("10", "18", expect.any(AbortSignal));
    page.unmount();
    expect(revoke).toHaveBeenCalledExactlyOnceWith("blob:report");
  });
  it("offers a PDF beside Back to an eligible client", () => {
    openAs(["client"], { status: "approved", is_client_visible: true, pdf_download_available: true });
    const back = screen.getByRole("link", { name: "Back" });
    expect(back.nextElementSibling).toBe(screen.getByRole("button", { name: "Download PDF" }));
  });
  it("downloads from the directory without activating the row", async () => {
    const downloadable = { ...report, status: "approved", pdf_download_available: true };
    state.reports = { data: { data: [downloadable, { ...downloadable, id: 19, title: "Unavailable", pdf_download_available: false }] } };
    const pdf = vi.spyOn(dailyReportsApi, "pdf").mockResolvedValue({ blob: new Blob(), filename: "Approved-report.pdf" });
    vi.stubGlobal("URL", class extends URL {
      static createObjectURL() { return "blob:directory-report"; }
      static revokeObjectURL() {}
    });
    const download = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});
    render(<QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={["/daily-reports?project=10&page=2"]}>
        <Routes>
          <Route path="/daily-reports" element={<DailyReportsPage />} />
          <Route path="/daily-reports/:id" element={<h1>Report details destination</h1>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>);
    const button = screen.getByRole("button", { name: "Download PDF" });
    expect(button.getAttribute("title")).toBe("Download PDF");
    await userEvent.click(button);
    await waitFor(() => expect(download).toHaveBeenCalledTimes(1));
    expect(pdf).toHaveBeenCalledExactlyOnceWith(10, 18, expect.any(AbortSignal));
    expect(screen.queryByText("Report details destination")).toBeNull();
  });
  it("requires feedback for changes and resets publication after switching decisions", async () => {
    const api = vi.spyOn(dailyReportsApi, "review").mockResolvedValue(report);
    openAs(["company_admin"]);
    await userEvent.click(screen.getByRole("button", { name: "Review" }));
    const modal = within(screen.getByRole("dialog"));
    const publication = () => modal.getByRole("switch", { name: "Publish to clients" });
    expect(publication().checked).toBe(false);
    await userEvent.click(publication());
    expect(modal.getByRole("button", { name: "Approve & Publish" })).toBeTruthy();
    await userEvent.click(modal.getByRole("radio", { name: "Request changes" }));
    expect(modal.queryByRole("switch")).toBeNull();
    const notes = modal.getByLabelText("Correction feedback");
    fireEvent.change(notes, { target: { value: "   " } });
    await userEvent.click(modal.getByRole("button", { name: "Request Changes" }));
    expect(modal.getByText("Enter feedback explaining the changes needed.")).toBeTruthy();
    expect(api).not.toHaveBeenCalled();
    await userEvent.click(modal.getByRole("radio", { name: "Approve report" }));
    expect(publication().checked).toBe(false);
    await userEvent.click(modal.getByRole("radio", { name: "Request changes" }));
    fireEvent.change(notes, { target: { value: "  Clarify the cure time.  " } });
    await userEvent.click(modal.getByRole("button", { name: "Request Changes" }));
    expect(api).toHaveBeenCalledExactlyOnceWith("10", "18", { action: "request_changes", review_notes: "Clarify the cure time." });
  });
  it.each([
    [["company_admin"], false, { action: "approve", review_notes: null }],
    [["company_admin"], true, { action: "approve", review_notes: null, publish_to_clients: true }],
    [["project_manager"], false, { action: "approve", review_notes: null }],
  ])("only sends combined publication with explicit authorized opt-in", async (roles, publish, payload) => {
    const api = vi.spyOn(dailyReportsApi, "review").mockResolvedValue(report);
    openAs(roles);
    await userEvent.click(screen.getByRole("button", { name: "Review" }));
    const modal = within(screen.getByRole("dialog"));
    if (publish) await userEvent.click(modal.getByRole("switch"));
    if (!roles.includes("company_admin")) expect(modal.queryByRole("switch")).toBeNull();
    await userEvent.click(modal.getByRole("button", { name: publish ? "Approve & Publish" : "Approve Report" }));
    expect(api).toHaveBeenCalledExactlyOnceWith("10", "18", payload);
  });
  it("opens the existing review dialog from the table and defaults publication off on reopening", async () => {
    state.user = { ...state.user, roles: ["company_admin"] };
    state.permissions = ["daily_reports.view", "daily_reports.approve"];
    state.reports = { data: { data: [report] } };
    detail.query = { data: report };
    render(<QueryClientProvider client={new QueryClient()}>
      <MemoryRouter initialEntries={["/daily-reports?project=10"]}>
        <Routes>
          <Route path="/daily-reports" element={<DailyReportsPage />} />
          <Route path="/daily-reports/:id" element={<DailyReportDetailsPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>);
    await userEvent.click(screen.getByRole("button", { name: "Review Foundation" }));
    const modal = within(await screen.findByRole("dialog", { name: "Review daily report" }));
    expect(modal.getByText("Foundation")).toBeTruthy();
    expect(modal.getByText("Tower")).toBeTruthy();
    const publication = modal.getByRole("switch", { name: "Publish to clients" });
    expect(publication.checked).toBe(false);
    await userEvent.click(publication);
    expect(publication.checked).toBe(true);
    await userEvent.click(modal.getByRole("button", { name: "Cancel" }));
    await userEvent.click(screen.getByRole("button", { name: "Review" }));
    expect(within(screen.getByRole("dialog")).getByRole("switch").checked).toBe(false);
  });
  it.each([[false, "Publish to clients", "Publish"], [true, "Unpublish from clients", "Unpublish"]])(
    "confirms publication changes separately from approval", async (visible, label, confirm) => {
      const api = vi.spyOn(dailyReportsApi, "visibility").mockResolvedValue(report);
      openAs(["company_admin"], { status: "approved", is_client_visible: visible });
      await userEvent.click(screen.getByRole("button", { name: label }));
      expect(api).not.toHaveBeenCalled();
      await userEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: confirm }));
      expect(api).toHaveBeenCalledExactlyOnceWith("10", "18", !visible);
    },
  );
  it("closes a stale review dialog and hides workflow controls and feedback for mixed-role clients", async () => {
    const page = openAs(["company_admin"]);
    await userEvent.click(screen.getByRole("button", { name: "Review" }));
    detail.query = { data: { ...report, status: "changes_required", review_notes: "Internal feedback" }, refetch: detail.refetch };
    state.user = { ...state.user, roles: ["company_admin", "client"] };
    page.rerender(view());
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.queryByText("Internal feedback")).toBeNull();
    expect(screen.queryByRole("link", { name: "Edit report" })).toBeNull();
    expect(screen.queryByRole("link", { name: "Resubmit for review" })).toBeNull();
  });
});
describe("daily reports list", () => {
  it("debounces title search, resets pagination, and clears filters", async () => {
    state.reports = { data: { data: [], meta: { current_page: 2, last_page: 3, total: 35 } }, refetch: vi.fn() };
    draw("/daily-reports?project=10&status=submitted&page=2");
    expect(collection).toHaveBeenLastCalledWith({ project_id: "10", status: "submitted", page: 2, per_page: 15 });
    await userEvent.type(screen.getByLabelText("Search title"), "concrete");
    await waitFor(() => expect(collection).toHaveBeenLastCalledWith({
      project_id: "10", status: "submitted", search: "concrete", page: 1, per_page: 15,
    }));
    await userEvent.click(screen.getByRole("button", { name: "Clear filters" }));
    expect(collection).toHaveBeenLastCalledWith({ page: 1, per_page: 15 });
  });
  it("removes management and attribution for a client with administrator grants", () => {
    state.permissions = ["daily_reports.view", "daily_reports.create", "site_reports.update", "site_reports.delete"];
    state.user = { ...state.user, roles: ["company_admin", "client"] };
    state.reports = { data: { data: [{
      id: 9, project: { id: 10, name: "Tower" }, title: "Published report",
      status: "approved", creator: { name: "Internal author" },
    }] } };
    draw();
    expect(screen.getByRole("link", { name: "Published report" }).getAttribute("href"))
      .toBe("/daily-reports/9?project=10");
    expect(screen.queryByText("New Report")).toBeNull();
    expect(screen.queryByText("Created by")).toBeNull();
    expect(screen.queryByText("Internal author")).toBeNull();
    expect(screen.queryByText("Actions", { selector: "summary" })).toBeNull();
  });
  it("renders project-scoped server data and hides mutation controls", () => { state.reports = { data: { data: [{ id: 8, report_date: "2026-10-28", project: { id: 10, name: "Tower" }, title: "Foundation", creator: { id: 2, name: "Supervisor" }, total_workers_present: 12, work_completed: "Rebar installed", status: "draft" }], meta: { current_page: 1, last_page: 1, total: 1 } }, refetch: vi.fn() }; draw(); expect(screen.getByText("Foundation")).toBeTruthy(); expect(screen.queryByText("New Report")).toBeNull(); expect(screen.queryByLabelText("Delete Foundation")).toBeNull(); });
  it("opens the report from a row click while keeping edit and deletion independent", async () => {
    state.permissions = ["daily_reports.view", "daily_reports.create", "site_reports.update", "site_reports.delete"];
    state.user = { ...state.user, roles: ["company_admin"] };
    const report = { id: 9, report_date: "2026-10-28", project: { id: 10, name: "Tower" }, title: "Admin report", creator: { id: 3 }, status: "draft" };
    state.reports = { data: { data: [report] } };
    render(<MemoryRouter initialEntries={["/daily-reports?project=10&search=Admin"]}>
      <Routes>
        <Route path="/daily-reports" element={<DailyReportsPage />} />
        <Route path="/daily-reports/:id" element={<h1>Report details destination</h1>} />
        <Route path="/daily-reports/:id/edit" element={<EditorDestination />} />
      </Routes>
    </MemoryRouter>);
    expect(screen.getByText("New Report")).toBeTruthy();
    expect(screen.getByRole("link", { name: "Admin report" }).getAttribute("href")).toBe("/daily-reports/9?project=10");
    expect(screen.queryByRole("button", { name: "Review Admin report" })).toBeNull();
    await userEvent.click(screen.getByRole("button", { name: "Edit Admin report" }));
    expect(await screen.findByText("Editor destination")).toBeTruthy();
    await userEvent.click(screen.getByRole("button", { name: "Return to directory" }));
    await screen.findByRole("heading", { name: "Daily Site Reports" });
    await userEvent.click(screen.getByRole("button", { name: "Delete Admin report" }));
    const dialog = within(screen.getByRole("dialog", { name: "Delete daily report" }));
    expect(screen.queryByText("Report details destination")).toBeNull();
    await userEvent.click(dialog.getByRole("button", { name: "Cancel" }));
    await userEvent.click(screen.getByRole("cell", { name: "Tower" }));
    expect(await screen.findByText("Report details destination")).toBeTruthy();
  });
  it("renders empty and API error states", () => { state.reports = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, error: { kind: "server", message: "Unavailable" }, refetch: vi.fn() }; draw(); expect(screen.getByText("Unavailable")).toBeTruthy(); });
  it("supports project, status, date, and server search controls", async () => { state.reports = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, refetch: vi.fn() }; draw(); await userEvent.type(screen.getByLabelText("Search title"), "concrete"); await userEvent.selectOptions(screen.getByLabelText("Status"), "submitted"); await userEvent.click(screen.getByRole("button", { name: "Search" })); expect(screen.getByDisplayValue("concrete")).toBeTruthy(); expect(screen.getByDisplayValue("Submitted")).toBeTruthy(); });
});
