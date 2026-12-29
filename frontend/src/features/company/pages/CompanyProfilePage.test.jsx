/* @vitest-environment jsdom */
import { afterEach, describe, expect, it, vi } from "vitest";
import { cleanup, render, screen, waitFor, fireEvent, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

const state = vi.hoisted(() => ({
  actor: null,
  allowed: false,
  update: vi.fn(),
  refresh: vi.fn(),
  company: {
    id: 1,
    name: "Company One",
    email: "one@example.test",
    phone: "1234567",
    address: "",
    city: "",
    state: "",
    country: "Pakistan",
    postal_code: "",
    website: "",
    currency: "PKR",
    timezone: "Asia/Karachi",
  },
}));
vi.mock("../../auth/context/AuthContext", () => ({
  useAuth: () => ({ user: state.actor, can: (permission) => permission === "company.view" || state.allowed }),
  useCompany: () => ({
    company: state.company,
    isLoading: false,
    refreshCompany: state.refresh,
  }),
}));
vi.mock("../../../api/endpoints", () => ({
  companyApi: { update: state.update },
  apiMessage: () => "Update failed",
  applyServerErrors: () => {},
}));
vi.mock("react-toastify", () => ({ toast: { success: vi.fn() } }));
vi.mock("../../../api/axiosClient", () => ({
  default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
import api from "../../../api/axiosClient";
import CompanyProfilePage from "./CompanyProfilePage";
afterEach(() => {
  cleanup();
  state.actor = null;
  vi.unstubAllGlobals();
  vi.clearAllMocks();
});
const draw = () =>
  render(
    <QueryClientProvider client={new QueryClient()}>
      <CompanyProfilePage />
    </QueryClientProvider>,
  );
describe("company profile authorization", () => {
  it("shows company data but no editor without company.update", () => {
    state.allowed = false;
    draw();
    expect(screen.getByText("Company One")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Edit company" })).toBeNull();
  });
  it("updates allowed fields and refreshes global company identity", async () => {
    state.allowed = true;
    state.update.mockResolvedValue({});
    state.refresh.mockResolvedValue(state.company);
    draw();
    await userEvent.click(screen.getByRole("button", { name: "Edit company" }));
    await userEvent.clear(screen.getByLabelText("Company name"));
    await userEvent.type(
      screen.getByLabelText("Company name"),
      "Updated Company",
    );
    await userEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() =>
      expect(state.update).toHaveBeenCalledWith(
        expect.objectContaining({ name: "Updated Company", currency: "PKR" }),
      ),
    );
    expect(state.refresh).toHaveBeenCalled();
  });
});

describe("private company logo", () => {
  const url = "/v1/company/logo";
  const png = () => new Blob(["synthetic normalized image"], { type: "image/png" });
  function setup(writable = true) {
    state.allowed = writable;
    state.actor = { id: 4, status: "Active", company: { ...state.company, status: "active" }, roles: ["company_admin"] };
    const release = vi.fn();
    let seq = 0;
    vi.stubGlobal("URL", class extends URL {
      static createObjectURL() { return "blob:local-" + ++seq; }
      static revokeObjectURL = release;
    });
    vi.stubGlobal("Image", class {
      naturalWidth = 300;
      naturalHeight = 100;
      set src(value) { if (value) queueMicrotask(() => this.onload?.()); }
    });
    return release;
  }

  it("does not request a logo for a mixed client or an unrelated tenant", () => {
    setup();
    const owner = state.actor;
    for (const identity of [
      { ...owner, roles: ["company_admin", "client"] },
      { ...owner, company: { id: 100, status: "active" } },
    ]) {
      state.actor = identity;
      const view = draw();
      expect(screen.queryByText("Company logo")).toBeNull();
      view.unmount();
    }
    expect(api.get).not.toHaveBeenCalled();
  });

  it("checks decoded dimensions before allowing an upload", async () => {
    setup();
    api.get.mockRejectedValue({ status: 404 });
    vi.stubGlobal("Image", class {
      naturalWidth = 2049;
      naturalHeight = 230;
      set src(value) { if (value) queueMicrotask(() => this.onload?.()); }
    });
    draw();
    const input = await screen.findByLabelText("Company logo file");
    const wide = new File(["test"], "wide.png", { type: "image/png" });
    fireEvent.change(input, { target: { files: [wide] } });
    expect(await screen.findByText(/2048.*pixels/)).toBeTruthy();
    expect(api.post).not.toHaveBeenCalled();
  });

  it("loads private company branding for a view-only admin without file or removal actions", async () => {
    setup(false);
    api.get.mockResolvedValue({ data: png() });
    draw();
    expect((await screen.findByAltText("Current company logo")).src).toContain("blob:local-");
    expect(screen.queryByText("Browse files")).toBeNull();
    expect(screen.queryByText("Remove logo")).toBeNull();
    expect(api.get).toHaveBeenCalledWith(url, expect.objectContaining({ responseType: "blob" }));
  });

  it("checks file constraints and keeps the authenticated image on failed replacement", async () => {
    const revoke = setup();
    api.get.mockResolvedValue({ data: png() });
    api.post.mockRejectedValueOnce({ status: 422, fieldErrors: { logo: ["Image is corrupt."] } });
    const { unmount } = draw();
    const current = await screen.findByAltText("Current company logo");
    const saved = current.src;
    const input = screen.getByLabelText("Company logo file");
    const select = (file) => fireEvent.change(input, { target: { files: [file] } });
    select(new File(["<svg/>"], "example.svg", { type: "image/svg+xml" }));
    expect(screen.getByText(/Choose one PNG/)).toBeTruthy();
    select(new File([new Uint8Array(2097153)], "oversized.jpg", { type: "image/jpeg" }));
    expect(screen.getByText(/non-empty image/)).toBeTruthy();
    expect(api.post).not.toHaveBeenCalled();
    const file = new File(["test"], "replacement.webp", { type: "image/webp" });
    select(file);
    await userEvent.click(await screen.findByRole("button", { name: "Replace logo" }));
    expect(await screen.findByText("Image is corrupt.")).toBeTruthy();
    expect(api.post.mock.calls[0][1].get("logo").name).toBe("replacement.webp");
    expect(current.src).toBe(saved);
    expect(revoke).toHaveBeenCalledWith("blob:local-2");
    unmount();
    expect(revoke).toHaveBeenCalledWith(saved);
  });

  it("uploads by drop, replaces by browsing and removes only after confirmation", async () => {
    const revoke = setup();
    let stored = null;
    api.get.mockImplementation(async () => {
      if (!stored) throw { status: 404 };
      return { data: stored };
    });
    api.post.mockImplementation(async () => {
      stored = png();
      return { data: { data: { has_logo: true } } };
    });
    api.delete.mockImplementation(async () => {
      stored = null;
      return { data: { data: { has_logo: false, logo: null } } };
    });
    draw();
    const browse = await screen.findByRole("button", { name: "Browse files" });
    const file = new File(["test"], "company.png", { type: "image/png" });
    fireEvent.drop(browse.parentElement, { dataTransfer: { files: [file] } });
    await userEvent.click(await screen.findByRole("button", { name: "Upload logo" }));
    const image = await screen.findByAltText("Current company logo");
    const old = image.src;
    expect(api.post).toHaveBeenCalledWith(url, expect.any(FormData));
    fireEvent.change(screen.getByLabelText("Company logo file"), { target: { files: [file] } });
    await userEvent.click(await screen.findByRole("button", { name: "Replace logo" }));
    await waitFor(() => expect(screen.getByAltText("Current company logo").src).not.toBe(old));
    expect(revoke).toHaveBeenCalledWith(old);
    await userEvent.click(screen.getByRole("button", { name: "Remove logo" }));
    expect(api.delete).not.toHaveBeenCalled();
    await userEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Remove logo" }));
    expect(await screen.findByText("Company logo removed.")).toBeTruthy();
    expect(api.delete).toHaveBeenCalledWith(url);
    expect(screen.queryByAltText("Current company logo")).toBeNull();
    expect(screen.getByText("CO")).toBeTruthy();
  });
});
