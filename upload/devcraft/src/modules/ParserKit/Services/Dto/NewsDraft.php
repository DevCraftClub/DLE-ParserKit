<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Черновик полей новости DLE после маппинга.
 */
final class NewsDraft {

	/**
	 * @param   array<string, string>  $fields
	 * @param   list<string>           $warnings
	 * @param   list<array<string, mixed>>  $rows
	 */
	public function __construct(
		public readonly array $fields,
		public readonly array $warnings = [],
		public readonly bool $needs_overwrite_confirm = false,
		public readonly array $rows = [],
	) {}

	/**
	 * Представление объекта массивом.
	 *
	 * @return array
	 */
	public function toArray(): array {
		return [
			'draft'                   => $this->fields,
			'rows'                    => $this->rows,
			'warnings'                => $this->warnings,
			'needs_overwrite_confirm' => $this->needs_overwrite_confirm,
		];
	}

}
