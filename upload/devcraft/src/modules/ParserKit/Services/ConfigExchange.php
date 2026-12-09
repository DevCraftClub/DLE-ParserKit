<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;
use InvalidArgumentException;

/**
 * Файл настроек донора или шаблона. Ключи доступа в файл не входят.
 */
final class ConfigExchange {

	public const string KIND_DONOR    = 'parserkit-donor';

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
	 * Собирает структуру файла обмена для экспорта донора.
	 *
	 * @param   Donor  $donor  Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	public function donorFile(Donor $donor): array {
		$schemas = $donor->requestSchemas !== []
			? $donor->requestSchemas
			: $this->legacySchemas($donor);

		return [
			'kind'              => self::KIND_DONOR,
			'version'           => 2,
			'name'              => $donor->name,
			'url'               => $donor->url,
			'parse_type'        => $donor->parse_type,
			'active'            => $donor->active,
			'allow_all_records' => $donor->allow_all_records,
			'user_agent_mode'   => $donor->user_agent_mode,
			'user_agent_custom' => $donor->user_agent_custom ?? '',
			'auth'              => $this->publicPool($donor->authPool()),
			'request_context'   => $donor->requestContext(),
			'schemas'           => array_map(fn (RequestSchema $s): array => $this->schemaToFile($s), $schemas),
		];
	}

	/**
	 * Схемы из полей старого донора (если строк requestSchemas ещё нет).
	 *
	 * @param   Donor  $donor  Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	private function legacySchemas(Donor $donor): array {
		$payloads = RequestSchemaLegacyCopy::schemasFromLegacy([
			'url' => $donor->url,
		]);

		return array_map(
			fn (array $row): RequestSchema => $this->schemaFromArray($row),
			$payloads,
		);
	}

	/**
	 * Схема в структуру файла настроек.
	 *
	 * @param   RequestSchema  $s
	 *
	 * @return array
	 */
	private function schemaToFile(RequestSchema $s): array {
		return [
			'prefix'               => $s->prefix,
			'title'                => $s->title,
			'kind'                 => $s->kind,
			'cardinality'          => $s->cardinality,
			'endpoint'             => $s->endpoint,
			'http_method'          => $s->http_method,
			'context_mode'         => $s->context_mode !== '' ? $s->context_mode : 'own',
			'request_params'       => $this->publicSchemaRows($s->requestParams()),
			'request_headers'      => $this->publicSchemaRows($s->requestHeaders()),
			'body_rows'            => $this->publicSchemaRows($s->bodyRows()),
			'search_source'        => $s->search_source,
			'search_schema_prefix' => $s->search_schema_prefix,
			'search_default'       => $s->search_default ?? '',
			'primary_key_path'     => $s->primary_key_path ?? '',
			'list_node'            => $s->list_node,
			'schema'               => $this->publicSchemaFields($s->schemaFields()),
			'sample_record'        => $this->scrubSampleRecord($s->sampleTree()),
			'last_probe_status'    => $s->last_probe_status,
		];
	}

	/**
	 * Образец опроса в файле выгрузки — без секретных ключей (импорт всё равно обнуляет).
	 *
	 * @param   array<string, mixed>|null  $tree
	 *
	 * @return array<string, mixed>|null
	 */
	private function scrubSampleRecord(?array $tree): ?array {
		if ($tree === NULL) {
			return NULL;
		}

		$scrubbed = $this->scrubStructuredValue($tree);

		return is_array($scrubbed) ? $scrubbed : [];
	}

	/**
	 * Поля схемы в выгрузке: пути сохранить, sample у секретных путей/подписей обнулить.
	 *
	 * @param   list<array<string, mixed>>  $fields
	 *
	 * @return list<array<string, mixed>>
	 */
	private function publicSchemaFields(array $fields): array {
		foreach ($fields as $i => $row) {
			if (!is_array($row)) {
				continue;
			}

			$path  = strtolower(trim((string) ($row['path'] ?? '')));
			$label = strtolower(trim((string) ($row['label'] ?? '')));
			$leaf  = $path;

			if ($path !== '' && str_contains($path, '.')) {
				$leaf = substr($path, (int) strrpos($path, '.') + 1);
			}

			if (
				($path !== '' && $this->isSecretLabel($path))
				|| ($leaf !== '' && $this->isSecretLabel($leaf))
				|| ($label !== '' && $this->isSecretLabel($label))
			) {
				$fields[$i]['sample'] = NULL;
			}
		}

		return $fields;
	}

