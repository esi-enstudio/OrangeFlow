# Project logo settings

## Intent and scope

Let a super admin configure one workspace-wide project logo from Settings. Enforce
the 500 KB upload limit and crop/resize accepted images to exactly 150×150 pixels
before storing them. Keep the existing OrangeFlow wordmark and use the uploaded
image in place of its current “OF” mark throughout the app.

## Constraints and calls

- Use the existing public storage disk and image-processing conventions; avoid a
  database settings table for this single replaceable asset.
- Accept JPEG, PNG, and WebP, validate the size on the backend, center-crop to a
  square, and encode to 150×150 WebP.
- Only super admins can replace the logo. The configured logo is publicly
  readable because it is app branding.
- Preserve the current built-in mark when no custom image has been uploaded.
- Surface upload and storage errors in Settings; do not silently report success.

## Approaches

- **Existing public storage (selected):** store one replaceable project logo and
  expose its current URL through a public branding endpoint. No schema migration.
- **Database setting record:** store the logo path in a settings table. This adds
  schema and migration work for a single global asset without a present need.

## Implementation outline

Add authenticated upload and public read endpoints, process and store the image
server-side, add a Settings upload control with a local preview and explicit
status/errors, and make the shared logo display use the configured image when
available. Add focused backend and frontend tests for size validation, exact
output dimensions, access control, and fallback behavior.
