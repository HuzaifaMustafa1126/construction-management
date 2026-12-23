/* @vitest-environment jsdom */
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom";
const state = vi.hoisted(() => ({ permissions: ["photos.view"], user: { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }, projects: { data: { data: [{ id: 9, name: "Tower", code: "T-1" }] } }, photos: {} }));
vi.mock("../../auth/context/AuthContext", () => ({ useAuth: () => ({ user: state.user, can: (p) => state.permissions.includes(p) }) }));
vi.mock("../../projects/hooks/useProjects", () => ({ useProjects: () => state.projects, useProject: () => ({}) }));
const { project, collection, detail, photoApi } = vi.hoisted(() => ({
  project: vi.fn(), collection: vi.fn(), detail: vi.fn(),
  photoApi: { review: vi.fn(), update: vi.fn(), resubmit: vi.fn(), visibility: vi.fn(), remove: vi.fn() },
}));
vi.mock("../hooks/useSitePhotos", () => ({
  useSitePhotos: (id, params, enabled) => { project(id, params, enabled); return state.photos; },
  useSitePhotoCollection: (params, enabled) => { collection(params, enabled); return state.photos; },
  useSitePhoto: (...args) => detail(...args),
  useSitePhotoMutation: (mutateAsync) => ({ mutateAsync }),
}));
vi.mock("../api/sitePhotosApi", () => ({ sitePhotosApi: photoApi }));
vi.mock("../../daily-reports/hooks/useDailyReportDetails", () => ({ useDailyReportDetails: () => ({}) }));
vi.mock("../components/SitePhotoGallery", () => ({ default: ({ photos, loading }) => <div>{loading ? "Gallery loading" : `${photos.length} gallery photos`}</div> }));
vi.mock("../components/ProtectedPhoto", () => ({ default: ({ variant, fallbackOnError }) => <span data-testid="protected-image" data-variant={variant} data-fallback={fallbackOnError} /> }));
import SitePhotosPage from "./SitePhotosPage";
import SitePhotoCard from "../components/SitePhotoCard";
import SitePhotoUploader from "../components/SitePhotoUploader";
import SitePhotoDetailsPage from "./SitePhotoDetailsPage";
vi.mock("../../daily-reports/hooks/useReportProjectOptions", () => ({
  useReportProjectOptions: (id) => ({
    query: { data: state.projects.data },
    selected: { data: state.projects.data.data.find((item) => String(item.id) === id) },
  }),
}));
const reportOptions = vi.hoisted(() => vi.fn());
vi.mock("../../daily-reports/hooks/useDailyReports", () => ({
  useDailyReports: (...args) => reportOptions(...args),
}));
afterEach(() => { cleanup(); vi.clearAllMocks(); state.permissions = ["photos.view"]; state.user = { id: 2, company: { id: 1 }, roles: [{ name: "site_supervisor" }] }; });
const draw = (route = "/site-photos?project=9") => render(<MemoryRouter initialEntries={[route]}><SitePhotosPage/></MemoryRouter>);
describe("site photo gallery", () => {
  it("uses protected thumbnails and carries the directory filters to the detail route", async () => {
    function PhotoRoute() {
      const location = useLocation();
      return <div>{location.state?.gallerySearch}</div>;
    }
    render(<MemoryRouter initialEntries={["/site-photos?project=9&page=2"]}>
      <Routes>
        <Route path="/site-photos" element={<SitePhotoCard
          photo={{ id: 3, caption: "Pour", photo_date: "2026-12-08", time_category: "morning", approval_status: "approved", is_client_visible: false }}
          projectId={9} showWorkflow directory={{ projectName: "Tower", returnSearch: "project=9&page=2", inProject: true, user: state.user, can: () => false }}
        />} />
        <Route path="/site-photos/:id" element={<PhotoRoute />} />
      </Routes>
    </MemoryRouter>);
    expect(screen.getByTestId("protected-image").getAttribute("data-variant")).toBe("thumbnail");
    expect(screen.getByTestId("protected-image").getAttribute("data-fallback")).toBe("true");
    expect(screen.getByText(/Tower/)).toBeTruthy();
    expect(screen.getByText("Approved")).toBeTruthy();
    expect(screen.getByText("Internal")).toBeTruthy();
    await userEvent.click(screen.getByRole("link", { name: "View Pour" }));
    expect(await screen.findByText("project=9&page=2")).toBeTruthy();
  });
  it("requests only supported all-project filters and can clear a paged URL", async () => {
    state.photos = { data: { data: [{ id: 3, project: { id: 9, name: "Tower" } }], meta: { current_page: 2, last_page: 3, total: 35 } } };
    draw("/site-photos?search=ignored&time_category=evening&approval_status=rejected&date_from=2026-12-01&page=2");
    expect(collection).toHaveBeenLastCalledWith({ page: 2, per_page: 15, date_from: "2026-12-01" }, true);
    expect(project.mock.lastCall[2]).toBe(false);
    expect(screen.queryByLabelText("Search caption")).toBeNull();
    expect(screen.queryByLabelText("Approval")).toBeNull();
    await userEvent.click(screen.getByRole("button", { name: "Clear filters" }));
    await waitFor(() => expect(collection).toHaveBeenLastCalledWith({ page: 1, per_page: 15 }, true));
  });
  it("debounces project caption search and strips approval for mixed-role clients", async () => {
    state.user = { ...state.user, roles: ["client", "company_admin"] };
    state.permissions = ["photos.view", "photos.create"];
    state.photos = { data: { data: [], meta: { current_page: 2, last_page: 2, total: 16 } } };
    draw("/site-photos?project=9&approval_status=rejected&page=2");
    expect(project).toHaveBeenLastCalledWith("9", { page: 2, per_page: 15 }, true);
    expect(collection.mock.lastCall[1]).toBe(false);
    expect(screen.queryByLabelText("Approval")).toBeNull();
    expect(screen.queryByText("Upload Photos")).toBeNull();
    await userEvent.type(screen.getByLabelText("Search caption"), "concrete");
    await waitFor(() => expect(project).toHaveBeenLastCalledWith("9", { page: 1, per_page: 15, search: "concrete" }, true));
  });
  it("renders project-scoped results and pagination", () => { state.photos = { data: { data: [{ id: 3 }], meta: { current_page: 1, last_page: 2, total: 16 } }, refetch: vi.fn() }; draw(); expect(screen.getByText("1 gallery photos")).toBeTruthy(); expect(screen.getByText(/16 photos/)).toBeTruthy(); });
  it("shows upload only with project access and permission, and never for clients", () => {
    state.permissions = ["photos.view", "photos.create", "projects.view"];
    state.photos = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, refetch: vi.fn() };
    draw();
    expect(screen.getByText("Upload Photos")).toBeTruthy();
    cleanup();
    draw("/site-photos?project=99");
    expect(screen.queryByText("Upload Photos")).toBeNull();
    cleanup();
    state.user = { ...state.user, roles: [{ name: "client" }] };
    draw();
    expect(screen.queryByText("Upload Photos")).toBeNull();
  });
  it("renders loading and error states", () => { state.photos = { isLoading: true, error: { kind: "server", message: "Unavailable" }, refetch: vi.fn() }; draw(); expect(screen.getByText("Unavailable")).toBeTruthy(); });
  it("supports caption, period, date, and project filters", async () => { state.photos = { data: { data: [], meta: { current_page: 1, last_page: 1, total: 0 } }, refetch: vi.fn() }; draw(); await userEvent.type(screen.getByLabelText("Search caption"), "foundation"); await userEvent.selectOptions(screen.getByLabelText("Period"), "evening"); await waitFor(() => expect(screen.getByLabelText("Period").value).toBe("evening")); await userEvent.click(screen.getByRole("button", { name: "Search" })); expect(screen.getByDisplayValue("foundation")).toBeTruthy(); await waitFor(() => expect(screen.getByLabelText("Period").value).toBe("evening")); });
});

