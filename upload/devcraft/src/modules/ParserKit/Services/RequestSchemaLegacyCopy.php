<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Application;
use DevCraft\Modules\ParserKit\Models\RequestSchema;

/**
 * Переносит старого донора в схемы запроса, пока колонка record_url ещё есть.
 * Повторный запуск не создаёт вторую схему query.
 * ponytail: одноразовый SQL; QueryBuilder — после стабилизации схемы v2.
 */
final class RequestSchemaLegacyCopy {

	/**
	 * Копирует устаревшие схемы запроса в новую таблицу при необходимости.
	 * @return void Ничего не возвращает.
	 */
	public static function copyIfNeeded(): void {
		if(!defined('PREFIX') || !preg_match('/^[A-Za-z0-9_]+$/', (string) PREFIX)) {
			return;
		}

		$donors = PREFIX . '_parserkit_donors';
		$schemas = PREFIX . '_parserkit_request_schemas';
		$templates = PREFIX . '_parserkit_templates';
		$db = Application::instance()->database();
		$hasLegacy = $db->query(
			'SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :col',
			['table' => $donors, 'col' => 'record_url'],
		)->fetchAll();

		if((int) ($hasLegacy[0]['total'] ?? 0) < 1) {
			return;
		}

		self::ensureTable($schemas);
		$lastId = 0;
		$window = 50;

		while(true) {
			$rows = $db->query(
				'SELECT * FROM `' . $donors . '` WHERE id > :last ORDER BY id ASC LIMIT ' . $window,
				['last' => $lastId],
			)->fetchAll();

			if($rows === []) {
				break;
			}

			$ids = [];

			foreach($rows as $row) {
				if(is_array($row) && (int) ($row['id'] ?? 0) > 0) {
					$ids[] = (int) $row['id'];
				}
			}

			$existing = self::existingQueryDonorIds($db, $schemas, $ids);
			$keys = self::templateKeysForDonors($db, $templates, $ids);

			foreach($rows as $row) {
				if(!is_array($row)) {
					continue;
				}

				$donorId = (int) ($row['id'] ?? 0);

				if($donorId < 1) {
					continue;
				}

				$lastId = $donorId;

				if(isset($existing[$donorId])) {
					continue;
				}

				$key = $keys[$donorId] ?? '';
				$payloads = self::schemasFromLegacy($row, $key);
				$baseUrl = trim((string) ($payloads[0]['base_url'] ?? ''));

				foreach($payloads as $payload) {
					self::insertSchema($db, $schemas, $donorId, $payload);
				}

				$pool = self::poolFromAuth(json_decode((string) ($row['auth_json'] ?? ''), true));
				$db->query(
					'UPDATE `' . $donors . '` SET auth_json = :auth, url = :url WHERE id = :id',
					[
						'auth' => (string) json_encode($pool, JSON_UNESCAPED_UNICODE),
						'url'  => $baseUrl !== ''? $baseUrl : (string) ($row['url'] ?? ''),
						'id'   => $donorId,
					],
				);
			}
		}
	}

	/**
	 * Возвращает идентификаторы доноров, уже имеющих схему запроса.
	 *
	 * @param   object  $db        Параметр метода.
	 * @param   string  $schemas   Строковое значение.
	 * @param   array   $donorIds  Список идентификаторов доноров.
	 *
	 * @return array Массив результата.
	 */
	private static function existingQueryDonorIds(object $db, string $schemas, array $donorIds): array {
		if($donorIds === []) {
			return [];
		}

		$placeholders = [];
		$params = ['prefix' => RequestSchema::PREFIX_QUERY];

		foreach($donorIds as $i => $id) {
			$key = 'd' . $i;
			$placeholders[] = ':' . $key;
			$params[$key] = $id;
		}

		$rows = $db->query(
			'SELECT donor_id FROM `' . $schemas . '` WHERE prefix = :prefix AND donor_id IN (' . implode(',', $placeholders) . ')',
			$params,
		)->fetchAll();
		$out = [];

		foreach($rows as $row) {
			if(is_array($row)) {
				$out[(int) ($row['donor_id'] ?? 0)] = true;
			}
		}

		return $out;
	}

