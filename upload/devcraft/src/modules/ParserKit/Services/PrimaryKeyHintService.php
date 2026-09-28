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
	 * @param   list<DiscoveredField>|list<array{path:string}>  $fields
	 *
	 * @return list<string>
	 */
	public function rank(array $fields): array {
		$paths = [];

		foreach($fields as $field) {
			if($field instanceof DiscoveredField) {
				if($field->present && $field->path !== '') {
					$paths[] = $field->path;
				}
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path !== '' && ($field['present'] ?? true)) {
				$paths[] = $path;
			}
		}

		$paths = array_values(array_unique($paths));
		$scored = [];

		foreach($paths as $path) {
			$score = 1000;
			$lower = strtolower($path);

			foreach(self::RANK as $idx => $needle) {
				if($lower === strtolower($needle) || str_ends_with($lower, '.' . strtolower($needle))) {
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
