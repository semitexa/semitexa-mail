# Changelog

Changes to `semitexa/mail` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins with 2026.12.30.0435; what earlier releases changed is in their tags and pull requests.

## 2026.12.30.0435 — 2026-12-30

### Security
- The mail server's password and the API token of a mailer are hidden in the trace of an error. A failed sign-in to the mail server could put the password in a log that keeps the arguments of calls. **Check** a mail transport of your own: put `#[\SensitiveParameter]` before its `$config` parameter, and before each parameter that takes a password.
