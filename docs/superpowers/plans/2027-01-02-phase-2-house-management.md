# Phase 2 House Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Complete the independent House management UI and routes around the existing Phase 2 APIs.

**Architecture:** Keep the existing list API and reusable House form/panel components; add thin App Router pages for create, edit, and details so URL, loading, authentication, and redirect behavior stay independently testable.

**Tech Stack:** Next.js 16 App Router, React 19, TypeScript, Laravel 13 APIs, Playwright.

**Spec:** User request: Phase 2 — House Management Refactoring.

## Global Constraints

- Routes: `/admin/houses`, `/admin/houses/create`, `/admin/houses/{id}/edit`, `/admin/houses/{id}`.
- Reuse existing validated House APIs; do not add duplicate client-side business rules.
- Only super-admins may access the module.
- Keep 13px base typography and the existing orange/zinc design system.
- Archive is controlled archival, not permanent delete.

### Task 1: Add independent House pages

**Files:**
- Create: `frontend/src/app/admin/houses/create/page.tsx`
- Create: `frontend/src/app/admin/houses/[id]/edit/page.tsx`
- Create: `frontend/src/app/admin/houses/[id]/page.tsx`
- Test: `frontend/e2e/admin-houses.spec.ts`

**Interfaces:**
- Create page calls `HouseForm` and redirects to the created House details route.
- Edit page loads `getHouse(id)`, calls `HouseForm`, and redirects back to the details route.
- Details page loads `getHouse(id)`, renders Overview/Members/Roles/Activity tabs, and includes status/archive actions.

