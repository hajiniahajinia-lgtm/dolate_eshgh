# Repository layout — دولت عشق

## Current layout policy

This repository is a PHP website with legacy public routes and shared PHP includes. Its root directory currently contains public HTML/PHP entry points, operational scripts, and some legacy files. Keep web-facing entry points at the root until routes, include/require paths, rewrite rules, scheduled tasks, and deployment configuration have been audited together.

## Directory responsibilities

- `.github/workflows/`: CI, validation, and deployment workflows.
- `docs/`: architecture notes, decisions, operational runbooks, and deployment guidance.
- `migrations/`: ordered database migration scripts; execute only after reviewing the target schema and taking a verified backup.
- `tests/`: automated, integration, and contract tests.
- `tools/`: developer utilities and local validation tools.
- Repository root: current public HTML/PHP routes and legacy files that may be referenced by URLs, includes, or hosting configuration.

## Safety rules

- Do not move or rename root-level PHP files until all callers, routes, includes, and deployment rules are checked.
- Keep database credentials and host-specific configuration out of version control. The existing tracked `db.php` requires a separate security review; this layout-only change does not alter or remove it.
- Never commit database dumps, backups, credentials, or production secrets.
- Do not execute SQL migrations during repository organization.
- Keep deployment and application source concerns separate.
- Perform future restructuring on dedicated branches and inspect diffs before merging.

## Migration approach

The present root-heavy layout is retained for compatibility. New non-public documentation, tests, migrations, and developer utilities should be placed in their designated directories. Moving existing application files should happen only as a separately tested refactor.
