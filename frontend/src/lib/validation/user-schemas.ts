import { z } from "zod";

const phoneSchema = z
  .string()
  .trim()
  .max(30, "Phone number must be 30 characters or fewer.")
  .refine(
    (value) => value === "" || /^[0-9]{6,30}$/.test(value),
    "Please enter a valid phone number using digits only.",
  );

export const createUserSchema = z
  .object({
    name: z.string().trim().min(1, "Please enter the user's name."),
    email: z
      .string()
      .trim()
      .min(1, "Please enter an email address.")
      .email("Please enter a valid email address."),
    phone: phoneSchema,
    password: z
      .string()
      .min(8, "Password must be at least 8 characters long.")
      .regex(/[A-Za-z]/, "Password must include at least one letter.")
      .regex(/\d/, "Password must include at least one number."),
    password_confirmation: z.string(),
  })
  .superRefine(({ password, password_confirmation }, context) => {
    if (password !== password_confirmation) {
      context.addIssue({
        code: "custom",
        path: ["password_confirmation"],
        message: "Passwords do not match.",
      });
    }
  });

export const updateUserSchema = z
  .object({
    name: z.string().trim().min(1, "Please enter the user's name."),
    email: z
      .string()
      .trim()
      .min(1, "Please enter an email address.")
      .email("Please enter a valid email address."),
    phone: phoneSchema,
    password: z.string(),
    password_confirmation: z.string(),
  })
  .superRefine(({ password, password_confirmation }, context) => {
    if (password === "" && password_confirmation === "") {
      return;
    }

    if (password === "") {
      context.addIssue({
        code: "custom",
        path: ["password"],
        message: "Enter a new password or leave both password fields blank.",
      });
      return;
    }

    if (password.length < 8) {
      context.addIssue({
        code: "custom",
        path: ["password"],
        message: "Password must be at least 8 characters long.",
      });
    }

    if (!/[A-Za-z]/.test(password)) {
      context.addIssue({
        code: "custom",
        path: ["password"],
        message: "Password must include at least one letter.",
      });
    }

    if (!/\d/.test(password)) {
      context.addIssue({
        code: "custom",
        path: ["password"],
        message: "Password must include at least one number.",
      });
    }

    if (password !== password_confirmation) {
      context.addIssue({
        code: "custom",
        path: ["password_confirmation"],
        message: "Passwords do not match.",
      });
    }
  });

export type CreateUserFormValues = z.infer<typeof createUserSchema>;
export type UpdateUserFormValues = z.infer<typeof updateUserSchema>;
