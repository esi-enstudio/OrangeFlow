# Phase 3 Member Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Provide independent member list, member detail, house assignment, and House-scoped access management.

**Architecture:** Keep global user accounts separate from House memberships. Extend the existing super-admin APIs with paginated member aggregation and member detail payloads; reuse `house_user`, Spatie teams, direct permissions, and `ActivityLog` for audit history.

**Tech Stack:** Laravel 13, Spatie Permission Teams, Next.js 16, React 19, TypeScript, Playwright.

**Spec:** User request: Phase 3 — Member Management.

## Global Constraints

- User accounts and House memberships are separate.
- A user cannot be duplicate-member of the same House.
- Roles are House-scoped and at least one role remains mandatory.
- Removing membership removes House role/direct-permission access.
- Global user deletion is separate from membership removal.
- Member access and membership mutations are super-admin-only and audited.

## Review Focus

- Duplicate assignment must remain idempotent and must not duplicate pivots.
- Cross-House role/permission IDs must be rejected.
- Inactive House or inactive account must be reflected as inactive membership status.
- Role-removal validation must not permit zero roles.
- Member removal must clear House roles/direct permissions only, preserving the global account.
