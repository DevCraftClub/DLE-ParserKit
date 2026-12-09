<?php

declare(strict_types=1);

use DevCraft\Builders\ChangelogBuilder;

/**
 * Журнал изменений ParserKit.
 *
 * @return list<\DevCraft\Types\Changelog>
 */
return [
	ChangelogBuilder::create('210.2.0')
		->date('2026-12-09')
		->added([
			__('Общие настройки запроса на вкладке донора (заголовки, параметры, тело, cookie, прокси) и режимы «общие / свои / дополнить» на схемах'),
			__('Импорт cookie из вставки Netscape или строки Cookie'),
			__('Ручной пул прокси и режимы выкл / свой / из пула в исходящем HTTP'),
			__('Капча: 2captcha (reCAPTCHA v2 и Turnstile), пауза антиспама и окно для ручного токена'),
			__('Точки расширения под сателлит ParserKit: Extended'),
		])
		->changed([
			__('Версия пакета **210.2.0**'),
		])
		->build(),
	ChangelogBuilder::create('210.1.1')
		->date('2026-12-04')
		->added([
			__('Шифрование секретов донора в БД (`SecretBox`); краткий кэш ответа донора и лимит запросов на хост'),
			__('Лимиты Twig в карте полей, белый список MIME у удалённых файлов, потолок таймаута/объёма опроса'),
		])
		->changed([
			__('Версия пакета **210.1.1**; нужен DevCraft Admin **210.4.3**'),
			__('Ротация UA: бюджет времени ~10 с; секрет крона только POST или заголовок `X-ParserKit-Cron`'),
			__('`SettingsHandler` через `AbstractSettingsHandler` Core'),
		])
		->fixed([
			__('OAuth: потолок размера ответа; доп. блокировки SSRF; безопасный разбор DOM; `JSON_HEX_*` у User-Agents'),
			__('Форма новости: ответы fill печатают `_dc_debug` в консоль (как DevCraft.Ajax)'),
		])
		->build(),
	ChangelogBuilder::create('210.1.0')
		->date('2026-12-04')
		->added([
			__('Первый публичный релиз ParserKit для DevCraft Admin'),
			__('Доноры feed: схемы запроса, опрос, Twig-карта полей, заполнение на форме новости'),
			__('Шаблоны заполнения, набор способов входа, пул User-Agent'),
			__('Схема таблиц через Cycle ORM (без сырого DDL в install.xml)'),
			__('Раздел админки только для группы 1; обновление не затирает allow_groups'),
		])
		->build(),
];
