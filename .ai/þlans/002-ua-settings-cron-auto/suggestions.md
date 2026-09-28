# Extra suggestions and informations

Date: 2026-09-28 14:53
Context: `002-ua-settings-cron-auto`
Last update: 2026-09-28 14:58

## Дополнить словарь context.md (строки 5–19) недостающими данными, обязательными для UA

### User intend / answer

Расширить словарь и факты: полные поля сущности, ключи настроек, лимиты пула/batch, fallback `http_user_agent`, хелперы, legacy-поля миграции, семантика topup/refill и overrides.

#### Question asked

—

#### Options provided

—

## checklist.md:9 — generateUaString «from all fields»

### User intend / answer

`generateUaString()` собирает строку из всех полей сущности (`operating_system`, `browser`, `device`, `additional_info`), а не «сначала additional_info, иначе multi». Обновлены checklist, context, tasks T001, plan.md.

#### Question asked

—

#### Options provided

—

## Настройка: подмешивать `http_user_agent` при автогенерации

Сейчас `http_user_agent` — только запасной/свой для донора. Нужен отдельный флаг: если включён, при автогенерации в строке UA должен быть дефолтный UA.

### Куда вшить значение `http_user_agent`?

#### Reply options

- A) В конец сырой строки от API (suffix): `{api_ua} {http_user_agent}`
- B) В начало (prefix): `{http_user_agent} {api_ua}`
- C) В `additional_info` записи пула рядом с сырым UA (не в HTTP-строку API как есть, а при сохранении / `generateUaString`)
- D) Другое (опиши)

#### Users intend / answer / option selected

A — суффикс `{api_ua} {http_user_agent}`

### На каких потоках действует флаг?

#### Reply options

- 1) Только topup/refill / «Сгенерировать N» (новые строки в пул)
- 2) Ещё и `renewAutoRows` (обновление отмеченных auto_renew)
- 3) Ещё и donor mode «свежий» (одноразовый generate без пула)
- 4) Все три (1+2+3)

#### Users intend / answer / option selected

4 — все три потока

### Имя ключа в schema

#### Reply options

- `ua_autogen_include_default` (checkbox, default false)
- `ua_include_http_default` (checkbox, default false)
- Своё имя

#### Users intend / answer / option selected

`ua_autogen_include_default` (checkbox, default false)
