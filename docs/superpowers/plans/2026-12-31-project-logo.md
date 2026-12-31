# Project Logo Settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Allow super admins to upload a workspace-wide logo from Settings, enforce a 500 KB limit, and store a centered 150×150 WebP crop.

**Architecture:** Reuse the public storage disk and share image decoding/cropping/encoding between avatar and project-logo services. Expose a public branding read endpoint and super-admin-only upload endpoint; a frontend provider supplies the configured logo to the shared Logo component and Settings upload control.

**Tech Stack:** Laravel 13, PHP GD/EXIF, Laravel feature tests, Next.js 16, React 19, TypeScript, Node test runner.

**Spec:** [2026-12-31-project-logo-design.md](../specs/2026-12-31-project-logo-design.md)

## Global Constraints

- Maximum input upload size: 500 KB.
- Store project logo output as a centered square 150×150 WebP image.
- Accept JPEG, PNG, and WebP input.
- Only super admins may change the workspace-wide logo.
- Use the existing public storage disk; do not add a settings database table.
- Keep the existing OrangeFlow wordmark and built-in mark as fallback when no logo exists.

## Review Focus

- A 501 KB image must not be accepted; pin this in `test_project_logo_upload_rejects_files_over_500_kb`.
- A non-square valid image must produce an exact 150×150 WebP; pin this in `test_super_admin_can_upload_a_150_by_150_webp_logo`.
- A guest or non-super-admin must not replace the global logo; pin this in guest and regular-user authorization tests.
- No configured logo must return `logo_url: null` and render the existing mark; pin the API fallback and frontend provider/parser tests.
- An image that cannot be decoded must return a validation error and leave any existing logo intact; pin this in `test_invalid_image_does_not_replace_existing_logo`.
- A storage write failure must be reported as a storage error, not an image-validation error; pin this in `test_storage_failure_is_reported_as_a_storage_error`.

---

### Task 1: Shared image processing and project-logo API

**Files:**
- Create: `backend/app/Services/SquareImageProcessor.php`
- Create: `backend/app/Services/ProjectLogoService.php`
- Create: `backend/app/Exceptions/ProjectLogoProcessingException.php`
- Create: `backend/app/Exceptions/ProjectLogoStorageException.php`
- Create: `backend/app/Http/Controllers/ProjectLogoController.php`
- Create: `backend/app/Http/Requests/UpdateProjectLogoRequest.php`
- Modify: `backend/app/Services/AvatarService.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/ProjectLogoTest.php`
- Test: `backend/tests/Feature/AvatarTest.php`

**Interfaces:**
- `SquareImageProcessor::toWebp(UploadedFile $file, int $maxDimension, bool $exactDimensions = false): string` returns encoded WebP bytes; preserve avatar output behavior when `exactDimensions` is false and produce exact target dimensions when true.
- `ProjectLogoService::logoUrl(): ?string` returns the public URL of `project/logo.webp`, or `null` when it does not exist.
- `ProjectLogoService::store(UploadedFile $file): string` writes the exact 150×150 logo to `project/logo.webp` and returns its versioned public URL.
- `POST /api/admin/project-logo` accepts multipart `logo`; `GET /api/branding` returns `{ "logo_url": string | null }`.

- [ ] **Step 1: Write failing Laravel feature tests** for public no-logo response, guest and regular-user rejection, successful super-admin upload with exact 150×150 WebP output, 500 KB accepted / 501 KB rejected, unsupported and undecodable images, invalid replacement leaving the existing logo untouched, and storage failure returning an explicit server error.
- [ ] **Step 2: Run `docker compose exec -T app php artisan test tests/Feature/ProjectLogoTest.php`** and confirm the new tests fail because the endpoint/service do not exist.
- [ ] **Step 3: Implement the request, service, controller, and routes.** Share image decoding, EXIF orientation, center crop, and WebP encoding with `AvatarService`, preserving its 512×512 max behavior and existing validation.
- [ ] **Step 4: Run `docker compose exec -T app php artisan test tests/Feature/ProjectLogoTest.php tests/Feature/AvatarTest.php`** and confirm all project-logo and avatar regression tests pass.

### Task 2: Settings upload control and shared logo display

**Files:**
- Create: `frontend/src/lib/project-branding-data.ts`
- Create: `frontend/src/lib/project-branding.ts`
- Create: `frontend/src/components/project-branding-provider.tsx`
- Create: `frontend/tests/project-branding.test.mjs`
- Modify: `frontend/src/components/logo.tsx`
- Modify: `frontend/src/app/layout.tsx`
- Modify: `frontend/src/app/settings/page.tsx`

**Interfaces:**
- `ProjectBranding` is `{ logoUrl: string | null }`.
- `getProjectBranding(): Promise<ProjectBranding>` reads the public branding endpoint.
- `uploadProjectLogo(file: File): Promise<ProjectBranding>` sends multipart `logo` with the CSRF token and parses the response.
- `useProjectBranding()` exposes `{ logoUrl, loadError, setLogoUrl }`; the provider initializes from the read endpoint and Settings applies the successful upload response through `setLogoUrl`.
- `parseProjectBranding(value: unknown): ProjectBranding` validates `logo_url` as null or a non-empty string and throws for malformed responses.

- [ ] **Step 1: Write failing Node tests** for parsing a configured logo URL, parsing the no-logo fallback, and rejecting malformed response shapes.
- [ ] **Step 2: Run `cd frontend && node --test tests/project-branding.test.mjs`** and confirm the parser tests fail because the module does not exist.
- [ ] **Step 3: Implement the parser, API functions, provider, shared Logo update, and super-admin Settings upload control.** The control must preview the selected image, reject files over 500 KB before sending, show upload progress/errors, and update the sidebar and other shared logo displays after success.
- [ ] **Step 4: Run `cd frontend && node --test tests/project-branding.test.mjs`, `npm run lint`, and `npx tsc --noEmit`**; confirm all checks pass and verify that the existing Settings changes remain intact.

### Task 3: End-to-end verification

**Files:**
- Verify: `backend/tests/Feature/ProjectLogoTest.php`
- Verify: `backend/tests/Feature/AvatarTest.php`
- Verify: `frontend/src/app/settings/page.tsx`
- Verify: `frontend/src/components/logo.tsx`

- [ ] **Step 1: Run the focused backend and frontend test commands from Tasks 1 and 2.**
- [ ] **Step 2: Run `cd frontend && npm run build`** and confirm the production build succeeds.
- [ ] **Step 3: Review the final diff** to confirm only this feature and its design/plan documents are included; do not commit or push.
