# Changelog

## 2026-10-30 — Public source release

- Publish the dashboard source in the previously placeholder-only repository.
- Include active/delivered views, search, delivery undo, CSRF protection, and on-demand refresh coalescing.
- Extract the current carrier parser and worker without production hosting dependencies.
- Add environment-based configuration, authenticated dashboard access, database schema, Docker setup and fictional sample packages.
- Replace legacy add/edit pages with validated IDs, prepared queries, escaped output and CSRF-protected writes.
- Keep cache files outside the public document root.

This release is a standalone public package. It does not deploy changes to the existing production tracker.
