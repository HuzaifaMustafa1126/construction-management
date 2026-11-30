import { z } from "zod";

export const taskCommentSchema = z.object({
  comment: z
    .string()
    .trim()
    .min(1, "Enter a comment.")
    .refine(
      (value) => Array.from(value).length <= 5000,
      "Use 5,000 characters or fewer.",
    ),
});
