<?php

declare(strict_types=1);

use DevCraft\Builders\ChangelogBuilder;

/**
 * Журнал изменений ParserKit.
 *
 * @return list<\DevCraft\Types\Changelog>
 */
return [
	ChangelogBuilder::create('200.0.0')
		->date('2026-09-21')
		->added([
			__('Модуль ParserKit: доноры feed, шаблоны заполнения, fill на форме новости'),
			__('Автообнаружение полей RSS/Atom/XML/JSON, конструктор карты полей'),
			__('Демо-сценарий RSS dle210.test + fixture tests/Fixtures/rss-dle210.xml'),
		])
		->build(),
];
