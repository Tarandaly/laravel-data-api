# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this package adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.1] - 2026-12-06

### Fixed

- A relation value of the wrong type (text for a numeric key, a number past 64 bits, anything but a UUID for a
  UUID key) is answered with `422` and one message for the field on every database; PostgreSQL answered with a
  server error.
- A filter on a relation with a value of the wrong type is answered with `400 invalid_filter`, and a numeric key
  past 64 bits in an address with `404`, on every database; PostgreSQL answered both with a server error, and the
  filter found nothing on the other databases.

## [1.0.0] - 2026-12-06

First release, implementing the [Tarandaly Data API v1.0](https://github.com/Tarandaly/data-api-spec) at the
Sync conformance level, with batches and idempotency keys.

### Added

- Resources that publish Eloquent models: an allowlist of fields of 16 kinds, with limits, options, defaults,
  relations, computed values, validation rules, scopes, tenants, policies and hooks.
- Discovery (`GET /v1`) and schema (`GET /v1/schema`, with `ETag` and `304`) per token.
- Lists with filters, case-insensitive search, sorting, keyset and sorted cursors, sparse fields and counts.
- Reads, creations, updates and deletions with `_version`, `If-Match`, `412 version_mismatch` with the current
  record, and optional `428` when `If-Match` is required.
- Exactly-once creations with `Idempotency-Key`, stored in the same transaction as the record.
- `POST /v1/batch`, atomic or not, with `424 failed_dependency` for the operations of a failed atomic batch.
- The change feed (`GET /v1/changes`): changes recorded after commit, collapsed per record, tombstones for records
  that left what a token may see, tenant isolation, `304` polling, `410` for expired cursors, and gap-safe
  positions so that late commits are never skipped.
- Tokens with per-table abilities, SHA-256 hashes at rest, expiry, revocation, an optional user (policies) and an
  optional tenant.
- HTTPS enforcement except on loopback, request size limits, rate limits per token and per address, gzip
  compression, `no-store` caching and RFC 9457 problem details without internal details.
- Artisan commands: `tarandaly:install`, `tarandaly:resource`, `tarandaly:token`, `tarandaly:tokens`,
  `tarandaly:token-revoke` and `tarandaly:prune` (scheduled daily).

[Unreleased]: https://github.com/Tarandaly/laravel-data-api/compare/v1.0.1...HEAD
[1.0.1]: https://github.com/Tarandaly/laravel-data-api/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/Tarandaly/laravel-data-api/releases/tag/v1.0.0
