/* eslint-disable react/prop-types */
import { Controller, useFieldArray, useWatch } from "react-hook-form";
import {
  AppButton,
  AppInput,
  SearchableSelect,
  SectionCard,
} from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { WORKER_TYPES } from "../schemas/dailyReportSchema";
import { humanize } from "../utils/reportFormatters";
import { workforceTotals } from "../utils/reportWorkforce";

export default function WorkersPresentField({ control, register, errors }) {
  const { fields, append, remove } = useFieldArray({
    control,
    name: "workers",
  });
  const values = useWatch({ control, name: "workers" }) ?? [];
  const used = new Set(values.map((row) => row.worker_type));
  const next = WORKER_TYPES.find((trade) => !used.has(trade));
  const totals = workforceTotals(values);

  return (
    <SectionCard
      title="Workforce"
      action={
        next && fields.length < 50 ? (
          <AppButton
            type="button"
            variant="secondary"
            onClick={() =>
              append({ worker_type: next, workers_present: 0, hours: "" })
            }
          >
            Add trade
          </AppButton>
        ) : null
      }
    >
      {(errors?.message || errors?.root?.message) && (
        <AppAlert tone="danger">
          {errors.message || errors.root.message}
        </AppAlert>
      )}
      {!fields.length && (
        <p className="daily-report-workers-empty">
          No workforce categories recorded.
        </p>
      )}
      <div className="daily-report-worker-list">
        {fields.map((field, index) => {
          const trade = values[index]?.worker_type || field.worker_type;
          return (
            <div className="daily-report-workforce-row" key={field.id}>
              <Controller
                name={`workers.${index}.worker_type`}
                control={control}
                render={({ field: category }) => (
                  <SearchableSelect
                    label="Worker trade"
                    required
                    name={category.name}
                    ref={category.ref}
                    value={category.value}
                    onChange={category.onChange}
                    onBlur={category.onBlur}
                    options={WORKER_TYPES.map((type) => ({
                      value: type,
                      label: humanize(type),
                      disabled: type !== trade && used.has(type),
                    }))}
                    error={errors?.[index]?.worker_type?.message}
                  />
                )}
              />
              <AppInput
                label="Workers present"
                type="number"
                min="0"
                step="1"
                {...register(`workers.${index}.workers_present`)}
                error={errors?.[index]?.workers_present?.message}
              />
              <AppInput
                label="Average hours per worker"
                inputMode="decimal"
                {...register(`workers.${index}.hours`)}
                error={errors?.[index]?.hours?.message}
              />
              <AppInput
                label="Man-hours"
                value={totals.manHours[index] ?? "Unknown"}
                readOnly
              />
              <AppButton
                type="button"
                variant="danger"
                aria-label={`Remove ${humanize(trade)} trade`}
                onClick={() => remove(index)}
              >
                Remove
              </AppButton>
            </div>
          );
        })}
      </div>
      <dl className="project-overview daily-report-totals" aria-live="polite">
        <div>
          <dt>Total workers</dt>
          <dd>{totals.count}</dd>
        </div>
        <div>
          <dt>Total man-hours</dt>
          <dd>{totals.total ?? "Unknown"}</dd>
        </div>
      </dl>
    </SectionCard>
  );
}
