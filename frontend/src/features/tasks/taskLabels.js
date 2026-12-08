export const taskStatuses = {
  todo: ["To do", "neutral"],
  in_progress: ["In progress", "info"],
  blocked: ["Blocked", "danger"],
  completed: ["Completed", "success"],
};

export function taskProjectName(task) {
  return task?.project?.name?.trim() || "Project unavailable";
}

export const taskPriorities = {
  low: ["Low", "neutral"],
  medium: ["Medium", "info"],
  high: ["High", "warning"],
  critical: ["Critical", "danger"],
};
