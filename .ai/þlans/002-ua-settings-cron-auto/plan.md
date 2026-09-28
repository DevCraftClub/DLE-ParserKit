# Plan adjustments (clarifications)

## ua_dle_cron levels (settled)

Aligned with DLE `engine/init.php` / `engine/modules/cron.php`:

| Value | Meaning |
|-------|---------|
| `off` | Do not call renew/rotate from DLE auto-cron |
| `1` | Run when global `$cron == 1` (about every 2 hours) |
| `2` | Run when global `$cron == 2` (once per calendar day) |

Hook still requires `ua_rotate_enabled`. External `ua_cron_token` URL remains optional.

## Data migration (settled)

No DDL in install.xml. One-time PHP migrate (T001b): if old columns/data exist, map `user_agent` → `additional_info`, parse meta → multi arrays, `source` ninjas→`apininja`, manual→`custom`. Prefer Cycle entity evolution; drop unique on `user_agent` with entity Index change.

## Provider ↔ ua_source

| ua_provider | New row ua_source |
|-------------|-------------------|
| api_ninjas | apininja |
| apilayer | apilayer |
| local | local (parse/compose only) |
| (manual add as-is) | custom |

## generateUaString (settled)

Собирать строку из **всех** полей сущности: `operating_system`, `browser`, `device`, `additional_info`. Не отдавать только `additional_info`, даже если оно похоже на полный UA.

## ua_autogen_include_default (settled)

- Checkbox в schema рядом с `http_user_agent`, default `false`.
- Если включён: после API-generate дописать суффикс `{api_ua} {http_user_agent}` (если default не пустой).
- Потоки: topup/refill / «Сгенерировать N», `renewAutoRows`, donor mode «свежий».
- Общий хелпер в PoolService / DonorUserAgent — один раз, не в каждом генераторе отдельно.
