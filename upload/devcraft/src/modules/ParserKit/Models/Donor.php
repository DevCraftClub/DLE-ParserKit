<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Table\Index;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\DonorRequestAuth;
use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;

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

	/** Адрес одной записи. {key} — ключ из списка. */
	#[Column(type: 'string(500)', nullable: true)]
	public ?string $record_url = NULL;

	#[Column(type: 'string(32)', default: 'feed')]
	public string $parse_type = 'feed';

	#[Column(type: 'string(255)', nullable: true)]
	public ?string $list_node = NULL;

	/** JSON: list<DiscoveredField>. */
	#[Column(type: 'text')]
	public string $schema_json = '[]';

	/** JSON: list<{name,value}> параметров запроса. */
	#[Column(type: 'text')]
	public string $request_params_json = '[]';

	/** JSON авторизации запроса к API. */
	#[Column(type: 'text')]
	public string $auth_json = '{}';

	#[Column(type: 'string(255)', nullable: true)]
	public ?string $search_default = NULL;

	/** JSON дерева образца записи после успешного probe/list. */
	#[Column(type: 'text', nullable: true)]
	public ?string $sample_record_json = NULL;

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
	 * @return list<array{path:string,label:string,sample:?string,present:bool,role:string,is_terminal:bool,alias:?string,data_type:string}>
	 */
	public function getSchemaFields(): array {
		$decoded = json_decode($this->schema_json, true);

		if(!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach($decoded as $row) {
			if(!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if($path === '') {
				continue;
			}

			$field = DiscoveredField::fromArray($row);
			$out[] = $field->toArray();
		}

		return DiscoveredField::dedupeList($out);
	}

	/**
	 * @param   list<array<string, mixed>>  $fields
	 */
	public function setSchemaFields(array $fields): void {
		$normalized = [];

		foreach($fields as $row) {
			if(!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if($path === '') {
				continue;
			}

			$normalized[] = DiscoveredField::fromArray($row)->toArray();
		}

		$normalized = DiscoveredField::dedupeList($normalized);
		$this->schema_json = (string) json_encode(array_values($normalized), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return list<array{name:string,value:string}>
	 */
	public function getRequestParams(): array {
		$decoded = json_decode($this->request_params_json, true);

		if(!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach($decoded as $row) {
			if(!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$out[] = [
				'name'  => $name,
				'value' => (string) ($row['value'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   list<array<string, mixed>>  $params
	 */
	public function setRequestParams(array $params): void {
		$normalized = [];

		foreach($params as $row) {
			if(!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$normalized[] = [
				'name'  => $name,
				'value' => (string) ($row['value'] ?? ''),
			];
		}

		$this->request_params_json = (string) json_encode(array_values($normalized), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return array<string, string>
	 */
	public function getAuth(): array {
		$decoded = json_decode($this->auth_json, true);

		return (new DonorRequestAuth())->normalize(is_array($decoded)? $decoded : []);
	}

	/**
	 * @param   array<string, mixed>  $auth
	 */
	public function setAuth(array $auth): void {
		$normalized = (new DonorRequestAuth())->normalize($auth);
		$this->auth_json = (string) json_encode($normalized, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getSampleRecord(): ?array {
		if($this->sample_record_json === NULL || $this->sample_record_json === '') {
			return NULL;
		}

		$decoded = json_decode($this->sample_record_json, true);

		return is_array($decoded)? $decoded : NULL;
	}

	/**
	 * @param   array<string, mixed>|null  $tree
	 */
	public function setSampleRecord(?array $tree): void {
		if($tree === NULL) {
			$this->sample_record_json = NULL;

			return;
		}

		$this->sample_record_json = (string) json_encode($tree, JSON_UNESCAPED_UNICODE);
	}

	public function hasSchema(): bool {
		return $this->getSchemaFields() !== [];
	}

	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'                   => $this->id(),
			'name'                 => $this->name,
			'url'                  => $this->url,
			'record_url'           => $this->record_url,
			'parse_type'           => $this->parse_type,
			'list_node'            => $this->list_node,
			'schema_json'          => $this->schema_json,
			'request_params_json'  => $this->request_params_json,
			'auth_json'            => $this->auth_json,
			'search_default'       => $this->search_default,
			'sample_record_json'   => $this->sample_record_json,
			'last_probe_status'    => $this->last_probe_status,
			'last_probe_error'     => $this->last_probe_error,
			'last_probed_at'       => $this->last_probed_at,
			'active'               => $this->active,
			default                => parent::getColumnVal($name),
		};
	}

}
