<?php

declare(strict_types=1);

use DevCraft\Builders\ChangelogBuilder;

/**
 * Журнал изменений ParserKit.
 *
 * @return list<\DevCraft\Types\Changelog>
 */
return [
	ChangelogBuilder::create('210.1.0')
		->date('2026-09-22')
		->added([
			__('Значения карты на Twig (условия, циклы, |date); окно схемы строки на Metro Window'),
			__('Параметры запроса донора и плейсхолдер {search}'),
			__('Авторизация донора: Bearer, имя и пароль, ключ в адресе, свой заголовок, OAuth2'),
			__('У донора два адреса: список ({search}) и карточка записи ({key})'),
			__('Alias и тип данных полей схемы; пути без числовых сегментов списка'),
			__('Подсветка сломанных ссылок на поля в таблице карты'),
		])
		->changed([
			__('Убран глобальный холст Rete; синтаксис {path}/[if_] заменён на Twig'),
			__('Версия пакета и User-Agent по умолчанию: 210.1.0'),
		])
		->removed([
			__('Локальные скрипты Rete и sync-rete-cdn'),
		])
		->build(),
	ChangelogBuilder::create('200.0.0')
		->date('2026-09-21')
		->added([
			__('Модуль ParserKit: доноры feed, шаблоны заполнения, fill на форме новости'),
			__('Автообнаружение полей RSS/Atom/XML/JSON, конструктор карты полей'),
			__('Демо-сценарий RSS dle210.test + fixture tests/Fixtures/rss-dle210.xml'),
		])
		->build(),
];
