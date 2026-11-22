# Changelog

What changed, newest first, in pig's format: `## [x.y.z] - YYYY-MM-DD`, then only the sections that
have entries (`### New Features`, `### Added`, `### Changed`, `### Fixed`). Notes under
`## Unreleased` belong to no version yet; the version itself lives in the git tag.

## [0.1.0] - 2026-11-22

### New Features

- `telegram_send` — a message, a file up to 2 GB, or a file with a caption to the one chat set in `telegram` in settings, through a local Telegram Bot API server (`telegram-bot-api --local`), which reads the file from disk. A file whose request got no answer (a timeout, a stop) is reported as possibly still on its way, so the model does not send it twice.
