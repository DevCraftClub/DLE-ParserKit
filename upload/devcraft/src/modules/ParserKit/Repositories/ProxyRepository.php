<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\Proxy;

/**
 * Репозиторий пула прокси.
 */
final class ProxyRepository extends AbstractRepository {

	public function findOneById(int $id): ?Proxy {
		/** @var Proxy|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	public function findOneByHostPort(string $host, int $port, ?string $username = NULL): ?Proxy {
		$select = $this->select()
			->where('host', $host)
			->where('port', $port);

		if ($username === NULL || $username === '') {
			$select->where('username', NULL);
		} else {
			$select->where('username', $username);
		}

		/** @var Proxy|null $entity */
		$entity = $select->fetchOne();

		return $entity;
	}

	public function countAll(): int {
		return (int) $this->select()->count();
	}

	public function countActive(): int {
		return (int) $this->select()->where('active', TRUE)->count();
	}

	/**
	 * @return list<Proxy>
	 */
	public function findAllNewestFirst(int $limit = 500): array {
		/** @var list<Proxy> */
		return $this->select()->orderBy('id', 'DESC')->limit(max(1, $limit))->fetchAll();
	}

	/**
	 * @return list<Proxy>
	 */
	public function findActiveOrdered(int $limit = 500): array {
		/** @var list<Proxy> */
		return $this->select()
			->where('active', TRUE)
			->orderBy('id', 'ASC')
			->limit(max(1, $limit))
			->fetchAll();
	}

	/**
	 * @param   list<int|string>  $ids
	 */
	public function deleteByIds(array $ids): int {
		$deleted = 0;

		foreach ($ids as $id) {
			$id = (int) $id;

			if ($id <= 0) {
				continue;
			}

			$row = $this->findOneById($id);

			if ($row === NULL) {
				continue;
			}

			$this->deleteEntity($row);
			$deleted++;
		}

		return $deleted;
	}

}
