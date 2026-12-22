# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
uses [Semantic Versioning](https://semver.org/). Before 1.0, minor versions
may contain breaking changes.

## [Unreleased]

### Security

- Update development dependencies to releases that fix published security
  advisories. This affects only the package's own development environment.

## [0.2.0] - 2026-12-22

### Added

- README with installation, configuration and a complete example.

### Changed

- The package now lives at the repository root, so it can be installed
  with `composer require` (ADR-076).

### Fixed

- Declare the `illuminate/console` dependency used by
  `workflow:dispatch-outbox`.

## [0.1.0] - 2026-12-22

First alpha release of the core engine.

### Added

- Workflow definitions with immutable, versioned graphs; graph validation,
  fingerprinting and publishing.
- Core node types `core.start`, `core.human_task`, `core.action` and
  `core.end`, with a registry of action handlers (ADR-061, ADR-065).
- Human-task outcomes, each selecting its own transition (ADR-068).
- Conditional routing with condition language v1 and fallback transitions
  (ADR-067, ADR-069).
- Return for clarification and resubmission (ADR-070).
- Controlled loops with per-transition iteration limits (ADR-071).
- Durable execution: worker claims, heartbeats, recovery after crashes and
  cancellation, with optimistic concurrency.
- Append-only history and a transactional outbox (ADR-072), delivered as
  Laravel events by `workflow:dispatch-outbox` (ADR-073).
- Task assignment resolved through `AssigneeResolver`, with resubmission
  policies (ADR-074), and a task inbox per actor (ADR-075).
- Continuous integration on SQLite (Laravel 12 and 13), PostgreSQL 18 and
  MySQL 8.4.

[Unreleased]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/NavinRiyaz/laravel-workflow-engine/releases/tag/v0.1.0
