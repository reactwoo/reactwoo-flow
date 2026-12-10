# Cursor output

## Status

done

## Summary

GitHub auth failures from `request_json` now carry a REST `status`, so `GET /integrations/github/repositories` no longer becomes HTTP 500. A rejected token is `rwf_github_unauthorized` (401 or 403). Network failures are 502 and timeouts are 504. Settings shows a fixed message and never includes the token.

## Files changed

| File | Reason |
|------|--------|
| `reactwoo-flow/includes/integrations/class-rwf-integration-http.php` | Add `status` on transport and upstream `WP_Error` results (401/403 pass through, timeout 504, otherwise 502). |
| `reactwoo-flow/includes/integrations/class-rwf-integration-github.php` | Normalise every GitHub `request_json` call. Auth failures use `rwf_github_unauthorized` and a fixed message. Token and response body are not copied into the error. Pull lookups surface auth and transport failures; a 404 stays "not found". |
| `reactwoo-flow/includes/class-rwf-admin.php` | Pass the same rejected-token sentence to the Settings script. |
| `reactwoo-flow/assets/admin.js` | Show that sentence in the repository status line when GitHub returns 401 or 403. |
| `reactwoo-flow/assets/admin.css` | Make the repository status error readable. |
| `tests/bootstrap.php` | HTTP stubs and `WP_Error::get_error_message()` for unit tests. |
| `tests/GitHubHttpErrorTest.php` | 401/403, network 502, timeout 504, Settings message, token redaction, success unchanged. |
| `CHANGELOG.md` | Unreleased note only. Version was not bumped. |

## What was not changed

- Plugin version (`RWF_VERSION`, plugin header, `readme.txt` Stable tag). No tag and no release.
- Pull request #2 (`feature/support-phase-0`).
- Successful GitHub responses, and a 404 pull lookup (still "no matching pull request").
- CI status remains optional: a later CI failure does not undo a pull that was fetched.
- Jira and Confluence success responses. Their error objects now also include `status`, because that gap was in the shared HTTP helper.

## Commands run

```bash
php -l reactwoo-flow/includes/integrations/class-rwf-integration-http.php
php -l reactwoo-flow/includes/integrations/class-rwf-integration-github.php
php -l reactwoo-flow/includes/class-rwf-admin.php
php -l tests/bootstrap.php
php -l tests/GitHubHttpErrorTest.php
node --check reactwoo-flow/assets/admin.js
composer install --no-interaction --prefer-dist
composer test
```

## Build / test result

pass. PHPUnit 9.6.39: OK (91 tests, 386 assertions).

## Remaining errors

```
(none)
```
