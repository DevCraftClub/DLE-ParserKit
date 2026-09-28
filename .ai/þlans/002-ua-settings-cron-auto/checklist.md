# Checklist: UA settings, multi, auto_renew, DLE cron

## Модель и БД

- [x] Сущность `UserAgent` больше не содержит: `user_agent`, `meta_json`, `getMeta`/`setMeta`, конструктора с ручным `createdAt`
- [x] Поля: `operating_system`, `browser`, `device` (text, JSON-массивы), `additional_info` (nullable text), `ua_source` (`apininja`|`apilayer`|`local`|`custom`), `auto_renew` (bool)
- [x] Хелперы: `get/setOperatingSystems`, `get/setBrowsers`, `get/setDevices`, `generateUaString()`
- [x] `createdAt` только через `AbstractEntity`
- [x] `generateUaString()`: сборка строки из **всех** полей сущности (`operating_system`, `browser`, `device`, `additional_info`)
- [x] В `install.xml` **нет** `CREATE`/`ALTER` для `parserkit_user_agents` (только Cycle ORM)

## Настройки

- [x] `http_user_agent` остаётся запасным/своим
- [x] `ua_autogen_include_default` (checkbox, default false): при автогенерации суффикс `{api} {http_user_agent}`
- [x] Флаг действует на: topup/refill / Generate N, renewAutoRows, donor «свежий»
- [x] `ua_provider`: `local` | `api_ninjas` | `apilayer`
- [x] Ключи API — password (Metro)
- [x] Фильтры: Ninjas multi OS/browser; APILayer три multi; legacy bool fallback
- [x] Видимость: Ninjas только при `api_ninjas`, APILayer только при `apilayer`, при `local` оба скрыты
- [x] JS `bindUaProviderSettings` + классы `pk-ua-ninjas` / `pk-ua-apilayer`
- [x] `ua_rotate_mode` только `topup` | `refill`
- [x] `ua_dle_cron` только `off` | `1` | `2`
- [x] Нет `ua_rotate_last_at` / `ua_rotate_last_message` в схеме

## Генераторы, пул, cron

- [x] `generate(config, overrides)`
- [x] После API-generate: если `ua_autogen_include_default` — суффикс default UA
- [x] `renewAutoRows`: `auto_renew` + `ua_source` ∈ {apininja, apilayer}; batch; обновление `additional_info` и multi из разбора
- [x] `pickRandom` → `generateUaString()`
- [x] `parserkitUaRunCron` + патч `engine/modules/cron.php` (маркеры ParserKit), без DDL

## UI пула

- [x] Metro multi для ОС / браузер / устройство
- [x] Checkbox `auto_renew`
- [x] Таблица отражает новые поля

## Документация и зеркало

- [x] mhdocs ParserKit 210.1.0
- [x] `changelog.data.php` / manifest отражают изменения
- [x] Donor HTTP использует `generateUaString()` / без legacy полей
- [x] Зеркало `dle210.test`
- [x] `graphify update` после правок

## Канон

- [x] Код в `/home/maxim/Dev/GIT/DLE-ParserKit/upload/devcraft/src/modules/ParserKit/`
