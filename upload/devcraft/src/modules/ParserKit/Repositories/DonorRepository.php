<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\ParserKit\Models\Donor;

/**
 * Репозиторий доноров ParserKit.
 */
final class DonorRepository extends AbstractRepository {

	public function findOneById(int $id): ?Donor {
		/** @var Donor|null $entity */
		$entity = $this->select()->where('id', $id)->fetchOne();

		return $entity;
	}

	public function findByName(string $name): ?Donor {
		/** @var Donor|null $entity */
		$entity = $this->select()->where('name', $name)->fetchOne();

		return $entity;
	}

	public function isNameTaken(string $name, ?int $exceptId = NULL): bool {
		$select = $this->select()->where('name', $name);

		if($exceptId !== NULL && $exceptId > 0) {
			$select = $select->where('id', '!=', $exceptId);
		}

		return $select->fetchOne() !== NULL;
	}

	/**
	 * @return list<Donor>
	 */
	public function findActiveWithSchema(): array {
		/** @var list<Donor> $all */
		$all = $this->select()->where('active', true)->orderBy('name')->fetchAll();
		$out = [];

		foreach($all as $donor) {
			if($donor->hasSchema()) {
				$out[] = $donor;
			}
		}

		return $out;
	}

	/**
	 * @return list<Donor>
	 */
	public function findAllOrdered(): array {
		/** @var list<Donor> */
		return $this->select()->orderBy('name')->fetchAll();
	}

}
