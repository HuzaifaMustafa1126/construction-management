/* eslint-disable react/prop-types */
import { zodResolver } from "@hookform/resolvers/zod";
import { useEffect } from "react";
import { useForm } from "react-hook-form";
import { AppButton, AppInput, AppSelect } from "../../../components/ui/AppUI";
import { AppAlert, AppTextarea } from "../../../components/ui/Controls";
import { apiMessage, applyServerErrors } from "../../../api/endpoints";
import { metadataPayload, PHOTO_PERIODS, sitePhotoEditSchema } from "../schemas/sitePhotoSchema";
import { humanizePhotoValue } from "../utils/photoFormatters";
import SitePhotoReportPicker from "./SitePhotoReportPicker";

export default function SitePhotoMetadataForm({
  photo, projectId, linkedReport, canViewReports, onSave, onCancel, onDirtyChange, busy,
}) {
  const form = useForm({
    resolver: zodResolver(sitePhotoEditSchema),
    defaultValues: {
      caption: photo.caption || "",
      description: photo.description || "",
      photo_date: photo.photo_date,
      time_category: photo.time_category,
      daily_site_report_id: String(photo.daily_site_report_id ?? ""),
    },
  });
  const { dirtyFields, errors, isDirty, isSubmitting } = form.formState;
  useEffect(() => { onDirtyChange(isDirty); }, [isDirty, onDirtyChange]);
  const disabled = busy || isSubmitting;
  const linkedOption = photo.daily_site_report_id ? {
    value: String(photo.daily_site_report_id),
    label: linkedReport?.title || "Currently linked report",
  } : undefined;

  const submit = form.handleSubmit(async (values) => {
    const changed = Object.fromEntries(Object.entries(values).filter(([field]) => dirtyFields[field]));
    if (!Object.keys(changed).length) return;
    try {
      await onSave(metadataPayload(changed));
    } catch (error) {
      applyServerErrors(error, form.setError);
      form.setError("root", { message: apiMessage(error, "Photo metadata could not be updated.") });
    }
  });

  return (
    <form className="photo-edit-form" onSubmit={submit} noValidate>
      {errors.root && <AppAlert tone="danger">{errors.root.message}</AppAlert>}
      <AppInput label="Caption" maxLength={255} disabled={disabled} {...form.register("caption")} error={errors.caption?.message} />
      <AppTextarea label="Description" rows={4} maxLength={5000} disabled={disabled} {...form.register("description")} error={errors.description?.message} />
      <AppInput label="Photo date" type="date" required disabled={disabled} {...form.register("photo_date")} error={errors.photo_date?.message} />
      <AppSelect label="Period" required disabled={disabled} {...form.register("time_category")} error={errors.time_category?.message}>
        {PHOTO_PERIODS.map((period) => <option key={period} value={period}>{humanizePhotoValue(period)}</option>)}
      </AppSelect>
      {canViewReports ? (
        <SitePhotoReportPicker projectId={projectId} form={form} disabled={disabled} linkedOption={linkedOption} />
      ) : linkedOption && (
        <AppSelect label="Daily report (optional)" disabled={disabled} {...form.register("daily_site_report_id")} error={errors.daily_site_report_id?.message}>
          <option value={linkedOption.value}>{linkedOption.label}</option>
          <option value="">No daily report</option>
        </AppSelect>
      )}
      <div className="modal-actions">
        <AppButton type="button" variant="secondary" disabled={disabled} onClick={onCancel}>Cancel</AppButton>
        <AppButton type="submit" busy={disabled} disabled={!isDirty}>Save metadata</AppButton>
      </div>
    </form>
  );
}