	/**
	 * Собирает ключи шаблонов для указанных доноров.
	 *
	 * @param   object  $db        Параметр метода.
	 * @param   string  $table     Строковое значение.
	 * @param   array   $donorIds  Список идентификаторов доноров.
	 *
	 * @return array Массив результата.
	 */
	private static function templateKeysForDonors(object $db, string $table, array $donorIds): array {
		if($donorIds === []) {
			return [];
		}

		$known = $db->query(
			'SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
			['table' => $table],
		)->fetchAll();

		if((int) ($known[0]['total'] ?? 0) < 1) {
			return [];
		}

		$placeholders = [];
		$params = [];

		foreach($donorIds as $i => $id) {
			$key = 'd' . $i;
			$placeholders[] = ':' . $key;
			$params[$key] = $id;
		}

		$rows = $db->query(
			'SELECT donor_id, primary_key_path FROM `' . $table . '` WHERE active = 1 AND primary_key_path <> \'\' AND donor_id IN (' . implode(',', $placeholders) . ') ORDER BY id ASC',
			$params,
		)->fetchAll();
		$out = [];

		foreach($rows as $row) {
			if(!is_array($row)) {
				continue;
			}

			$donorId = (int) ($row['donor_id'] ?? 0);

			if($donorId < 1 || isset($out[$donorId])) {
				continue;
			}

			$path = trim((string) ($row['primary_key_path'] ?? ''));

			if($path !== '') {
				$out[$donorId] = $path;
			}
		}

		return $out;
	}

	/**
	 * Старый донор или старый файл обмена → набор схем запроса.
	 *
	 * @param   array<string, mixed>  $row
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function schemasFromLegacy(array $row, string $templateKey = ''): array {
		$split = self::splitBase((string) ($row['url'] ?? ''), (string) ($row['record_url'] ?? ''));
		$fields = self::fieldsByPrefix($row['schema_json'] ?? $row['schema'] ?? []);
		$queryKey = trim((string) ($row['query_key_path'] ?? ''));

		if($queryKey === '') {
			$queryKey = $templateKey;
		}

		$searchDefault = trim((string) ($row['search_default'] ?? ''));
		$list = [
			'kind'                  => RequestSchema::KIND_LIST,
			'cardinality'           => RequestSchema::MANY,
			'prefix'                => RequestSchema::PREFIX_QUERY,
			'title'                 => 'Список',
			'endpoint'              => $split['query'],
			'http_method'           => self::method((string) ($row['http_method'] ?? 'GET')),
			'request_params_json'   => self::paramsJson($row['request_params_json'] ?? $row['request_params'] ?? '[]'),
			'request_headers_json'  => self::paramsJson($row['request_headers_json'] ?? $row['request_headers'] ?? '[]'),
			'body_json'             => self::bodyJson($row['request_body'] ?? ''),
			'search_source'         => trim((string) ($row['search_source'] ?? 'title')) ?: 'title',
			'search_schema_prefix'  => '',
			'search_default'        => $searchDefault !== ''? $searchDefault : NULL,
			'primary_key_path'      => $queryKey !== ''? $queryKey : NULL,
			'list_node'             => self::nullableString($row['list_node'] ?? NULL),
			'schema_json'           => self::fieldsJson($fields['query']),
			'sample_record_json'    => self::nullableString($row['sample_record_json'] ?? NULL),
			'last_probe_status'     => trim((string) ($row['last_probe_status'] ?? 'never')) ?: 'never',
			'last_probe_error'      => self::nullableString($row['last_probe_error'] ?? NULL),
			'last_probed_at'        => self::nullableString($row['last_probed_at'] ?? NULL),
			'sort_order'            => 0,
			'base_url'              => $split['base'],
		];
		$out = [$list];

		if($split['single'] === NULL) {
			return $out;
		}

		$singleKey = trim((string) ($row['single_key_path'] ?? ''));
		$out[] = [
			'kind'                  => RequestSchema::KIND_SINGLE,
			'cardinality'           => RequestSchema::ONE,
			'prefix'                => RequestSchema::PREFIX_SINGLE,
			'title'                 => 'Одна запись',
			'endpoint'              => $split['single'],
			'http_method'           => self::method((string) ($row['record_http_method'] ?? 'GET')),
			'request_params_json'   => '[]',
			'request_headers_json'  => self::paramsJson($row['record_request_headers_json'] ?? $row['record_request_headers'] ?? '[]'),
			'body_json'             => self::bodyJson($row['record_request_body'] ?? ''),
			'search_source'         => '',
			'search_schema_prefix'  => RequestSchema::PREFIX_QUERY,
			'search_default'        => NULL,
			'primary_key_path'      => $singleKey !== ''? $singleKey : NULL,
			'list_node'             => NULL,
			'schema_json'           => self::fieldsJson($fields['single']),
			'sample_record_json'    => NULL,
			'last_probe_status'     => 'never',
			'last_probe_error'      => NULL,
			'last_probed_at'        => NULL,
			'sort_order'            => 1,
			'base_url'              => $split['base'],
		];

		return $out;
	}

	/**
	 * Делит базовую строку настроек на части.
	 *
	 * @param   string  $listUrl    Строковое значение.
	 * @param   string  $recordUrl  Строковое значение.
	 *
	 * @return array Массив результата.
	 */
	public static function splitBase(string $listUrl, string $recordUrl): array {
		$listUrl = trim($listUrl);
		$recordUrl = str_replace('{key}', '{search}', trim($recordUrl));

		if($recordUrl === '') {
			return ['base' => $listUrl, 'query' => '', 'single' => NULL];
		}

		$left = rtrim($listUrl, '/');
		$right = rtrim($recordUrl, '/');

		// Одинаковый адрес списка и карточки: путь не режем, иначе joinBase склеит хвост дважды.
		if($left === $right) {
			return ['base' => $listUrl, 'query' => '', 'single' => ''];
		}

		$len = min(strlen($left), strlen($right));
		$index = 0;

		while($index < $len && $left[$index] === $right[$index]) {
			$index++;
		}

		$common = substr($left, 0, $index);
		$slash = strrpos($common, '/');

		if($slash !== false) {
			$common = substr($common, 0, $slash);
		}

		if(!preg_match('#^https?://[^/]+#i', $common)) {
			return ['base' => $listUrl, 'query' => '', 'single' => $recordUrl];
		}

		return [
			'base'   => $common,
			'query'  => ltrim(substr($listUrl, strlen($common)), '/'),
			'single' => ltrim(substr($recordUrl, strlen($common)), '/'),
		];
	}

