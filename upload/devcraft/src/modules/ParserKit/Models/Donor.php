<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Table\Index;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;

/**
 * Донор разбора (`{prefix}_parserkit_donors`).
 */
#[Entity(role: 'parserkit_donor', repository: DonorRepository::class, table: 'parserkit_donors')]
#[Index(columns: ['name'], unique: true, name: 'idx_parserkit_donor_name')]
class Donor extends AbstractEntity {

	#[Column(type: 'string(150)')]
	public string $name = '';

	#[Column(type: 'string(500)')]
	public string $url = '';

	#[Column(type: 'string(32)', default: 'feed')]
	public string $parse_type = 'feed';

	#[Column(type: 'string(255)', nullable: true)]
	public ?string $list_node = NULL;

	/** JSON: list<DiscoveredField>. */
	#[Column(type: 'text')]
	public string $schema_json = '[]';

	#[Column(type: 'string(16)', default: 'never')]
	public string $last_probe_status = 'never';

	#[Column(type: 'text', nullable: true)]
	public ?string $last_probe_error = NULL;

	#[Column(type: 'datetime', nullable: true)]
	public ?DateTimeImmutable $last_probed_at = NULL;

	#[Column(type: 'boolean', default: true)]
	public bool $active = true;

	public function __construct() {
		$this->createdAt = new DateTimeImmutable();
	}

	/**
	 * @return list<array{path:string,label:string,sample:?string,present:bool}>
	 */
	public function getSchemaFields(): array {
		$decoded = json_decode($this->schema_json, true);

		return is_array($decoded)? $decoded : [];
	}

	/**
	 * @param   list<array{path:string,label:string,sample:?string,present:bool}>  $fields
	 */
	public function setSchemaFields(array $fields): void {
		$this->schema_json = (string) json_encode(array_values($fields), JSON_UNESCAPED_UNICODE);
	}

	public function hasSchema(): bool {
		return $this->getSchemaFields() !== [];
	}

	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'                 => $this->id(),
			'name'               => $this->name,
			'url'                => $this->url,
			'parse_type'         => $this->parse_type,
			'list_node'          => $this->list_node,
			'schema_json'        => $this->schema_json,
			'last_probe_status'  => $this->last_probe_status,
			'last_probe_error'   => $this->last_probe_error,
			'last_probed_at'     => $this->last_probed_at,
			'active'             => $this->active,
			default              => parent::getColumnVal($name),
		};
	}

}
