/* eslint-disable react/prop-types */
import { useEffect, useState } from "react";
import { Controller, useFieldArray, useWatch } from "react-hook-form";
import {
  AppButton,
  AppInput,
  AppSelect,
  SearchableSelect,
  SectionCard,
} from "../../../components/ui/AppUI";
import { AppAlert, AppTextarea } from "../../../components/ui/Controls";
import { useProjectPhases } from "../../projects/hooks/useProjectSchedule";
import { useTasks } from "../../tasks/hooks/useTasks";

export default function ReportActivitiesField({
  form,
  projectId,
  initialRows = [],
  permissions,
}) {
  const {
    control,
    formState: { errors },
  } = form;
  const { fields, append, remove } = useFieldArray({
    control,
    name: "activities",
    keyName: "formKey",
  });
  const phases = useProjectPhases(
    permissions.phases && fields.length ? projectId : undefined,
  );
  const saved = new Map(initialRows.map((row) => [String(row.id), row]));
  return (
    <SectionCard
      title="Work activities"
      action={
        <AppButton
          type="button"
          variant="secondary"
          disabled={fields.length >= 100}
          onClick={() =>
            append({
              client_key: crypto.randomUUID(),
              description: "",
              quantity: "",
              unit: "",
              progress_percentage: "",
            })
          }
        >
          Add activity
        </AppButton>
      }
    >
      {(errors.activities?.message || errors.activities?.root?.message) && (
        <AppAlert tone="danger">
          {errors.activities.message || errors.activities.root.message}
        </AppAlert>
      )}
      {!fields.length && (
        <p className="daily-report-workers-empty">No activities recorded.</p>
      )}
      {phases.isError && (
        <AppAlert tone="warning">
          Project phases could not be loaded. Saved references are retained.
        </AppAlert>
      )}
      <div className="daily-report-worker-list">
        {fields.map((field, index) => (
          <ActivityRow
            key={`${field.formKey}:${projectId}`}
            form={form}
            index={index}
            original={saved.get(String(field.id))}
            projectId={projectId}
            phases={phases.data ?? []}
            permissions={permissions}
            onRemove={() => remove(index)}
          />
        ))}
      </div>
    </SectionCard>
  );
}

