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
	 */
	public function __construct(
		public readonly array $fields,
		public readonly array $warnings = [],
		public readonly bool $needs_overwrite_confirm = false,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'draft'                   => $this->fields,
			'warnings'                => $this->warnings,
			'needs_overwrite_confirm' => $this->needs_overwrite_confirm,
		];
	}

}