	/**
	 * Убирает значения секретных ключей из рядов параметров/заголовков/тела.
	 *
	 * @param   list<array<string, mixed>>  $rows
	 *
	 * @return list<array<string, mixed>>
	 */
	private function publicSchemaRows(array $rows): array {
		foreach ($rows as $i => $row) {
			if (!is_array($row)) {
				continue;
			}

			foreach (self::SECRET_KEYS as $key) {
				if (array_key_exists($key, $row)) {
					$rows[$i][$key] = is_array($row[$key]) ? [] : '';
				}
			}

			$label = strtolower(trim((string) (
				$row['name']
				?? $row['header_name']
				   ?? $row['param_name']
				      ?? $row['field_name']
				         ?? ''
			)));

			if ($label !== '' && $this->isSecretLabel($label)) {
				if (array_key_exists('value', $rows[$i])) {
					$rows[$i]['value'] = is_array($rows[$i]['value'] ?? NULL) ? [] : '';
				}
			} elseif (array_key_exists('value', $rows[$i])) {
				// JSON/структуры в значении — вычистить вложенные секретные ключи.
				$rows[$i]['value'] = $this->scrubStructuredValue($rows[$i]['value']);
			}
		}

		return $rows;
	}

	/**
	 * Определяет, является ли метка поля секретом.
	 *
	 * @param   string  $label  Метка поля.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function isSecretLabel(string $label): bool {
		return preg_match('/(api[_-]?key|token|secret|password|authorization|auth)/', $label) === 1;
	}

	/**
	 * Рекурсивная очистка секретных ключей в массивах и JSON-строках.
	 *
	 * @param   mixed  $value  Значение для преобразования.
	 *
	 * @return mixed Значение типа mixed.
	 */
	private function scrubStructuredValue(mixed $value): mixed {
		if (is_array($value)) {
			$out = [];

			foreach ($value as $key => $child) {
				if ($this->isSecretLabel(strtolower((string) $key)) || in_array((string) $key, self::SECRET_KEYS, TRUE)) {
					$out[$key] = is_array($child) ? [] : '';
					continue;
				}

				$out[$key] = $this->scrubStructuredValue($child);
			}

			return $out;
		}

		if (!is_string($value)) {
			return $value;
		}

		$trim = trim($value);

		if ($trim === '' || ($trim[0] !== '{' && $trim[0] !== '[')) {
			return $value;
		}

		$decoded = json_decode($trim, TRUE);

		if (!is_array($decoded)) {
			return $value;
		}

		$json = json_encode(
			$this->scrubStructuredValue($decoded),
			JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES,
		);

		return is_string($json) ? $json : '';
	}

	/**
	 * Схема из массива файла настроек.
	 *
	 * @param   array  $row  Строка данных.
	 *
	 * @return RequestSchema
	 */
	private function schemaFromArray(array $row): RequestSchema {
		$s                       = new RequestSchema();
		$s->kind                 = (string) ($row['kind'] ?? RequestSchema::KIND_CUSTOM);
		$s->cardinality          = (string) ($row['cardinality'] ?? RequestSchema::MANY);
		$s->prefix               = (string) ($row['prefix'] ?? '');
		$s->title                = (string) ($row['title'] ?? '');
		$s->endpoint             = (string) ($row['endpoint'] ?? '');
		$s->http_method          = (string) ($row['http_method'] ?? 'GET');
		$s->context_mode         = (new DonorRequestContext())->normalizeMode($row['context_mode'] ?? 'own');
		$s->search_source        = (string) ($row['search_source'] ?? '');
		$s->search_schema_prefix = (string) ($row['search_schema_prefix'] ?? '');
		$s->search_default       = trim((string) ($row['search_default'] ?? '')) !== '' ? $row['search_default'] : NULL;
		$s->primary_key_path     = trim((string) ($row['primary_key_path'] ?? '')) !== '' ? $row['primary_key_path'] : NULL;
		$s->list_node            = trim((string) ($row['list_node'] ?? '')) !== '' ? $row['list_node'] : NULL;
		$s->sort_order           = (int) ($row['sort_order'] ?? 0);
		$s->last_probe_status    = (string) ($row['last_probe_status'] ?? 'never');
		$s->last_probe_error     = trim((string) ($row['last_probe_error'] ?? '')) !== '' ? $row['last_probe_error'] : NULL;
		$s->last_probed_at       = trim((string) ($row['last_probed_at'] ?? '')) !== '' ? $row['last_probed_at'] : NULL;

		$params  = $row['request_params_json'] ?? $row['request_params'] ?? '[]';
		$headers = $row['request_headers_json'] ?? $row['request_headers'] ?? '[]';
		$s->replaceRequestParams(is_array($params) ? $params : (json_decode((string) $params, TRUE) ? : []));
		$s->replaceRequestHeaders(is_array($headers) ? $headers : (json_decode((string) $headers, TRUE) ? : []));
		$body = $row['body_json'] ?? $row['body_rows'] ?? '';
		$s->replaceBodyRows(is_array($body) ? $body : (json_decode((string) $body, TRUE) ? : []));
		$fields = $row['schema_json'] ?? $row['schema'] ?? [];
		$s->replaceSchemaFields(is_array($fields) ? $fields : (json_decode((string) $fields, TRUE) ? : []));
		$sample = $row['sample_record_json'] ?? $row['sample_record'] ?? NULL;
		$s->replaceSampleTree(is_array($sample) ? $sample : (json_decode((string) $sample, TRUE) ? : NULL));

		return $s;
	}

