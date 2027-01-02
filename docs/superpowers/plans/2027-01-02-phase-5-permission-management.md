# Phase 5 Permission Management Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Build a centralized dynamic permission catalog with module grouping, immutable keys, usage tracking, and lifecycle protection.

**Architecture:** Extend Spatie `permissions` rows with catalog metadata and an active flag. Keep permission keys immutable after creation, block deletions with role/direct-member usage, clear Spatie permission cache after mutations, and add independent Next.js catalog pages.

**Tech Stack:** Laravel 13, Spatie Permission, PostgreSQL/SQLite, Next.js 16, React 19, TypeScript, Playwright.

**Spec:** User request: Phase 5 — Permission Management.

## Global Constraints

- Permission key is immutable after creation.
- Permission keys are globally unique per web guard.
- A permission linked to a role or direct member grant cannot be deleted.
- Catalog permissions and subscription feature access remain separate.
- Permission CRUD is super-admin-only.
- Permission mutations clear the Spatie permission cache.
