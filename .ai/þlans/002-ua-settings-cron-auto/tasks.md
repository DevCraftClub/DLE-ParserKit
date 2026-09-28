# Tasks: UA settings, multi, auto_renew, DLE cron

Canon: `/home/maxim/Dev/GIT/DLE-ParserKit/upload/devcraft/src/modules/ParserKit/`

Order: T001∥T003 → T001b → T002; T004 after T003; T005 after T001+T001b+T003; T006 after T001; T007 after T006; T008 after T005+T003; T009 after T005; T010–T014 as listed.

**Mapping:** `ua_provider` `api_ninjas`→`ua_source` `apininja`; `apilayer`→`apilayer`; local work→`local`; manual as-is→`custom`.

**ua_dle_cron:** `off` | `1` ($cron==1 ≈2h) | `2` ($cron==2 daily). Still requires `ua_rotate_enabled`. Keep optional `ua_cron_token` URL.

**ua_autogen_include_default:** checkbox; if on → after API generate append ` {http_user_agent}` on topup/refill/Generate N, renewAutoRows, donor fresh.

---

## T001 — ✅ Модель UserAgent

**Outcome:** Поля JSON multi + `additional_info` + `ua_source` + `auto_renew`; хелперы; `generateUaString()` собирает из **всех** полей (OS + browser + device + additional_info); без legacy `user_agent`/`meta_json`/ручного `createdAt`; Index не на `user_agent` (dedupe в сервисе по `generateUaString()`).

**Paths:** `Models/UserAgent.php`, `Repositories/UserAgentRepository.php`

**Dependencies:** —

## T001b — ✅ Миграция данных legacy-пула (PHP, без DDL)

**Outcome:** Если на сайте уже есть старые строки (`user_agent`/`meta_json`/`source`), одноразово перенести в новую модель: `user_agent`→`additional_info`, meta→multi, `ninjas`→`apininja`, `manual`→`custom`. Без CREATE/ALTER в install.xml.

**Paths:** `Services/UserAgent/UserAgentPoolService.php` или отдельный migrate helper; вызов при первом заходе на UserAgents / cron

**Dependencies:** T001

## T002 — ✅ install.xml: убрать DDL UA-таблицы

**Outcome:** Удалить `CREATE TABLE`/`ALTER` для `parserkit_user_agents` из mysqlupgrade. `DROP TABLE` при uninstall можно оставить. Не добавлять ALTER колонок.

**Paths:** `upload/install.xml`

**Dependencies:** T001

## T003 — ✅ settings.schema

**Outcome:** `ua_provider` (+`local`); `ua_autogen_include_default` (checkbox рядом с `http_user_agent`, default false); password keys (`metro type=password`); multi Ninjas OS/browser; multi APILayer devices/os/browsers + legacy bool fallback при чтении; metro class `pk-ua-ninjas` / `pk-ua-apilayer`; `ua_rotate_mode` topup|refill; `ua_dle_cron` off|1|2; **удалить** `ua_rotate_last_at`/`ua_rotate_last_message` из схемы; оставить `ua_rotate_enabled`, `ua_cron_token`, pool/batch, `http_user_agent`.

**Paths:** `settings.schema.php`

**Dependencies:** —

## T004 — ✅ Видимость настроек по провайдеру

**Outcome:** `bindUaProviderSettings` в `parserkit.js`; Ninjas-блок только при api_ninjas, APILayer при apilayer, local — оба скрыты. Статус последней ротации — только Twig из config (не поля формы), или убрать с settings если путает.

**Paths:** `Public/parserkit.js`, `Pages/SettingsPage.php`, `templates/settings.twig`

**Dependencies:** T003

## T005 — ✅ Генераторы и renewAutoRows

**Outcome:** Interface `generate(config, overrides=[])`; multi→random; `local` → clear error на API-generate; `renewAutoRows`: только `auto_renew` + `ua_source` ∈ {apininja,apilayer}; **не** renew local/custom; batch; обновить `additional_info` + multi из parse; `pickRandom`→`generateUaString`; topup/refill пишут `ua_source` по маппингу; после API-generate (topup/refill/Generate N **и** renew) если `ua_autogen_include_default` → суффикс `{api} {http_user_agent}` (общий хелпер); `rememberRotate` может писать last_* в config для UI, не через schema fields.

**Paths:** `Services/UserAgent/*`, `Services/DonorUserAgent.php`

**Dependencies:** T001, T001b, T003

## T006 — ✅ AJAX/страница пула (бэкенд)

**Outcome:** CRUD новых полей; enum `ua_source`; когда ставится `custom` vs `local` (parse→local, add as-is без parse→custom); без legacy полей в JSON API.

**Paths:** `Ajax/UserAgentsHandler.php`, `Pages/UserAgentsPage.php`, `Repositories/UserAgentRepository.php`

**Dependencies:** T001

## T007 — ✅ UI пула

**Outcome:** Metro multi OS/browser/device; checkbox `auto_renew` (для local/custom — disabled или hint); таблица: multi-списки, ua_source, auto, строка UA.

**Paths:** `templates/user_agents.twig`, `Public/parserkit.js`, `Public/parserkit.css` (по нужде)

**Dependencies:** T006

## T008 — ✅ Cron hook + патч cron.php

**Outcome:** `Controller/hooks.php` → `parserkitUaRunCron()`: если `ua_rotate_enabled` и `ua_dle_cron`∈{1,2} и `$cron == (int)ua_dle_cron` → `renewAutoRows` + topup/refill по режиму. install.xml: только патч `engine/modules/cron.php` с маркерами `// DevCraft ParserKit:`; без DDL. Внешний token URL не ломать.

**Paths:** `Controller/hooks.php`, `upload/install.xml`

**Dependencies:** T005, T003

## T009 — ✅ Donor HTTP через generateUaString

**Outcome:** DonorUserAgent/RequestBuilder/Probe/Fill без legacy полей сущности; donor «свежий» тоже применяет `ua_autogen_include_default` (суффикс default) через тот же хелпер.

**Paths:** `Services/DonorUserAgent.php`, `Services/DonorRequestBuilder.php`, связанные потребители

**Dependencies:** T005

## T010 — ✅ changelog.data + manifest

**Outcome:** История изменений; publicMethod ua_rotate остаётся если нужен token URL.

**Paths:** `changelog.data.php`, `manifest.php`

**Dependencies:** T001–T008

## T011 — ✅ mhdocs 210.1.0

**Outcome:** user_agents + settings: multi, auto_renew, ua_dle_cron 1/2, Cycle (не DDL), внешний token как опция; changelog.mdx; meta.json.

**Paths:** `/home/maxim/Dev/GIT/mhdocs-dev/content/docs/dev/dle/parserkit/210.1.0/`

**Dependencies:** T003–T008

## T012 — ✅ Зеркало dle210.test

**Outcome:** rsync ParserKit; install cron-патч на primary; без UA DDL.

**Paths:** `dle210.test/src/devcraft/src/modules/ParserKit/`, install.xml сайта

**Dependencies:** T001–T010

## T013 — ✅ graphify update

**Outcome:** Граф в dle210.test актуален.

**Paths:** tooling

**Dependencies:** T012

## T014 — ✅ Приёмка по checklist

**Outcome:** Пройти все пункты checklist.md (вкл. donor HTTP и changelog).

**Paths:** —

**Dependencies:** T001–T013
