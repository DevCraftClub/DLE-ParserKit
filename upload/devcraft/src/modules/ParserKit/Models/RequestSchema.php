<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Relation\BelongsTo;
use Cycle\Annotated\Annotation\Table\Index;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\RequestSchemaRepository;
use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;
use InvalidArgumentException;

/**
 * Схема запроса одного донора (`{prefix}_parserkit_request_schemas`).
 * Таблица найденных путей остаётся схемой и лежит в schema_json.
 */
#[Entity(role: 'parserkit_request_schema', repository: RequestSchemaRepository::class, table: 'parserkit_request_schemas')]
#[Index(columns: ['donor_id', 'prefix'], unique: TRUE, name: 'idx_parserkit_req_schema_prefix')]
#[Index(columns: ['donor_id', 'sort_order'], name: 'idx_parserkit_req_schema_sort')]
class RequestSchema extends AbstractEntity {

	public const string KIND_LIST     = 'list';

	public const string KIND_SINGLE   = 'single';

	public const string KIND_CUSTOM   = 'custom';

	public const string MANY          = 'many';

	public const string ONE           = 'one';

	public const string PREFIX_QUERY  = 'query';

	public const string PREFIX_SINGLE = 'single';

	/** @var list<string> */
	public const array BODY_TYPES = ['string', 'number', 'bool', 'news', 'json'];

	#[Column(type: 'integer', unsigned: TRUE)]
	public int $donor_id = 0;

	#[Column(type: 'string(16)', default: 'custom')]
	public string $kind = self::KIND_CUSTOM;

	#[Column(type: 'string(8)', default: 'many')]
	public string $cardinality = self::MANY;

	#[Column(type: 'string(64)')]
	public string $prefix = '';

	#[Column(type: 'string(150)')]
	public string $title = '';

	/** Путь от основного адреса. Пустая строка — запрос по самому адресу. */
	#[Column(type: 'string(500)', default: '')]
	public string $endpoint = '';

	#[Column(type: 'string(8)', default: 'GET')]
	public string $http_method = 'GET';

	#[Column(type: 'text')]
	public string $request_params_json = '[]';

	#[Column(type: 'text')]
	public string $request_headers_json = '[]';

	/** Строки тела: имя, тип, значение. Перед отправкой собираются в одну строку JSON. */
	#[Column(type: 'text')]
	public string $body_json = '[]';

	/** Поле новости для {search}. Пусто, если фраза берётся из ключа другой схемы. */
	#[Column(type: 'string(64)', default: '')]
	public string $search_source = '';

	/** Префикс другой схемы запроса этого донора, чей первичный ключ подставляется в {search}. */
	#[Column(type: 'string(64)', default: '')]
	public string $search_schema_prefix = '';

	#[Column(type: 'string(255)', nullable: TRUE)]
	public ?string $search_default = NULL;

	#[Column(type: 'string(255)', nullable: TRUE)]
	public ?string $primary_key_path = NULL;

	#[Column(type: 'string(255)', nullable: TRUE)]
	public ?string $list_node = NULL;

	#[Column(type: 'longText')]
	public string $schema_json = '[]';

	#[Column(type: 'longText', nullable: TRUE)]
	public ?string $sample_record_json = NULL;

	#[Column(type: 'string(16)', default: 'never')]
	public string $last_probe_status = 'never';

	#[Column(type: 'text', nullable: TRUE)]
	public ?string $last_probe_error = NULL;

	#[Column(type: 'datetime', nullable: TRUE)]
	public ?DateTimeImmutable $last_probed_at = NULL;

	#[Column(type: 'integer', unsigned: TRUE, default: 0)]
	public int $sort_order = 0;

