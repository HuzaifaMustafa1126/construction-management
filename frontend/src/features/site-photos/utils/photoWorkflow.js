import { hasRole } from "../../auth/permissions";

export function photoActions({ user, can, photo, hasProjectAccess }) {
  const client = hasRole(user, "client");
  const admin = !client && hasRole(user, "company_admin");
  const internalAccess = !!user?.id && !client && (admin || hasProjectAccess === true);
  const owner = !!photo?.uploader?.id && String(photo.uploader.id) === String(user?.id);
  const status = photo?.approval_status;
  const update = internalAccess && (admin || owner) && can("photos.update");
  const publication = admin && can("photos.approve");
  return {
    client,
    upload: internalAccess && can("photos.create"),
    edit: update && !!photo?.id && (admin || ["pending", "rejected"].includes(status)),
    review: publication && status === "pending",
    resubmit: update && status === "rejected",
    publish: publication && status === "approved" && !photo.is_client_visible,
    unpublish: publication && status === "approved" && !!photo.is_client_visible,
    remove: admin && !!photo?.id && can("photos.delete"),
  };
}
