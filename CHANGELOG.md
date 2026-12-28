# Changelog — waffle-commons/http

All notable changes to this component are documented in this file.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Released in lockstep with the Waffle Commons umbrella tag.

## [Unreleased]

### Security
- S-A01-01.
- S-A01-02.
- S-A01-07 (LOW, http).
- S-B1-02 (MEDIUM, queue).
- S-B1-07 (LOW, queue).
- S-B1-08 (LOW, queue).
- S-A03-04 (LOW, http).
- Second audit, S-A08-02 (MEDIUM, http).
- Second audit, S-A03-01 (MEDIUM, skeleton).

### Changed
- A host whose last label is a number is an IPv4 address only as a dotted quad (utils' `Http\NumericHost`). `Uri` refuses a shorthand such as `127.1`, `2130706433` or `0x7f000001` with an `InvalidArgumentException`, and a `Host` header that holds one leaves the request without a host, which `TrustedHostMiddleware` refuses.
- `Response` gives 413 and 422 their RFC 9110 reason phrases, `Content Too Large` and `Unprocessable Content`, the names the error handler titles them with.
- `Factory\ServerRequestFactory` still implements contracts' `Http\ServerRequestFactoryInterface`, deprecated in 0.1.0-beta8; it implements PSR-17's `ServerRequestFactoryInterface` directly from 1.0.0-RC1, when the contracts alias is removed. Type against the PSR-17 interface (§10.4).
- **Breaking:** requires PHP `^8.5.14` (was `^8.5`), the security release of December 2026.
- CI: TruffleHog v3.100.1 (pinned with its `version:` input), igor-php 0.11.0 (pinned for every step of the igor job), Composer 2.11.2 and the Codecov CLI v11.3.2, each a fixed release.
- Development dependencies: PHPUnit 12.5.45, psalm 6.21.4, igor-php `^0.11.0` and mago `^1.61`. `phpunit.xml` drops `cacheResult`, the PHPUnit 12.5 default.
- `composer igor` runs `scripts/igor-pinned.sh`: igor-php 0.11.0, the release pinned there, kept in `vendor/` after its first download.
- `composer mago` runs `scripts/mago-pinned.sh`: Mago 1.61.0, the release pinned there, checked against its SHA-256 before it runs, kept in `vendor/` after its first download.
- `igor.json`: `Psr\` is back among the safe namespaces, which igor's own defaults include.
- M-http-12: `Request` and `ServerRequest` share one request-line implementation, the new `Abstract\AbstractRequest`: the Host header a URI sets is validated like any header value in both, and their withers return `static`. `Abstract\AbstractRequest` is `@internal`.
- M-http-06: `Uri`, `ServerRequest`, `Response`, `Abstract\AbstractRequest`, `GlobalsFactory` and `Abstract\AbstractMessage` (headers, body, protocol version) keep their fields `readonly` and copy with clone-with. `AbstractMessage` sets them in a new protected constructor a subclass calls, and `normalizeHeaders()` no longer writes the header-name map.
- M-http-02, M-http-03, M-http-04: native types where PHP 8.5 can express them: typed class constants, no `mixed` in `UploadedFilesNormalizer`, `ServerRequest::getParsedBody(): array|object|null` and a `readonly Closure` body-stream factory in `GlobalsFactory`.
- M-http-11: `TrustedProxyClientIpResolver` uses utils' `Assert::parseCidr()` and `Assert::packedInCidr()` instead of its own CIDR parser and matcher. An invalid entry is refused with utils' `ValidationException` (an `InvalidArgumentException`), and a prefix is decimal digits only, as everywhere else in the framework.
- M-http-17: `GlobalsFactory` uses utils' `ErrorCapture` to keep the upload directory's `mkdir()` warning quiet, instead of its own scoped error handler; an upload directory that cannot be created names `mkdir()`'s reason in its exception.
- M-http-20: `Uri` and `ServerRequestUriMapper` use utils' `Http\DefaultPort` for a scheme's default port, instead of their own table and tests.
- `GlobalsFactory` decodes a posted JSON body only up to `maxJsonBytes` (1 MiB) and `maxJsonDepth` (64), two new optional constructor arguments with the serializer's defaults. A body past either is left unparsed and reported by `BODY_ERROR_ATTRIBUTE`, as `malformed_json` when it nests too deeply and as the new `BODY_ERROR_TOO_LARGE` (`too_large`) when it is too long. The raw body is back at its start after the factory read it. A larger JSON upload needs a higher `maxJsonBytes` in `public/index.php`.

### Fixed
- M-http-18: `Request` and `ServerRequest` refuse a method that is not an RFC 9110 token with `InvalidArgumentException`.
- M-http-15: `GlobalsFactory` no longer reports a JSON body it could not read as an empty body, and tells a malformed JSON body from an empty one: the parsed body stays `null` and the request carries the new attribute `GlobalsFactory::BODY_ERROR_ATTRIBUTE` (`waffle.body_error`) set to `malformed_json`. An attribute rather than an exception: the factory runs before the PSR-15 pipeline, where the error handler's `InvalidArgumentException` → 400 mapping cannot catch it, and a throw would fail requests that pass today.
- M-http-05: the body-error attribute and its values are utils' `Http\RequestBodyError`, which any component can read; the `GlobalsFactory` constants are its aliases.

## [0.1.0-beta7] — 2026-11

**Theme: the client address behind trusted proxies.**

### Added
- `ClientIp\TrustedProxyClientIpResolver` (NET-01) — implements `ClientIpResolverInterface`: `X-Forwarded-For` is read only when `REMOTE_ADDR` is an allow-listed proxy (addresses or CIDR ranges, IPv4 and IPv6), right to left, and the first hop that is not a trusted proxy is the client; a client-prepended hop cannot win, and a malformed hop falls back to `REMOTE_ADDR`.

### Fixed
- `GlobalsFactory` no longer emits `mkdir(): File exists` when workers that boot together race to create the upload root, a warning the EcoShield Gateway logged at every worker start. The creation runs under a scoped error handler (no `@` operator), and the `is_dir()` re-check still throws when the directory really cannot be created.

## [0.1.0-beta6] — 2026-09

**Theme: upload path containment.**

### Fixed
- `UploadedFile::moveTo()` enforces containment with `Assert::within()` against an optional constructor-injected upload root, closing absolute-path escapes that `Assert::safePath()` alone does not catch (Beta6 audit FIX-01/SEC-03).

### Documentation
- The README now links into the central Diátaxis documentation tree (DOC-02).

## [0.1.0-beta5] — 2026-07-08

**Theme: stateless uploads & PSR-7 factory refactor.**

### Added
- `Factory\ServerRequestHeadersMapper` — extracted the `$_SERVER`-to-PSR-7 header mapping (including `Authorization` recovery) from `GlobalsFactory` into an isolated, independently-tested class (CPLX-04).
- `Factory\ServerRequestUriMapper` — extracted scheme detection, host/port resolution, and user-info reconstruction of the request URI from `GlobalsFactory` into its own tested class (CPLX-04).

### Changed
- `GlobalsFactory` now delegates `$_SERVER` parsing to the focused `ServerRequestHeadersMapper` / `ServerRequestUriMapper` collaborators (both constructor-injectable, defaulting to fresh instances), shrinking the factory to request assembly only (CPLX-04).
- `Factory\GlobalsFactory`, `Factory\UploadedFileFactory`, and `UploadedFile` are now `final`.
- Enabled the `cyclomatic-complexity` Mago lint with a threshold of 50.

### Security
- `Factory\UploadedFileFactory` no longer copies stream-backed uploads into a shared system temp file via `tempnam(sys_get_temp_dir(), …)`. It hands the request-scoped stream (`php://temp`-backed) straight to `UploadedFile`, which streams the content to its destination in bounded 8 KiB chunks on `moveTo()` and raises a `RuntimeException` on write failure — the upload path never touches a shared temp directory (STATE-02).
- `UploadedFile` now accepts a `string|StreamInterface` source: a `$_FILES` filesystem path still moves via `move_uploaded_file()` / `rename()`, while a stream-backed upload is copied chunk-wise with no intermediate temp file (STATE-02).

## [0.1.0-beta4] — 2026-06-13

**Theme: resource-leak resolution & upload safety.**

### Added
- `Factory\UploadedFilesNormalizer` — extracted the recursive `$_FILES` parsing into an isolated, fully-tested class (ARCH-06).
- `UploadedFile::moveTo()` now screens its destination through `Assert::safePath()`, rejecting directory-traversal / null-byte targets (SEC-05).

### Changed
- `Stream` resource-ownership model (`$ownsResource`): `detach()` / `close()` release the underlying descriptor cleanly, with no double-free (STB-01).
- Added an optional dev-only connection-tracer hook to `Stream` (DIAG-03).
- Worker-safety migration to igor-php 0.7 (`#[WorkerSafe]`).

## [0.1.0-beta3] — 2026-06-07

**Theme: identity federation & stateless persistence (ecosystem wave).**

### Changed
- Header normalisation and URI parsing refactored across the message classes for clarity and performance.
- Lockstep version bump; `composer.lock` refreshed with the beta-3 dependency wave.

## [0.1.0-beta2.1] — 2026-05-30

### Changed
- Lockstep re-tag of `0.1.0-beta2` (umbrella housekeeping patch) — no source changes in this component.

## [0.1.0-beta2] — 2026-05-29

### Changed
- Lockstep version bump only. No behavioural changes since `0.1.0-beta1`.
- `composer.lock` refreshed to align with the ecosystem-wide dependency wave.

## [0.1.0-beta1]

See the umbrella [CHANGELOG](../CHANGELOG.md#010-beta1) for the full Beta-1 narrative — PSR-7/17 implementation, `GlobalsFactory`, `ResponseEmitter`, trusted-host hardening.
