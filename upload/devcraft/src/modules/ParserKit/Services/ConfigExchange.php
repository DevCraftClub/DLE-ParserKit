<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use RuntimeException;

/**
 * Файл настроек донора или шаблона. Ключи доступа в файл не входят.
 */
final class ConfigExchange {

	public const string KIND_DONOR = 'parserkit-donor';

	public const string KIND_TEMPLATE = 'parserkit-template';

	/** @var list<string> */
	public const array SECRET_KEYS = [
		'token',
		'password',
		'param_value',
		'header_value',
		'client_secret',
		'field_value',
	];

	/**
	 * @return array<string, mixed>
	 */
	public function donorFile(Donor $donor): array {
		$schemas = $donor->requestSchemas !== []
			? $donor->requestSchemas
			: $this->legacySchemas($donor);

		return [
			'kind'               => self::KIND_DONOR,
			'version'            => 2,
			'name'               => $donor->name,
			'url'                => $donor->url,
			'parse_type'         => $donor->parse_type,
			'active'             => $donor->active,
			'allow_all_records'  => $donor->allow_all_records,
			'user_agent_mode'    => $donor->user_agent_mode,
			'user_agent_custom'  => $donor->user_agent_custom ?? '',
			'auth'               => $this->publicPool($donor->authPool()),
			'schemas'            => array_map(fn(RequestSchema $s): array => $this->schemaToFile($s), $schemas),
		];
	}