	#[BelongsTo(
		target     : Donor::class,
		innerKey   : 'donor_id',
		cascade    : FALSE,
		fkCreate   : FALSE,
		indexCreate: FALSE,
	)]
	public ?Donor $donor = NULL;

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct() {
		$this->createdAt = new DateTimeImmutable();
	}

	/**
	 * Проверяет допустимость префикса схемы.
	 */
	public static function checkPrefix(string $prefix, bool $reservedAllowed = FALSE): void {
		if ($prefix === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $prefix)) {
			throw new InvalidArgumentException(__('Префикс схемы запроса: латиница, цифры и знак подчёркивания, начинается с буквы или подчёркивания.'));
		}

		if (!$reservedAllowed && ($prefix === self::PREFIX_QUERY || $prefix === self::PREFIX_SINGLE)) {
			throw new InvalidArgumentException(__('Префиксы query и single закреплены за списком и одиночной записью.'));
		}
	}

	/**
	 * Префикс нельзя менять после сохранения.
	 */
	public function prefixLocked(): bool {
		return $this->id() > 0;
	}

	/**
	 * Схема возвращает много записей.
	 */
	public function isMany(): bool {
		return $this->cardinality === self::MANY;
	}

	/**
	 * @return list<array{path:string,label:string,sample:?string,present:bool,role:string,is_terminal:bool,alias:?string,data_type:string}>
	 */
	public function schemaFields(): array {
		$decoded = json_decode($this->schema_json, TRUE);

		if (!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach ($decoded as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if ($path === '') {
				continue;
			}

			$out[] = DiscoveredField::fromArray($row)->toArray();
		}

		return DiscoveredField::dedupeList($out);
	}

	/**
	 * @param   list<array<string, mixed>>  $fields
	 */
	public function replaceSchemaFields(array $fields): void {
		$normalized = [];

		foreach ($fields as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if ($path === '') {
				continue;
			}

			$normalized[] = DiscoveredField::fromArray($row)->toArray();
		}

		$normalized        = DiscoveredField::dedupeList($normalized);
		$this->schema_json = (string) json_encode(array_values($normalized), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Схема полей уже собрана опросом.
	 */
	public function fieldSchemaReady(): bool {
		return $this->schemaFields() !== [];
	}

	/**
	 * @return list<array{name:string,value:string,mode:string,source:string}>
	 */
	public function requestParams(): array {
		return $this->decodeParamList($this->request_params_json);
	}

	/**
	 * @param   list<array<string, mixed>>  $params
	 */
	public function replaceRequestParams(array $params): void {
		$this->request_params_json = $this->encodeParamList($params);
	}

	/**
	 * @return list<array{name:string,value:string,mode:string,source:string}>
	 */
	public function requestHeaders(): array {
		return $this->decodeParamList($this->request_headers_json);
	}

	/**
	 * @param   list<array<string, mixed>>  $headers
	 */
	public function replaceRequestHeaders(array $headers): void {
		$this->request_headers_json = $this->encodeParamList($headers);
	}

	/**
	 * @return list<array{name:string,type:string,value:string,source:string}>
	 */
	public function bodyRows(): array {
		$decoded = json_decode($this->body_json, TRUE);

		if (!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach ($decoded as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));
			$type = (string) ($row['type'] ?? 'string');

			if ($name === '' || !in_array($type, self::BODY_TYPES, TRUE)) {
				continue;
			}

			$out[] = [
				'name'   => $name,
				'type'   => $type,
				'value'  => (string) ($row['value'] ?? ''),
				'source' => (string) ($row['source'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   list<array<string, mixed>>  $rows
	 */
	public function replaceBodyRows(array $rows): void {
		$normalized = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));
			$type = (string) ($row['type'] ?? 'string');

			if ($name === '' || !in_array($type, self::BODY_TYPES, TRUE)) {
				continue;
			}

			$normalized[] = [
				'name'   => $name,
				'type'   => $type,
				'value'  => (string) ($row['value'] ?? ''),
				'source' => trim((string) ($row['source'] ?? '')),
			];
		}

		$this->body_json = (string) json_encode(array_values($normalized), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function sampleTree(): ?array {
		if ($this->sample_record_json === NULL || $this->sample_record_json === '') {
			return NULL;
		}

		$decoded = json_decode($this->sample_record_json, TRUE);

		return is_array($decoded) ? $decoded : NULL;
	}

	/**
	 * @param   array<string, mixed>|null  $tree
	 */
	public function replaceSampleTree(?array $tree): void {
		if ($tree === NULL) {
			$this->sample_record_json = NULL;

			return;
		}

		$this->sample_record_json = (string) json_encode($tree, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Сбрасывает снимок опроса.
	 */
	public function clearProbe(): void {
		$this->schema_json        = '[]';
		$this->list_node          = NULL;
		$this->primary_key_path   = NULL;
		$this->sample_record_json = NULL;
		$this->last_probe_status  = 'never';
		$this->last_probe_error   = NULL;
		$this->last_probed_at     = NULL;
	}

	/**
	 * @return list<array{name:string,value:string,mode:string,source:string}>
	 */
	private function decodeParamList(string $json): array {
		$decoded = json_decode($json, TRUE);

		if (!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach ($decoded as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$out[] = [
				'name'   => $name,
				'value'  => (string) ($row['value'] ?? ''),
				'mode'   => (($row['mode'] ?? '') === 'dynamic') ? 'dynamic' : 'predefined',
				'source' => (string) ($row['source'] ?? ''),
			];
		}

		return $out;
	}

	/**
	 * @param   list<array<string, mixed>>  $rows
	 */
	private function encodeParamList(array $rows): string {
		$normalized = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
				continue;
			}

			$dynamic      = ($row['mode'] ?? '') === 'dynamic';
			$normalized[] = [
				'name'   => $name,
				'value'  => $dynamic ? '' : (string) ($row['value'] ?? ''),
				'mode'   => $dynamic ? 'dynamic' : 'predefined',
				'source' => $dynamic ? trim((string) ($row['source'] ?? '')) : '',
			];
		}

		return (string) json_encode(array_values($normalized), JSON_UNESCAPED_UNICODE);
	}

}
