/* eslint-disable react/prop-types */
import { AppButton, AppInput, SectionCard } from "../../../components/ui/AppUI";
import { useWatch } from "react-hook-form";
import { AppTextarea } from "../../../components/ui/Controls";
import ReportProjectField from "./ReportProjectField";
import WorkersPresentField from "./WorkersPresentField";
import ReportActivitiesField from "./ReportActivitiesField";
import ReportMaterialsField from "./ReportMaterialsField";
import {
  ReportDelayFields,
  WeatherConditionsField,
} from "./DailyReportConditionsFields";

export default function DailyReportCreateSections({
  form,
  fixedProjectId,
  initialValues,
  permissions,
  submitLabel,
  onCancel,
  saving,
  saveDisabled,
  reviewAction,
  readOnly,
}) {
  const {
    register,
    control,
    getValues,
    setValue,
    formState: { errors, isSubmitting },
  } = form;
  const projectId = useWatch({ control, name: "project_id" });
  const changeProject = (next) => {
    if (String(next) === String(projectId)) return;
    const activities = getValues("activities");
    if (!activities?.length) return;
    setValue(
      "activities",
      activities.map((row) => ({
        ...row,
        phase_id: undefined,
        task_id: undefined,
        phase_name_snapshot: undefined,
        task_title_snapshot: undefined,
      })),
      { shouldDirty: true },
    );
  };
  return (
    <>
      <fieldset
        className="daily-report-sectioned-form daily-report-form-fields"
        aria-label="Report fields"
        disabled={readOnly}
      >
        <SectionCard title="General information">
          <div className="daily-report-fields">
            <ReportProjectField
              control={control}
              fixedProjectId={fixedProjectId}
              initialProject={initialValues?.project}
              onProjectChange={changeProject}
              error={errors.project_id?.message}
            />
            <AppInput
              label="Report date"
              type="date"
              required
              {...register("report_date")}
              error={errors.report_date?.message}
            />
            <div className="daily-report-span">
              <AppInput
                label="Report title"
                required
                {...register("title")}
                error={errors.title?.message}
              />
            </div>
            <WeatherConditionsField
              control={control}
              error={errors.weather_conditions?.message}
            />
            <AppInput
              label="Temperature (°C)"
              inputMode="decimal"
              {...register("temperature")}
              error={errors.temperature?.message}
            />
          </div>
        </SectionCard>
        <SectionCard title="Work summary">
          <div className="daily-report-fields daily-report-textareas">
            <AppTextarea
              label="Completed work *"
              rows="5"
              required
              placeholder="Describe the work completed today."
              {...register("work_completed")}
              error={errors.work_completed?.message}
            />
            <AppTextarea
              label="Work in progress"
              rows="5"
              placeholder="Describe work that is still underway."
              {...register("work_in_progress")}
              error={errors.work_in_progress?.message}
            />
          </div>
        </SectionCard>
        <WorkersPresentField
          control={control}
          register={register}
          errors={errors.workers}
        />
        <ReportActivitiesField
          form={form}
          projectId={projectId}
          initialRows={initialValues?.activities}
          permissions={permissions}
        />
        {permissions.materials && (
          <ReportMaterialsField
            form={form}
            initialRows={initialValues?.materials}
          />
        )}
        <SectionCard title="Issues and delays">
          <div className="daily-report-fields daily-report-textareas daily-report-issues-and-delays">
            <ReportDelayFields form={form} sectioned />
            <AppTextarea
              label="Issues"
              rows="5"
              placeholder="Record any site issues."
              {...register("issues")}
              error={errors.issues?.message}
            />
          </div>
        </SectionCard>
        <SectionCard title="Safety, visitors and notes">
          <div className="daily-report-fields">
            <AppTextarea
              label="Safety notes"
              rows="4"
              maxLength={5000}
              {...register("safety_notes")}
              error={errors.safety_notes?.message}
            />
            <AppTextarea
              label="Visitor notes"
              rows="4"
              maxLength={5000}
              {...register("visitor_notes")}
              error={errors.visitor_notes?.message}
            />
            <div className="daily-report-span">
              <AppTextarea
                label="General notes"
                rows="4"
                maxLength={10000}
                {...register("general_notes")}
                error={errors.general_notes?.message}
              />
            </div>
          </div>
        </SectionCard>
        <SectionCard title="Report progress">
          <AppInput
            label="Overall report progress (%)"
            type="number"
            min="0"
            max="100"
            step="1"
            {...register("progress_percentage")}
            error={errors.progress_percentage?.message}
          />
        </SectionCard>
      </fieldset>
      <footer className="daily-report-create-actions">
        <AppButton
          type="button"
          variant="secondary"
          disabled={saving || isSubmitting}
          onClick={onCancel}
        >
          Cancel
        </AppButton>
        <AppButton
          type="submit"
          busy={saving || isSubmitting}
          disabled={saveDisabled}
        >
          {submitLabel}
        </AppButton>
        {reviewAction}
      </footer>
    </>
  );
}
