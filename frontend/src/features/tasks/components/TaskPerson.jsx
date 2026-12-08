/* eslint-disable react/prop-types */
export default function TaskPerson({ person, unassigned = false }) {
  if (unassigned) return "Unassigned";

  const name = person?.name?.trim();
  if (!name) return "User unavailable";

  const role = person.responsibility ?? person.company_role;
  return (
    <span>
      {name}
      {role && <>{" · "}<small className="muted-copy">{role}</small></>}
    </span>
  );
}
