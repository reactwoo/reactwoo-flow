# Cursor output

## Status

done

## Summary

Contact Support intake (RG-94) now matches the portal payload from reactwoo-mainwp PR #69. The seven support types are accepted alongside the original four categories. `create_item()` stores reply-to, from name, site admin email, maintenance plan and site name, and the item screen shows them. The intake notification From name is the site name and the mailbox is ReactWoo's own address (`admin_email`, or `rwf_email_own_address`). Reply-To is set only when `reply_to` is a valid email. Items without those fields are mailed as before.

## Files changed

| File | Reason |
|------|--------|
| `reactwoo-flow/includes/class-rwf-cpt.php` | Add the seven categories and the Managed Site Support fields. |
| `reactwoo-flow/includes/class-rwf-intake.php` | Validate and store the new fields. Set notification headers. |
| `tests/IntakeCreateItemTest.php` | Categories, stored meta, invalid emails, and mail headers. |
| `tests/bootstrap.php` | Stubs for `sanitize_email` and `admin_url`. |
| `reactwoo-flow/reactwoo-flow.php` | Version 0.8.3. |
| `reactwoo-flow/readme.txt` | Stable tag and changelog. |
| `CHANGELOG.md` | v0.8.3 notes. |
| `PLAN.md` | RG-94 row. |

## What was not changed

- No tag, release, or deploy.
- Security settings, including the GitHub webhook secret.
- `support_type` is still not a stored field. The portal sends it, and it matches `category` once Flow accepts the new types.
- Priority is still whatever the caller sends. The portal sends `high` for Site down / urgent.
- The subject is still the title the portal sends. Flow does not rebuild it.

## Commands run

```bash
php /tmp/composer install --no-interaction --prefer-dist
php vendor/bin/phpunit -c phpunit.xml.dist
```

## Build / test result

OK (114 tests, 496 assertions).

## Remaining errors

None.
