# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- The page scrollbar starts below the header instead of leaving an empty strip next to it.
- On narrow screens the README link on the package page is on its own line, aligned to the left.

## [0.15.0] - 2027-01-01

### Changed

- The View and Restart actions in the admin Jobs list are icon buttons, like those in the admin Sources list.
- The REST API block on the landing page shows request examples and, when the API documentation is public, a link to it.
- The README link on the package page is in the top card, next to the source, and is shown only when the package has a README.
- Scrollbars are thin, rounded and follow the color theme.

### Fixed

- `storage:archives:cleanup-dev --delete` no longer deletes archives of hidden dev versions, archives stored under a recorded path, or files younger than 24 hours. The `kept_current` counter in its output is now `kept`.
- Dialogs no longer show up to three nested scrollbars: the page behind an open dialog does not scroll, and a tall dialog fits the screen.

## [0.14.0] - 2026-12-31

### Added

- Administrators can re-sync one source from the admin source list, or every active source of an organization from its admin page. Versions from branches that no longer exist upstream are removed together with their archives.
- A new admin Storage page checks the archive storage for files that no package version uses, such as those of deleted versions, packages and organizations, and deletes them after confirmation. Deletion cannot be undone: do not use it if the database was restored from an older backup or if another installation uses the same storage.

## [0.13.1] - 2026-12-30

### Changed

- The interface uses the Inter font, which also covers Cyrillic text. Page titles, package and source names, statistics and README headings are smaller, and the smallest labels are larger.

### Security

- Updated `egulias/email-validator`, `league/commonmark`, `nette/php-generator` and `nette/utils` to versions that fix newly published security advisories.

## [0.13.0] - 2026-12-26

### Added

- When you remove an owner from an organization or make them a member, the dialog lists the registry tokens they issued and can revoke them. Revocation is off by default, and tokens you do not revoke keep working. Removing a member through the REST API does not revoke tokens.
- The registry token list shows who issued each token.
- The Sources page warns organization owners about webhooks that Packio could not remove when it deleted their sources, so they can be deleted at the provider. The warning covers the last 30 days.

### Changed

- Any organization owner can revoke any registry token of the organization, also through the REST API. Before, only the owner who issued a token could revoke it. Regeneration is still limited to the issuer.
- When the provider is temporarily unavailable, deleting a source retries the webhook removal and can take up to about 13 minutes; deleting its organization waits for it. A refusal from the provider is not retried. GitHub can answer requests over its rate limit with 403 or 429; only 403 counts as a refusal.
- A repository cannot be added again while its source is still being deleted. The REST API answers 422. An import from the Sources page is retried in the background a few times and fails if the deletion takes longer.
- A source that is being deleted cannot be archived, restored or activated. Before, this silently canceled the deletion. The REST API answers 422.

### Fixed

- A sync that overlaps the deletion of its source no longer leaves packages or releases behind.
- Deleting the last provider authorization that uses a connected OAuth account now also deletes the account and its stored tokens.

## [0.12.1] - 2026-12-25

### Fixed

- Deleting an organization now also deletes its provider authorizations, self-hosted provider instances and stored OAuth tokens. Before, they stayed in the database and the tokens were still refreshed. OAuth accounts used by another organization are kept. A migration removes what earlier deletions left behind.

### Security

