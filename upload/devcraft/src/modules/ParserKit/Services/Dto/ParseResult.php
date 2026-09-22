<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Результат разбора списка записей донора.
 */
final class ParseResult {

	/**
	 * @param   list<Record>  $records
	 */
	public function __construct(
		public readonly array $records,
		public readonly ?Record $selected = NULL,
	) {}

}
