<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\RequestSchema;

/**
 * Репозиторий схем запроса. Схема запроса принадлежит ровно одному донору.
 */
final class RequestSchemaRepository extends AbstractRepository {

	/**
	 * Находит сущность по id.
	 */
	public function findOneById(int $id): ?RequestSchema {
		/** @var RequestSchema|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	/**
	 * Находит схему по донору и префиксу.
	 */
	public function findByDonorAndPrefix(int $donorId, string $prefix): ?RequestSchema {
		/** @var RequestSchema|null $entity */
		$entity = $this->select()
			->where('donor_id', $donorId)
			->where('prefix', $prefix)
			->fetchOne();

		return $entity;
	}

	/**
	 * @return list<RequestSchema>
	 */
	public function findByDonor(int $donorId): array {
		/** @var list<RequestSchema> */
		return $this->select()
			->where('donor_id', $donorId)
			->orderBy('sort_order')
			->fetchAll();
	}

	/**
	 * Проверяет, занят ли префикс у донора.
	 */
	public function prefixTaken(int $donorId, string $prefix, ?int $exceptId = NULL): bool {
		$select = $this->select()
			->where('donor_id', $donorId)
			->where('prefix', $prefix);

		if($exceptId !== NULL && $exceptId > 0) {
			$select = $select->where('id', '!=', $exceptId);
		}

		return $select->fetchOne() !== NULL;
	}

}
