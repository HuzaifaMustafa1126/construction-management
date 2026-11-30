import { tasksApi } from "../../../api/endpoints";

export const createTask = tasksApi.create;
export const getTask = tasksApi.get;
export const updateTask = tasksApi.update;
export const updateTaskStatus = tasksApi.status;
export const deleteTask = tasksApi.remove;
export const listTaskChecklist = tasksApi.checklist;
export const createTaskChecklistItem = tasksApi.createChecklistItem;
export const updateTaskChecklistItem = tasksApi.updateChecklistItem;
export const deleteTaskChecklistItem = tasksApi.deleteChecklistItem;
export const reorderTaskChecklist = tasksApi.reorderChecklist;
export const listTaskComments = tasksApi.comments;
export const createTaskComment = tasksApi.createComment;
export const updateTaskComment = tasksApi.updateComment;
export const deleteTaskComment = tasksApi.deleteComment;
export const listTaskAttachments = tasksApi.attachments;
export const uploadTaskAttachment = tasksApi.uploadAttachment;
export const getTaskAttachment = tasksApi.attachment;
export const previewTaskAttachment = tasksApi.previewAttachment;
export const downloadTaskAttachment = tasksApi.downloadAttachment;
export const deleteTaskAttachment = tasksApi.deleteAttachment;
export const listTaskActivity = tasksApi.activity;

export function listTasks(projectId, params, signal) {
  return projectId
    ? tasksApi.projectList(projectId, params, signal)
    : tasksApi.list(params, signal);
}