- Updated `cycle/database` to 2.24.2, which fixes [GHSA-pp9g-prmg-x6c5](https://github.com/cycle/database/security/advisories/GHSA-pp9g-prmg-x6c5) and [GHSA-j4xr-cvcj-3vcf](https://github.com/cycle/database/security/advisories/GHSA-j4xr-cvcj-3vcf).

## [0.12.0] - 2026-12-23

### Added

- Old webhook delivery events and rate limit files are now cleaned up automatically. `WEBHOOK_EVENTS_RETENTION_DAYS` (default 30) sets how long events are kept.
- The `schedule:list`, `schedule:run` and `schedule:work` commands. Installations without Docker can run all periodic tasks from one cron line, see `docs/commands.md`.

### Changed

- Admin settings are saved as soon as you change them, and a toast shows the result. The `Save settings` button is gone.
- On screens narrower than 1280px, the admin settings page shows the version, runtime summary and registry identity cards above the settings form.
- One `scheduler` process replaces the `maintenance`, `email-verification-cleanup`, `password-reset-cleanup` and `source-oauth-refresh` processes. Update any monitoring that refers to them by name.
- Periodic tasks no longer run right after the start: an interval task first runs one interval (an hour by default) after the first start of this version, or after the scheduler state is lost.
- `deploy/compose.yaml` adds the `scheduler-state` volume and mounts `rate-limits` in `workers`. Use the new file when updating.
- Webhook delivery events older than 30 days are deleted within a day after updating. To keep more, set `WEBHOOK_EVENTS_RETENTION_DAYS` before updating.
- Source OAuth refresh runs daily at 03:47 UTC unless `SOURCE_OAUTH_REFRESH_INTERVAL_SECONDS` is set.

### Removed

- `WORKER_CLEANUP_INTERVAL_SECONDS`. Use `MAINTENANCE_INTERVAL_SECONDS`.

### Security

- `league/commonmark` is updated to 2.11.1, which fixes GHSA-3jp3-hwvj-8g9p: a small Markdown document could exhaust the PHP memory limit.
- Twig is updated to 3.32.1, which fixes four advisories: two sandbox bypasses (CVE-2026-156287, CVE-2026-156288) and two autoescaping issues in embeds and macros (CVE-2026-156285, CVE-2026-156286). Packio does not use the Twig sandbox, and its templates use neither embeds nor macros.

## [0.11.0] - 2026-12-20

### Added

- The admin Dashboard shows an alert when a newer Packio release is out, and the Settings page has a Version card with the installed and latest versions. Packio asks the GitHub API for the latest release once an hour. GitHub sees the server IP address and the User-Agent `Packio`, nothing else. Turn it off with `UPDATE_CHECK_ENABLED=false` or the `system.update_check` runtime setting; see [ENV.md](ENV.md#update-check).
- The `update:check` command refreshes the latest release version. Installations without Docker can run it from cron, see `docs/commands.md`.

### Changed

- The Docker `worker-cleanup` process is now called `maintenance`, and it also runs the update check. Update any monitoring that refers to it by name. The loop interval is set by `MAINTENANCE_INTERVAL_SECONDS` (default 3600).

### Deprecated

- `WORKER_CLEANUP_INTERVAL_SECONDS` is replaced by `MAINTENANCE_INTERVAL_SECONDS`. The old variable still works, but the process logs a warning.

## [0.10.3] - 2026-12-19

### Changed

- Boolean environment variables now treat `yes` and `on` (case-insensitive) as `true`; they used to be `false`. Check variables set to these values before upgrading.
- Text environment variables are read literally: `null`, `empty`, `true` and `false` are no longer converted. Leave a variable empty instead of setting it to `null` or `empty`.

### Fixed

- Text environment variables that look like numbers, such as an all-digit database password or OAuth client ID, are no longer converted to numbers.
- Comma-separated environment variables may contain spaces around items and empty items, for example `CORS_ALLOWED_ORIGINS=https://a.example, https://b.example`.

## [0.10.2] - 2026-12-17

### Changed

- The RoadRunner HTTP worker and runtime resets now come from the `sirix/mezzio-roadrunner` package instead of in-house code. Behaviour is unchanged, except that the plain-text 400 and 500 worker responses are now built with the PSR-17 response factory.

### Security

- The Docker images run PHP 8.5.14 instead of 8.5.13, which includes the upstream security fixes released on 2026-12-17.
- Updated `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `cuyz/valinor`, `nette/php-generator`, `symfony/mailer` and `symfony/mime` to versions that fix newly published security advisories.

## [0.10.1] - 2026-12-15

### Fixed

- API endpoints that take a request body now check permissions before validating the body, so a caller without access gets 403 instead of a validation error, as on the web routes.

### Security

- roadrunner/http is updated to 4.2.2, which fixes a security advisory (GHSA-hfxg-98wf-3h5c): request header names with underscores could override proxy-set headers in PSR-7 server params.

## [0.10.0] - 2026-12-13

### Added

- `GET /health` and `GET /api/v1/health` now report the running Packio version in `version`.
- Gitea support: gitea.com as a source and sign-in provider, self-hosted Gitea instances added by organizations, and webhook updates for both.

### Security

- laminas-stratigility is updated to 4.4.1, which fixes a security advisory (GHSA-rjfp-5fv9-wjp4) about bypassing path-segregated middleware with percent-encoded request paths when FastRouteRouter is used. Packio uses a different router.

## [0.9.3] - 2026-12-10

### Security

- Composer is updated to 2.11.4, which fixes a security advisory (PKSA-t92s-1vck-jm9n) allowing code execution via script commands in untrusted projects. Packio uses Composer as a library to resolve package metadata and does not run script commands from untrusted projects.

### Fixed

- Admin jobs show System in the Organization column and on the job page for jobs that belong to no organization, such as sign-in emails and sign-in IP geolocation. Before, they showed the internal scope id `system:identity`.

### Changed

- The Admin link in the header is a bold button in the same neutral colors as the Site link in the admin header, so it stands out from the other sections.

## [0.9.2] - 2026-12-09

### Removed

- `SENTRY_RELEASE` is removed. The Sentry release is always the version the image was built from (`data/build/release.json`); a value left in `.env` is ignored.
- The source details page no longer links to Manage provider access. Provider access is managed on the sources list.

### Fixed

- The landing page and the README list self-hosted Forgejo among the source providers, and the generic Git provider is described as HTTPS only.
- Rotating a webhook secret deletes the webhook at the provider and registers it again with the new secret, for providers with automatic registration (web and REST API). Before, the provider kept signing deliveries with the old secret and they were rejected.
- The Register webhook button replaces an existing webhook at the provider with one that uses the current secret, and is also shown when the webhook is registered. Before, it reported an existing webhook as registered even when its secret was out of date. The REST `webhook/register` endpoint is unchanged.

## [0.9.1] - 2026-12-08

### Changed

- Third-party notices for the RoadRunner Go modules and Swagger UI are generated; checksums and archive links are removed, license texts are kept.
- RoadRunner is updated from 2025.1.15 to 3.3.2. Its JSON logs use `time` (RFC 3339) instead of `ts` and uppercase levels such as `INFO`; maintenance service logs have `logger: "service"` and the service name in a separate `service` field.
- Swagger UI is updated to 5.36.0.
- The OpenAPI document is generated in swagger-php hybrid mode: same content, different key order in some objects.
- Composer and npm dependencies, PHP tools, pinned GitHub Actions and runtime versions are updated.
- The images are based on Debian 13 (trixie) instead of Debian 12.

## [0.9.0] - 2026-12-07

### Changed

- Branches with numeric names are published as `X.Y.x-dev`, and stable versions come only from tags.
- Source sync removes versions of deleted branches together with their dist archives; versions of deleted tags are kept.

### Fixed

- Source sync updates the stored default branch when the repository default branch changes; it is left as is when the remote does not report `HEAD`.

## [0.8.0] - 2026-12-03

### Added

- Optional IP geolocation for sign-in history via ip-geo.info, shown on hover over the IP address. Off by default (`IP_GEO_ENABLED`), with an admin runtime override and an optional API key (`IP_GEO_API_KEY`).

## [0.7.3] - 2026-11-29

### Changed

- Webhook deliveries on the source page are a compact table with expandable rows.
- Organization settings are a single column with an instance dialog and row menu, organization deletion in a dialog and a read-only view for members.
- The members page is a single column, and an invitation link is created and copied in place.
- The Composer setup and registry tokens pages use the same narrower column as the organization pages.

### Fixed

- Flash messages are as wide as the page content.

## [0.7.2] - 2026-11-29

The same application as 0.7.1. The 0.7.1 tag has no published images: its release check failed on a test that was not updated for the new Add source dialog.

## [0.7.1] - 2026-11-29

### Changed

- The Composer setup page is a compact three-step guide (authentication for local development or CI, repository, install) with a collapsible Public repository block; copy buttons show Copied or Copy failed.
- The registry tokens page is redesigned: one list with masked token, created and last-used dates, a Create registry token form, a Composer setup link, a result block with the new token and Copy token (the new token is no longer shown in a success message) and a confirmation before revoking; Revoke is offered only for tokens you issued.
- The package catalog is compact, with an always-visible search, a Filters panel and applied-filter chips.
- The package page shows a summary with the `composer require` command, expandable version rows with confirmed hide/restore, and a collapsible Source details block.
- The profile page is redesigned: on wide screens the account card with sign-in methods and sign-in history form the wider left column and API tokens the right one, so growing the token list does not move the history, and the header shows "Personal account".
- API token expiration offers 1 month, 3 months, 6 months and 1 year presets, a custom date, or an explicit "No expiration".
- A new API token is shown once, with a Copy token button.
- The password form opens inline in the Password row of Sign-in methods.
- Disconnecting a connected OAuth account asks for confirmation, and the last sign-in method cannot be disconnected.
- Sign-in history shows the five latest sign-ins with a Show all button, with the browser time zone labelled.
- The Sources list is compact, with an always-visible search, a Filters panel, applied-filter chips and separate source state and sync result; the source page shows a summary with Re-sync, settings and webhook side by side, an Activity card with webhook deliveries and audit log tabs, and confirmed source actions.
- Manage provider access on a source page opens the access dialog for that source's provider and returns to the source.
- The Add source and Manage provider access dialogs are a single compact column with a Provider select, an access status line and a footer that stays visible; repositories load with a retry on error, a repository URL can be entered manually, and rarely used options sit under Advanced settings.
- Saved provider access is listed compactly with a collapsible Add provider access form; access added from the Add source dialog returns to it.

### Fixed

- An API token expiration chosen on the profile page is now saved in the browser's time zone, instead of possibly shifting by the server's offset.
- Re-sync is not offered again while a sync of the source is queued or running, and the source page refreshes its status until the sync finishes.
- A failed provider access save shows the error in the form and keeps the entered values, and a partly failed source connection keeps the failed repositories selected for a retry.
- The Sources dialogs keep keyboard focus inside while open and return it to the button that opened them, and pagination buttons have accessible labels.

## [0.7.0] - 2026-11-26

### Added

- Self-hosted Forgejo as a source provider: organizations add their own Forgejo instances and connect them with OAuth (PKCE) or an access token, with webhooks for automatic sync.

### Security

- Twig is updated to 3.31.1, which fixes several sandbox bypass advisories. Packio does not use the Twig sandbox.
- Symfony Mailer is updated to 8.1.12, which fixes two STARTTLS man-in-the-middle advisories (CVE-2026-133751, CVE-2026-133755) affecting SMTP delivery.

### Fixed

- Switching providers in the Add source dialog no longer changes visibility from Private to Public, and a warning appears when a private repository is about to be connected as Public.
- Clicking Edit on a self-hosted instance and the password link on the profile page no longer scroll the target under the sticky header.
- The app and admin headers are more compact: about 67px tall on desktop instead of 95px.

## [0.6.0] - 2026-11-23

### Added

- The profile page shows your 20 most recent successful sign-ins: time, method, IP address and browser.
- The admin user page shows the user's sign-in methods (password and connected OAuth accounts) and their sign-in history. The admin users list has a "Last sign-in" column.
- Sign-in history is kept for `SIGN_IN_HISTORY_RETENTION_DAYS` days (90 by default). The new `sign-in-history:prune` command deletes older entries, and `worker-cleanup` runs it in its loop.
- Optional privacy policy and terms pages from Markdown files (`PRIVACY_POLICY_PATH`, `TERMS_OF_SERVICE_PATH`), linked in the footer and on sign-up.

### Security

- The session gets a new ID when a user logs in, which protects against session fixation.

### Changed

- Outbound HTTPS requests (Git and OAuth providers, webhooks, dist downloads, S3-compatible storage) now require TLS 1.2 or newer. Self-hosted services that still use TLS 1.0 or 1.1 stop working.
- PHP and JavaScript dependencies are updated, including Guzzle 8 and Symfony Mailer 8.
- The scroll-to-top button is now a small pill centred at the top of the page instead of a button in the bottom-right corner.

### Fixed

- The password icon in the sign-in methods block of the profile page now matches the size and colour of the OAuth provider icons.

## [0.5.1] - 2026-11-19

### Security

- The Docker images run PHP 8.5.13 instead of 8.5.11. PHP 8.5.13 fixes security issues in the engine, sessions, dates, DOM, Phar, HTTPS stream wrappers and the URI extension.

## [0.5.0] - 2026-11-18

### Added

- The admin jobs page has a "Refresh" button that reloads the jobs, counts and queue health with the current filters.
- The admin dashboard shows queue health, failed syncs and recent audit events.
- The admin organizations page has a search field.

### Changed

- The admin Users and Organizations pages look like the other admin sections: a section heading without a card, and badges for statuses and roles. Organizations are listed in a table.
- The admin Sources table is compact: the source URL stays on one line, there are fewer columns, and the actions are icon buttons.
- Table headers are no longer uppercase across the app.
- The admin detail and settings cards follow the admin style, and the side cards on the settings page no longer stretch to the height of the main column.
- The admin jobs page shows one "Queue health" card instead of "Queue progress" and "System auth mail", which repeated the status counts. It shows retrying, stuck and oldest ready age for the whole queue and pending, failed and oldest ready age for auth mail, and highlights stuck jobs, failed auth mail and a ready age above five minutes. The status counts are in a "Statuses" card that says whether the page filters apply.
- Source URLs in package and source cards and tables stay on one line and end with an ellipsis when they do not fit, instead of breaking mid-word. The full URL is shown on hover.
- The admin Users and Organizations pages show pagination above and below the list with a page size selector, like the other admin lists. Admin lists hide pagination when they have no records.

## [0.4.0] - 2026-11-17

### Added

- The version in the footer links to GitHub: the commit hash to its commit, and the version of a tagged build to its release.

### Changed

- Package cards in the package list have an "Open details" button that opens the package, as the table view does. The source name on the card links to the source; the "Open source" button is removed.
- `sirix/mezzio-radixrouter` is updated to 4.0.0. A `HEAD` request to a `GET` route now reaches middleware and handlers as `GET`, and the response body is emptied afterwards. After updating, run `composer refresh-route-cache`.

## [0.3.2] - 2026-11-16

### Changed

- Local development runs on RoadRunner, like production. In `compose.yaml` one `workers` service replaces `worker` and the four maintenance services; run `docker compose up -d --build --remove-orphans` once to remove the old containers.

### Removed

- `compose.prod.yaml` and `.env.prod.example`. A source build now runs with the `deploy/` files, see "Production from a source build" in `docs/docker.md`. To keep the volumes of an existing `compose.prod.yaml` installation, move its settings to `deploy/.env`, add `PACKIO_DOMAIN`, `COMPOSE_PROJECT_NAME=packio-prod` and `compose.ssr.yaml` in `COMPOSE_FILE`, and tag your images as `ghcr.io/packio-php/packio`, `packio-worker` and `packio-ssr`.
- The FrankenPHP development runtime: `compose.roadrunner.yaml`, `public/index-worker.php`, the FrankenPHP, standalone worker and SSR Dockerfiles, and the `SERVER_NAME` setting.
- `third-party-sources.json`, from the repository and the images. `THIRD_PARTY_NOTICES.md` now says where the upstream sources are.

## [0.3.1] - 2026-11-15

### Changed

- Self-hosting guide: the local trial comes first and can be followed on its own, with the full download command, the expected result and the steps after registration. It also states the download sizes of the images and explains how to run a trial on a machine that already runs Packio.

## [0.3.0] - 2026-11-15

### Added

- Verified production images are published to GitHub Container Registry on release tags.
- `deploy/`: Compose files and `.env` examples that start Packio from the published images, with an optional Caddy overlay for automatic HTTPS and a local trial variant. See `docs/self-hosting.md`.

### Changed

- Production images are smaller.

### Removed

- The manual release bundle workflow and its source archive of third-party packages. `third-party-sources.json` still lists the upstream sources.

## [0.2.0] - 2026-11-14

### Added

- Audit log retention: `audit:log:prune` deletes entries older than `AUDIT_LOG_RETENTION_DAYS` (default 180 days). The Docker `worker-cleanup` service runs it; other installations need a cron entry, see `docs/commands.md`.
- Admin actions are written to the audit log: user email and role changes, manual email verification, runtime setting changes, organization updates, and creating, revoking and deleting invitations.

### Fixed

- Two simultaneous "add source" requests for the same repository can no longer create two sources: `sources (organization_id, canonical_url)` is now unique. The migration stops with an explanation if such duplicates already exist; delete the extra sources and run it again.
- Webhooks: the 409 answer for a payload from another repository no longer depends on the wording of the message, and the receiving endpoint no longer keeps its own list of providers. An unknown provider in the webhook URL now answers `Source not found.` (still 404).
- REST API: `POST /organizations/{organization}/sources` answers 422 instead of 500 when the provider is unknown or `resource` is not a repository URL the provider accepts.
- REST API: `scopes`, `permissions` and `roles` that are not lists of strings are rejected with 422; before, the invalid items were dropped silently.
- REST API: the `admin:*` token scope is no longer accepted when a token is created. It never granted anything; use `admin`.
- OpenAPI: token scopes are described by the full accepted pattern, and `DELETE` package documents the 503 response.
- GitHub repository listing no longer fails when the token cannot read organizations (no `read:org` scope, or an SSO-protected organization); those organizations are skipped.
- Failed console commands are logged with secrets redacted; before, the raw exception message and trace were written to the log.
- The webhook secret of a source is no longer passed along with release archive download data.
- Worker: a worker that lost the race for a job could not take that job later if it returned to the queue; it retried against a stale copy until the dequeue timeout.
- The 404 page for an unknown route shows the configured `BRAND_*` name and domain instead of the defaults.
- Docker: web sessions are stored in the `sessions` volume and expire after 2 hours without activity. Before, the PHP defaults applied: sessions went to the container's temp directory, were lost when the container was recreated, and could expire after 24 minutes.

### Changed

- Packio no longer sets PHP session settings with `ini_set`; it did so only when the config cache was off. The Docker image sets them in its PHP configuration. Other installations: set `session.save_path` and `session.gc_maxlifetime` (at least `7200`) in `php.ini`, see `docs/docker.md`.

### Removed

- The legacy job type `increment.install.count`. Before upgrading, make sure the queue has no such jobs: `SELECT COUNT(*) FROM jobs WHERE type = 'increment.install.count' AND status IN ('pending', 'running');` must return 0. A job of this type left in the queue fails after the upgrade.

## [0.1.0] - 2026-11-13

### Added

- Initial public release of Packio, a self-hosted private Composer package registry. The supported deployment scope is described in [docs/support.md](docs/support.md).
