# Changelog

All notable changes to `sailantis/symfony-volucer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Version numbers follow `sailantis/volucer-worker`, and `dev-main` is aliased to
`0.8.x-dev` to match.

## [0.6.0] - 2026-12-09

### Added

- **gRPC support.** The same worker serves HTTP and gRPC calls, identifying gRPC by content type.
  Register services in `grpc-services.php`. Handlers are resolved from the container and dispatched
  by `sailantis/volucer-worker`'s `ServiceDispatcher`, which removes message framing, parses the
  request into the method's `protoc`-generated class, and frames the reply.
- `services_resetter` runs before each gRPC call, matching the per-request reset boundary in
  `Kernel::handle()`. This resets request-scoped services before call handling and isolates each
  call from state left by a preceding HTTP request.
- Superglobals are cleared after each gRPC call, matching the cleanup performed after an HTTP
  request.

### Changed

- Requires `sailantis/volucer-worker` `^0.7` for the dispatcher and shared registration loader.
  Use `dev-main` until that release is tagged.

## [0.5.0] - 2026-12-02

No code changes. This release tracks `sailantis/volucer-worker` 0.5.0 and widens the worker requirement to `^0.5`.

## [0.4.2] - 2026-11-16

First tagged release.

### Added

- A bundle and worker runner that serve Symfony requests from a persistent volucer
  worker, rebooting the kernel per request without touching the application's code.
- `kv`, `lock`, `jobs` and `metrics` services reachable from the container, recycling on
  worker RSS, and no HTTP framing on the hot path.
- Multipart uploads, so a worker request reaches `$request->files()`.
- Requires `sailantis/volucer-worker` `^0.4.2`.