	/**
	 * Строит пул параметров авторизации из сырых данных.
	 *
	 * @param   array|string|null  $auth  Данные авторизации.
	 *
	 * @return array Массив результата.
	 */
	public static function poolFromAuth(array|string|null $auth): array {
		if(is_string($auth)) {
			$decoded = json_decode($auth, true);
			$auth = is_array($decoded)? $decoded : [];
		}

		$auth = is_array($auth)? $auth : [];

		if(isset($auth['methods']) && is_array($auth['methods'])) {
			return (new DonorRequestAuth())->normalizePool($auth);
		}

		$one = (new DonorRequestAuth())->normalize($auth);

		if($one['type'] === 'none') {
			return ['random' => false, 'methods' => []];
		}

		$one['name'] = '';
		$one['enabled'] = true;
		$one['last_error'] = '';

		return ['random' => false, 'methods' => [$one]];
	}

	/**
	 * Разбирает текст тела запроса в строки полей.
	 *
	 * @param   string  $text  Текстовая строка.
	 *
	 * @return array Массив результата.
	 */
	public static function bodyRowsFromText(string $text): array {
		$text = str_replace('{key}', '{search}', trim($text));

		if($text === '') {
			return [];
		}

		$decoded = json_decode($text, true);

		if(!is_array($decoded) || array_is_list($decoded)) {
			return [[
				'name'   => 'body',
				'type'   => 'json',
				'value'  => $text,
				'source' => '',
			]];
		}

		$rows = [];

		foreach($decoded as $name => $value) {
			$name = trim((string) $name);

			if($name === '') {
				continue;
			}

			if(is_bool($value)) {
				$rows[] = ['name' => $name, 'type' => 'bool', 'value' => $value? '1' : '0', 'source' => ''];
			} elseif(is_int($value) || is_float($value)) {
				$rows[] = ['name' => $name, 'type' => 'number', 'value' => (string) $value, 'source' => ''];
			} elseif(is_string($value)) {
				$rows[] = ['name' => $name, 'type' => 'string', 'value' => str_replace('{key}', '{search}', $value), 'source' => ''];
			} else {
				$rows[] = [
					'name'   => $name,
					'type'   => 'json',
					'value'  => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
					'source' => '',
				];
			}
		}

		return $rows;
	}

