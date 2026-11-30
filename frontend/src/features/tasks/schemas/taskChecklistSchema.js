import { z } from "zod";

export const taskChecklistSchema = z.object({
  title: z
    .string()
    .trim()
    .min(1, "Enter a checklist item title.")
    .max(255, "Use 255 characters or fewer."),
});
