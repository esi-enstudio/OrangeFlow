# Phase 6 Security and Quality Assurance Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Harden the complete management system with centralized effective access, complete audit history, tenant/security tests, cache verification, API documentation, and production readiness checks.

**Architecture:** Keep existing middleware and Spatie Teams. Add a focused effective-access service, extend audit context, add a super-admin audit API/UI, then add feature tests for cross-House isolation, inactive House/member access, subscription-feature AND permission behavior, cache invalidation, and removed membership.

**Tech Stack:** Laravel 13, PHP 8.5, Spatie Permission Teams, Next.js 16, React 19, TypeScript, Playwright.

**Spec:** `docs/superpowers/specs/2027-01-02-phase-6-security-hardening-design.md`

## Global Constraints

- Backend is the authorization source of truth.
- Super-admin-only administration remains protected by authentication and role middleware.
- House-local roles/direct permissions are team-scoped.
- Effective access uses role/direct allow-union plus subscription feature AND semantics.
- Removed membership removes role/direct access.
- Role or permission changes clear package cache.
- Audit records contain actor, timestamp, action, target, House context, and old/new values.

## Review Focus

- User in House A cannot read House B data.
- House A role cannot be assigned to House B.
- Inactive House denies protected resources.
- Disabled subscription feature denies access even with a granted permission.
- Permission cache refresh removes stale effective access.
- Removed member loses both role and direct House access.
- Direct and role permissions combine by allow-union.