describe("site photo details workflow", () => {
  function openPhoto(status, roles = ["company_admin"], permissions = ["photos.update", "photos.approve", "photos.delete"]) {
    state.user = { ...state.user, roles };
    state.permissions = ["photos.view", ...permissions];
    const photo = {
      id: 8, project_id: 9, caption: "Footing", approval_status: status, is_client_visible: false,
      uploader: { id: 2, name: "Sam" }, photo_date: "2026-12-23", time_category: "morning",
      file_size: 2048, mime_type: "image/png", review_notes: status === "rejected" ? "Name the footing." : null,
    };
    const result = { data: photo, refetch: vi.fn() };
    detail.mockReturnValue(result);
    render(<MemoryRouter initialEntries={[{
      pathname: "/site-photos/8", search: "?project=9",
      state: { gallerySearch: "project=9&page=2" },
    }]}>
      <Routes>
        <Route path="/site-photos/:id" element={<SitePhotoDetailsPage />} />
        <Route path="/site-photos" element={<GalleryDestination />} />
      </Routes>
    </MemoryRouter>);
    return result;
  }

  function GalleryDestination() {
    return <div>{useLocation().search}</div>;
  }

  const click = (name, scope = screen) => fireEvent.click(scope.getByRole("button", { name }));
  const modal = () => within(screen.getByRole("dialog"));

  it("requires rejection feedback and keeps approval separate from publication", async () => {
    const query = openPhoto("pending");
    click("Reject");
    fireEvent.change(modal().getByLabelText(/Rejection feedback/), { target: { value: "   " } });
    click("Reject photo", modal());
    expect(modal().getByText("Enter rejection feedback.")).toBeTruthy();
    expect(photoApi.review).not.toHaveBeenCalled();
    click("Cancel", modal());
    click("Approve");
    photoApi.review.mockImplementationOnce(async () => {
      query.data = { ...query.data, approval_status: "approved" };
      return query.data;
    });
    click("Approve photo", modal());
    await screen.findByText("Approved");
    expect(photoApi.review).toHaveBeenCalledWith("9", "8", { action: "approve", review_notes: null });
    expect(photoApi.visibility).not.toHaveBeenCalled();
    click("Publish to clients");
    photoApi.visibility.mockImplementationOnce(async () => {
      query.data = { ...query.data, is_client_visible: true };
      return query.data;
    });
    click("Publish to clients", modal());
    await screen.findByText("Published");
    click("Unpublish from clients");
    photoApi.visibility.mockImplementationOnce(async () => {
      query.data = { ...query.data, is_client_visible: false };
      return query.data;
    });
    click("Unpublish from clients", modal());
    await screen.findByText("Internal");
    expect(photoApi.visibility.mock.calls).toEqual([["9", "8", true], ["9", "8", false]]);
    photoApi.remove.mockResolvedValueOnce({});
    click("Delete");
    click("Delete photo", modal());
    expect(await screen.findByText("?project=9&page=2")).toBeTruthy();
  });

  it("keeps correction separate from resubmission and clears the live feedback on acknowledgement", async () => {
    const query = openPhoto("rejected", ["site_supervisor"], ["photos.update", "daily_reports.view"]);
    reportOptions.mockReturnValue({ data: { data: [{ id: 6, report_date: "2026-12-23", title: "Pour" }] } });
    expect(screen.getByText("Name the footing.")).toBeTruthy();
    click("Edit metadata");
    fireEvent.change(modal().getByLabelText("Caption"), { target: { value: "Draft" } });
    expect(screen.getByRole("button", { name: "Resubmit for review", hidden: true }).disabled).toBe(true);
    click("Cancel", modal());
    click("Discard changes", within(screen.getByRole("dialog", { name: "Discard metadata changes?" })));
    expect(photoApi.update).not.toHaveBeenCalled();
    click("Edit metadata");
    fireEvent.change(modal().getByLabelText("Caption"), { target: { value: "South footing" } });
    fireEvent.change(modal().getByLabelText("Daily report (optional)"), { target: { value: "6" } });
    photoApi.update.mockImplementationOnce(async () => {
      query.data = { ...query.data, caption: "South footing", daily_site_report_id: 6 };
      return query.data;
    });
    click("Save metadata", modal());
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(photoApi.update).toHaveBeenCalledWith("9", "8", { caption: "South footing", daily_site_report_id: 6 });
    expect(screen.getByText("Rejected")).toBeTruthy();
    expect(photoApi.resubmit).not.toHaveBeenCalled();
    click("Resubmit for review");
    photoApi.resubmit.mockImplementationOnce(async () => {
      query.data = { ...query.data, approval_status: "pending", review_notes: null };
      return query.data;
    });
    click("Resubmit for review", modal());
    await screen.findByText("Pending");
    expect(photoApi.resubmit).toHaveBeenCalledExactlyOnceWith("9", "8");
    expect(screen.queryByText("Name the footing.")).toBeNull();
    expect(screen.getByRole("heading", { name: "South footing" })).toBeTruthy();
  });

  it("refreshes a stale pending photo and removes review controls without repeating the mutation", async () => {
    const query = openPhoto("pending");
    click("Reject");
    fireEvent.change(modal().getByLabelText(/Rejection feedback/), { target: { value: "Check the date." } });
    photoApi.review.mockRejectedValueOnce({ status: 422, fieldErrors: { approval_status: ["Only pending photos can be reviewed."] } });
    query.refetch.mockImplementationOnce(async () => { query.data = { ...query.data, approval_status: "approved" }; });
    click("Reject photo", modal());
    await screen.findByText(/Check its current status/);
    expect(query.refetch).toHaveBeenCalledTimes(1);
    expect(photoApi.review).toHaveBeenCalledExactlyOnceWith("9", "8", { action: "reject", review_notes: "Check the date." });
    expect(screen.queryByRole("button", { name: "Reject" })).toBeNull();
  });

  it("shows server feedback errors, then allows rejection and resubmission without a metadata write", async () => {
    const query = openPhoto("pending");
    click("Reject");
    fireEvent.change(modal().getByLabelText(/Rejection feedback/), { target: { value: "Use the structure name." } });
    photoApi.review.mockRejectedValueOnce({ status: 422, fieldErrors: { review_notes: ["Feedback was rejected."] } });
    click("Reject photo", modal());
    expect(await modal().findByText("Feedback was rejected.")).toBeTruthy();
    expect(modal().getByLabelText(/Rejection feedback/).value).toBe("Use the structure name.");
    photoApi.review.mockImplementationOnce(async () => {
      query.data = { ...query.data, approval_status: "rejected", review_notes: "Use the structure name." };
      return query.data;
    });
    click("Reject photo", modal());
    await screen.findByText("Use the structure name.");
    expect(screen.getByText("Internal")).toBeTruthy();
    click("Resubmit for review");
    photoApi.resubmit.mockImplementationOnce(async () => {
      query.data = { ...query.data, approval_status: "pending", review_notes: null };
      return query.data;
    });
    click("Resubmit for review", modal());
    await screen.findByText("Pending");
    expect(photoApi.update).not.toHaveBeenCalled();
    expect(photoApi.resubmit).toHaveBeenCalledExactlyOnceWith("9", "8");
  });

  it("hides internal status, notes and actions for mixed-role clients", () => {
    openPhoto("rejected", ["company_admin", "client"]);
    expect(screen.getByText("Footing", { selector: "h1" })).toBeTruthy();
    expect(screen.queryByText("Name the footing.")).toBeNull();
    expect(screen.queryByText("Approval")).toBeNull();
    expect(screen.queryByRole("button", { name: "Resubmit for review" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Edit metadata" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Delete" })).toBeNull();
  });
});

