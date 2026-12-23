import { describe, expect, it } from "vitest";
import { dailyReportSchema, normalizeReportForm, reportFormChanges, reportPayload, WORKER_TYPES } from "./dailyReportSchema";
import { reportActions, reportReviewPayload } from "../utils/reportWorkflow";
import { workforceTotals } from "../utils/reportWorkforce";
import { reconcileActivityIds } from "../utils/reportDraftRecovery";

const valid = { project_id: "4", report_date: "2026-10-28", title: "Foundation", work_completed: "Rebar installed.", progress_percentage: "35", workers: [{ worker_type: "mason", workers_present: "8" }] };
describe("daily report contract", () => {
  it("reconciles saved activity IDs without replacing newer edits or resurrecting removed rows", () => {
    const sent = { activities: [{ id: 9 }, { client_key: "a" }, { client_key: "b" }] };
    const payload = { activities: [{ id: 9 }, { description: "A" }, { description: "B" }] };
    const current = { activities: [{ client_key: "b", description: "B revised" }, { client_key: "c", description: "C" }] };
    expect(reconcileActivityIds(current, sent, payload, { activities: [{ id: 9 }, { id: 10 }, { id: 11 }] }))
      .toEqual({ activities: [{ client_key: "b", id: 11, description: "B revised" }, { client_key: "c", description: "C" }] });
  });
  it("validates duplicate trades and materials, required counts and activity decimal pairing", () => {
    const result = dailyReportSchema.safeParse({
      ...valid,
      temperature: "23.11",
      workers: [{ worker_type: "mason", workers_present: "" }, { worker_type: "mason", workers_present: 1 }],
      activities: [{ description: "Install", quantity: "1.000", progress_percentage: "101.00" }],
      materials: [{ material_id: 2, quantity: "1.000" }, { material_id: "2", quantity: "2.000" }],
    });
    expect(result.success).toBe(false);
    expect(result.error.issues.map((issue) => issue.path.join("."))).toEqual(expect.arrayContaining([
      "temperature", "workers.0.workers_present", "activities.0.progress_percentage", "materials.1.material_id",
    ]));
    expect(dailyReportSchema.safeParse({
      ...valid, workers: [{ worker_type: "mason", workers_present: 0 }, { worker_type: "mason", workers_present: 1 }],
    }).error.issues[0].path).toEqual(["workers", 1, "worker_type"]);
    expect(dailyReportSchema.safeParse({
      ...valid, activities: [{ description: "Install", quantity: "1.000" }],
    }).error.issues[0].path).toEqual(["activities", 0, "unit"]);
  });
  it("calculates man-hours exactly and keeps explicit zero distinct from unknown hours", () => {
    const rows = [{ workers_present: 3, hours: "0.10" }, { workers_present: 1, hours: "0.00" }];
    expect(workforceTotals(rows)).toEqual({ count: "4", manHours: ["0.30", "0.00"], total: "0.30" });
    expect(workforceTotals([...rows, { workers_present: 0, hours: "" }]).total).toBe("0.30");
    expect(workforceTotals([...rows, { workers_present: 2, hours: null }]).total).toBeNull();
  });
  it("excludes untouched collections and preserves protected references when editing an activity", () => {
    const original = { id: 2, activities: [{ id: 10, description: "Pour", phase_id: 4 }], materials: [{ material_id: 5, quantity: "3.000" }] };
    const permissions = { phases: true, tasks: false, materials: false };
    const edited = { ...original, title: "Revised", activities: [{ ...original.activities[0], description: "Finish pour", task_id: null }], materials: [] };
    expect(reportFormChanges(edited, original, { title: true }, permissions)).toEqual({ title: "Revised" });
    expect(reportFormChanges(edited, original, { activities: true, materials: true }, permissions))
      .toEqual({ activities: [{ id: 10, description: "Finish pour" }] });
    const historical = { id: 2, activities: [{ id: 10, phase_id: null, phase_name_snapshot: "Old", description: "Pour" }] };
    expect(reportFormChanges({ activities: [{ id: 10, description: "Pour", phase_id: null }] }, historical, { activities: true }, permissions))
      .toEqual({ activities: [{ id: 10, description: "Pour", phase_id: null }] });
  });
  it("accepts only backend-supported content and normalizes numbers", () => { const parsed = dailyReportSchema.parse(valid); const payload = reportPayload(parsed); expect(payload.progress_percentage).toBe(35); expect(payload.workers[0].workers_present).toBe(8); expect(payload).not.toHaveProperty("company_id"); expect(payload).not.toHaveProperty("project_id"); });
  it("rejects missing required content and negative workers", () => { const result = dailyReportSchema.safeParse({ ...valid, title: "", work_completed: "", workers: [{ worker_type: "helper", workers_present: -1 }] }); expect(result.success).toBe(false); expect(result.error.issues.map((x) => x.path.join("."))).toEqual(expect.arrayContaining(["title", "work_completed", "workers.0.workers_present"])); });
  it("matches Laravel workforce categories", () => { expect(WORKER_TYPES).toEqual(["mason", "helper", "electrician", "plumber", "carpenter", "painter", "steel_fixer", "operator", "other"]); });
  it("preserves historical activity identity and precision without writing snapshots or totals", () => {
    const values = normalizeReportForm({
      ...valid, temperature: "21.0", total_man_hours: "80.00",
      workers: [{ worker_type: "mason", workers_present: 8, hours: "10.00", man_hours: "80.00" }],
      activities: [{ id: 12, description: "Rebar", phase_id: null, phase_name_snapshot: "Former phase" }],
      materials: [{ material_id: 9, quantity: "99999999999.999", material_name_snapshot: "Steel" }],
    });
    expect(values.activities[0].phase_name_snapshot).toBe("Former phase");
    expect(reportPayload(dailyReportSchema.parse(values))).toMatchObject({
      temperature: "21.0", workers: [{ worker_type: "mason", workers_present: 8, hours: "10.00" }],
      activities: [{ id: 12, description: "Rebar" }], materials: [{ material_id: 9, quantity: "99999999999.999" }],
    });
    expect(reportPayload(values).activities[0]).toEqual({ id: 12, description: "Rebar" });
    expect(reportPayload(values).workers[0]).not.toHaveProperty("man_hours");
    expect(reportPayload(values).materials[0]).not.toHaveProperty("material_name_snapshot");
    expect(reportPayload(values)).not.toHaveProperty("total_man_hours");
  });
  it("distinguishes an omitted collection, clearing rows and explicit null references", () => {
    expect(reportPayload({ title: "Revised" })).toEqual({ title: "Revised" });
    expect(reportPayload({ workers: [], materials: [], temperature: null })).toEqual({
      workers: [], materials: [], temperature: null,
    });
    expect(reportPayload({ activities: [{ id: 12, description: "Rebar", phase_id: null, task_id: "" }] }))
      .toEqual({ activities: [{ id: 12, description: "Rebar", phase_id: null }] });
  });
  it("gates publication by authority and explicit opt-in", () => {
    const user = { id: 2, roles: ["company_admin"] };
    const report = { id: 3, status: "submitted", creator: { id: 1 } };
    const actions = reportActions({ user, can: () => true, report });
    expect(actions.publishOnApproval).toBe(true);
    expect(reportReviewPayload("approve", "", actions)).not.toHaveProperty("publish_to_clients");
    expect(reportReviewPayload("approve", "", actions, true).publish_to_clients).toBe(true);
    expect(reportReviewPayload("approve", "", {}, true)).not.toHaveProperty("publish_to_clients");
    expect(reportActions({ user: { ...user, roles: ["company_admin", "client"] }, can: () => true, report }))
      .toMatchObject({ review: false, remove: false, history: false, publishOnApproval: false });
  });
});
