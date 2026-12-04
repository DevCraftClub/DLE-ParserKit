<?php

declare(strict_types=1);

use DevCraft\Builders\ChangelogBuilder;

/**
 * Журнал изменений ParserKit (первый публичный релиз).
 *
 * @return list<\DevCraft\Types\Changelog>
 */
return [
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