	/**
	 * Шаблон в структуру файла настроек.
	 *
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   string        $donorName
	 *
	 * @return array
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
	 * Читает значение из хранилища.
	 *
	 * @param   array|string  $raw  Сырые данные.
	 *
	 * @return array
	 */
	public function read(array|string $raw): array {
		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : [];
		}

		if ($raw === []) {
			throw new InvalidArgumentException(__('Файл пустой или повреждён'));
		}

		$kind = (string) ($raw['kind'] ?? '');

		if ($kind !== self::KIND_DONOR && $kind !== self::KIND_TEMPLATE) {
			throw new InvalidArgumentException(__('В файле нет настроек донора или шаблона'));
		}

		return $raw;
	}

	/**
	 * Проверяет kind файла настроек.
	 *
	 * @param   array   $file  Массив параметров.
	 * @param   string  $kind  Строковое значение.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function requireKind(array $file, string $kind): void {
		if ((string) ($file['kind'] ?? '') !== $kind) {
			throw new InvalidArgumentException(
				$kind === self::KIND_DONOR
					? __('Нужен файл донора')
					: __('Нужен файл шаблона'),
			);
		}
	}

	/**
	 * Свободное имя: само название, затем «Название (2)».
	 *
	 * @param   string    $base     Базовый URL.
	 * @param   callable  $isTaken  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	public function freeName(string $base, callable $isTaken): string {
		$base = trim($base);

		if ($base === '') {
			$base = __('Без имени');
		}

		if (!$isTaken($base)) {
			return $base;
		}

		$n = 2;

		do {
			$name = $base . ' (' . $n . ')';
			$n++;
		} while ($isTaken($name));

		return $name;
	}

	/**
	 * Имя файла выгрузки настроек.
	 *
	 * @param   string  $title   Строковое значение.
	 * @param   string  $suffix  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	public function downloadName(string $title, string $suffix): string {
		$raw = preg_replace('/[^\p{L}\p{N}_-]+/u', '-', trim($title)) ?? '';
		$raw = trim((string) $raw, '-');

		if ($raw === '') {
			$raw = 'config';
		}

		return $raw . '-' . $suffix . '.json';
	}

	/**
	 * Заполняет донора из файла. Секреты из файла не берутся.
	 *
	 * @param   Donor  $donor              Параметр метода.
	 * @param   array  $file               Массив параметров.
	 * @param   bool   $keepStoredSecrets  Логический флаг.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function fillDonor(Donor $donor, array $file, bool $keepStoredSecrets): void {
		$this->requireKind($file, self::KIND_DONOR);
		$name = trim((string) ($file['name'] ?? ''));
		$url  = trim((string) ($file['url'] ?? ''));

		if ($name === '' || $url === '') {
			throw new InvalidArgumentException(__('В файле нет названия или адреса списка'));
		}

		$donor->name              = $name;
		$donor->url               = $url;
		$donor->parse_type        = trim((string) ($file['parse_type'] ?? 'feed')) ? : 'feed';
		$donor->active            = !array_key_exists('active', $file) || !empty($file['active']);
		$donor->allow_all_records = array_key_exists('allow_all_records', $file) && !empty($file['allow_all_records']);

		$uaMode                   = trim((string) ($file['user_agent_mode'] ?? 'fixed'));
		$donor->user_agent_mode   = in_array($uaMode, ['fixed', 'pool', 'fresh'], TRUE) ? $uaMode : 'fixed';
		$uaCustom                 = trim((string) ($file['user_agent_custom'] ?? ''));
		$donor->user_agent_custom = $uaCustom !== '' ? $uaCustom : NULL;

		$pool = $this->poolFromFile($file, $keepStoredSecrets, $donor->authPool());
		$donor->replaceAuthPool($pool);

		$context = is_array($file['request_context'] ?? NULL) ? $file['request_context'] : [];
		$donor->replaceRequestContext($context);

		$schemas               = $this->schemasFromFile($file, $donor);
		$donor->requestSchemas = $schemas;
	}

	/**
	 * Пул способов входа из файла настроек.
	 *
	 * @param   array  $file  Содержимое файла настроек.
	 * @param   bool   $keepStoredSecrets
	 * @param   array  $storedPool
	 *
	 * @return array
	 */
	private function poolFromFile(array $file, bool $keepStoredSecrets, array $storedPool): array {
		$auth = is_array($file['auth'] ?? NULL) ? $file['auth'] : [];

		if (array_key_exists('methods', $auth) && is_array($auth['methods'])) {
			$pool = $this->publicPool((new DonorRequestAuth())->normalizePool($auth));
		} else {
			$pool = $this->publicPool(RequestSchemaLegacyCopy::poolFromAuth($auth));
		}

		if ($keepStoredSecrets) {
			$pool = $this->keepPoolSecrets($pool, $storedPool);
		}

		return $pool;
	}

	/**
	 * Подставляет сохранённые секреты пула, если в форме пусто.
	 *
	 * @param   array  $pool  Пул способов входа.
	 * @param   array  $stored  Сохранённое значение.
	 *
	 * @return array
	 */
	public function keepPoolSecrets(array $pool, array $stored): array {
		$methods       = $pool['methods'] ?? [];
		$storedMethods = [];

		foreach ($stored['methods'] ?? [] as $storedMethod) {
			if (is_array($storedMethod)) {
				$storedMethods[] = $storedMethod;
			}
		}

		$byId          = [];
		$byFingerprint = [];

		foreach ($storedMethods as $storedMethod) {
			$id = trim((string) ($storedMethod['id'] ?? ''));

			if ($id !== '') {
				$byId[$id] = $storedMethod;
			}

			$fp = $this->authFingerprint($storedMethod);

			if ($fp === '') {
				continue;
			}

			// Коллизия отпечатков — уникальное сопоставление по fp недоступно.
			if (array_key_exists($fp, $byFingerprint)) {
				$byFingerprint[$fp] = FALSE;

				continue;
			}

			$byFingerprint[$fp] = $storedMethod;
		}

		foreach ($methods as $i => $method) {
			if (!is_array($method)) {
				continue;
			}

			$match = NULL;
			$id    = trim((string) ($method['id'] ?? ''));

			if ($id !== '' && isset($byId[$id])) {
				$match = $byId[$id];
			} else {
				$fp = $this->authFingerprint($method);

				// При коллизии отпечатка — только id; индексный запасной путь не используем.
				if ($fp !== '' && isset($byFingerprint[$fp]) && is_array($byFingerprint[$fp])) {
					$match = $byFingerprint[$fp];
				}
			}

			if (!is_array($match)) {
				continue;
			}

			foreach (self::SECRET_KEYS as $key) {
				$incoming    = trim((string) ($method[$key] ?? ''));
				$storedValue = (string) ($match[$key] ?? '');

				if ($incoming === '' && $storedValue !== '') {
					$methods[$i][$key] = $storedValue;
				}
			}
		}

		$pool['methods'] = $methods;

		return $pool;
	}

	/**
	 * Отпечаток способа входа без секретов: тип + поля назначения.
	 *
	 * @param   array  $method  Массив параметров.
	 *
	 * @return string Строковый результат.
	 */
	public function authFingerprint(array $method): string {
		$type = (string) ($method['type'] ?? '');

		if ($type === '' || $type === 'none') {
			return '';
		}

		// Без UI-имени: переименование не ломает сопоставление секретов.
		return implode('|', [
			$type,
			(string) ($method['token_url'] ?? ''),
			(string) ($method['client_id'] ?? ''),
			(string) ($method['scope'] ?? ''),
			(string) ($method['param_name'] ?? ''),
			(string) ($method['header_name'] ?? ''),
			(string) ($method['field_name'] ?? ''),
			(string) ($method['username'] ?? ''),
		]);
	}

	/**
	 * Список схем из файла настроек.
	 *
	 * @param   array  $file  Содержимое файла настроек.
	 * @param   Donor  $donor  Донор.
	 *
	 * @return array
	 */
	private function schemasFromFile(array $file, Donor $donor): array {
		if (array_key_exists('schemas', $file) && is_array($file['schemas'])) {
			$rows = [];

			foreach ($file['schemas'] as $row) {
				if (!is_array($row)) {
					continue;
				}

				$rows[] = $this->schemaFromArray($row);
			}

			return $rows;
		}

		$legacy = [
			'url'                         => $donor->url,
			'record_url'                  => (string) ($file['record_url'] ?? ''),
			'query_key_path'              => (string) ($file['query_key_path'] ?? ''),
			'single_key_path'             => (string) ($file['single_key_path'] ?? ''),
			'http_method'                 => (string) ($file['http_method'] ?? 'GET'),
			'record_http_method'          => (string) ($file['record_http_method'] ?? 'GET'),
			'request_params_json'         => $file['request_params'] ?? '[]',
			'request_headers_json'        => $file['request_headers'] ?? '[]',
			'request_body'                => (string) ($file['request_body'] ?? ''),
			'record_request_headers_json' => $file['record_request_headers'] ?? '[]',
			'record_request_body'         => (string) ($file['record_request_body'] ?? ''),
			'list_node'                   => $file['list_node'] ?? NULL,
			'search_default'              => (string) ($file['search_default'] ?? ''),
			'search_source'               => (string) ($file['search_source'] ?? 'title'),
			'schema_json'                 => $file['schema'] ?? [],
			'sample_record_json'          => NULL,
			'last_probe_status'           => 'never',
			'last_probe_error'            => NULL,
			'last_probed_at'              => NULL,
		];
		$rows   = RequestSchemaLegacyCopy::schemasFromLegacy($legacy, trim((string) ($file['query_key_path'] ?? '')));

		return array_map(fn (array $r): RequestSchema => $this->schemaFromArray($r), $rows);
	}

	/**
	 * Заполняет новость по шаблону и записи.
	 *
	 * @param   FillTemplate  $template  Текст шаблона Twig.
	 * @param   array         $file      Массив параметров.
	 * @param   int           $donorId   Целое число.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function fillTemplate(FillTemplate $template, array $file, int $donorId): void {
		$this->requireKind($file, self::KIND_TEMPLATE);
		$name = trim((string) ($file['name'] ?? ''));

		if ($name === '' || $donorId <= 0) {
			throw new InvalidArgumentException(__('В файле нет названия шаблона или донора'));
		}

		$template->donor_id           = $donorId;
		$template->name               = $name;
		$template->condition_relation = (string) ($file['condition_relation'] ?? 'and');
		$template->template_type      = trim((string) ($file['template_type'] ?? '')) ? : 'addnews,editnews';
		$template->list_label_expr    = (string) ($file['list_label_expr'] ?? '');
		$template->active             = !array_key_exists('active', $file) || !empty($file['active']);

		$condition = $file['condition'] ?? [];
		$template->setConditionArray(is_array($condition) ? $condition : []);

		$graph                 = $file['field_graph'] ?? [];
		$template->field_graph = (string) json_encode(is_array($graph) ? $graph : [], JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Имя донора из файла настроек.
	 *
	 * @param   array  $file  Содержимое файла настроек.
	 *
	 * @return string
	 */
	public function donorNameOf(array $file): string {
		return trim((string) ($file['donor_name'] ?? ''));
	}

	/**
	 * Пул способов входа без секретов.
	 *
	 * @param   array  $pool  Пул способов входа.
	 *
	 * @return array
	 */
	public function publicPool(array $pool): array {
		$pool    = (new DonorRequestAuth())->normalizePool($pool);
		$methods = $pool['methods'] ?? [];

		foreach ($methods as $i => $method) {
			foreach (self::SECRET_KEYS as $key) {
				$methods[$i][$key] = '';
			}

			// Текст ошибки запроса не уезжает в выгрузку / публичный набор.
			$methods[$i]['last_error'] = '';
		}

		$pool['methods'] = $methods;

		return $pool;
	}

	/**
	 * Способ входа без секретов (для UI/файла).
	 *
	 * @param   array  $auth  Способ входа.
	 *
	 * @return array
	 */
	public function publicAuth(array $auth): array {
		$auth = (new DonorRequestAuth())->normalize($auth);

		foreach (self::SECRET_KEYS as $key) {
			$auth[$key] = '';
		}

		return $auth;
	}

	/**
	 * Подставляет сохранённые секреты одного способа входа.
	 *
	 * @param   array  $incoming  Входящие данные формы.
	 * @param   array  $stored  Сохранённое значение.
	 *
	 * @return array
	 */
	public function keepSecrets(array $incoming, array $stored): array {
		foreach (self::SECRET_KEYS as $key) {
			$incoming[$key] = (string) ($stored[$key] ?? '');
		}

		return $incoming;
	}

}
