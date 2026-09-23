<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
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
	];

	/**
	 * @return array<string, mixed>
	 */
	public function donorFile(Donor $donor): array {
		$auth = $donor->getAuth();

		return [
			'kind'            => self::KIND_DONOR,
			'version'         => 1,
			'name'            => $donor->name,
			'url'             => $donor->url,
			'record_url'      => $donor->record_url ?? '',
			'parse_type'      => $donor->parse_type,
			'list_node'       => $donor->list_node,
			'search_default'  => $donor->search_default ?? '',
			'request_params'  => $donor->getRequestParams(),
			'auth'            => $this->publicAuth($auth),
			'schema'          => $donor->getSchemaFields(),
			'active'          => $donor->active,
		];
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
			'primary_key_path'   => $template->primary_key_path,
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
		$stored = $donor->getAuth();
		$name = trim((string) ($file['name'] ?? ''));
		$url = trim((string) ($file['url'] ?? ''));

		if($name === '' || $url === '') {
			throw new RuntimeException(__('В файле нет названия или адреса списка'));
		}

		$donor->name = $name;
		$donor->url = $url;
		$recordUrl = trim((string) ($file['record_url'] ?? ''));
		$donor->record_url = $recordUrl !== ''? $recordUrl : NULL;
		$donor->parse_type = trim((string) ($file['parse_type'] ?? 'feed')) ?: 'feed';
		$donor->list_node = !array_key_exists('list_node', $file) || $file['list_node'] === NULL
			? NULL
			: trim((string) $file['list_node']);
		$search = trim((string) ($file['search_default'] ?? ''));
		$donor->search_default = $search !== ''? $search : NULL;
		$donor->active = !array_key_exists('active', $file) || !empty($file['active']);

		$params = $file['request_params'] ?? [];
		$donor->setRequestParams(is_array($params)? $params : []);

		$schema = $file['schema'] ?? [];
		$donor->setSchemaFields(is_array($schema)? $schema : []);

		$auth = $this->publicAuth(is_array($file['auth'] ?? NULL)? $file['auth'] : []);

		if($keepStoredSecrets) {
			$auth = $this->keepSecrets($auth, $stored);
		}

		$donor->setAuth($auth);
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
		$template->primary_key_path = trim((string) ($file['primary_key_path'] ?? ''));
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