	/**
	 * Создаёт таблицу кэша, если её ещё нет.
	 *
	 * @param   string  $table  Строковое значение.
	 *
	 * @return void Ничего не возвращает.
	 */
	private static function ensureTable(string $table): void {
		$sql = 'CREATE TABLE IF NOT EXISTS `' . $table . '` (
			`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			`donor_id` INT UNSIGNED NOT NULL,
			`kind` VARCHAR(16) NOT NULL DEFAULT \'custom\',
			`cardinality` VARCHAR(8) NOT NULL DEFAULT \'many\',
			`prefix` VARCHAR(64) NOT NULL,
			`title` VARCHAR(150) NOT NULL,
			`endpoint` VARCHAR(500) NOT NULL DEFAULT \'\',
			`http_method` VARCHAR(8) NOT NULL DEFAULT \'GET\',
			`request_params_json` TEXT NOT NULL,
			`request_headers_json` TEXT NOT NULL,
			`body_json` TEXT NOT NULL,
			`search_source` VARCHAR(64) NOT NULL DEFAULT \'\',
			`search_schema_prefix` VARCHAR(64) NOT NULL DEFAULT \'\',
			`search_default` VARCHAR(255) NULL,
			`primary_key_path` VARCHAR(255) NULL,
			`list_node` VARCHAR(255) NULL,
			`schema_json` LONGTEXT NOT NULL,
			`sample_record_json` LONGTEXT NULL,
			`last_probe_status` VARCHAR(16) NOT NULL DEFAULT \'never\',
			`last_probe_error` TEXT NULL,
			`last_probed_at` DATETIME NULL,
			`sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
			`created_at` DATETIME NOT NULL,
			`creator` BIGINT NULL,
			`last_editor` BIGINT NULL,
			`updated_at` DATETIME NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `idx_parserkit_req_schema_prefix` (`donor_id`, `prefix`),
			KEY `idx_parserkit_req_schema_sort` (`donor_id`, `sort_order`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
		Application::instance()->database()->query($sql);
	}

	/**
	 * Вставляет запись схемы запроса в хранилище.
	 *
	 * @param   object  $db       Параметр метода.
	 * @param   string  $table    Строковое значение.
	 * @param   int     $donorId  Целое число.
	 * @param   array   $payload  Массив параметров.
	 *
	 * @return void Ничего не возвращает.
	 */
	private static function insertSchema(object $db, string $table, int $donorId, array $payload): void {
		$db->query(
			'INSERT INTO `' . $table . '` (
				donor_id, kind, cardinality, prefix, title, endpoint, http_method,
				request_params_json, request_headers_json, body_json,
				search_source, search_schema_prefix, search_default, primary_key_path, list_node,
				schema_json, sample_record_json, last_probe_status, last_probe_error, last_probed_at,
				sort_order, created_at
			) VALUES (
				:donor_id, :kind, :cardinality, :prefix, :title, :endpoint, :http_method,
				:request_params_json, :request_headers_json, :body_json,
				:search_source, :search_schema_prefix, :search_default, :primary_key_path, :list_node,
				:schema_json, :sample_record_json, :last_probe_status, :last_probe_error, :last_probed_at,
				:sort_order, NOW()
			)',
			[
				'donor_id'              => $donorId,
				'kind'                  => $payload['kind'],
				'cardinality'           => $payload['cardinality'],
				'prefix'                => $payload['prefix'],
				'title'                 => $payload['title'],
				'endpoint'              => $payload['endpoint'],
				'http_method'           => $payload['http_method'],
				'request_params_json'   => $payload['request_params_json'],
				'request_headers_json'  => $payload['request_headers_json'],
				'body_json'             => $payload['body_json'],
				'search_source'         => $payload['search_source'],
				'search_schema_prefix'  => $payload['search_schema_prefix'],
				'search_default'        => $payload['search_default'],
				'primary_key_path'      => $payload['primary_key_path'],
				'list_node'             => $payload['list_node'],
				'schema_json'           => $payload['schema_json'],
				'sample_record_json'    => $payload['sample_record_json'],
				'last_probe_status'     => $payload['last_probe_status'],
				'last_probe_error'      => $payload['last_probe_error'],
				'last_probed_at'        => $payload['last_probed_at'],
				'sort_order'            => $payload['sort_order'],
			],
		);
	}

