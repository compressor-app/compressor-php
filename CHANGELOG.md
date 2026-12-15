# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.1](https://github.com/compressor-app/compressor-php/compare/v0.1.0...v0.1.1) (2026-12-15)


### Continuous Integration

* pin the GitHub Actions to commits, add Dependabot and a security policy ([47195c0](https://github.com/compressor-app/compressor-php/commit/47195c063a0b923b2220f6c5828c1eca1bdf0285))

## [0.1.0] - 2026-12-07

### Added

- `Compressor\Client` with `upload()`, `fetch()`, `jobs->get()`, `jobs->wait()` and `account->get()`.
- `upload()` and `fetch()` wait for the result when the API answers `202` or `504 job_timeout`
  and the caller did not ask for asynchronous processing.
- `Compressor\Job` with `download()`, `contents()`, `savedBytes` and `savedPercent`.
- `Compressor\Webhook::verify()` for webhook signatures.
- Typed exceptions under `Compressor\Exception\`.
- Automatic retries with backoff, `Retry-After` support on 409 and 429, and an `Idempotency-Key` on every `POST`.
