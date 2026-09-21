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
			__('Каркас модуля DLE-ParserKit под DevCraft Admin'),
		])
		->build(),
];
