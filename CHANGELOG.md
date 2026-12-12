# Changelog

All notable changes to `capell-app/publishing-studio` will be documented in this file.

## Unreleased

- The "Show Publishing Studio user details" switch is removed. While workspaces and approvals are on, user records always show the workspace and approval summaries and the Publishing Studio relation managers. A site that had switched the panel off will see it after upgrading; a settings migration deletes the stored value.
- The workspace switcher moves from the admin header into the Tools menu: Published site and each open, in-review or approved workspace are rows there, with Manage workspaces for users who may create them. The header keeps only Preview site, Search, Tools and the user menu. Sites can switch the rows off under Admin settings → Admin header ("Published site"). Requires `capell-app/admin` 1.0.92 or later.

### 2026-06-05

#### Changed

- Declared the real package settings class, settings migration, and full package-owned storage table set in `capell.json` so Diagnostics and marketplace metadata match the installed surfaces.
- Moved the load-test draftable fixture into production autoload under `src/Support/LoadTesting`, keeping the advertised `load-testing` capability reachable outside the test suite.

### 2026-06-03

#### Changed

- Rewrote the marketplace summary, package description, and `composer.json` description to lead with the review-first value proposition rather than a flat feature list.
- Expanded `marketplace.screenshots` from a single extension card to the desktop and mobile heroes plus the editorial timeline, draft workspace, review/approval, preview-link, scheduled-publishing, and stale-draft workflow captures.

#### Fixed

- Replaced the stubbed `PublishingStudioHealthCheck` (which asserted nothing despite being declared a `critical` health check) with a real probe. It now verifies the workflow, revision, and scheduler storage tables exist and that at least one publish-readiness check is configured and resolvable, so a silent no-op publish-gating install is surfaced by Diagnostics. Added pass and fail coverage.

### Earlier

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
