/* @vitest-environment jsdom */
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

const state = vi.hoisted(() => ({ permissions: ["daily_reports.view"], user: { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }, projects: { data: { data: [{ id: 10, name: "Tower", code: "T-1" }] } }, reports: {}, mutateAsync: vi.fn(), navigate: vi.fn() }));
vi.mock("../../auth/context/AuthContext", () => ({ useAuth: () => ({ user: state.user, can: (permission) => state.permissions.includes(permission) }) }));
vi.mock("../hooks/useReportProjectOptions", () => ({ useReportProjectOptions: () => ({ query: state.projects, selected: {}, enabled: true }) }));
const collection = vi.hoisted(() => vi.fn());
vi.mock("../hooks/useDailyReports", () => ({ useDailyReportCollection: (params) => (collection(params), { isSuccess: !state.reports.error, isError: !!state.reports.error, ...state.reports }), useDailyReportMutation: () => ({ mutateAsync: state.mutateAsync, isPending: false }) }));
vi.mock("react-router-dom", async (original) => ({ ...(await original()), useNavigate: () => state.navigate }));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
import DailyReportsPage from "./DailyReportsPage";
import DailyReportForm from "../components/DailyReportForm";
import { dailyReportsApi } from "../api/dailyReportsApi";
import { clearReportRecovery, readReportRecovery, reportDraftScope, writeReportRecovery } from "../utils/reportDraftRecovery";

afterEach(() => { cleanup(); clearReportRecovery(); vi.restoreAllMocks(); vi.clearAllMocks(); state.permissions = ["daily_reports.view"]; state.user = { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }; });
const draw = (route = "/daily-reports?project=10") => render(<MemoryRouter initialEntries={[route]}><DailyReportsPage/></MemoryRouter>);
describe("structured report form", () => {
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
  it("checks an uncertain creation and never applies the draft to a matching report", async () => {
    const onCreated = vi.fn();
    const onSubmit = vi.fn().mockRejectedValue({ kind: "network" });
    const list = vi.spyOn(dailyReportsApi, "list").mockResolvedValue({ data: [{ id: 44 }], meta: { total: 1 } });
    render(<MemoryRouter><QueryClientProvider client={new QueryClient()}>
      <DailyReportForm draftId="uncertain-create" fixedProjectId="10" onSubmit={onSubmit} onCreated={onCreated} />
    </QueryClientProvider></MemoryRouter>);
    fireEvent.change(screen.getByLabelText(/Report date/), { target: { value: "2026-12-23" } });
    await userEvent.type(screen.getByLabelText(/Report title/), "New draft");
    await userEvent.type(screen.getByLabelText(/Completed work/), "Set forms");
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));
    await userEvent.click(await screen.findByRole("button", { name: "Check existing reports" }));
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
    expect(screen.getByRole("link", { name: "View Published report" }).getAttribute("href"))
      .toBe("/daily-reports/9?project=10");
    expect(screen.queryByText("New Report")).toBeNull();
    expect(screen.queryByText("Created by")).toBeNull();
    expect(screen.queryByText("Internal author")).toBeNull();
    expect(screen.queryByText("Actions", { selector: "summary" })).toBeNull();
  });
  it("renders project-scoped server data and hides mutation controls", () => { state.reports = { data: { data: [{ id: 8, report_date: "2026-10-28", project: { id: 10, name: "Tower" }, title: "Foundation", creator: { id: 2, name: "Supervisor" }, total_workers_present: 12, work_completed: "Rebar installed", status: "draft" }], meta: { current_page: 1, last_page: 1, total: 1 } }, refetch: vi.fn() }; draw(); expect(screen.getByText("Foundation")).toBeTruthy(); expect(screen.queryByText("New Report")).toBeNull(); expect(screen.queryByLabelText("Delete Foundation")).toBeNull(); });
  it("shows create/edit/delete only under effective permission and policy hints", async () => { state.permissions = ["daily_reports.view", "daily_reports.create", "site_reports.update", "site_reports.delete"]; state.user = { ...state.user, roles: [{ name: "company_admin" }] }; state.reports = { data: { data: [{ id: 9, report_date: "2026-10-28", project: { id: 10, name: "Tower" }, title: "Admin report", creator: { id: 3, name: "Other" }, total_workers_present: 0, work_completed: "Done", status: "draft" }], meta: { current_page: 1, last_page: 1, total: 1 } }, refetch: vi.fn() }; draw(); expect(screen.getByText("New Report")).toBeTruthy(); await userEvent.click(screen.getByText("Actions", { selector: "summary" })); expect(screen.getByLabelText("Edit Admin report")).toBeTruthy(); expect(screen.getByLabelText("Delete Admin report")).toBeTruthy(); });
  it("renders empty and API error states", () => { state.reports = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, error: { kind: "server", message: "Unavailable" }, refetch: vi.fn() }; draw(); expect(screen.getByText("Unavailable")).toBeTruthy(); });
  it("supports project, status, date, and server search controls", async () => { state.reports = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, refetch: vi.fn() }; draw(); await userEvent.type(screen.getByLabelText("Search title"), "concrete"); await userEvent.selectOptions(screen.getByLabelText("Status"), "submitted"); await userEvent.click(screen.getByRole("button", { name: "Search" })); expect(screen.getByDisplayValue("concrete")).toBeTruthy(); expect(screen.getByDisplayValue("Submitted")).toBeTruthy(); });
});
