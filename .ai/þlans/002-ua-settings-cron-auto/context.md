# Context: 002-ua-settings-cron-auto

## Dictionary

### Сущность `UserAgent` (таблица `parserkit_user_agents`)

| Term | Meaning |
|------|---------|
| `operating_system` | text: JSON-массив выбранных ОС (multi на UI) |
| `browser` | text: JSON-массив браузеров |
| `device` | text: JSON-массив устройств / типов |
| `additional_info` | text nullable: полная сырая строка UA (канон для HTTP) + хвост |
| `ua_source` | string(32): `apininja` \| `apilayer` \| `local` \| `custom` |
| `auto_renew` | bool, default false: обновлять эту строку по крону через API |
| `createdAt` / `creator` | только из `AbstractEntity` (не руками в конструкторе) |
| Хелперы | `getOperatingSystems()` / `setOperatingSystems(array)`; то же для browser/device |
| `generateUaString()` | Сборка из **всех** полей: multi `operating_system` + `browser` + `device` + `additional_info` (не «только additional_info, если похоже на UA») |
| Убрать с сущности | `user_agent`, `meta_json`, `source`, `getMeta`/`setMeta`, ctor с ручным `createdAt`, unique Index на `user_agent` |
| Dedupe | по `generateUaString()` / `additional_info` в сервисе, не unique Index ORM |

### Настройки модуля (User-Agent section)

| Ключ | Meaning |
|------|---------|
| `http_user_agent` | Фиксированная строка по умолчанию / запасной вариант для донора |
| `ua_autogen_include_default` | checkbox, default false: при автогенерации дописать `http_user_agent` в конец сырой строки: `{api} {http_user_agent}` |
| `ua_provider` | `local` \| `api_ninjas` \| `apilayer` |
| `ua_api_key_ninjas` | password (`X-Api-Key`); нужен для генерации / renew / fresh |
| `ua_api_key_apilayer` | password (`apikey`); оба ключа хранятся при смене провайдера |
| `ua_ninjas_os` / `ua_ninjas_browser` | multi (массивы); в API — одно случайное значение |
| `ua_ninjas_brand` / `ua_ninjas_model` | text (как сейчас; не multi) |
| `ua_apilayer_devices` / `ua_apilayer_os` / `ua_apilayer_browsers` | multi; заменяют legacy bool-флаги; генератор читает multi + fallback на старые bool при чтении config |
| `ua_pool_size` | целевой размер пула после topup/refill (default 50) |
| `ua_rotate_enabled` | мастер-выключатель: без него ни DLE cron renew, ни rotate пула |
| `ua_rotate_mode` | только `topup` \| `refill` (размер пула, не auto на записи) |
| `ua_rotate_batch` | лимит вызовов API за один прогон (renew + generate N) |
| `ua_dle_cron` | `off` \| `1` ($cron==1 ≈2ч) \| `2` ($cron==2 daily) |
| `ua_cron_token` | секрет внешнего URL; опционально; publicMethod не убирать |
| Не в schema | `ua_rotate_last_at` / `ua_rotate_last_message` — только запись в config для Twig, не поля формы |

### Поведение

| Term | Meaning |
|------|---------|
| Mapping provider→row | `api_ninjas`→`apininja`; `apilayer`→`apilayer`; local parse/compose→`local`; ручной as-is→`custom` |
| topup | добить пул до `ua_pool_size`, старые оставить |
| refill | очистить пул и набрать заново до `ua_pool_size` |
| renewAutoRows | строки `auto_renew` + `ua_source`∈{apininja,apilayer}; не local/custom; лимит `ua_rotate_batch`; overrides = одно random из multi строки; обновить `additional_info` + multi из parse; после API — суффикс default если `ua_autogen_include_default` |
| overrides | массив/словарь фильтров поверх настроек провайдера при `generate(config, overrides)` |
| include default UA | если `ua_autogen_include_default`: после любого API-generate (topup/refill/Generate N, renewAutoRows, donor «свежий») → `{api_ua} {http_user_agent}` (пустой default не дописывать; не дублировать, если уже хвост) |
| pickRandom | для HTTP донора → `generateUaString()` активной записи |
| Cycle only | нет CREATE/ALTER колонок `parserkit_user_agents` в install.xml |
| Legacy migrate (T001b) | `user_agent`→`additional_info`; meta→multi; `ninjas`→`apininja`; `manual`→`custom` |

### Пути

| Term | Path |
|------|------|
| Canon | `/home/maxim/Dev/GIT/DLE-ParserKit/upload/devcraft/src/modules/ParserKit/` |
| Mirror | `/home/maxim/Dev/PHP/dle210.test/src/devcraft/src/modules/ParserKit/` |
| Docs | `mhdocs-dev/content/docs/dev/dle/parserkit/210.1.0/` |

## Paths (файлы)

Models/UserAgent.php, Repositories/UserAgentRepository.php, settings.schema.php, Pages/SettingsPage.php, templates/settings.twig, Pages/UserAgentsPage.php, templates/user_agents.twig, Public/parserkit.js, Public/parserkit.css, Services/UserAgent/* (Pool, Factory, ApiNinjas, ApiLayer, LocalParser, Interface), Services/DonorUserAgent.php, Services/DonorRequestBuilder.php, Ajax/UserAgentsHandler.php, Controller/hooks.php (new), upload/install.xml (cron patch only + remove UA CREATE), changelog.data.php, mhdocs, dle210 mirror.

## Facts

- Сейчас в коде ещё legacy-поля + CREATE TABLE в install.xml — снимают T001/T002.
- Внешний token URL остаётся; DLE `cron.php` — дополнительный канал.
- Статус последней ротации можно писать в config для отображения, но не как редактируемые поля schema.
- UI пула: Metro multi для OS/browser/device; checkbox `auto_renew` (для local/custom — disabled или подсказка).
- Видимость настроек: `pk-ua-ninjas` / `pk-ua-apilayer` + `bindUaProviderSettings()`; при `local` обе группы API скрыты.
