# Rem-Based Typography Design

## Intent

Use scalable CSS units for typography across the frontend while keeping the current visual sizing. The user approved preserving the existing 13px root font size and setting the OrangeFlow wordmark to `1.125rem`.

## Goals

- Convert explicit pixel font-size values in frontend CSS and Tailwind arbitrary text-size utilities to equivalent `rem` values, calculated against the existing 13px root.
- Set the brand wordmark font size to exactly `1.125rem`.
- Preserve rendered font sizes at the current default root size.

## Non-goals and constraints

- Do not change the 13px root/body typography baseline.
- Keep the `html` root declaration at `13px`; express the equivalent body font size as `1rem`.
- Do not change Tailwind spacing utilities such as `px-4`: `px-` means horizontal padding, and Tailwind spacing utilities are already rem-based.
- Do not change layout dimensions, spacing, colors, or component behavior.
- Keep the current Tailwind CSS v4 setup and use utilities close to the markup.

## Approaches

1. Replace each explicit pixel font size with its equivalent `rem` value using the existing 13px root. This preserves the current visual sizes and is recommended.
2. Replace the custom sizes with Tailwind's default text utilities. These use Tailwind's standard type scale and 16px assumptions, so several sizes would change under the current 13px root; this does not meet the visual-preservation goal.

## Design

Retain `html { font-size: 13px; }` as the root reference and set the body baseline to `1rem`. Convert other font-size declarations/utilities (for example, 13px becomes `1rem` and 20px becomes `1.5385rem`, rounded to four decimal places), leaving line-height, spacing, and geometry untouched. Set the OrangeFlow wordmark to `1.125rem`; convert the icon-mark's text size to its equivalent rem while retaining its visual size.

## Verification

- Audit frontend source for remaining pixel-valued `font-size` CSS and `text-[...px]` utilities.
- Confirm root font size remains 13px and logo wordmark is `1.125rem`.
- Run frontend lint and production build.
