<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Proxy;

use DevCraft\Core\Application;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\Proxy;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\ProxyRepository;
use InvalidArgumentException;
use RuntimeException;

/**
 * Пул прокси: список, CRUD, выбор следующей записи.
 */
final class ProxyPoolService {

	/**
	 * Строки пула для таблицы админки.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listRows(int $limit = 500): array {
		$out = [];

		foreach ($this->repo()->findAllNewestFirst($limit) as $row) {
			$out[] = $row->toListRow();
		}

		return $out;
	}

	public function count(): int {
		return $this->repo()->countAll();
	}

	/**
	 * @param   array<string,mixed>  $data
	 */
	public function add(array $data): Proxy {
		$row = new Proxy();
		$this->fill($row, $data);
		$this->repo()->saveEntity($row);

		return $row;
	}

	/**
	 * @param   array<string,mixed>  $data
	 */
	public function update(int $id, array $data): Proxy {
		$row = $this->repo()->findOneById($id);

		if ($row === NULL) {
			throw new InvalidArgumentException('Прокси не найден');
		}

		$this->fill($row, $data);
		$this->repo()->saveEntity($row);

		return $row;
	}

	/**
	 * @param   list<int|string>  $ids
	 */
	public function deleteIds(array $ids): int {
		return $this->repo()->deleteByIds($ids);
	}

	/**
	 * Удаляет все записи пула (режим refill у провайдера).
	 */
	public function deleteAll(): int {
		$ids = [];

		foreach ($this->repo()->findAllNewestFirst(10000) as $row) {
			$ids[] = $row->id();
		}

		return $ids === [] ? 0 : $this->repo()->deleteByIds($ids);
	}

	public function findOne(int $id): ?Proxy {
		return $this->repo()->findOneById($id);
	}

	public function findByHostPort(string $host, int $port, ?string $username = NULL): ?Proxy {
		return $this->repo()->findOneByHostPort($host, $port, $username);
	}

	/**
	 * Добавляет или обновляет прокси по host+port (+логин, если задан).
	 *
	 * @param   array<string,mixed>  $data
	 *
	 * @return array{row:Proxy,created:bool}
	 */
	public function upsertByHostPort(array $data): array {
		$host     = trim((string) ($data['host'] ?? $data['ip'] ?? ''));
		$port     = (int) ($data['port'] ?? 0);
		$username = array_key_exists('username', $data)
			? (trim((string) $data['username']) !== '' ? trim((string) $data['username']) : NULL)
			: NULL;

		if ($host === '' || $port < 1 || $port > 65535) {
			throw new InvalidArgumentException('Укажите адрес и порт прокси');
		}

		$existing = $this->findByHostPort($host, $port, $username);

		if ($existing === NULL) {
			return ['row' => $this->add($data), 'created' => TRUE];
		}

		return ['row' => $this->update($existing->id(), $data), 'created' => FALSE];
	}

	/**
	 * Следующий активный прокси (round-robin по id в конфиге).
	 *
	 * @throws RuntimeException Пул пуст.
	 */
	public function pickNext(): Proxy {
		// DevCraft ParserKitExtended: start
		// якорь: перед выбором из пула можно обновить записи с провайдера (Webshare)
		// DevCraft ParserKitExtended: end

		$active = $this->repo()->findActiveOrdered();

		if ($active === []) {
			throw new RuntimeException('Пул прокси пуст: добавьте запись или выключите режим «из пула»');
		}

		$config   = DataManager::getConfig(ParserKitIdentity::code());
		$config   = is_array($config) ? $config : [];
		$lastId   = (int) ($config['proxy_pool_cursor'] ?? 0);
		$chosen   = $active[0];
		$takeNext = $lastId <= 0;

		foreach ($active as $row) {
			if ($takeNext) {
				$chosen = $row;
				break;
			}

			if ($row->id() === $lastId) {
				$takeNext = TRUE;
			}
		}

		if (!$takeNext) {
			$chosen = $active[0];
		}

		$config['proxy_pool_cursor'] = $chosen->id();
		DataManager::saveConfig(ParserKitIdentity::code(), $config);

		return $chosen;
	}

	/**
	 * @param   array<string,mixed>  $data
	 */
	private function fill(Proxy $row, array $data): void {
		$creating = $row->id() <= 0;

		if (array_key_exists('host', $data) || array_key_exists('ip', $data) || $creating) {
			$host = trim((string) ($data['host'] ?? $data['ip'] ?? $row->host));

			if ($host === '') {
				throw new InvalidArgumentException('Укажите адрес прокси (IP или хост)');
			}

			$row->host = $host;
		}

		if (array_key_exists('port', $data) || $creating) {
			$port = (int) ($data['port'] ?? $row->port);

			if ($port < 1 || $port > 65535) {
				throw new InvalidArgumentException('Порт прокси должен быть от 1 до 65535');
			}

			$row->port = $port;
		}

		if (array_key_exists('type', $data) || $creating) {
			$row->type = Proxy::normalizeType($data['type'] ?? $row->type);
		}

		if (array_key_exists('username', $data)) {
			$user = trim((string) $data['username']);
			$row->username = $user !== '' ? $user : NULL;
		}

		if (array_key_exists('password', $data)) {
			$pass = (string) $data['password'];
			$row->password = $pass !== '' ? $pass : NULL;
		}

		if (array_key_exists('active', $data)) {
			$row->active = !empty($data['active']);
		} elseif ($creating) {
			$row->active = TRUE;
		}
	}

	private function repo(): ProxyRepository {
		/** @var ProxyRepository $repo */
		$repo = Application::instance()->database()->repository(Proxy::class);

		return $repo;
	}

}
