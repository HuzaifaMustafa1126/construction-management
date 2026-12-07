/* eslint-disable react/prop-types */
import { useMemo, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { toast } from "react-toastify";
import { usersApi, apiMessage } from "../../../api/endpoints";
import { AppButton, AppSelect, EmptyState } from "../../../components/ui/AppUI";
import { AppAlert } from "../../../components/ui/Controls";
import { useProjectKeys, useProjectMutation, useProjectTeam } from "../hooks/useProjects";
import { projectsApi } from "../api/projectsApi";

const emptyMembers = [];

export default function ProjectTeamManager({ projectId }) {
  const team = useProjectTeam(projectId, true, true);
  const keys = useProjectKeys();
  const canManage = team.isSuccess && team.data.meta?.can_manage_team === true;
  const users = useQuery({
    queryKey: [...keys.team(projectId), "eligible-users"],
    queryFn: () => usersApi.list({ status: "Active", per_page: 100 }),
    enabled: canManage,
  });
  const members = team.data?.data ?? emptyMembers;
  const [userId, setUserId] = useState("");
  const [type, setType] = useState("member");
  const userRows = useMemo(
    () => users.data?.users || users.data?.data || [],
    [users.data],
  );
  const available = useMemo(
    () =>
      userRows.filter((user) => {
        if (members.some((member) => Number(member.id) === Number(user.id)))
          return false;
        const roles = (user.roles || [user.role]).map((role) =>
          typeof role === "string" ? role : role?.name,
        );
        return type === "client"
          ? roles.includes("client")
          : type === "supervisor"
            ? roles.includes("site_supervisor")
            : roles.some((role) =>
                [
                  "company_admin",
                  "project_manager",
                  "site_supervisor",
                ].includes(role),
              );
      }),
    [userRows, members, type],
  );
  const save = useProjectMutation((payload) =>
    projectsApi.updateTeam(projectId, payload),
  );
  if (team.isLoading || (canManage && users.isLoading))
    return <div role="status">Loading project team…</div>;
  if (team.error)
    return (
      <AppAlert tone="danger">
        {apiMessage(team.error, "The project team could not be loaded.")}
      </AppAlert>
    );
  const persist = async (next) => {
    try {
      await save.mutateAsync(
        next.map((member) => ({
          user_id: Number(member.id),
          assignment_type: member.assignment_type,
        })),
      );
      toast.success("Project team updated.");
    } catch (error) {
      toast.error(apiMessage(error));
    }
  };
  const add = () => {
    const user = available.find(
      (candidate) => Number(candidate.id) === Number(userId),
    );
    if (user) persist([...members, { ...user, assignment_type: type }]);
  };

  return (
    <div className="project-team">
      {!members.length && (
        <EmptyState
          title="No team members"
          description="Authorized project members will appear here."
        />
      )}
      {members.map((member, index) => (
        <div className="project-team-row" key={member.id ?? `roster-${index}`}>
          <span>
            <strong>{member.name}</strong>
            <small>
              {member.email && `${member.email} · `}
              {member.responsibility ?? member.assignment_type}
            </small>
          </span>
          {canManage && (
            <AppButton
              variant="secondary"
              busy={save.isPending}
              onClick={() =>
                persist(
                  members.filter((candidate) => candidate.id !== member.id),
                )
              }
            >
              Remove
            </AppButton>
          )}
        </div>
      ))}
      {canManage ? (
        <div className="project-team-add">
          <AppSelect
            label="Company user"
            value={userId}
            onChange={(event) => setUserId(event.target.value)}
          >
            <option value="">Select a user</option>
            {available.map((user) => (
              <option key={user.id} value={user.id}>
                {user.name || `${user.first_name} ${user.last_name}`}
              </option>
            ))}
          </AppSelect>
          <AppSelect
            label="Assignment type"
            value={type}
            onChange={(event) => setType(event.target.value)}
          >
            <option value="member">Member</option>
            <option value="supervisor">Supervisor</option>
            <option value="client">Client</option>
          </AppSelect>
          <AppButton
            type="button"
            disabled={!userId}
            busy={save.isPending}
            onClick={add}
          >
            Assign
          </AppButton>
        </div>
      ) : (
        <AppAlert>
          Team membership changes are restricted to authorized project
          administrators.
        </AppAlert>
      )}
    </div>
  );
}
