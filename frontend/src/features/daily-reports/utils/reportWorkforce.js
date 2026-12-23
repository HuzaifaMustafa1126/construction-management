export function workforceTotals(rows) {
  let count = 0n;
  let total = null;
  let incomplete = false;
  const manHours = rows.map((row) => {
    const workers = String(row.workers_present ?? "").trim();
    const hours = String(row.hours ?? "").trim();
    const validCount = /^\d+$/.test(workers);
    const workerCount = validCount ? BigInt(workers) : 0n;
    count += workerCount;
    if (!validCount || !/^\d+(?:\.\d{1,2})?$/.test(hours)) {
      incomplete ||= !validCount || workerCount > 0n;
      return null;
    }
    const [whole, fraction = ""] = hours.split(".");
    const cents = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, "0"));
    if (cents > 2400n) {
      incomplete ||= workerCount > 0n;
      return null;
    }
    const value = workerCount * cents;
    total = (total ?? 0n) + value;
    return formatHours(value);
  });
  return { count: count.toString(), manHours, total: incomplete || total === null ? null : formatHours(total) };
}

function formatHours(cents) {
  return `${cents / 100n}.${String(cents % 100n).padStart(2, "0")}`;
}
