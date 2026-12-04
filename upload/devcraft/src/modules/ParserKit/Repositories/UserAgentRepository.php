<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\UserAgent;

/**
 * Репозиторий пула User-Agent.
 */
final class UserAgentRepository extends AbstractRepository {

	/**
	 * Находит сущность по id.
	 *
	 * @param   int  $id  Идентификатор.
	 *
	 * @return ?UserAgent Значение типа UserAgent или null.
	 */
	public function findOneById(int $id): ?UserAgent {
		/** @var UserAgent|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	/**
	 * Ищет запись пула по строке UA.
	 *
	 * @param   string  $ua  Строка User-Agent.
	 *
	 * @return ?UserAgent Значение типа UserAgent или null.
	 */
	public function findByAdditionalInfo(string $ua): ?UserAgent {
		$ua = trim($ua);

		if($ua === '') {
			return NULL;
		}

		/** @var UserAgent|null $entity */
		$entity = $this->select()->where('additional_info', $ua)->fetchOne();

		return $entity;
	}

	/**
	 * Число записей в пуле.
	 *
	 * @return int Целое число.
	 */
	public function countAll(): int {
		return (int) $this->select()->count();
	}

	/**
	 * Все записи пула, новые сверху.
	 *
	 * @param   int  $limit  Ограничение выборки.
	 *
	 * @return array
	 */
	public function findAllNewestFirst(int $limit = 500): array {
		/** @var list<UserAgent> */
		return $this->select()->orderBy('id', 'DESC')->limit(max(1, $limit))->fetchAll();
	}

	/**
	 * Строки с авто-обновлением через API.
	 *
	 * @param   int  $limit  Максимальная длина или число.
	 *
	 * @return array Массив результата.
	 */
	public function findAutoRenewApi(int $limit = 20): array {
		/** @var list<UserAgent> */
		return $this->select()
			->where('auto_renew', true)
			->where('ua_source', 'in', ['apininja', 'apilayer'])
			->orderBy('id', 'ASC')
			->limit(max(1, $limit))
			->fetchAll();
	}

	/**
	 * Очищает пул.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function deleteAll(): void {
		foreach($this->findAllNewestFirst(100000) as $row) {
			$this->deleteEntity($row);
		}
	}

	/**
	 * Удаляет записи пула по списку id.
	 *
	 * @param   array  $ids  Список идентификаторов.
	 *
	 * @return int
	 */
	public function deleteByIds(array $ids): int {
		$deleted = 0;

		foreach($ids as $id) {
			$id = (int) $id;

			if($id <= 0) {
				continue;
			}

			$row = $this->findOneById($id);

			if($row === NULL) {
				continue;
			}

			$this->deleteEntity($row);
			$deleted++;
		}

		return $deleted;
	}

	/**
	 * Случайная запись пула.
	 *
	 * @return ?UserAgent Значение типа UserAgent или null.
	 */
	public function pickRandom(): ?UserAgent {
		$count = $this->countAll();

		if($count < 1) {
			return NULL;
		}

		$offset = random_int(0, $count - 1);
		/** @var UserAgent|null $entity */
		$entity = $this->select()->orderBy('id')->offset($offset)->limit(1)->fetchOne();

		return $entity;
	}

}
