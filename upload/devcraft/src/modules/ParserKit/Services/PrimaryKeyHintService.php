<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;

/**
 * Ранжирование кандидатов первичного ключа для UI.
 */
final class PrimaryKeyHintService {

	/** @var list<string> */
	private const RANK = [
		'guid',
		'id',
		'@id',
		'link',
	];

	/**
	 * Ранжирует кандидатов в первичный ключ по эвристикам модуля.
	 *
	 * @param   array  $fields  Карта или список полей.
	 *
	 * @return array Массив результата.
	 */
	public function rank(array $fields): array {
		$paths = [];

		foreach($fields as $field) {
			if($field instanceof DiscoveredField) {
				if($field->present && $field->path !== '' && $field->role === DiscoveredField::ROLE_LEAF) {
					$paths[] = $field->path;
				}
				continue;
			}

			$path = (string) ($field['path'] ?? '');
			$role = (string) ($field['role'] ?? DiscoveredField::ROLE_LEAF);

			if($path !== '' && ($field['present'] ?? true) && $role !== DiscoveredField::ROLE_GROUP) {
				$paths[] = $path;
			}
		}

		$paths = array_values(array_unique($paths));
		$scored = [];

		foreach($paths as $path) {
			$score = 1000;
			$lower = strtolower($path);

			foreach(self::RANK as $idx => $needle) {
				$n = strtolower($needle);
				if(
					$lower === $n
					|| str_starts_with($lower, $n . '.')
					|| str_ends_with($lower, '.' . $n)
				) {
					$score = $idx;
					break;
				}
			}

			$scored[] = ['path' => $path, 'score' => $score];
		}

		usort($scored, static function(array $a, array $b): int {
			$c = $a['score'] <=> $b['score'];

			return $c !== 0? $c : strcmp($a['path'], $b['path']);
		});

		return array_map(static fn(array $row): string => $row['path'], $scored);
	}

}