	/**
	 * @return list<RequestSchema>
	 */
	private function legacySchemas(Donor $donor): array {
		return [];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function schemaToFile(RequestSchema $s): array {
		return [
			'prefix'               => $s->prefix,
			'title'                => $s->title,
			'kind'                 => $s->kind,
			'cardinality'          => $s->cardinality,
			'endpoint'             => $s->endpoint,
			'http_method'          => $s->http_method,
			'request_params'       => $s->requestParams(),
			'request_headers'      => $s->requestHeaders(),
			'body_rows'            => $s->bodyRows(),
			'search_source'        => $s->search_source,
			'search_schema_prefix' => $s->search_schema_prefix,
			'search_default'       => $s->search_default ?? '',
			'primary_key_path'     => $s->primary_key_path ?? '',
			'list_node'            => $s->list_node,
			'schema'               => $s->schemaFields(),
			'sample_record'        => $s->sampleTree(),
			'last_probe_status'    => $s->last_probe_status,
		];
	}

	/**
	 * @param   array<string, mixed>  $row
	 */
	private function schemaFromArray(array $row): RequestSchema {
		$s = new RequestSchema();
		$s->kind         = (string) ($row['kind'] ?? RequestSchema::KIND_CUSTOM);
		$s->cardinality  = (string) ($row['cardinality'] ?? RequestSchema::MANY);
		$s->prefix       = (string) ($row['prefix'] ?? '');
		$s->title        = (string) ($row['title'] ?? '');
		$s->endpoint     = (string) ($row['endpoint'] ?? '');
		$s->http_method  = (string) ($row['http_method'] ?? 'GET');
		$s->search_source        = (string) ($row['search_source'] ?? '');
		$s->search_schema_prefix = (string) ($row['search_schema_prefix'] ?? '');
		$s->search_default = trim((string) ($row['search_default'] ?? '')) !== ''? $row['search_default'] : NULL;
		$s->primary_key_path = trim((string) ($row['primary_key_path'] ?? '')) !== ''? $row['primary_key_path'] : NULL;
		$s->list_node    = trim((string) ($row['list_node'] ?? '')) !== ''? $row['list_node'] : NULL;
		$s->sort_order   = (int) ($row['sort_order'] ?? 0);
		$s->last_probe_status = (string) ($row['last_probe_status'] ?? 'never');
		$s->last_probe_error  = trim((string) ($row['last_probe_error'] ?? '')) !== ''? $row['last_probe_error'] : NULL;
		$s->last_probed_at    = trim((string) ($row['last_probed_at'] ?? '')) !== ''? $row['last_probed_at'] : NULL;

		$params  = $row['request_params_json'] ?? $row['request_params'] ?? '[]';
		$headers = $row['request_headers_json'] ?? $row['request_headers'] ?? '[]';
		$s->replaceRequestParams(is_array($params)? $params : (json_decode((string) $params, true) ?: []));
		$s->replaceRequestHeaders(is_array($headers)? $headers : (json_decode((string) $headers, true) ?: []));
		$body = $row['body_json'] ?? $row['body_rows'] ?? '';
		$s->replaceBodyRows(is_array($body)? $body : (json_decode((string) $body, true) ?: []));
		$fields = $row['schema_json'] ?? $row['schema'] ?? [];
		$s->replaceSchemaFields(is_array($fields)? $fields : (json_decode((string) $fields, true) ?: []));
		$sample = $row['sample_record_json'] ?? $row['sample_record'] ?? NULL;
		$s->replaceSampleTree(is_array($sample)? $sample : (json_decode((string) $sample, true) ?: NULL));

		return $s;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function templateFile(FillTemplate $template, string $donorName): array {
		return [
			'kind'               => self::KIND_TEMPLATE,
			'version'            => 1,
			'name'               => $template->name,
			'donor_name'         => $donorName,
			'condition'          => $template->getConditionArray(),
			'condition_relation' => $template->condition_relation,
			'template_type'      => $template->template_type,
			'field_graph'        => $template->getFieldGraphArray(),
			'list_label_expr'    => $template->list_label_expr,
			'active'             => $template->active,
		];
	}

	/**
	 * @param   array<string, mixed>|string  $raw
	 *
	 * @return array<string, mixed>
	 */
	public function read(array|string $raw): array {
		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		if($raw === []) {
			throw new RuntimeException(__('Файл пустой или повреждён'));
		}

		$kind = (string) ($raw['kind'] ?? '');

		if($kind !== self::KIND_DONOR && $kind !== self::KIND_TEMPLATE) {
			throw new RuntimeException(__('В файле нет настроек донора или шаблона'));
		}

		return $raw;
	}

	/**
	 * @param   array<string, mixed>  $file
	 */
	public function requireKind(array $file, string $kind): void {
		if((string) ($file['kind'] ?? '') !== $kind) {
			throw new RuntimeException(
				$kind === self::KIND_DONOR
					? __('Нужен файл донора')
					: __('Нужен файл шаблона'),
			);
		}
	}

	/**
	 * Свободное имя: само название, затем «Название (2)».
	 *
	 * @param   callable(string): bool  $isTaken
	 */
	public function freeName(string $base, callable $isTaken): string {
		$base = trim($base);

		if($base === '') {
			$base = __('Без имени');
		}

		if(!$isTaken($base)) {
			return $base;
		}

		$n = 2;

		do {
			$name = $base . ' (' . $n . ')';
			$n++;
		} while($isTaken($name));

		return $name;
	}

	public function downloadName(string $title, string $suffix): string {
		$raw = preg_replace('/[^\p{L}\p{N}_-]+/u', '-', trim($title)) ?? '';
		$raw = trim((string) $raw, '-');

		if($raw === '') {
			$raw = 'config';
		}

		return $raw . '-' . $suffix . '.json';
	}

	/**
	 * Заполняет донора из файла. Секреты из файла не берутся.
	 * При замене уже записанный ключ остаётся.
	 *
	 * @param   array<string, mixed>  $file
	 */
	public function fillDonor(Donor $donor, array $file, bool $keepStoredSecrets): void {
		$this->requireKind($file, self::KIND_DONOR);
		$name = trim((string) ($file['name'] ?? ''));
		$url = trim((string) ($file['url'] ?? ''));

		if($name === '' || $url === '') {
			throw new RuntimeException(__('В файле нет названия или адреса списка'));
		}

		$donor->name = $name;
		$donor->url = $url;
		$donor->parse_type = trim((string) ($file['parse_type'] ?? 'feed')) ?: 'feed';
		$donor->active = !array_key_exists('active', $file) || !empty($file['active']);
		$donor->allow_all_records = array_key_exists('allow_all_records', $file) && !empty($file['allow_all_records']);

		$uaMode = trim((string) ($file['user_agent_mode'] ?? 'fixed'));
		$donor->user_agent_mode = in_array($uaMode, ['fixed', 'pool', 'fresh'], true)? $uaMode : 'fixed';
		$uaCustom = trim((string) ($file['user_agent_custom'] ?? ''));
		$donor->user_agent_custom = $uaCustom !== ''? $uaCustom : NULL;

		$pool = $this->poolFromFile($file, $keepStoredSecrets, $donor->authPool());
		$donor->replaceAuthPool($pool);

		$schemas = $this->schemasFromFile($file, $donor);
		$donor->requestSchemas = $schemas;
	}

	/**
	 * @param   array<string, mixed>  $file
	 *
	 * @return array<string, mixed>
	 */
	private function poolFromFile(array $file, bool $keepStoredSecrets, array $storedPool): array {
		$auth = is_array($file['auth'] ?? NULL)? $file['auth'] : [];

		if(array_key_exists('methods', $auth) && is_array($auth['methods'])) {
			$pool = $this->publicPool((new DonorRequestAuth())->normalizePool($auth));
		} else {
			$pool = $this->publicPool(RequestSchemaLegacyCopy::poolFromAuth($auth));
		}

		if($keepStoredSecrets) {
			$pool = $this->keepPoolSecrets($pool, $storedPool);
		}

		return $pool;
	}

	/**
	 * @param   array<string, mixed>  $pool
	 * @param   array<string, mixed>  $stored
	 *
	 * @return array<string, mixed>
	 */
	private function keepPoolSecrets(array $pool, array $stored): array {
		$methods = $pool['methods'] ?? [];
		$storedMethods = $stored['methods'] ?? [];

		foreach($methods as $i => $method) {
			foreach(self::SECRET_KEYS as $key) {
				$storedValue = (string) ($storedMethods[$i][$key] ?? '');

				if($storedValue !== '') {
					$methods[$i][$key] = $storedValue;
				}
			}
		}

		$pool['methods'] = $methods;

		return $pool;
	}

	/**
	 * @param   array<string, mixed>  $file
	 *
	 * @return list<RequestSchema>
	 */
	private function schemasFromFile(array $file, Donor $donor): array {
		if(array_key_exists('schemas', $file) && is_array($file['schemas'])) {
			$rows = [];

			foreach($file['schemas'] as $row) {
				if(!is_array($row)) {
					continue;
				}

				$rows[] = $this->schemaFromArray($row);
			}

			return $rows;
		}

		$legacy = [
			'url'                     => $donor->url,
			'record_url'              => (string) ($file['record_url'] ?? ''),
			'query_key_path'          => (string) ($file['query_key_path'] ?? ''),
			'single_key_path'         => (string) ($file['single_key_path'] ?? ''),
			'http_method'             => (string) ($file['http_method'] ?? 'GET'),
			'record_http_method'      => (string) ($file['record_http_method'] ?? 'GET'),
			'request_params_json'     => $file['request_params'] ?? '[]',
			'request_headers_json'    => $file['request_headers'] ?? '[]',
			'request_body'            => (string) ($file['request_body'] ?? ''),
			'record_request_headers_json' => $file['record_request_headers'] ?? '[]',
			'record_request_body'     => (string) ($file['record_request_body'] ?? ''),
			'list_node'               => $file['list_node'] ?? NULL,
			'search_default'          => (string) ($file['search_default'] ?? ''),
			'search_source'           => (string) ($file['search_source'] ?? 'title'),
			'schema_json'             => $file['schema'] ?? [],
			'sample_record_json'      => NULL,
			'last_probe_status'       => 'never',
			'last_probe_error'        => NULL,
			'last_probed_at'          => NULL,
		];
		$rows = RequestSchemaLegacyCopy::schemasFromLegacy($legacy, trim((string) ($file['query_key_path'] ?? '')));

		return array_map(fn(array $r): RequestSchema => $this->schemaFromArray($r), $rows);
	}

	/**
	 * @param   array<string, mixed>  $file
	 */
	public function fillTemplate(FillTemplate $template, array $file, int $donorId): void {
		$this->requireKind($file, self::KIND_TEMPLATE);
		$name = trim((string) ($file['name'] ?? ''));

		if($name === '' || $donorId <= 0) {
			throw new RuntimeException(__('В файле нет названия шаблона или донора'));
		}

		$template->donor_id = $donorId;
		$template->name = $name;
		$template->condition_relation = (string) ($file['condition_relation'] ?? 'and');
		$template->template_type = trim((string) ($file['template_type'] ?? '')) ?: 'addnews,editnews';
		$template->list_label_expr = (string) ($file['list_label_expr'] ?? '');
		$template->active = !array_key_exists('active', $file) || !empty($file['active']);

		$condition = $file['condition'] ?? [];
		$template->setConditionArray(is_array($condition)? $condition : []);

		$graph = $file['field_graph'] ?? [];
		$template->field_graph = (string) json_encode(is_array($graph)? $graph : [], JSON_UNESCAPED_UNICODE);
	}

	public function donorNameOf(array $file): string {
		return trim((string) ($file['donor_name'] ?? ''));
	}

	/**
	 * @param   array<string, mixed>  $pool
	 *
	 * @return array<string, mixed>
	 */
	public function publicPool(array $pool): array {
		$pool = (new DonorRequestAuth())->normalizePool($pool);
		$methods = $pool['methods'] ?? [];

		foreach($methods as $i => $method) {
			foreach(self::SECRET_KEYS as $key) {
				$methods[$i][$key] = '';
			}
		}

		$pool['methods'] = $methods;

		return $pool;
	}

	/**
	 * @param   array<string, mixed>  $auth
	 *
	 * @return array<string, mixed>
	 */
	public function publicAuth(array $auth): array {
		$auth = (new DonorRequestAuth())->normalize($auth);

		foreach(self::SECRET_KEYS as $key) {
			$auth[$key] = '';
		}

		return $auth;
	}

	/**
	 * @param   array<string, mixed>  $incoming
	 * @param   array<string, string>  $stored
	 *
	 * @return array<string, mixed>
	 */
	public function keepSecrets(array $incoming, array $stored): array {
		foreach(self::SECRET_KEYS as $key) {
			$incoming[$key] = (string) ($stored[$key] ?? '');
		}

		return $incoming;
	}

}
