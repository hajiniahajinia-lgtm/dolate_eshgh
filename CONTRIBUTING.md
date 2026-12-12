# Contribution guidelines

1. Start from the current `main` branch and create a focused branch for each task.
2. Keep changes scoped; do not mix formatting, behavior changes, and database migrations in one change.
3. Preserve public URLs and PHP include/require paths unless a separately tested routing refactor is approved.
4. Never commit credentials, database dumps, backups, or host-specific secrets.
5. Review the complete diff and run the relevant tests before opening a pull request.
6. Do not deploy automatically as a side effect of repository housekeeping.
