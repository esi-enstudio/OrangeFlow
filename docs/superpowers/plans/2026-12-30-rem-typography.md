# Rem-Based Typography Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans or superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Convert explicit frontend font sizes to rem units while preserving the current visual scale and setting the OrangeFlow wordmark to `1.125rem`.

**Architecture:** Keep the HTML root at 13px as the rem reference. Change only CSS font-size declarations and Tailwind arbitrary text-size utilities across the frontend, converting each pixel value using `px / 13`; leave Tailwind spacing, layout, and line-height utilities unchanged.

**Tech Stack:** Next.js 16, React 19, Tailwind CSS 4.3.3, TypeScript.

**Spec:** `docs/superpowers/specs/2026-12-30-rem-typography-design.md`

## Global Constraints

- Do not change the 13px root/body typography baseline.
- Keep the `html` root declaration at `13px`; express the equivalent body font size as `1rem`.
- Do not change Tailwind spacing utilities such as `px-4`: `px-` means horizontal padding, and Tailwind spacing utilities are already rem-based.
- Do not change layout dimensions, spacing, colors, or component behavior.
- Keep the current Tailwind CSS v4 setup and use utilities close to the markup.

## Review Focus

- Root-relative rem conversion must preserve the existing computed sizes; verify the root is 13px and the converted values follow `pixel size / 13`.
- The brand wordmark must be exactly `1.125rem`; verify the wordmark selector's class and rendered computed font size.
- Existing `px-*` padding and arbitrary pixel-valued non-typography dimensions must remain untouched; compare the relevant class occurrences before and after.
- Tailwind must emit the arbitrary rem font-size utilities; run the production build.
- All pages, including password reset variants, must be covered; audit all source files under `frontend/src`.

---

### Task 1: Convert frontend typography to rem

**Files:**
- Modify: `frontend/src/app/globals.css`
- Modify: `frontend/src/components/logo.tsx`
- Modify: `frontend/src/app/login/page.tsx`
- Modify: `frontend/src/app/password-reset/page.tsx`
- Modify: `frontend/src/app/logout/page.tsx`
- Modify: `frontend/src/app/dashboard/page.tsx`

**Interfaces:**
- No API changes. Preserve existing font sizes with `rem = px / 13`, rounded to four decimal places.
- Set the OrangeFlow wordmark to `1.125rem`; retain the existing 13px root reference.

- [x] **Step 1: Convert CSS typography declarations**: keep `html` at `13px`, set `body` to `1rem`, and change no line-height or other styles.
- [x] **Step 2: Convert Tailwind text-size classes** in the listed components from `text-[Npx]` to `text-[N/13 rem]`, rounded to four decimals; set the wordmark to `text-[1.125rem]`.
- [x] **Step 3: Audit all `frontend/src` sources** to confirm no pixel-valued font-size declarations or arbitrary text-size utilities remain, the root is still 13px, and no spacing/dimension utilities changed.
- [x] **Step 4: Run `cd frontend && npm run lint && npm run build`** and confirm both commands pass.