	/**
	 * Строит ключ шаблона для кэша Twig.
	 *
	 * @param   object  $db       Параметр метода.
	 * @param   string  $table    Строковое значение.
	 * @param   int     $donorId  Целое число.
	 *
	 * @return string Строковый результат.
	 */
	private static function templateKey(object $db, string $table, int $donorId): string {
		$known = $db->query(
			'SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
			['table' => $table],
		)->fetchAll();

		if((int) ($known[0]['total'] ?? 0) < 1) {
			return '';
		}

		$rows = $db->query(
			'SELECT primary_key_path FROM `' . $table . '` WHERE donor_id = :donor AND active = 1 AND primary_key_path <> \'\' ORDER BY id ASC LIMIT 1',
			['donor' => $donorId],
		)->fetchAll();

		return trim((string) ($rows[0]['primary_key_path'] ?? ''));
	}

	/**
	 * Отбирает поля схемы по префиксу имени.
	 *
	 * @param   mixed  $raw  Сырые входные данные.
	 *
	 * @return array Массив результата.
	 */
	private static function fieldsByPrefix(mixed $raw): array {
		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		$query = [];
		$single = [];

		foreach(is_array($raw)? $raw : [] as $field) {
			if(!is_array($field)) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if(str_starts_with($path, 'single.')) {
				$single[] = $field;
			} else {
				$query[] = $field;
			}
		}

		return ['query' => $query, 'single' => $single];
	}

	/**
	 * Кодирует карту полей в JSON.
	 *
	 * @param   array  $fields  Карта или список полей.
	 *
	 * @return string Строковый результат.
	 */
	private static function fieldsJson(array $fields): string {
		return (string) json_encode(array_values($fields), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Кодирует параметры запроса в JSON.
	 *
	 * @param   mixed  $raw  Сырые входные данные.
	 *
	 * @return string Строковый результат.
	 */
	private static function paramsJson(mixed $raw): string {
		if(is_string($raw)) {
			$decoded = json_decode($raw, true);
			$raw = is_array($decoded)? $decoded : [];
		}

		$rows = [];

		foreach(is_array($raw)? $raw : [] as $row) {
			if(!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if($name === '') {
				continue;
			}

			$dynamic = ($row['mode'] ?? '') === 'dynamic';
			$rows[] = [
				'name'   => $name,
				'value'  => $dynamic? '' : str_replace('{key}', '{search}', (string) ($row['value'] ?? '')),
				'mode'   => $dynamic? 'dynamic' : 'predefined',
				'source' => $dynamic? trim((string) ($row['source'] ?? '')) : '',
			];
		}

		return (string) json_encode($rows, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Кодирует тело ответа в JSON-строку для хранения.
	 *
	 * @param   mixed  $text  Текстовая строка.
	 *
	 * @return string Строковый результат.
	 */
	private static function bodyJson(mixed $text): string {
		return (string) json_encode(self::bodyRowsFromText((string) $text), JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Возвращает HTTP-метод текущего запроса.
	 *
	 * @param   string  $method  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	private static function method(string $method): string {
		$method = strtoupper(trim($method));

		return in_array($method, ['GET', 'POST'], true)? $method : 'GET';
	}

	/**
	 * Приводит значение к строке или null.
	 *
	 * @param   mixed  $value  Значение для преобразования.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private static function nullableString(mixed $value): ?string {
		if($value === NULL) {
			return NULL;
		}

		$text = trim((string) $value);

		return $text !== ''? $text : NULL;
	}

}
