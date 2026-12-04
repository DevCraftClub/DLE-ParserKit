<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;

/**
 * Репозиторий доноров ParserKit.
 */
final class DonorRepository extends AbstractRepository {

	/**
	 * Находит сущность по id.
	 *
	 * @param   int  $id  Идентификатор.
	 *
	 * @return ?Donor Значение типа Donor или null.
	 */
	public function findOneById(int $id): ?Donor {
		/** @var Donor|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	/**
	 * Находит сущность по имени.
	 *
	 * @param   string  $name  Имя записи.
	 *
	 * @return ?Donor Значение типа Donor или null.
	 */
	public function findByName(string $name): ?Donor {
		/** @var Donor|null $entity */
		$entity = $this->select()->where('name', $name)->fetchOne();

		return $entity;
	}

	/**
	 * Проверяет, занято ли имя.
	 *
	 * @param   string  $name      Имя записи.
	 * @param   ?int    $exceptId  Целое число.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function isNameTaken(string $name, ?int $exceptId = NULL): bool {
		$select = $this->select()->where('name', $name);

		if ($exceptId !== NULL && $exceptId > 0) {
			$select = $select->where('id', '!=', $exceptId);
		}

		return $select->fetchOne() !== NULL;
	}

	/**
	 * Активные доноры со схемой списка.
	 *
	 * @return array
	 */
	public function findActiveWithSchema(): array {
		/** @var list<Donor> $all */
		$all = $this->select()
			->where('active', TRUE)
			->load('requestSchemas')
			->orderBy('name')
			->fetchAll();
		$out = [];

		foreach ($all as $donor) {
			if ($donor->hasSchema()) {
				$out[] = $donor;
			}
		}

		return $out;
	}

	/**
	 * Возвращает всех доноров в порядке сортировки списка.
	 *
	 * @return array Массив результата.
	 */
	public function findAllOrdered(): array {
		/** @var list<Donor> */
		return $this->select()->orderBy('name')->fetchAll();
	}

	/**
	 * Удаляет сущность (и связанные записи при необходимости).
	 *
	 * @param   object  $entity  Сущность новости.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function deleteEntity(object $entity): bool {
		if ($entity instanceof Donor) {
			/** @var RequestSchemaRepository $schemas */
			$schemas = Application::instance()->database()->repository(RequestSchema::class);

			foreach ($schemas->findByDonor($entity->id()) as $schema) {
				parent::deleteEntity($schema);
			}
		}

		return parent::deleteEntity($entity);
	}

}