function ActivityRow({
  form,
  index,
  original,
  projectId,
  phases,
  permissions,
  onRemove,
}) {
  const {
    control,
    register,
    setValue,
    formState: { errors },
  } = form;
  const path = `activities.${index}`;
  const row = useWatch({ control, name: path }) ?? {};
  const error = errors.activities?.[index];
  const restricted =
    !!original &&
    (!permissions.phases ||
      !permissions.tasks ||
      !Object.hasOwn(original, "phase_id") ||
      !Object.hasOwn(original, "task_id"));
  const [search, setSearch] = useState("");
  const [lookup, setLookup] = useState({ search: "", page: 1 });
  const [selectedTask, setSelectedTask] = useState(null);
  useEffect(() => {
    const timer = setTimeout(
      () => setLookup({ search: search.trim(), page: 1 }),
      250,
    );
    return () => clearTimeout(timer);
  }, [search]);
  const tasks = useTasks(
    projectId,
    { ...lookup, sort: "title", direction: "asc" },
    !!projectId && permissions.tasks && !restricted,
  );
  const phaseOptions = phases.map((phase) => ({
    id: String(phase.id),
    name: phase.name,
  }));
  const taskOptions = (tasks.data?.data ?? []).filter(
    (task) =>
      String(task.project_id) === String(projectId) &&
      (task.phase_id == null ||
        phaseOptions.some((phase) => phase.id === String(task.phase_id))),
  );
  const taskId = row.task_id == null ? "" : String(row.task_id);
  const phaseId = row.phase_id == null ? "" : String(row.phase_id);
  const task =
    taskOptions.find((item) => String(item.id) === taskId) ||
    (selectedTask && String(selectedTask.id) === taskId ? selectedTask : null);
  const phaseKnown = phaseOptions.some((phase) => phase.id === phaseId);
  const setReference = (field, value) =>
    setValue(`${path}.${field}`, value, { shouldDirty: true });

  return (
    <fieldset className="daily-report-structured-row">
      <legend>Activity {index + 1}</legend>
      {error?.id?.message && (
        <AppAlert tone="danger">{error.id.message}</AppAlert>
      )}
      <AppTextarea
        label="Description"
        rows="3"
        required
        maxLength={2000}
        {...register(`${path}.description`)}
        error={error?.description?.message}
      />
      <div className="daily-report-fields">
        {permissions.phases && (
          <AppSelect
            label="Phase"
            value={phaseId}
            disabled={!projectId || restricted}
            error={error?.phase_id?.message}
            onChange={(event) => {
              const next = event.target.value;
              setReference("phase_id", next || null);
              if (taskId && (!task || String(task.phase_id ?? "") !== next)) {
                setReference("task_id", null);
                setSelectedTask(null);
              }
            }}
          >
            <option value="">No phase</option>
            {phaseId && !phaseKnown && (
              <option value={phaseId} disabled>
                {original?.phase_name_snapshot || "Saved phase unavailable"}
              </option>
            )}
            {phaseOptions.map((phase) => (
              <option key={phase.id} value={phase.id}>
                {phase.name}
              </option>
            ))}
          </AppSelect>
        )}
        {permissions.tasks && (
          <div>
            <Controller
              control={control}
              name={`${path}.task_id`}
              render={({ field }) => (
                <SearchableSelect
                  label="Task"
                  name={field.name}
                  ref={field.ref}
                  onBlur={field.onBlur}
                  value={taskId}
                  disabled={!projectId || restricted}
                  options={[
                    { value: "", label: "No task" },
                    ...taskOptions.map((item) => ({
                      value: String(item.id),
                      label: item.title,
                    })),
                  ]}
                  selectedOption={
                    taskId
                      ? {
                          value: taskId,
                          label:
                            task?.title ||
                            original?.task_title_snapshot ||
                            "Saved task unavailable",
                        }
                      : undefined
                  }
                  onChange={(value) => {
                    if (!value) {
                      setReference("task_id", null);
                      setSelectedTask(null);
                      return;
                    }
                    const next = taskOptions.find(
                      (item) => String(item.id) === String(value),
                    );
                    if (!next) return;
                    setSelectedTask(next);
                    setReference("task_id", String(next.id));
                    if (permissions.phases)
                      setReference(
                        "phase_id",
                        next.phase_id == null ? null : String(next.phase_id),
                      );
                  }}
                  onSearchChange={setSearch}
                  filterOptions={false}
                  maxLength={255}
                  loading={tasks.isFetching}
                  requestError={
                    tasks.isError
                      ? "Project tasks could not be loaded."
                      : undefined
                  }
                  menuMessage={
                    tasks.data?.meta?.last_page > 1
                      ? "Search by title to find more tasks."
                      : undefined
                  }
                  error={error?.task_id?.message}
                />
              )}
            />
            {tasks.data?.meta?.last_page > 1 && (
              <div className="button-group">
                <AppButton
                  type="button"
                  variant="secondary"
                  disabled={lookup.page <= 1}
                  onClick={() =>
                    setLookup({ ...lookup, page: lookup.page - 1 })
                  }
                >
                  Previous tasks
                </AppButton>
                <AppButton
                  type="button"
                  variant="secondary"
                  disabled={lookup.page >= tasks.data.meta.last_page}
                  onClick={() =>
                    setLookup({ ...lookup, page: lookup.page + 1 })
                  }
                >
                  Next tasks
                </AppButton>
              </div>
            )}
          </div>
        )}
      </div>
      {restricted && (
        <p className="daily-report-workers-help">
          Saved references are restricted and will be retained.
        </p>
      )}
      {permissions.phases && original?.phase_name_snapshot && (
        <p className="daily-report-workers-empty">
          Captured phase: {original.phase_name_snapshot}
        </p>
      )}
      {permissions.tasks && original?.task_title_snapshot && (
        <p className="daily-report-workers-empty">
          Captured task: {original.task_title_snapshot}
        </p>
      )}
      {!restricted &&
        original?.phase_name_snapshot &&
        original.phase_id === null &&
        row.phase_id === undefined && (
          <AppButton
            type="button"
            variant="secondary"
            onClick={() => {
              setReference("phase_id", null);
              if (taskId || original.task_title_snapshot)
                setReference("task_id", null);
              setSelectedTask(null);
            }}
          >
            Clear captured phase and task
          </AppButton>
        )}
      {((error?.phase_id?.message && !permissions.phases) ||
        (error?.task_id?.message && !permissions.tasks)) && (
        <AppAlert tone="danger">
          {error.phase_id?.message || error.task_id?.message}
        </AppAlert>
      )}
      <div className="daily-report-activity-amounts">
        <AppInput
          label="Quantity"
          inputMode="decimal"
          {...register(`${path}.quantity`)}
          error={error?.quantity?.message}
        />
        <AppInput
          label="Unit"
          maxLength={50}
          {...register(`${path}.unit`)}
          error={error?.unit?.message}
        />
        <AppInput
          label="Activity progress (%)"
          inputMode="decimal"
          {...register(`${path}.progress_percentage`)}
          error={error?.progress_percentage?.message}
        />
        <AppButton
          type="button"
          variant="danger"
          disabled={restricted}
          onClick={onRemove}
        >
          Remove activity
        </AppButton>
      </div>
    </fieldset>
  );
}
