<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\FillTemplate;

/**
 * Репозиторий шаблонов заполнения ParserKit.
 */
final class FillTemplateRepository extends AbstractRepository {

	/**
	 * Находит сущность по id.
	 */
	public function findOneById(int $id): ?FillTemplate {
		/** @var FillTemplate|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	/**
	 * Находит шаблон по донору и имени.
	 */
	public function findByDonorAndName(int $donorId, string $name): ?FillTemplate {
		/** @var FillTemplate|null $entity */
		$entity = $this->select()
			->where('donor_id', $donorId)
			->where('name', $name)
			->fetchOne();

		return $entity;
	}

	/**
	 * Проверяет, занято ли имя.
	 */
	public function isNameTaken(int $donorId, string $name, ?int $exceptId = NULL): bool {
		$select = $this->select()
			->where('donor_id', $donorId)
			->where('name', $name);

		if($exceptId !== NULL && $exceptId > 0) {
			$select = $select->where('id', '!=', $exceptId);
		}

		return $select->fetchOne() !== NULL;
	}

	/**
	 * @return list<FillTemplate>
	 */
	public function findByDonor(int $donorId): array {
		/** @var list<FillTemplate> */
		return $this->select()
			->where('donor_id', $donorId)
			->orderBy('name')
			->fetchAll();
	}

	/**
	 * @return list<FillTemplate>
	 */
	public function findActiveByDonor(int $donorId): array {
		/** @var list<FillTemplate> */
		return $this->select()
			->where('donor_id', $donorId)
			->where('active', true)
			->orderBy('name')
			->fetchAll();
	}

	/**
	 * Считает шаблоны со сломанными ссылками на поля.
	 */
	public function countBrokenTags(): int {
		return $this->select()->where('has_broken_tags', true)->count();
	}

}
