<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Снимок схемы полей донора после discoverSchema.
 */
final class SchemaSnapshot {

	/**
	 * @param   list<DiscoveredField>  $fields
	 * @param   list<string>           $list_node_candidates
	 * @param   list<string>           $primary_key_candidates
	 */
	public function __construct(
		public readonly string $list_node,
		public readonly array $fields,
		public readonly array $list_node_candidates = [],
		public readonly array $primary_key_candidates = [],
	) {}

	/**
	 * @return list<array{path:string,label:string,sample:?string,present:bool,role:string,is_terminal:bool}>
	 */
	public function fieldsToArray(): array {
		return array_map(static fn(DiscoveredField $f): array => $f->toArray(), $this->fields);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'list_node'              => $this->list_node,
			'list_node_candidates'   => $this->list_node_candidates,
			'fields'                 => $this->fieldsToArray(),
			'primary_key_candidates' => $this->primary_key_candidates,
		];
	}

}
