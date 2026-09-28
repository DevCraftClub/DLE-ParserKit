<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Поле схемы донора.
 */
final class DiscoveredField {

	public function __construct(
		public readonly string $path,
		public readonly string $label,
		public readonly ?string $sample = NULL,
		public readonly bool $present = true,
	) {}

	/**
	 * @return array{path:string,label:string,sample:?string,present:bool}
	 */
	public function toArray(): array {
		return [
			'path'    => $this->path,
			'label'   => $this->label,
			'sample'  => $this->sample,
			'present' => $this->present,
		];
	}

	/**
	 * @param   array<string, mixed>  $row
	 */
	public static function fromArray(array $row): self {
		return new self(
			path   : (string) ($row['path'] ?? ''),
			label  : (string) ($row['label'] ?? $row['path'] ?? ''),
			sample : isset($row['sample'])? (string) $row['sample'] : NULL,
			present: !empty($row['present']),
		);
	}

}
