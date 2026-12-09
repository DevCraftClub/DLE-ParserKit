<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Application;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Core\Logging\LogGenerator;
use DateTimeImmutable;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Repositories\RequestSchemaRepository;
use DevCraft\Modules\ParserKit\Services\ConfigExchange;
use DevCraft\Modules\ParserKit\Services\CookieTextParser;
use DevCraft\Modules\ParserKit\Services\DonorProbeCoordinator;
use DevCraft\Modules\ParserKit\Services\DonorRequestAuth;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;
use InvalidArgumentException;

/**
 * CRUD доноров (с опциональным опросом при сохранении).
 */
final class DonorHandler implements AjaxHandlerInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	public function handle(AjaxRequest $request): ResponseInterface {
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);

		if ($request->method === 'donor_export' || $request->method === 'donor_import') {
			return $this->exchange($request, $repo);
		}

		if ($request->method === 'donor_delete') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if ($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
			}

			$repo->deleteEntity($item);

			return JsonResponse::ok(['id' => $id]);
		}

		if ($request->method === 'donor_toggle') {
			$id   = (int) ($request->data['id'] ?? 0);
			$item = $repo->findOneById($id);

			if ($item === NULL) {
				return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
			}

			$item->active = !$item->active;
			$repo->saveEntity($item);

			return JsonResponse::ok(['id' => $item->id(), 'active' => $item->active]);
		}

		if ($request->method === 'donor_probe_draft') {
			return $this->probeDraft($request, $repo);
		}

		if ($request->method === 'donor_probe_commit') {
			return $this->probeCommit($request, $repo);
		}

		if ($request->method === 'donor_parse_cookies') {
			return $this->parseCookies($request);
		}

		if (array_key_exists('schemas', $request->data)) {
			return $this->saveShell($request, $repo);
		}

		return JsonResponse::fail(
			__('Ошибка'),
			__('Обновите страницу: сохранение донора идёт через схемы запроса'),
			'validation',
			422,
		);
	}

	/**
	 * Разбор вставленного текста cookie в пары имя→значение.
	 */
	private function parseCookies(AjaxRequest $request): ResponseInterface {
		try {
			$pairs = (new CookieTextParser())->parse((string) ($request->data['text'] ?? ''));
		} catch (InvalidArgumentException $e) {
			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'validation', 422);
		}

		return JsonResponse::ok(['cookies' => $pairs]);
	}

	/**
	 * Экспорт или импорт конфигурации донора через обмен файлами.
	 *
	 * @param   AjaxRequest      $request  AJAX- или HTTP-запрос.
	 * @param   DonorRepository  $repo     Параметр метода.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	private function exchange(AjaxRequest $request, DonorRepository $repo): ResponseInterface {
		$exchange = new ConfigExchange();

		try {
			if ($request->method === 'donor_export') {
				$item = $repo->findOneById((int) ($request->data['id'] ?? 0));

				if ($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
				}

				return JsonResponse::ok([
					'filename' => $exchange->downloadName($item->name, 'donor'),
					'file'     => $exchange->donorFile($item),
				]);
			}

			$file = $exchange->read($request->data['config'] ?? []);
			$exchange->requireKind($file, ConfigExchange::KIND_DONOR);
			$mode = (string) ($request->data['mode'] ?? 'create');
			$id   = (int) ($request->data['id'] ?? 0);

			if ($mode === 'replace') {
				$item = $repo->findOneById($id);

				if ($item === NULL) {
					return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
				}

				$exchange->fillDonor($item, $file, TRUE);

				if ($repo->isNameTaken($item->name, $item->id())) {
					return JsonResponse::fail(__('Ошибка'), __('Имя донора уже занято'), 'validation', 422);
				}
			} else {
				$item = new Donor();
				$exchange->fillDonor($item, $file, FALSE);
				$item->name = $exchange->freeName(
					$item->name,
					static fn (string $name): bool => $repo->isNameTaken($name),
				);
			}

			$repo->saveEntity($item);
			$this->saveSchemas($item);
		} catch (\Throwable $e) {
			return JsonResponse::fail(__('Ошибка'), $this->publicAdminError($e), 'validation', 422);
		}

		return JsonResponse::ok(['id' => $item->id()], __('Сохранено'));
	}

	/**
	 * Короткий текст для админки: детали проверки — да; сырые исключения — нет.
	 *
	 * @param   \Throwable  $e  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	private function publicAdminError(\Throwable $e): string {
		if ($e instanceof InvalidArgumentException) {
			$msg = trim($e->getMessage());

			return $msg !== '' ? $msg : __('Ошибка проверки данных');
		}

		return __('Операция не выполнена');
	}

	/**
	 * Сохраняет схемы запроса донора после импорта.
	 *
	 * @param   Donor  $donor  Параметр метода.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function saveSchemas(Donor $donor): void {
		/** @var RequestSchemaRepository $schemas */
		$schemas  = Application::instance()->database()->repository(RequestSchema::class);
		$existing = [];

		foreach ($schemas->findByDonor($donor->id()) as $old) {
			$existing[$old->prefix] = $old;
		}

		$posted = [];

		foreach ($donor->requestSchemas as $schema) {
			$schema->donor_id        = $donor->id();
			$posted[$schema->prefix] = [
				'prefix'               => $schema->prefix,
				'search_schema_prefix' => $schema->search_schema_prefix,
			];

			if (isset($existing[$schema->prefix])) {
				$dst                       = $existing[$schema->prefix];
				$dst->kind                 = $schema->kind;
				$dst->cardinality          = $schema->cardinality;
				$dst->title                = $schema->title;
				$dst->endpoint             = $schema->endpoint;
				$dst->http_method          = $schema->http_method;
				$dst->search_source        = $schema->search_source;
				$dst->search_schema_prefix = $schema->search_schema_prefix;
				$dst->search_default       = $schema->search_default;
				$dst->primary_key_path     = $schema->primary_key_path;
				$dst->list_node            = $schema->list_node;
				$dst->sort_order           = $schema->sort_order;
				$dst->replaceRequestParams($schema->requestParams());
				$dst->replaceRequestHeaders($schema->requestHeaders());
				$dst->replaceBodyRows($schema->bodyRows());
				$dst->replaceSchemaFields($schema->schemaFields());
				$dst->replaceSampleTree($schema->sampleTree());
				$schemas->saveEntity($dst);
			} else {
				$schemas->saveEntity($schema);
			}
		}

		foreach ($existing as $prefix => $old) {
			if (isset($posted[$prefix]) || $prefix === RequestSchema::PREFIX_QUERY) {
				continue;
			}

			$reason = $this->schemaDeleteBlock($donor->id(), $prefix, $posted);

			if ($reason !== NULL) {
				continue;
			}

			$schemas->deleteEntity($old);
		}
	}

	/**
	 * Определяет путь к списку записей из данных формы (или auto).
	 *
	 * @param   array  $data  Входные данные.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function resolveListNode(array $data): ?string {
		$choice = (string) ($data['list_node_choice'] ?? '');

		if ($choice === 'auto') {
			return NULL;
		}

		if ($choice === 'root') {
			return '';
		}

		if (str_starts_with($choice, 'pick:')) {
			return substr($choice, 5);
		}

		if (array_key_exists('list_node', $data)) {
			return (string) $data['list_node'];
		}

		return NULL;
	}

	/**
	 * Терминальные пути схемы.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return ?array
	 */
	private function resolveTerminals(array $data): ?array {
		if (!array_key_exists('schema_terminals', $data)) {
			return NULL;
		}

		$raw = $data['schema_terminals'];

		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : (preg_split('/\s*,\s*/', $raw) ? : []);
		}

		if (!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach ($raw as $item) {
			$path = trim((string) $item);

			if ($path !== '') {
				$out[] = $path;
			}
		}

		return array_values(array_unique($out));
	}

	/**
	 * Параметры из запроса сохранения.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return ?array
	 */
	private function resolveRequestParams(array $data): ?array {
		if (!array_key_exists('request_params', $data)) {
			return NULL;
		}

		$raw = $data['request_params'];

		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach ($raw as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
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
	 * Заголовки из запроса сохранения.
	 *
	 * @param   array   $data  Массив данных.
	 * @param   string  $key  Ключ кэша.
	 *
	 * @return ?array
	 */
	private function resolveRequestHeaders(array $data, string $key = 'request_headers'): ?array {
		if (!array_key_exists($key, $data)) {
			return NULL;
		}

		$raw = $data[$key];

		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach ($raw as $row) {
			if (!is_array($row)) {
				continue;
			}

			$name = trim((string) ($row['name'] ?? ''));

			if ($name === '') {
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
	 * HTTP-метод схемы из запроса.
	 *
	 * @param   array   $data  Массив данных.
	 * @param   string  $key  Ключ кэша.
	 *
	 * @return ?string
	 */
	private function resolveHttpMethod(array $data, string $key = 'http_method'): ?string {
		if (!array_key_exists($key, $data)) {
			return NULL;
		}

		$method = strtoupper(trim((string) $data[$key]));

		return in_array($method, ['GET', 'POST'], TRUE) ? $method : 'GET';
	}

	/**
	 * Режим User-Agent донора из запроса.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return ?string
	 */
	private function resolveUserAgentMode(array $data): ?string {
		if (!array_key_exists('user_agent_mode', $data)) {
			return NULL;
		}

		$mode = trim((string) $data['user_agent_mode']);

		return in_array($mode, ['fixed', 'pool', 'fresh'], TRUE) ? $mode : 'fixed';
	}

	/**
	 * Нормализует auth из запроса сохранения донора.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return ?array
	 */
	private function resolveAuth(array $data): ?array {
		if (!array_key_exists('auth', $data)) {
			return NULL;
		}

		$raw = $data['auth'];

		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($raw)) {
			$raw = [];
		}

		return (new DonorRequestAuth())->normalize($raw);
	}

	/**
	 * Метаданные схемы из запроса сохранения.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return ?array
	 */
	private function resolveSchemaMeta(array $data): ?array {
		if (!array_key_exists('schema_meta', $data)) {
			return NULL;
		}

		$raw = $data['schema_meta'];

		if (is_string($raw)) {
			$decoded = json_decode($raw, TRUE);
			$raw     = is_array($decoded) ? $decoded : [];
		}

		if (!is_array($raw)) {
			return [];
		}

		$out = [];

		foreach ($raw as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = trim((string) ($row['path'] ?? ''));

			if ($path === '') {
				continue;
			}

			$item = ['path' => $path];

			if (array_key_exists('alias', $row)) {
				$item['alias'] = (string) $row['alias'];
			}

			if (array_key_exists('data_type', $row)) {
				$item['data_type'] = (string) $row['data_type'];
			}

			if (array_key_exists('description', $row)) {
				$item['description'] = trim((string) $row['description']);
			}

			if (array_key_exists('role', $row)) {
				$item['role'] = (string) $row['role'];
			}

			if (array_key_exists('sample', $row)) {
				$item['sample'] = (string) $row['sample'];
			}

			if (array_key_exists('present', $row)) {
				$item['present'] = !empty($row['present']);
			}

			$out[] = $item;
		}

		return $out;
	}

	/**
	 * Сохраняет оболочку (каркас) донора без полной карты.
	 *
	 * @param   AjaxRequest      $request  Данные HTTP-запроса.
	 * @param   DonorRepository  $repo     Параметр метода.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function saveShell(AjaxRequest $request, DonorRepository $repo): ResponseInterface {
		$persisted = $this->persistShell($request, $repo);

		if ($persisted['ok'] !== TRUE) {
			return $persisted['response'];
		}

		$item   = $persisted['item'];
		$stored = $persisted['stored'];
		/** @var RequestSchemaRepository $schemas */
		$schemas = Application::instance()->database()->repository(RequestSchema::class);

		$reset = trim((string) ($request->data['reset_prefix'] ?? ''));

		if ($reset !== '' && isset($stored[$reset])) {
			$stored[$reset]->clearProbe();
			$schemas->saveEntity($stored[$reset]);

			return JsonResponse::ok(['id' => $item->id()], __('Схема запроса сброшена'));
		}

		// Опрос схемы — только donor_probe_draft / donor_probe_commit (не через run_probe).
		return JsonResponse::ok(['id' => $item->id()], __('Сохранено'));
	}

	/**
	 * Черновик опроса: сохраняет оболочку, гоняет discovery без записи полей схемы.
	 *
	 * @param   AjaxRequest      $request  AJAX-запрос.
	 * @param   DonorRepository  $repo     Параметр метода.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	private function probeDraft(AjaxRequest $request, DonorRepository $repo): ResponseInterface {
		$persisted = $this->persistShell($request, $repo);

		if ($persisted['ok'] !== TRUE) {
			return $persisted['response'];
		}

		$item   = $persisted['item'];
		$stored = $persisted['stored'];
		$prefix = trim((string) ($request->data['probe_prefix'] ?? RequestSchema::PREFIX_QUERY));

		if ($prefix === '' || !isset($stored[$prefix])) {
			return JsonResponse::fail(__('Ошибка'), __('Схема запроса для опроса не найдена'), 'validation', 422);
		}

		$merge = (string) ($request->data['schema_merge'] ?? 'keep');
		if (!in_array($merge, ['keep', 'heuristic', 'replace'], TRUE)) {
			$merge = 'keep';
		}

		$draft = $this->buildProbeDraft(
			$item,
			$stored[$prefix],
			array_key_exists('search', $request->data) ? trim((string) $request->data['search']) : NULL,
			$merge,
			trim((string) ($request->data['captcha_token'] ?? '')),
		);

		// last_error у способов входа мог обновиться в памяти — без полей схемы.
		$repo->saveEntity($item);

		if (is_array($draft['sample_tree'] ?? NULL)) {
			$draft['sample_tree'] = $this->truncateSampleTree(
				DonorProbeCoordinator::maskSampleTree($draft['sample_tree']),
				40,
				0,
			);
		}

		return JsonResponse::ok([
			'id'           => $item->id(),
			'probe_prefix' => $prefix,
			'draft'        => $draft,
		], $draft['error'] !== NULL ? __('Опрос завершился с ошибкой') : __('Черновик схемы готов'));
	}

	/**
	 * Подтверждение: повторный опрос на сервере, затем запись полей / ключа / образца.
	 *
	 * @param   AjaxRequest      $request  AJAX-запрос.
	 * @param   DonorRepository  $repo     Параметр метода.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	private function probeCommit(AjaxRequest $request, DonorRepository $repo): ResponseInterface {
		$id   = (int) ($request->data['id'] ?? 0);
		$item = $id > 0 ? $repo->findOneById($id) : NULL;

		if ($item === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404);
		}

		$prefix = trim((string) ($request->data['probe_prefix'] ?? ''));

		if ($prefix === '') {
			return JsonResponse::fail(__('Ошибка'), __('Нет черновика для подтверждения'), 'validation', 422);
		}

		$merge = (string) ($request->data['schema_merge'] ?? 'keep');

		if (!in_array($merge, ['keep', 'heuristic', 'replace'], TRUE)) {
			$merge = 'keep';
		}

		$search = array_key_exists('search', $request->data)
			? trim((string) $request->data['search'])
			: NULL;

		/** @var RequestSchemaRepository $schemas */
		$schemas = Application::instance()->database()->repository(RequestSchema::class);
		$schema  = NULL;

		foreach ($schemas->findByDonor($item->id()) as $row) {
			if ($row->prefix === $prefix) {
				$schema = $row;
				break;
			}
		}

		if ($schema === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Схема запроса не найдена'), 'not_found', 404);
		}

		$draft = $this->buildProbeDraft(
			$item,
			$schema,
			$search,
			$merge,
			trim((string) ($request->data['captcha_token'] ?? '')),
		);

		if (($draft['error'] ?? NULL) !== NULL) {
			// last_error пула мог обновиться даже при неуспехе повторного опроса.
			$repo->saveEntity($item);

			return JsonResponse::fail(__('Ошибка'), (string) $draft['error'], 'probe', 422);
		}

		$fields = $draft['fields'] ?? NULL;

		if (!is_array($fields) || $fields === []) {
			$repo->saveEntity($item);

			return JsonResponse::fail(__('Ошибка'), __('В черновике нет полей схемы'), 'validation', 422);
		}

		$schema->last_probed_at    = new DateTimeImmutable();
		$schema->last_probe_status = 'success';
		$schema->last_probe_error  = NULL;
		$schema->replaceSchemaFields($fields);

		$key                      = trim((string) ($draft['primary_key_path'] ?? ''));
		$schema->primary_key_path = $key !== '' ? $key : NULL;

		if ($schema->isMany() && array_key_exists('list_node', $draft)) {
			$node              = trim((string) ($draft['list_node'] ?? ''));
			$schema->list_node = $node !== '' ? $node : NULL;
		}

		$sample = $draft['sample_tree'] ?? NULL;
		$schema->replaceSampleTree(is_array($sample) ? $sample : NULL);
		$schemas->saveEntity($schema);
		// Пул входа / last_error могли обновиться в buildProbeDraft → fetchSchema.
		$repo->saveEntity($item);

		LogGenerator::for(ParserKitIdentity::MODULE)
		            ->log('schema_probe_commit', 'info', [
			            'donor_id' => $item->id(),
			            'prefix'   => $prefix,
			            'fields'   => count($fields),
		            ]);

		return JsonResponse::ok(['id' => $item->id(), 'probe_prefix' => $prefix], __('Схема подтверждена'));
	}

	/**
	 * Создаёт или обновляет каркас донора и возвращает сохранённые поля.
	 *
	 * @param   AjaxRequest      $request  AJAX-запрос.
	 * @param   DonorRepository  $repo     Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	private function persistShell(AjaxRequest $request, DonorRepository $repo): array {
		$id   = (int) ($request->data['id'] ?? 0);
		$name = trim((string) ($request->data['name'] ?? ''));
		$url  = trim((string) ($request->data['url'] ?? ''));

		if ($name === '' || $url === '') {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), __('Укажите имя и основной адрес'), 'validation', 422),
			];
		}

		if ($repo->isNameTaken($name, $id > 0 ? $id : NULL)) {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), __('Имя донора уже занято'), 'validation', 422),
			];
		}

		$existing = $id > 0 ? $repo->findOneById($id) : NULL;

		if ($id > 0 && $existing === NULL) {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), __('Донор не найден'), 'not_found', 404),
			];
		}

		/** @var RequestSchemaRepository $schemas */
		$schemas = Application::instance()->database()->repository(RequestSchema::class);
		$rows    = $request->data['schemas'];

		if (!is_array($rows) || $rows === []) {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), __('Нужна хотя бы схема запроса списка'), 'validation', 422),
			];
		}

		try {
			$posted = $this->normalizeSchemaRows($rows);
		} catch (InvalidArgumentException $e) {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), $this->publicAdminError($e), 'validation', 422),
			];
		}

		$item                    = $existing ?? new Donor();
		$item->name              = $name;
		$item->url               = $url;
		$item->parse_type        = 'feed';
		$item->active            = !empty($request->data['active']);
		$item->allow_all_records = !empty($request->data['allow_all_records']);
		$uaMode                  = (string) ($request->data['user_agent_mode'] ?? 'fixed');
		$item->user_agent_mode   = in_array($uaMode, ['fixed', 'pool', 'fresh'], TRUE) ? $uaMode : 'fixed';
		$uaCustom                = trim((string) ($request->data['user_agent_custom'] ?? ''));
		$item->user_agent_custom = $uaCustom !== '' ? $uaCustom : NULL;
		$pool                    = $request->data['auth_pool'] ?? ['random' => FALSE, 'methods' => []];
		$pool                    = is_array($pool) ? $pool : [];

		if ($existing !== NULL) {
			$pool = (new ConfigExchange())->keepPoolSecrets(
				(new DonorRequestAuth())->normalizePool($pool),
				$existing->authPool(),
			);
		}

		$item->replaceAuthPool($pool);

		$context = $request->data['request_context'] ?? [];
		$item->replaceRequestContext(is_array($context) ? $context : []);

		$repo->saveEntity($item);

		$stored = [];

		foreach ($schemas->findByDonor($item->id()) as $schema) {
			$stored[$schema->prefix] = $schema;
		}

		foreach (array_keys($stored) as $prefix) {
			if (isset($posted[$prefix]) || $prefix === RequestSchema::PREFIX_QUERY) {
				continue;
			}

			$reason = $this->schemaDeleteBlock($item->id(), $prefix, $posted);

			if ($reason !== NULL) {
				return [
					'ok'       => FALSE,
					'response' => JsonResponse::fail(__('Ошибка'), $reason, 'validation', 422),
				];
			}

			$schemas->deleteEntity($stored[$prefix]);
			unset($stored[$prefix]);
		}

		$sort = 0;

		try {
			foreach ($posted as $prefix => $row) {
				$schema = $stored[$prefix] ?? new RequestSchema();
				$this->fillSchema($schema, $item->id(), $row, $sort);
				$schemas->saveEntity($schema);
				$stored[$prefix] = $schema;
				$sort++;
			}
		} catch (InvalidArgumentException $e) {
			return [
				'ok'       => FALSE,
				'response' => JsonResponse::fail(__('Ошибка'), $this->publicAdminError($e), 'validation', 422),
			];
		}

		return ['ok' => TRUE, 'item' => $item, 'stored' => $stored];
	}

	/**
	 * Нормализует строки схемы полей из данных формы.
	 *
	 * @param   array  $rows  Массив параметров.
	 *
	 * @return array Массив результата.
	 */
	private function normalizeSchemaRows(array $rows): array {
		$posted = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$prefix = trim((string) ($row['prefix'] ?? ''));
			RequestSchema::checkPrefix($prefix, TRUE);

			if (isset($posted[$prefix])) {
				throw new InvalidArgumentException('Префикс схемы запроса повторяется: ' . $prefix);
			}

			$kind = (string) ($row['kind'] ?? RequestSchema::KIND_CUSTOM);

			if ($prefix === RequestSchema::PREFIX_QUERY) {
				$kind               = RequestSchema::KIND_LIST;
				$row['cardinality'] = RequestSchema::MANY;
			} elseif ($prefix === RequestSchema::PREFIX_SINGLE) {
				$kind               = RequestSchema::KIND_SINGLE;
				$row['cardinality'] = RequestSchema::ONE;
			} else {
				$kind = RequestSchema::KIND_CUSTOM;
			}

			$row['kind']     = $kind;
			$row['prefix']   = $prefix;
			$posted[$prefix] = $row;
		}

		if (!isset($posted[RequestSchema::PREFIX_QUERY])) {
			throw new InvalidArgumentException('Схема запроса списка обязательна.');
		}

		foreach ($posted as $prefix => $row) {
			$source = trim((string) ($row['search_schema_prefix'] ?? ''));

			if ($source === '') {
				continue;
			}

			if ($source === $prefix || !isset($posted[$source])) {
				throw new InvalidArgumentException('Источник {search} должен быть другой схемой этого донора.');
			}

			if (trim((string) ($posted[$source]['search_schema_prefix'] ?? '')) !== '') {
				throw new InvalidArgumentException('Цепочка {search} — только один шаг.');
			}
		}

		return $posted;
	}

	/**
	 * Заполняет схему найденными путями после опроса.
	 *
	 * @param   RequestSchema  $schema   Параметр метода.
	 * @param   int            $donorId  Целое число.
	 * @param   array          $row      Массив параметров.
	 * @param   int            $sort     Целое число.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function fillSchema(RequestSchema $schema, int $donorId, array $row, int $sort): void {
		$prefix = (string) $row['prefix'];

		if ($schema->id() > 0 && $schema->prefix !== '' && $schema->prefix !== $prefix) {
			throw new InvalidArgumentException('Префикс сохранённой схемы запроса не меняется.');
		}

		$schema->donor_id             = $donorId;
		$schema->prefix               = $prefix;
		$schema->kind                 = (string) $row['kind'];
		$schema->cardinality          = ($row['cardinality'] ?? '') === RequestSchema::ONE
			? RequestSchema::ONE
			: RequestSchema::MANY;
		$schema->title                = trim((string) ($row['title'] ?? '')) !== ''
			? trim((string) $row['title'])
			: $prefix;
		$schema->endpoint             = str_replace('{key}', '{search}', trim((string) ($row['endpoint'] ?? '')));
		$method                       = strtoupper(trim((string) ($row['http_method'] ?? 'GET')));
		$schema->http_method          = in_array($method, ['GET', 'POST'], TRUE) ? $method : 'GET';
		$schema->context_mode         = (new DonorRequestContext())->normalizeMode($row['context_mode'] ?? 'own');
		$schema->search_source        = trim((string) ($row['search_source'] ?? ''));
		$schema->search_schema_prefix = trim((string) ($row['search_schema_prefix'] ?? ''));
		$phrase                       = trim((string) ($row['search_default'] ?? ''));
		$schema->search_default       = $phrase !== '' ? $phrase : NULL;
		$key                          = trim((string) ($row['primary_key_path'] ?? ''));
		$schema->primary_key_path     = $key !== '' ? $key : NULL;
		if (!$schema->isMany()) {
			$schema->list_node = NULL;
		} elseif (array_key_exists('list_node', $row)) {
			// Пустая строка = корень списка; не оставляем прежний узел.
			$node              = trim((string) ($row['list_node'] ?? ''));
			$schema->list_node = $node !== '' ? $node : NULL;
		}
		$schema->sort_order = $sort;
		$schema->replaceRequestParams(is_array($row['params'] ?? NULL) ? $row['params'] : []);
		$schema->replaceRequestHeaders(is_array($row['headers'] ?? NULL) ? $row['headers'] : []);
		$schema->replaceBodyRows(is_array($row['body'] ?? NULL) ? $row['body'] : []);

		if (is_array($row['fields'] ?? NULL)) {
			$schema->replaceSchemaFields($row['fields']);
		}
	}

	/**
	 * Причина запрета удаления схемы.
	 *
	 * @param   int     $donorId  Id донора.
	 * @param   string  $prefix  Префикс путей.
	 * @param   array   $posted
	 *
	 * @return ?string
	 */
	private function schemaDeleteBlock(int $donorId, string $prefix, array $posted): ?string {
		foreach ($posted as $row) {
			if (trim((string) ($row['search_schema_prefix'] ?? '')) === $prefix) {
				return 'Схему «' . $prefix . '» нельзя удалить: от неё берётся {search}.';
			}
		}

		/** @var FillTemplateRepository $templates */
		$templates = Application::instance()->database()->repository(FillTemplate::class);

		foreach ($templates->findByDonor($donorId) as $template) {
			$blob = $template->field_graph;

			if (str_contains($blob, $prefix . '.')) {
				return 'Схему «' . $prefix . '» нельзя удалить: на неё ссылается шаблон.';
			}
		}

		return NULL;
	}

	/**
	 * Discovery без записи в сущность схемы.
	 *
	 * @return array{
	 *     error:?string,
	 *     fields:list<array<string,mixed>>,
	 *     list_node:?string,
	 *     primary_key_path:?string,
	 *     sample_tree:?array,
	 *     request_preview:array{url:string,method:string,headers:list<string>,body:mixed},
	 *     response_preview:array{http_code:int,status:string,format:string,body:string,truncated:bool,error:?string}
	 * }
	 */
	private function buildProbeDraft(
		Donor         $donor,
		RequestSchema $schema,
		?string       $search,
		string        $schemaMerge = 'keep',
		string        $captchaToken = '',
	): array {
		$coordinator = new DonorProbeCoordinator();
		$phrase      = $search ?? (string) ($schema->search_default ?? '');
		$extra       = $captchaToken !== '' ? ['captcha_token' => $captchaToken] : [];
		$fetched     = $coordinator->fetchSchema($donor, $schema, $phrase, [], $extra);
		$probe       = $fetched['probe'];
		$preview     = DonorProbeCoordinator::maskRequestPreview($fetched['request'] ?? []);
		$response    = $this->probeResponsePreview($probe);

		if (!$probe->isSuccess()) {
			$err = (string) ($probe->error ?? __('Запрос не выполнен'));

			return [
				'error'            => DonorProbeCoordinator::maskPreviewText($err),
				'fields'           => [],
				'list_node'        => $schema->isMany() ? $schema->list_node : NULL,
				'primary_key_path' => $schema->primary_key_path,
				'sample_tree'      => NULL,
				'request_preview'  => $preview,
				'response_preview' => $response,
			];
		}

		$driver = DonorDriverRegistry::get($donor->parse_type);
		// replace — с нуля; heuristic — прошлые поля нужны (терминалы / «пропавшие»), мета обновляется эвристикой.
		$previous = $schemaMerge === 'replace'
			? []
			: $schema->schemaFields();
		$snapshot = $driver instanceof FeedDonorDriver
			? $driver->discoverSchema(
				$probe,
				$schema->isMany() ? $schema->list_node : '',
				[],
				$previous,
				$schemaMerge === 'heuristic' ? 'heuristic' : 'keep',
				$schema->prefix,
			)
			: $driver->discoverSchema($probe, $schema->isMany() ? $schema->list_node : '');
		$fields   = $snapshot->fieldsToArray();
		$key      = trim((string) ($schema->primary_key_path ?? ''));

		if ($key === '') {
			$ranked = (new PrimaryKeyHintService())->rank($fields);
			$key    = (string) ($ranked[0] ?? '');
		}

		$sample = NULL;

		if ($driver instanceof FeedDonorDriver) {
			$tree = $schema->isMany()
				? $driver->extractFirstItemTree($probe, $schema->list_node)
				: $driver->cardRoot($probe);
			// Полное дерево — для commit в БД; для AJAX draft режется/маскируется в probeDraft.
			$sample = is_array($tree) ? $tree : NULL;
		}

		return [
			'error'            => NULL,
			'fields'           => $fields,
			'list_node'        => $schema->isMany() ? $schema->list_node : NULL,
			'primary_key_path' => $key !== '' ? $key : NULL,
			'sample_tree'      => $sample,
			'request_preview'  => $preview,
			'response_preview' => $response,
		];
	}

	/**
	 * Укороченный снимок ответа для окна черновика (с маскировкой тела).
	 *
	 * @param   ProbeResult  $probe  Результат пробного опроса.
	 *
	 * @return array Массив результата.
	 */
	private function probeResponsePreview(ProbeResult $probe): array {
		// Сначала маска по полному телу (JSON-ключи), потом обрезка для окна.
		$body = DonorProbeCoordinator::maskPreviewText((string) $probe->body);
		$max  = 8000;
		$cut  = strlen($body) > $max;

		if ($cut) {
			$body = substr($body, 0, $max) . "\n…";
		}

		$error = $probe->error;

		if (is_string($error) && $error !== '') {
			$error = DonorProbeCoordinator::maskPreviewText($error);
		}

		return [
			'http_code' => $probe->http_code,
			'status'    => $probe->status,
			'format'    => $probe->format,
			'body'      => $body,
			'truncated' => $cut,
			'error'     => $error,
		];
	}

	/**
	 * Ограничение глубины и числа ключей в sample_tree для ответа AJAX.
	 *
	 * @param   array<string, mixed>  $tree
	 *
	 * @return array<string, mixed>
	 */
	private function truncateSampleTree(array $tree, int $maxKeys, int $depth): array {
		if ($depth >= 4) {
			return ['_' => '…'];
		}

		$out   = [];
		$count = 0;

		foreach ($tree as $key => $value) {
			if ($count >= $maxKeys) {
				$out['…'] = 'обрезано';
				break;
			}

			if (is_array($value)) {
				$out[$key] = $this->truncateSampleTree($value, $maxKeys, $depth + 1);
			} else {
				$out[$key] = is_string($value) && strlen($value) > 200
					? substr($value, 0, 200) . '…'
					: $value;
			}

			$count++;
		}

		return $out;
	}

}
