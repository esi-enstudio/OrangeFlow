# Phase 4 Role Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Provide independent House-scoped role CRUD, permission assignment, member overview, search/filter, and audit history.

**Architecture:** Extend Spatie roles with an optional description, add dedicated `/api/admin/roles` endpoints alongside existing House routes, and add independent Next.js list/create/edit/details pages. Permission names are grouped in the UI by module prefix before the dot.

**Tech Stack:** Laravel 13, Spatie Permission, Next.js 16, React 19, TypeScript, Playwright.

**Spec:** User request: Phase 4 — Role Management.

## Global Constraints

- Roles belong to exactly one House.
- Duplicate role names are forbidden within one House and allowed across Houses.
- Default `member` role cannot be renamed or deleted.
- Roles assigned to members cannot be deleted.
- Permission changes update effective member access through Spatie team context.
- Role CRUD and permission changes are super-admin-only and audited.
