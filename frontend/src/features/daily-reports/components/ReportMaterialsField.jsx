/* eslint-disable react/prop-types */
import { useEffect, useState } from "react";
import { Controller, useFieldArray, useWatch } from "react-hook-form";
import {
  AppButton,
  AppInput,
  SearchableSelect,
  SectionCard,
} from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import {
  useActiveMaterialUnits,
  useMaterials,
} from "../../materials/hooks/useMaterials";

export default function ReportMaterialsField({ form, initialRows = [] }) {
  const {
    control,
    formState: { errors },
  } = form;
  const { fields, append, remove } = useFieldArray({
    control,
    name: "materials",
  });
  const rows = useWatch({ control, name: "materials" }) ?? [];
  const units = useActiveMaterialUnits(fields.length > 0);
  const eligibleUnits = new Set(
    (units.data ?? []).map((unit) => String(unit.id)),
  );
  const snapshots = new Map(
    initialRows.map((row) => [String(row.material_id), row]),
  );
  return (
    <SectionCard
      title="Materials used"
      action={
        <AppButton
          type="button"
          variant="secondary"
          disabled={fields.length >= 100}
          onClick={() => append({ material_id: "", quantity: "", notes: "" })}
        >
          Add material
        </AppButton>
      }
    >
      {(errors.materials?.message || errors.materials?.root?.message) && (
        <AppAlert tone="danger">
          {errors.materials.message || errors.materials.root.message}
        </AppAlert>
      )}
      {units.isError && (
        <AppAlert tone="warning">
          Measurement units could not be loaded. Saved materials remain
          available.
        </AppAlert>
      )}
      {!fields.length && (
        <p className="daily-report-workers-empty">No materials recorded.</p>
      )}
      <div className="daily-report-worker-list">
        {fields.map((field, index) => (
          <MaterialRow
            key={field.id}
            form={form}
            index={index}
            rows={rows}
            snapshots={snapshots}
            unitsReady={units.isSuccess}
            eligibleUnits={eligibleUnits}
            onRemove={() => remove(index)}
          />
        ))}
      </div>
    </SectionCard>
  );
}

function MaterialRow({
  form,
  index,
  rows,
  snapshots,
  eligibleUnits,
  unitsReady,
  onRemove,
}) {
  const {
    control,
    register,
    formState: { errors },
  } = form;
  const path = `materials.${index}`;
  const error = errors.materials?.[index];
  const value = String(rows[index]?.material_id ?? "");
  const [search, setSearch] = useState("");
  const [lookup, setLookup] = useState({ search: "", page: 1 });
  const [selection, setSelection] = useState(null);
  useEffect(() => {
    const timer = setTimeout(
      () => setLookup({ search: search.trim(), page: 1 }),
      250,
    );
    return () => clearTimeout(timer);
  }, [search]);
  const catalog = useMaterials(
    { ...lookup, is_active: 1, sort: "name", direction: "asc", per_page: 50 },
    unitsReady,
  );
  const eligible = (catalog.data?.data ?? []).filter(
    (material) =>
      material.is_active &&
      eligibleUnits.has(String(material.measurement_unit?.id)) &&
      Array.from(material.name).length <= 255 &&
      Array.from(material.measurement_unit.symbol).length <= 50,
  );
  const used = new Set(
    rows
      .filter((_, rowIndex) => rowIndex !== index)
      .map((row) => String(row.material_id)),
  );
  const snapshot = snapshots.get(value);
  const selected =
    eligible.find((material) => String(material.id) === value) ||
    (selection && String(selection.id) === value ? selection : null);
  const name =
    snapshot?.material_name_snapshot ||
    selected?.name ||
    "Saved material unavailable";
  const unit =
    snapshot?.unit_snapshot || selected?.measurement_unit?.symbol || "";
  return (
    <fieldset className="daily-report-structured-row">
      <legend>Material {index + 1}</legend>
      <div className="daily-report-material-fields">
        <div>
          <Controller
            name={`${path}.material_id`}
            control={control}
            render={({ field }) => (
              <SearchableSelect
                label="Material"
                required
                name={field.name}
                ref={field.ref}
                onBlur={field.onBlur}
                value={value}
                options={eligible.map((material) => ({
                  value: String(material.id),
                  label: material.name,
                  disabled: used.has(String(material.id)),
                }))}
                selectedOption={value ? { value, label: name } : undefined}
                disabled={!unitsReady}
                onChange={(id) => {
                  const next = eligible.find(
                    (material) => String(material.id) === String(id),
                  );
                  if (!next || used.has(String(id))) return;
                  setSelection(next);
                  field.onChange(String(id));
                }}
                onSearchChange={setSearch}
                filterOptions={false}
                maxLength={255}
                loading={catalog.isFetching}
                requestError={
                  catalog.isError
                    ? "The material catalog could not be loaded."
                    : undefined
                }
                menuMessage={
                  catalog.data?.meta?.last_page > 1
                    ? "Search by material name or code to see more matches."
                    : undefined
                }
                error={error?.material_id?.message}
              />
            )}
          />
          {catalog.data?.meta?.last_page > 1 && (
            <div className="button-group">
              <AppButton
                type="button"
                variant="secondary"
                disabled={lookup.page <= 1}
                onClick={() => setLookup({ ...lookup, page: lookup.page - 1 })}
              >
                Previous materials
              </AppButton>
              <AppButton
                type="button"
                variant="secondary"
                disabled={lookup.page >= catalog.data.meta.last_page}
                onClick={() => setLookup({ ...lookup, page: lookup.page + 1 })}
              >
                Next materials
              </AppButton>
            </div>
          )}
        </div>
        <AppInput
          label="Quantity"
          inputMode="decimal"
          required
          {...register(`${path}.quantity`)}
          error={error?.quantity?.message}
        />
        <AppInput label="Measurement unit" value={unit} readOnly />
        <AppButton type="button" variant="danger" onClick={onRemove}>
          Remove material
        </AppButton>
      </div>
      <AppInput
        label="Notes"
        maxLength={255}
        {...register(`${path}.notes`)}
        error={error?.notes?.message}
      />
    </fieldset>
  );
}
