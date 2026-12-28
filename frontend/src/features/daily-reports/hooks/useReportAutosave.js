import { useCallback, useEffect, useRef, useState } from "react";
import { useWatch } from "react-hook-form";
import { apiMessage, applyServerErrors } from "../../../api/endpoints";
import { dailyReportsApi } from "../api/dailyReportsApi";
import {
  dailyReportSchema,
  reportFormChanges,
} from "../schemas/dailyReportSchema";
import { validReportDate } from "../utils/reportListFilters";
import {
  clearReportRecovery,
  diffReportDraft,
  editableReportDraft,
  readReportRecovery,
  reconcileActivityIds,
  reportDraftScope,
  reportDraftTiming,
  stashReportHandoff,
  takeReportHandoff,
  writeReportRecovery,
} from "../utils/reportDraftRecovery";

export function useReportAutosave({
  form,
  initialReport,
  initialValues,
  toForm,
  fixedProjectId,
  permissions,
  user,
  draftId,
  enabled,
  onSave,
  onCreated,
  onSaved,
  onSubmitForReview,
  onSubmitted,
  onWorkflowError,
}) {
  const scope = reportDraftScope(user, initialReport?.id, draftId);
  const [report, setReport] = useState(initialReport);
  const [recovery, setRecovery] = useState(() =>
    readReportRecovery(scope, fixedProjectId),
  );
  const [uncertain, setUncertain] = useState(null);
  const [reconciling, setReconciling] = useState(false);
  const [problem, setProblem] = useState("");
  const [saving, setSaving] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [stopped, setStopped] = useState(false);
  const [online, setOnline] = useState(() => navigator.onLine !== false);
  const [acknowledged, setAcknowledged] = useState(false);
  const [local, setLocal] = useState(null);
  const baseline = useRef(initialValues);
  const pending = useRef(null);
  const submissionLock = useRef(false);
  const paused = useRef(null);
  const alive = useRef(false);
  const left = useRef(false);
  const blockAutomatic = useRef(false);
  const creation = useRef(recovery?.uncertain ?? null);
  const latest = useRef(null);
  const watched = useWatch({ control: form.control });
  const current = editableReportDraft(watched, permissions);
  const changes = diffReportDraft(
    current,
    editableReportDraft(baseline.current, permissions),
  );
  const dirty = Object.keys(changes).length > 0;
  const signature = JSON.stringify(current);
  latest.current = {
    form,
    report,
    permissions,
    scope,
    recovery,
    enabled,
    stopped,
    online,
    onSave,
    toForm,
    onCreated,
    onSaved,
    user,
    onSubmitForReview,
    onSubmitted,
    onWorkflowError,
  };

  const persist = useCallback(() => {
    const context = latest.current;
    if (!context.scope || context.recovery || left.current) return null;
    const values = editableReportDraft(
      context.form.getValues(),
      context.permissions,
    );
    const base = editableReportDraft(baseline.current, context.permissions);
    if (
      !Object.keys(diffReportDraft(values, base)).length &&
      !creation.current
    ) {
      clearReportRecovery(context.scope);
      return null;
    }
    return writeReportRecovery(context.scope, {
      values,
      baseline: base,
      updatedAt: context.report?.updated_at ?? null,
      savedAt: Date.now(),
      uncertain: creation.current,
    });
  }, []);

  useEffect(() => {
    alive.current = true;
    const moved = takeReportHandoff(scope);
    if (moved) {
      const context = latest.current;
      const base = editableReportDraft(baseline.current, context.permissions);
      if (
        moved.updatedAt === (context.report?.updated_at ?? null) &&
        JSON.stringify(moved.baseline) === JSON.stringify(base)
      ) {
        form.reset({ ...baseline.current, ...moved.values });
        setRecovery(null);
      } else {
        setRecovery(moved);
      }
    }
    const up = () => {
      setOnline(true);
      if (paused.current?.network) paused.current = null;
    };
    const down = () => setOnline(false);
    const sessionEnded = () => {
      left.current = true;
      alive.current = false;
    };
    const beforeUnload = (event) => {
      const context = latest.current;
      const values = editableReportDraft(
        context.form.getValues(),
        context.permissions,
      );
      if (
        left.current ||
        (!pending.current &&
          !Object.keys(
            diffReportDraft(
              values,
              editableReportDraft(baseline.current, context.permissions),
            ),
          ).length)
      )
        return;
      persist();
      event.preventDefault();
      event.returnValue = "";
    };
    const routeClick = (event) => {
      const link = event.target.closest?.("a[href]");
      if (
        !link ||
        event.defaultPrevented ||
        event.button !== 0 ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        event.shiftKey ||
        (link.target && link.target !== "_self") ||
        link.hasAttribute("download") ||
        link.href === window.location.href
      )
        return;
      const values = editableReportDraft(
        latest.current.form.getValues(),
        latest.current.permissions,
      );
      if (
        !Object.keys(
          diffReportDraft(
            values,
            editableReportDraft(baseline.current, latest.current.permissions),
          ),
        ).length
      )
        return;
      const stored = persist();
      if (
        !window.confirm(
          stored
            ? "Leave this report? Unsynchronized changes are saved on this device."
            : "Leave this report? Unsaved changes may be lost.",
        )
      ) {
        event.preventDefault();
        event.stopPropagation();
      }
    };
    window.addEventListener("online", up);
    window.addEventListener("offline", down);
    window.addEventListener("beforeunload", beforeUnload);
    window.addEventListener("pagehide", persist);
    window.addEventListener("popstate", persist);
    window.addEventListener("tenant-cache-clear", sessionEnded);
    document.addEventListener("click", routeClick, true);
    return () => {
      persist();
      alive.current = false;
      window.removeEventListener("online", up);
      window.removeEventListener("offline", down);
      window.removeEventListener("beforeunload", beforeUnload);
      window.removeEventListener("pagehide", persist);
      window.removeEventListener("popstate", persist);
      window.removeEventListener("tenant-cache-clear", sessionEnded);
      document.removeEventListener("click", routeClick, true);
    };
  }, [form, persist, scope]);

  const save = useCallback(
    async (manual = false, forSubmission = false) => {
      if (submissionLock.current && !forSubmission) return false;
      if (pending.current) {
        if (!manual) return false;
        await pending.current;
        if (!alive.current || left.current) return false;
        if (pending.current) return false;
      }
      const context = latest.current;
      if (
        !context.enabled ||
        context.stopped ||
        context.recovery ||
        creation.current ||
        left.current
      )
        return false;
      const raw = context.form.getValues();
      const sent = editableReportDraft(raw, context.permissions);
      const sentKey = JSON.stringify(sent);
      if (
        !manual &&
        (!context.online ||
          blockAutomatic.current ||
          paused.current?.key === sentKey)
      )
        return false;
      const dirtyFields = diffReportDraft(
        sent,
        editableReportDraft(baseline.current, context.permissions),
      );
      if (!Object.keys(dirtyFields).length) return true;
      if (manual && !(await context.form.trigger())) return false;
      if (
        pending.current ||
        left.current ||
        !latest.current.enabled ||
        latest.current.stopped ||
        (submissionLock.current && !forSubmission)
      )
        return false;
      // Validation can yield to an edit or another save. Use the latest snapshot on retry.
      if (
        JSON.stringify(
          editableReportDraft(context.form.getValues(), context.permissions),
        ) !== sentKey
      )
        return false;
      const parsed = dailyReportSchema.safeParse(raw);
      if (!parsed.success) return false;
      if (!/^[1-9]\d*$/.test(parsed.data.project_id)) {
        if (manual)
          context.form.setError("project_id", {
            message: "Select a valid project.",
          });
        return false;
      }
      if (!validReportDate(parsed.data.report_date)) {
        if (manual)
          context.form.setError("report_date", {
            message: "Enter a valid report date.",
          });
        return false;
      }
      const projectId = parsed.data.project_id;
      const creating = !context.report?.id;
      const payload = reportFormChanges(
        parsed.data,
        context.report,
        dirtyFields,
        context.permissions,
      );
      if (!creating) {
        const previous = dailyReportSchema.safeParse(baseline.current);
        if (previous.success) {
          const before = reportFormChanges(
            previous.data,
            context.report,
            dirtyFields,
            context.permissions,
          );
          for (const field of Object.keys(payload)) {
            if (
              JSON.stringify(payload[field]) === JSON.stringify(before[field])
            )
              delete payload[field];
          }
        }
      }
      if (!Object.keys(payload).length) {
        if (!creating) {
          baseline.current = { ...baseline.current, ...sent };
          setLocal(persist());
        }
        return true;
      }
      if (creating) {
        creation.current = { projectId, date: parsed.data.report_date };
        setLocal(persist());
      }
      setSaving(true);
      setProblem("");
      paused.current = null;
      blockAutomatic.current = false;
      const work = (async () => {
        try {
          const result = await context.onSave(projectId, payload);
          if (!result?.id)
            throw new Error("The server did not return a saved report.");
          if (!alive.current || left.current) return false;
          const now = editableReportDraft(
            context.form.getValues(),
            context.permissions,
          );
          const remaining = diffReportDraft(now, sent);
          const rebased = reconcileActivityIds(now, sent, payload, result);
          const nextBase = context.toForm(result, projectId);
          const next = {
            ...nextBase,
            ...Object.fromEntries(
              Object.entries(rebased ?? now).filter(([key]) => remaining[key]),
            ),
          };
          if (!rebased) {
            next.activities = now.activities;
            blockAutomatic.current = true;
            setStopped(true);
            setProblem(
              "Activity IDs could not be reconciled. Keep this draft and review the saved report before continuing.",
            );
          }
          creation.current = null;
          setUncertain(null);
          baseline.current = nextBase;
          setReport(result);
          latest.current.report = result;
          context.form.reset(next);
          setAcknowledged(true);
          if (creating && context.onCreated && rebased) {
            const editScope = reportDraftScope(context.user, result.id);
            const values = editableReportDraft(next, context.permissions);
            const base = editableReportDraft(nextBase, context.permissions);
            if (Object.keys(diffReportDraft(values, base)).length) {
              const record = {
                values,
                baseline: base,
                updatedAt: result.updated_at ?? null,
                savedAt: Date.now(),
              };
              writeReportRecovery(editScope, record);
              stashReportHandoff(editScope, record);
            }
            clearReportRecovery(context.scope);
            left.current = true;
            context.onCreated(result, projectId);
          } else {
            setLocal(persist());
            if (manual) context.onSaved?.(result);
          }
          return !!rebased;
        } catch (error) {
          if (!alive.current || left.current) return false;
          const network = error?.kind === "network" || !error?.status;
          const creationTimedOut = !!creation.current && error?.status === 408;
          if (
            creation.current &&
            (network || creationTimedOut || error.status >= 500)
          ) {
            setUncertain({
              ...creation.current,
              message:
                "The server may have created this draft. Check for an existing report before trying again.",
            });
          } else {
            creation.current = null;
          }
          const denied = [401, 403, 404].includes(error?.status);
          if (denied) setStopped(true);
          if (
            JSON.stringify(
              editableReportDraft(
                context.form.getValues(),
                context.permissions,
              ),
            ) === sentKey
          ) {
            applyServerErrors(error, context.form.setError);
          }
          paused.current = { key: sentKey, network };
          setProblem(
            creationTimedOut
              ? "The draft save timed out. Check for an existing report before retrying."
              : denied
                ? "Editing is no longer available for this report."
                : network
                  ? "The report has unsynchronized changes."
                  : apiMessage(
                      error,
                      "The report could not be saved. Use the save button to retry.",
                    ),
          );
          setLocal(persist());
          return false;
        }
      })();
      pending.current = work;
      try {
        return await work;
      } finally {
        if (pending.current === work) pending.current = null;
        if (alive.current) setSaving(false);
      }
    },
    [persist],
  );

  useEffect(() => {
    if (!dirty || recovery) return undefined;
    setLocal(null);
    const timer = setTimeout(
      () => setLocal(persist()),
      reportDraftTiming.localDelay,
    );
    return () => clearTimeout(timer);
  }, [dirty, signature, recovery, persist]);

  useEffect(() => {
    if (
      !enabled ||
      !dirty ||
      saving ||
      submitting ||
      stopped ||
      !online ||
      recovery ||
      uncertain
    )
      return undefined;
    const timer = setTimeout(() => {
      void save();
    }, reportDraftTiming.serverDelay);
    return () => clearTimeout(timer);
  }, [
    dirty,
    enabled,
    online,
    recovery,
    save,
    saving,
    signature,
    stopped,
    submitting,
    uncertain,
  ]);

  const restore = (conflict) => {
    const values = editableReportDraft(recovery.values, permissions);
    const restored = diffReportDraft(values, recovery.baseline ?? {});
    form.reset({
      ...baseline.current,
      ...Object.fromEntries(
        Object.entries(values).filter(([key]) => restored[key]),
      ),
    });
    creation.current = recovery.uncertain ?? null;
    if (creation.current)
      setUncertain({
        ...creation.current,
        message: "Check whether the interrupted creation saved a report.",
      });
    blockAutomatic.current = conflict;
    setRecovery(null);
    if (conflict)
      setProblem(
        "Recovered changes are ready to review. Use Save changes to apply them.",
      );
  };
  const discard = () => {
    if (recovery.uncertain) {
      creation.current = recovery.uncertain;
      setUncertain({
        ...creation.current,
        message: "Check whether the interrupted creation saved a report.",
      });
      const base = editableReportDraft(baseline.current, permissions);
      writeReportRecovery(scope, {
        values: base,
        baseline: base,
        savedAt: Date.now(),
        uncertain: creation.current,
      });
    } else {
      creation.current = null;
      clearReportRecovery(scope);
    }
    setRecovery(null);
  };
  const reconcile = async () => {
    if (!creation.current || reconciling || !navigator.onLine) return;
    const { projectId, date } = creation.current;
    setReconciling(true);
    try {
      const result = await dailyReportsApi.list(projectId, {
        date,
        per_page: 1,
      });
      if (!alive.current || left.current) return;
      const match = result.data?.[0];
      if (match) {
        setUncertain({
          projectId,
          date,
          matchId: match.id,
          message:
            "A report already exists on that date. Review it separately. This draft has not been applied to it.",
        });
      } else if (Array.isArray(result.data) && result.meta?.total === 0) {
        creation.current = null;
        blockAutomatic.current = true;
        setUncertain(null);
        setProblem(
          "No report was found for the interrupted save. Use Save draft to try again.",
        );
        setLocal(persist());
      } else {
        setProblem("The creation outcome could not be confirmed.");
      }
    } catch (error) {
      if (alive.current)
        setProblem(
          apiMessage(error, "The creation outcome could not be confirmed."),
        );
    } finally {
      if (alive.current) setReconciling(false);
    }
  };
  const leave = (onLeave) => {
    if (
      (!dirty && !saving) ||
      window.confirm(
        persist()
          ? "Leave this report? Unsynchronized changes are saved on this device."
          : "Leave this report? Unsaved changes may be lost.",
      )
    )
      onLeave();
  };
  const separate = () => {
    if (
      !uncertain?.matchId ||
      (String(current.project_id) === String(uncertain.projectId) &&
        current.report_date === uncertain.date)
    )
      return;
    creation.current = null;
    blockAutomatic.current = true;
    setUncertain(null);
    setProblem(
      "Use Save draft to create a separate report for the selected project and date.",
    );
    setLocal(persist());
  };
  const canSeparate =
    !!uncertain?.matchId &&
    (String(current.project_id) !== String(uncertain.projectId) ||
      current.report_date !== uncertain.date);
  const flush = async (forSubmission = false) => {
    while (alive.current && !left.current) {
      const context = latest.current;
      if (
        !context.enabled ||
        context.stopped ||
        context.recovery ||
        creation.current
      )
        return false;
      const values = editableReportDraft(
        context.form.getValues(),
        context.permissions,
      );
      if (
        !pending.current &&
        !Object.keys(
          diffReportDraft(
            values,
            editableReportDraft(baseline.current, context.permissions),
          ),
        ).length
      )
        return true;
      if (!(await save(true, forSubmission))) return false;
    }
    return false;
  };
  const submitForReview = async () => {
    const start = latest.current;
    if (
      submissionLock.current ||
      !start.onSubmitForReview ||
      !start.report?.id ||
      !start.enabled ||
      start.stopped ||
      start.recovery ||
      creation.current ||
      left.current
    )
      return false;
    submissionLock.current = true;
    setSubmitting(true);
    setProblem("");
    try {
      const activeSave = pending.current;
      if (activeSave && !(await activeSave)) return false;
      if (!(await start.form.trigger()) || !(await flush(true))) return false;
      const current = latest.current;
      if (
        !alive.current ||
        left.current ||
        !current.enabled ||
        current.stopped ||
        !current.onSubmitForReview
      )
        return false;
      const result = await current.onSubmitForReview(current.report.id);
      if (!alive.current || left.current) return false;
      clearReportRecovery(current.scope);
      left.current = true;
      setReport(result);
      setStopped(true);
      current.onSubmitted?.(result);
      return true;
    } catch (error) {
      if (!alive.current || left.current) return false;
      applyServerErrors(error, start.form.setError);
      const unavailable = [401, 403, 404].includes(error?.status);
      if (unavailable) setStopped(true);
      setProblem(
        apiMessage(error, "The report could not be submitted for review."),
      );
      setLocal(persist());
      start.onWorkflowError?.(error);
      return false;
    } finally {
      submissionLock.current = false;
      if (alive.current) setSubmitting(false);
    }
  };
  const conflict = !!(
    recovery &&
    initialReport?.id &&
    (recovery.updatedAt !== (initialReport.updated_at ?? null) ||
      JSON.stringify(recovery.baseline) !==
        JSON.stringify(editableReportDraft(initialValues, permissions)))
  );
  return {
    report,
    save,
    flush,
    submitForReview,
    submitting,
    saving,
    dirty,
    acknowledged,
    local,
    online,
    problem,
    stopped: stopped || !enabled,
    recovery,
    conflict,
    restore,
    discard,
    uncertain,
    reconcile,
    reconciling,
    canSeparate,
    separate,
    leave,
  };
}
