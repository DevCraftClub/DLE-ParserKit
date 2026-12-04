<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent;

use DevCraft\Core\Application;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\UserAgent;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\UserAgentRepository;

/**
 * Пул User-Agent: генерация, разбор, ротация, renew.
 */
final class UserAgentPoolService {

	private readonly LocalUserAgentParser $parser;

	private readonly UserAgentGeneratorFactory $factory;

	private bool $migrated = FALSE;

	/** Бюджет времени ротации в наносекундах (null — без лимита). */
	private ?int $rotateDeadlineNs = NULL;

	/** Максимум секунд на один прогон ротации в фоновом cron / AJAX. */
	private const int ROTATE_TIME_BUDGET_SEC = 10;

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		?LocalUserAgentParser      $parser = NULL,
		?UserAgentGeneratorFactory $factory = NULL,
	) {
		$this->parser  = $parser ?? new LocalUserAgentParser();
		$this->factory = $factory ?? new UserAgentGeneratorFactory();
	}

	/**
	 * Конфигурация модуля ParserKit из DataManager.
	 *
	 * @return array
	 */
	public function moduleConfig(): array {
		$config = DataManager::getConfig(ParserKitIdentity::code());

		return is_array($config) ? $config : [];
	}

	/**
	 * Строки пула для таблицы админки.
	 *
	 * @param   int  $limit  Ограничение выборки.
	 *
	 * @return array
	 */
	public function listRows(int $limit = 500): array {
		$this->migrateLegacyIfNeeded();
		$out = [];

		foreach ($this->repo()->findAllNewestFirst($limit) as $row) {
			$out[] = $this->rowToArray($row);
		}

		return $out;
	}

	/**
	 * Число элементов.
	 *
	 * @return int
	 */
	public function count(): int {
		$this->migrateLegacyIfNeeded();

		return $this->repo()->countAll();
	}

	/**
	 * Генерирует несколько строк User-Agent.
	 *
	 * @param   int  $n  Количество.
	 *
	 * @return array
	 */
	public function generateMany(int $n): array {
		$this->migrateLegacyIfNeeded();
		$config = $this->moduleConfig();
		$batch  = max(1, min(50, (int) ($config['ua_rotate_batch'] ?? 20)));
		$n      = max(1, min($n, $batch));
		if (!$this->factory->canGenerate($config)) {
			return [
				'ok'    => FALSE,
				'added' => 0,
				'error' => __('Не задан ключ API для генерации User-Agent. Укажите ключ в настройках или впишите строку вручную.'),
				'items' => [],
			];
		}

		$generator = $this->factory->make($config);
		$source    = $this->factory->providerToUaSource($config);
		$added     = 0;
		$items     = [];

		try {
			for ($i = 0; $i < $n; $i++) {
				if (!$this->withinRotateBudget()) {
					break;
				}

				$ua  = UserAgentConfigHelper::applyDefaultSuffix($generator->generate($config), $config);
				$row = $this->persistGenerated($ua, $source, FALSE);

				if ($row !== NULL) {
					$added++;
					$items[] = $this->rowToArray($row);
				}
			}
		} catch (\Throwable $e) {
			return [
				'ok'    => FALSE,
				'added' => $added,
				'error' => $e->getMessage(),
				'items' => $items,
			];
		}

		return [
			'ok'    => TRUE,
			'added' => $added,
			'error' => NULL,
			'items' => $items,
		];
	}

	/**
	 * Разбирает несколько строк User-Agent.
	 *
	 * @param   array  $lines  Список строк.
	 *
	 * @return array
	 */
	public function parseLines(array $lines): array {
		$out = [];

		foreach ($lines as $line) {
			$line = trim($line);

			if ($line === '') {
				continue;
			}

			$out[] = $this->parser->parse($line)->toArray();
		}

		return $out;
	}

	/**
	 * Добавить строку: parse → local, as-is без parse meta → custom.
	 *
	 * @param   list<string>|null  $os
	 * @param   list<string>|null  $browsers
	 * @param   list<string>|null  $devices
	 */
	public function addEntry(
		string $ua,
		string $source = 'custom',
		bool   $parseMeta = TRUE,
		bool   $autoRenew = FALSE,
		?array $os = NULL,
		?array $browsers = NULL,
		?array $devices = NULL,
	): ?UserAgent {
		$this->migrateLegacyIfNeeded();
		$ua = trim($ua);

		if ($ua === '') {
			return NULL;
		}

		if (!in_array($source, UserAgent::SOURCES, TRUE)) {
			$source = 'custom';
		}

		if ($parseMeta && $source === 'custom') {
			$source = 'local';
		}

		$entity                  = new UserAgent();
		$entity->additional_info = $ua;
		$entity->ua_source       = $source;
		$entity->auto_renew      = $autoRenew && in_array($source, ['apininja', 'apilayer'], TRUE);
		$entity->createdAt       = new \DateTimeImmutable();

		if ($os !== NULL) {
			$entity->setOperatingSystems($os);
		}

		if ($browsers !== NULL) {
			$entity->setBrowsers($browsers);
		}

		if ($devices !== NULL) {
			$entity->setDevices($devices);
		}

		if ($parseMeta) {
			$this->applyParseToEntity($entity, $ua);
		}

		if ($this->findDuplicate($entity) !== NULL) {
			return NULL;
		}

		$this->repo()->saveEntity($entity);

		return $entity;
	}

	/**
	 * Обновляет запись пула UA.
	 *
	 * @param   int      $id  Идентификатор записи.
	 * @param   ?array   $os  ОС.
	 * @param   ?array   $browsers  Браузеры.
	 * @param   ?array   $devices  Устройства.
	 * @param   ?string  $additionalInfo
	 * @param   ?string  $source  Код источника.
	 * @param   ?bool    $autoRenew  Флаг auto_renew.
	 *
	 * @return bool
	 */
	public function updateEntry(
		int     $id,
		?array  $os = NULL,
		?array  $browsers = NULL,
		?array  $devices = NULL,
		?string $additionalInfo = NULL,
		?string $source = NULL,
		?bool   $autoRenew = NULL,
	): bool {
		$this->migrateLegacyIfNeeded();
		$entity = $this->repo()->findOneById($id);

		if ($entity === NULL) {
			return FALSE;
		}

		if ($os !== NULL) {
			$entity->setOperatingSystems($os);
		}

		if ($browsers !== NULL) {
			$entity->setBrowsers($browsers);
		}

		if ($devices !== NULL) {
			$entity->setDevices($devices);
		}

		if ($additionalInfo !== NULL) {
			$entity->additional_info = $additionalInfo;
		}

		if ($source !== NULL && in_array($source, UserAgent::SOURCES, TRUE)) {
			$entity->ua_source = $source;
		}

		if ($autoRenew !== NULL) {
			$entity->auto_renew = $autoRenew && in_array($entity->ua_source, ['apininja', 'apilayer'], TRUE);
		}

		$this->repo()->saveEntity($entity);

		return TRUE;
	}

	/**
	 * Удаляет записи по id.
	 *
	 * @param   array  $ids  Список идентификаторов.
	 *
	 * @return int
	 */
	public function deleteIds(array $ids): int {
		$this->migrateLegacyIfNeeded();

		return $this->repo()->deleteByIds($ids);
	}

	/**
	 * Случайная строка UA из пула.
	 *
	 * @return ?string
	 */
	public function pickRandomString(): ?string {
		$this->migrateLegacyIfNeeded();
		$row = $this->repo()->pickRandom();

		if ($row === NULL) {
			return NULL;
		}

		$ua = $row->generateUaString();

		return $ua !== '' ? $ua : NULL;
	}

	/**
	 * Обновить строки с auto_renew через API.
	 *
	 * @return array{ok:bool,renewed:int,error:?string}
	 */
	public function renewAutoRows(): array {
		$this->migrateLegacyIfNeeded();
		$config  = $this->moduleConfig();
		$batch   = max(1, min(50, (int) ($config['ua_rotate_batch'] ?? 20)));
		$rows    = $this->repo()->findAutoRenewApi($batch);
		$renewed = 0;

		if ($rows === []) {
			return ['ok' => TRUE, 'renewed' => 0, 'error' => NULL];
		}

		try {
			foreach ($rows as $row) {
				if (!$this->withinRotateBudget()) {
					break;
				}

				$rowConfig                = $config;
				$rowConfig['ua_provider'] = $row->ua_source === 'apilayer' ? 'apilayer' : 'api_ninjas';

				if (!$this->factory->hasKey($rowConfig)) {
					continue;
				}

				$overrides            = [
					'os'      => UserAgentConfigHelper::pickOne($row->getOperatingSystems()),
					'browser' => UserAgentConfigHelper::pickOne($row->getBrowsers()),
					'device'  => UserAgentConfigHelper::pickOne($row->getDevices()),
				];
				$generator            = $this->factory->make($rowConfig);
				$ua                   = UserAgentConfigHelper::applyDefaultSuffix(
					$generator->generate($rowConfig, array_filter($overrides, static fn (string $v): bool => $v !== '')),
					$config,
				);
				$row->additional_info = $ua;
				$this->applyParseToEntity($row, $ua);
				$this->repo()->saveEntity($row);
				$renewed++;
			}
		} catch (\Throwable $e) {
			return ['ok' => FALSE, 'renewed' => $renewed, 'error' => $e->getMessage()];
		}

		return ['ok' => TRUE, 'renewed' => $renewed, 'error' => NULL];
	}

	/**
	 * Ротация пула UA (renew + пополнение) с бюджетом времени.
	 *
	 * @return array
	 */
	public function rotate(): array {
		$this->rotateDeadlineNs = hrtime(true) + self::ROTATE_TIME_BUDGET_SEC * 1_000_000_000;

		try {
			return $this->rotateWithinBudget();
		} finally {
			$this->rotateDeadlineNs = NULL;
		}
	}

	/**
	 * Проверяет, не превышен ли лимит ротаций.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function withinRotateBudget(): bool {
		return $this->rotateDeadlineNs === NULL || hrtime(true) <= $this->rotateDeadlineNs;
	}

	/**
	 * Внутренний прогон ротации в лимите времени.
	 *
	 * @return array
	 */
	private function rotateWithinBudget(): array {
		$this->migrateLegacyIfNeeded();
		$config = $this->moduleConfig();

		if (empty($config['ua_rotate_enabled'])) {
			$message = __('Ротация выключена в настройках');
			$this->rememberRotate($message);

			return ['ok' => FALSE, 'message' => $message, 'count' => $this->count()];
		}

		$renew = $this->renewAutoRows();
		$parts = [];

		if ($renew['renewed'] > 0) {
			$parts[] = __('Обновлено строк: ') . $renew['renewed'];
		}

		if ($renew['error'] !== NULL) {
			$parts[] = $renew['error'];
		}

		$provider = (string) ($config['ua_provider'] ?? 'api_ninjas');

		if ($provider === 'local') {
			$message = $parts !== [] ? implode('. ', $parts) : __('Локальный режим: только renew API-строк, пополнение пула пропущено');
			$this->rememberRotate($message);

			return ['ok' => $renew['ok'], 'message' => $message, 'count' => $this->count()];
		}

		if (!$this->factory->hasKey($config)) {
			$message = __('Не задан ключ выбранного сервиса генерации');

			if ($parts !== []) {
				$message = implode('. ', $parts) . '. ' . $message;
			}

			$this->rememberRotate($message);

			return ['ok' => FALSE, 'message' => $message, 'count' => $this->count()];
		}

		$mode   = (string) ($config['ua_rotate_mode'] ?? 'topup');
		$target = max(1, (int) ($config['ua_pool_size'] ?? 50));
		$batch  = max(1, min(50, (int) ($config['ua_rotate_batch'] ?? 20)));
		$repo   = $this->repo();

		if ($mode === 'refill') {
			$repo->deleteAll();
		}

		$need       = max(0, $target - $repo->countAll());
		$toGenerate = min($need, $batch);

		if ($toGenerate < 1) {
			$message = $parts !== [] ? implode('. ', $parts) . '. ' . __('Пул уже заполнен') : __('Пул уже заполнен');
			$this->rememberRotate($message);

			return ['ok' => TRUE, 'message' => $message, 'count' => $repo->countAll()];
		}

		$result = $this->generateMany($toGenerate);

		if (!$result['ok']) {
			$message = (string) ($result['error'] ?? __('Ошибка генерации'));

			if ($parts !== []) {
				$message = implode('. ', $parts) . '. ' . $message;
			}

			$this->rememberRotate($message);

			return ['ok' => FALSE, 'message' => $message, 'count' => $repo->countAll()];
		}

		$count   = $repo->countAll();
		$parts[] = __('Добавлено строк: ') . $result['added'];
		$parts[] = __('В пуле сейчас: ') . $count;

		if (!$this->withinRotateBudget() && $result['added'] < $toGenerate) {
			$parts[] = __('Остановлено по лимиту времени; остаток — в следующем прогоне');
		}

		$message = implode('. ', $parts);
		$this->rememberRotate($message);

		return ['ok' => TRUE, 'message' => $message, 'count' => $count];
	}

	/**
	 * Одноразовый перенос legacy-колонок без DDL в install.xml.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function migrateLegacyIfNeeded(): void {
		if ($this->migrated) {
			return;
		}

		$this->migrated = TRUE;
		$config         = $this->moduleConfig();

		if (!empty($config['ua_pool_schema_v2'])) {
			return;
		}

		try {
			$db      = Application::instance()->database();
			$prefix  = DataManager::getPrefix();
			$table   = $prefix . '_parserkit_user_agents';
			$colStmt = $db->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`');
			$cols    = [];

			foreach ($colStmt as $row) {
				$name = is_array($row) ? (string) ($row['Field'] ?? $row['field'] ?? '') : '';

				if ($name !== '') {
					$cols[] = $name;
				}
			}

			if ($cols === [] || !in_array('user_agent', $cols, TRUE)) {
				$config['ua_pool_schema_v2'] = 1;
				DataManager::saveConfig(ParserKitIdentity::code(), $config);

				return;
			}

			$hasNew   = in_array('additional_info', $cols, TRUE);
			// ponytail: одноразовый перенос legacy-колонок; QueryBuilder не обязателен.
			$dataStmt = $db->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`');

			foreach ($dataStmt as $raw) {
				if (!is_array($raw)) {
					continue;
				}

				$legacyUa = trim((string) ($raw['user_agent'] ?? ''));

				if ($legacyUa === '') {
					continue;
				}

				$id     = (int) ($raw['id'] ?? 0);
				$entity = $id > 0 ? $this->repo()->findOneById($id) : NULL;

				if ($entity === NULL) {
					if ($hasNew) {
						continue;
					}

					$entity = new UserAgent();
				}

				$entity->additional_info = $legacyUa;
				$source                  = strtolower(trim((string) ($raw['source'] ?? 'custom')));
				$entity->ua_source       = match ($source) {
					'ninjas', 'apininja', 'api_ninjas' => 'apininja',
					'apilayer'                         => 'apilayer',
					'local'                            => 'local',
					default                            => 'custom',
				};
				$entity->auto_renew      = FALSE;
				$metaJson                = (string) ($raw['meta_json'] ?? '');
				$meta                    = $metaJson !== '' ? json_decode($metaJson, TRUE) : NULL;

				if (is_array($meta)) {
					$os      = trim((string) ($meta['os'] ?? ''));
					$browser = trim((string) ($meta['browser'] ?? ''));
					$device  = trim((string) ($meta['device_type'] ?? $meta['device'] ?? ''));
					$entity->setOperatingSystems($os !== '' ? [$os] : []);
					$entity->setBrowsers($browser !== '' ? [$browser] : []);
					$entity->setDevices($device !== '' ? [$device] : []);
				} else {
					$this->applyParseToEntity($entity, $legacyUa);
				}

				$this->repo()->saveEntity($entity);
			}

			$config['ua_pool_schema_v2'] = 1;
			DataManager::saveConfig(ParserKitIdentity::code(), $config);
		} catch (\Throwable) {
			// Таблицы ещё нет или Cycle ещё не создал — пропуск.
		}
	}

	/**
	 * Сохраняет сгенерированный User-Agent в хранилище.
	 *
	 * @param   string  $ua         Строка User-Agent.
	 * @param   string  $source     Строковое значение.
	 * @param   bool    $autoRenew  Логический флаг.
	 *
	 * @return ?UserAgent Значение типа UserAgent или null.
	 */
	private function persistGenerated(string $ua, string $source, bool $autoRenew): ?UserAgent {
		$ua = trim($ua);

		if ($ua === '') {
			return NULL;
		}

		$entity                  = new UserAgent();
		$entity->additional_info = $ua;
		$entity->ua_source       = $source;
		$entity->auto_renew      = $autoRenew;
		$entity->createdAt       = new \DateTimeImmutable();
		$this->applyParseToEntity($entity, $ua);

		if ($this->findDuplicate($entity) !== NULL) {
			return NULL;
		}

		$this->repo()->saveEntity($entity);

		return $entity;
	}

	/**
	 * Применяет разобранные поля к сущности новости.
	 *
	 * @param   UserAgent  $entity  Сущность новости.
	 * @param   string     $ua      Строка User-Agent.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function applyParseToEntity(UserAgent $entity, string $ua): void {
		$parsed = $this->parser->parse($ua);

		if (!$parsed->valid) {
			return;
		}

		if ($parsed->os !== '') {
			$entity->setOperatingSystems([$parsed->os]);
		}

		if ($parsed->browser !== '') {
			$browser = $parsed->browser;

			if ($parsed->browser_version !== '') {
				$browser .= ' ' . $parsed->browser_version;
			}

			$entity->setBrowsers([$browser]);
		}

		$device = $parsed->device_type !== '' ? $parsed->device_type : $parsed->device;

		if ($device !== '') {
			$entity->setDevices([$device]);
		}
	}

	/**
	 * Ищет дубликат новости по правилам модуля.
	 *
	 * @param   UserAgent  $entity  Сущность новости.
	 *
	 * @return ?UserAgent Значение типа UserAgent или null.
	 */
	private function findDuplicate(UserAgent $entity): ?UserAgent {
		$info = trim((string) ($entity->additional_info ?? ''));

		if ($info !== '') {
			$byInfo = $this->repo()->findByAdditionalInfo($info);

			if ($byInfo !== NULL && ($entity->id() === 0 || $byInfo->id() !== $entity->id())) {
				return $byInfo;
			}
		}

		$needle = $entity->generateUaString();

		if ($needle === '') {
			return NULL;
		}

		foreach ($this->repo()->findAllNewestFirst(5000) as $row) {
			if ($entity->id() > 0 && $row->id() === $entity->id()) {
				continue;
			}

			if ($row->generateUaString() === $needle) {
				return $row;
			}
		}

		return NULL;
	}

	/**
	 * Запоминает факт ротации User-Agent.
	 *
	 * @param   string  $message  Строковое значение.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function rememberRotate(string $message): void {
		$config                           = $this->moduleConfig();
		$config['ua_rotate_last_at']      = date('c');
		$config['ua_rotate_last_message'] = $message;
		DataManager::saveConfig(ParserKitIdentity::code(), $config);
	}

	/**
	 * Возвращает репозиторий сущностей модуля.
	 *
	 * @return UserAgentRepository Экземпляр UserAgentRepository.
	 */
	private function repo(): UserAgentRepository {
		/** @var UserAgentRepository $repo */
		$repo = Application::instance()->database()->repository(UserAgent::class);

		return $repo;
	}

	/**
	 * Преобразует сущность User-Agent в массив для ответа API.
	 *
	 * @param   UserAgent  $row  Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	private function rowToArray(UserAgent $row): array {
		$created = '';

		try {
			$created = $row->createdAt()->format('c');
		} catch (\Error) {
			$created = '';
		}

		return [
			'id'               => $row->id(),
			'operating_system' => $row->getOperatingSystems(),
			'browser'          => $row->getBrowsers(),
			'device'           => $row->getDevices(),
			'additional_info'  => $row->additional_info,
			'ua_source'        => $row->ua_source,
			'auto_renew'       => $row->auto_renew,
			'ua_string'        => $row->generateUaString(),
			'created_at'       => $created,
		];
	}

}
