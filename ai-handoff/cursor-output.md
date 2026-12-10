# Cursor output

## Status

done

## Summary

Settings now has a global GitHub webhook secret. Signature checks use that secret first, then the matching per-product secret. A blank save keeps the saved secret. Clearing it is a separate tick box. The saved value is not printed in the settings HTML. The plugin has no encryption helper, so the secret is stored as a WordPress option and only shown as set or not set.

## Files changed

| File | Reason |
|------|--------|
| `reactwoo-flow/includes/class-rwf-settings.php` | Register `rwf_github_global_webhook_secret`. Blank saves keep it. The clear checkbox removes it. |
| `reactwoo-flow/admin/views/settings.php` | Masked password field, set/not set text, and an explicit clear control. The saved secret is not written into the HTML. |
| `reactwoo-flow/includes/integrations/class-rwf-integration-github.php` | Verify with the global secret first, then the per-row secret, using `hash_equals`. A global secret is enough for the enabled webhook to run without a map row. |
| `tests/GitHubGlobalWebhookSecretTest.php` | Global secret, per-row fallback, wrong signature, blank save, and settings output. |
| `CHANGELOG.md` | Unreleased note only. Version was not bumped. |

## What was not changed

- Plugin version (`RWF_VERSION`, plugin header, `readme.txt` Stable tag). No tag and no release.
- Pull request #2 (`feature/support-phase-0`).
- `rwf_github_webhook_enabled` still has to be `yes` before a verified webhook is processed.
- GitHub token storage and the product map rebuild.
- Legacy option `rwf_github_webhook_secret`, which is still only used for map migration.

## Commands run

```bash
php -l reactwoo-flow/includes/class-rwf-settings.php
php -l reactwoo-flow/includes/integrations/class-rwf-integration-github.php
php -l reactwoo-flow/admin/views/settings.php
php -l tests/GitHubGlobalWebhookSecretTest.php
composer test
```

## Build / test result

pass. PHPUnit 9.6.39: OK (97 tests, 405 assertions).

## Remaining errors

```
(none)
```
