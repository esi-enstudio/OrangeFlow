import { z } from "zod";

const emailSchema = z
  .string()
  .trim()
  .min(1, "Please enter your email address.")
  .email("Please enter a valid email address.");

const loginIdentifierSchema = z
  .string()
  .trim()
  .min(1, "Please enter your email or phone number.")
  .refine(
    (value) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) || /^[0-9]{6,30}$/.test(value),
    "Enter a valid email address or phone number.",
  );

export const loginSchema = z.object({
  email: loginIdentifierSchema,
  password: z.string().min(1, "Please enter your password."),
  remember: z.boolean(),
});

export const loginOtpSchema = z.object({
  code: z.string().regex(/^\d{6}$/, "Enter the 6-digit code sent to your email."),
});

export const resetRequestSchema = z.object({
  email: emailSchema,
});

export const resetPasswordSchema = z
  .object({
    email: emailSchema,
    password: z
      .string()
      .min(12, "Password must be at least 12 characters long.")
      .refine(
        (value) => /\p{L}/u.test(value) && /\d/.test(value),
        "Password must include letters and numbers.",
      ),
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

export const profileSchema = z.object({
  name: z.string().trim().min(1, "Please enter your name."),
  email: emailSchema,
  phone: z
    .string()
    .min(1, "Phone number is required.")
    .regex(/^01[0-9]{9}$/, "Enter an 11-digit phone number starting with 01."),
});

export const profilePasswordSchema = z
  .object({
    current_password: z.string().min(1, "Please enter your current password."),
    password: z.string().min(12, "Password must be at least 12 characters long."),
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

export type LoginFormValues = z.infer<typeof loginSchema>;
export type LoginOtpFormValues = z.infer<typeof loginOtpSchema>;
export type ProfileFormValues = z.infer<typeof profileSchema>;
export type ProfilePasswordFormValues = z.infer<typeof profilePasswordSchema>;
export type ResetRequestFormValues = z.infer<typeof resetRequestSchema>;
export type ResetPasswordFormValues = z.infer<typeof resetPasswordSchema>;