describe("site photo upload", () => {
  const makePhoto = (name) => new File(["image"], name, { type: "image/png" });

  function drawUpload(onUpload, onComplete = vi.fn(), canViewReports = false) {
    const result = render(<SitePhotoUploader
      fixedProjectId="9" canViewReports={canViewReports} onUpload={onUpload}
      onComplete={onComplete} onCancel={vi.fn()} renderGalleryRefresh={() => <button type="button">Refresh gallery</button>}
    />);
    fireEvent.change(screen.getByLabelText(/Photo date/), { target: { value: "2026-12-23" } });
    fireEvent.change(screen.getByLabelText("Period"), { target: { value: "morning" } });
    return result;
  }

  it("uploads a single original and revokes its preview after acknowledgement", async () => {
    const revoke = vi.fn();
    vi.stubGlobal("URL", class extends URL {
      static createObjectURL() { return "blob:preview"; }
      static revokeObjectURL = revoke;
    });
    try {
      const onUpload = vi.fn().mockResolvedValue({ id: 1 });
      const onComplete = vi.fn();
      const { unmount } = drawUpload(onUpload, onComplete);
      const file = makePhoto("pour.png");
      fireEvent.change(screen.getByLabelText(/Select photos/), { target: { files: [file] } });
      expect(screen.getByText("pour.png")).toBeTruthy();
      expect(revoke).not.toHaveBeenCalled();
      fireEvent.click(screen.getByRole("button", { name: "Upload Photo" }));
      await waitFor(() => expect(onComplete).toHaveBeenCalledWith("9", 1));
      const [{ batch, body }] = onUpload.mock.calls[0];
      expect(batch).toBe(false);
      expect(body.get("photo").name).toBe("pour.png");
      expect(body.get("photo_date")).toBe("2026-12-23");
      expect(reportOptions).not.toHaveBeenCalled();
      expect(revoke).toHaveBeenCalledExactlyOnceWith("blob:preview");
      unmount();
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it("distinguishes transfer from acknowledgement and preserves a failed batch", async () => {
    let reject;
    const onUpload = vi.fn(() => new Promise((_, fail) => { reject = fail; }));
    const onComplete = vi.fn();
    reportOptions.mockReturnValue({ data: { data: [{ id: 6, report_date: "2026-12-23", title: "Pour" }] } });
    drawUpload(onUpload, onComplete, true);
    fireEvent.change(screen.getByLabelText("Daily report (optional)"), { target: { value: "6" } });
    fireEvent.drop(screen.getByLabelText(/Select photos/), {
      dataTransfer: { files: [makePhoto("first.png"), makePhoto("second.png")] },
    });
    fireEvent.click(screen.getByRole("button", { name: "Upload Photos" }));
    await waitFor(() => expect(onUpload).toHaveBeenCalledTimes(1));
    const [{ batch, body, onProgress }] = onUpload.mock.calls[0];
    expect(batch).toBe(true);
    expect(body.getAll("photos[]").map(({ name }) => name)).toEqual(["first.png", "second.png"]);
    expect(body.get("daily_site_report_id")).toBe("6");
    expect(screen.getByRole("progressbar").hasAttribute("value")).toBe(false);
    act(() => onProgress({ loaded: 100, total: 100 }));
    expect(screen.getByText(/Waiting for the server/)).toBeTruthy();
    expect(onComplete).not.toHaveBeenCalled();
    await act(async () => reject({ status: 422, fieldErrors: { "photos.1": ["The second image is invalid."] } }));
    expect(screen.getByText("The second image is invalid.")).toBeTruthy();
    expect(screen.getByText("first.png")).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Remove second.png" }));
    fireEvent.click(screen.getByRole("button", { name: "Upload Photo" }));
    await waitFor(() => expect(onUpload).toHaveBeenCalledTimes(2));
    await act(async () => reject({ status: null }));
    expect(screen.getByRole("button", { name: "Refresh gallery" })).toBeTruthy();
    expect(screen.getByText("first.png")).toBeTruthy();
    expect(onComplete).not.toHaveBeenCalled();
  });

  it("clears the report association when changing authorized projects", () => {
    const originalProjects = state.projects;
    state.projects = { data: { data: [...originalProjects.data.data, { id: 10, name: "Road" }] } };
    reportOptions.mockImplementation((id) => ({
      data: { data: id === "9" ? [{ id: 6, report_date: "2026-12-23", title: "Pour" }] : [] },
    }));
    try {
      render(<SitePhotoUploader fixedProjectId="" canViewReports onUpload={vi.fn()} />);
      const picker = screen.getByRole("combobox", { name: /Project/ });
      expect(reportOptions).not.toHaveBeenCalled();
      fireEvent.focus(picker);
      fireEvent.click(screen.getByRole("option", { name: "Tower" }));
      fireEvent.change(screen.getByLabelText("Daily report (optional)"), { target: { value: "6" } });
      fireEvent.click(picker);
      fireEvent.click(screen.getByRole("option", { name: "Road" }));
      expect(screen.getByLabelText("Daily report (optional)").value).toBe("");
      expect(screen.queryByRole("option", { name: /Pour/ })).toBeNull();
    } finally {
      state.projects = originalProjects;
    }
  });
});
