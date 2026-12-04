<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;

/**
 * Слияние плоских путей полей, роли leaf/group и пометка исчезнувших полей.
 */
final class SchemaDiscoveryService {

	/**
	 * @param   list<list<array{sample:string,source:string}>>|list<array<string, string>>  $recordFieldMaps
	 * @param   list<array<string, mixed>>|null                                             $previous
	 * @param   list<string>                                                                $terminalPaths
	 * @param   array<string, string>                                                       $sources  Короткий путь => исходный путь первой записи
	 *
	 * @return list<DiscoveredField>
	 */
	public function buildFields(
		array  $recordFieldMaps,
		?array $previous = NULL,
		array  $terminalPaths = [],
		string $schemaMerge = 'keep',
		array  $sources = [],
	): array {
		$useKeepMeta = $schemaMerge !== 'heuristic';
		$terminals   = [];

		foreach ($terminalPaths as $tp) {
			$t = trim($tp);

			if ($t !== '') {
				$terminals[$t] = TRUE;
			}
		}

		if ($previous !== NULL) {
			foreach ($previous as $row) {
				if (!is_array($row)) {
					continue;
				}

				$path = (string) ($row['path'] ?? '');

				if ($path !== '' && !empty($row['is_terminal']) && (($row['role'] ?? '') === DiscoveredField::ROLE_GROUP || !isset($row['role']))) {
					$terminals[$path] = TRUE;
				}
			}
		}

		$paths = [];

		foreach ($recordFieldMaps as $map) {
			foreach ($map as $path => $value) {
				$path = (string) $path;

				if ($path === '' || $this->pathHasNumericSegment($path) || $this->isUnderTerminal($path, $terminals)) {
					continue;
				}

				if (!isset($paths[$path])) {
					$paths[$path] = $value;
				} elseif ($paths[$path] === '' && $value !== '') {
					$paths[$path] = $value;
				}
			}
		}

		ksort($paths);

		$previousMap = [];

		if ($previous !== NULL) {
			foreach ($previous as $row) {
				if (!is_array($row)) {
					continue;
				}

				$p = (string) ($row['path'] ?? '');

				if ($p !== '') {
					$previousMap[$p] = $row;
				}
			}
		}

		$groupPaths = [];

		foreach (array_keys($paths) as $path) {
			foreach ($this->ancestorPaths($path) as $ancestor) {
				if (!$this->isUnderTerminal($ancestor, $terminals)) {
					$groupPaths[$ancestor] = TRUE;
				}
			}
		}

		foreach (array_keys($terminals) as $tp) {
			$groupPaths[$tp] = TRUE;
		}

		$fields         = [];
		$listGroupPaths = $this->listGroupPaths(array_keys($paths));

		foreach ($groupPaths as $path => $_) {
			$prev          = $previousMap[$path] ?? NULL;
			$keepMeta      = $useKeepMeta && is_array($prev);
			$isListGroup   = isset($listGroupPaths[$path]);
			$heuristicType = DiscoveredField::heuristicDataType(NULL, DiscoveredField::ROLE_GROUP, $isListGroup);
			$fields[]      = new DiscoveredField(
				path       : $path,
				label      : $keepMeta ? (string) ($prev['label'] ?? $this->labelForPath($path)) : $this->labelForPath($path),
				sample     : NULL,
				present    : TRUE,
				role       : DiscoveredField::ROLE_GROUP,
				is_terminal: isset($terminals[$path]),
				alias      : $this->resolveAlias($path, $prev, $useKeepMeta),
				data_type  : $keepMeta
					? DiscoveredField::normalizeDataType((string) ($prev['data_type'] ?? 'object'), DiscoveredField::ROLE_GROUP)
					: $heuristicType,
				description: $this->keptDescription($prev, $keepMeta),
				source_path: $this->sourceFor($path, $sources, is_array($prev) ? $prev : NULL),
			);
		}

		foreach ($paths as $path => $sample) {
			if (isset($groupPaths[$path])) {
				continue;
			}

			$prev      = $previousMap[$path] ?? NULL;
			$keepMeta  = $useKeepMeta && is_array($prev);
			$heuristic = DiscoveredField::heuristicDataType($sample !== '' ? $sample : NULL, DiscoveredField::ROLE_LEAF);
			$alias     = $this->resolveAlias($path, $prev, $useKeepMeta);

			$dataType = $keepMeta && isset($prev['data_type'])
				? DiscoveredField::normalizeDataType((string) $prev['data_type'], DiscoveredField::ROLE_LEAF)
				: $heuristic;

			$fields[] = new DiscoveredField(
				path       : $path,
				label      : $this->labelForPath($path),
				sample     : $sample !== '' ? $sample : NULL,
				present    : TRUE,
				role       : DiscoveredField::ROLE_LEAF,
				is_terminal: FALSE,
				alias      : $alias,
				data_type  : $dataType,
				description: $this->keptDescription($prev, $keepMeta),
				source_path: $this->sourceFor($path, $sources, $prev),
			);
		}

		foreach ($previousMap as $path => $row) {
			if (isset($paths[$path]) || isset($groupPaths[$path])) {
				continue;
			}

			if ($this->pathHasNumericSegment($path) || $this->isUnderTerminal($path, $terminals)) {
				continue;
			}

			$role     = (string) ($row['role'] ?? DiscoveredField::ROLE_LEAF);
			$roleNorm = $role === DiscoveredField::ROLE_GROUP ? DiscoveredField::ROLE_GROUP : DiscoveredField::ROLE_LEAF;

			$fields[] = new DiscoveredField(
				path       : $path,
				label      : (string) ($row['label'] ?? $this->labelForPath($path)),
				sample     : isset($row['sample']) ? (string) $row['sample'] : NULL,
				present    : FALSE,
				role       : $roleNorm,
				is_terminal: $roleNorm === DiscoveredField::ROLE_GROUP && isset($terminals[$path]),
				alias      : isset($row['alias']) && trim((string) $row['alias']) !== '' ? (string) $row['alias'] : NULL,
				data_type  : DiscoveredField::normalizeDataType((string) ($row['data_type'] ?? 'string'), $roleNorm),
				description: $this->keptDescription($row, TRUE),
				source_path: trim((string) ($row['source_path'] ?? '')),
			);
		}

		$rows = [];

		foreach ($fields as $field) {
			$rows[] = $field->toArray();
		}

		return array_map(
			static fn (array $row): DiscoveredField => DiscoveredField::fromArray($row),
			DiscoveredField::dedupeList($rows),
		);
	}

	/**
	 * Наложить schema_terminals на уже собранные поля (без повторного probe).
	 *
	 * @param   list<array<string, mixed>>  $fields
	 * @param   list<string>                $terminalPaths
	 *
	 * @return list<array{path:string,label:string,sample:?string,present:bool,role:string,is_terminal:bool}>
	 */
	public function applyTerminals(array $fields, array $terminalPaths): array {
		$terminals = [];

		foreach ($terminalPaths as $tp) {
			$t = trim($tp);

			if ($t !== '') {
				$terminals[$t] = TRUE;
			}
		}

		$out = [];

		foreach ($fields as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if ($path === '' || $this->isUnderTerminal($path, $terminals)) {
				continue;
			}

			$role    = (string) ($row['role'] ?? DiscoveredField::ROLE_LEAF);
			$isGroup = $role === DiscoveredField::ROLE_GROUP;
			$out[]   = [
				'path'        => $path,
				'label'       => (string) ($row['label'] ?? $path),
				'sample'      => array_key_exists('sample', $row) && $row['sample'] !== NULL ? (string) $row['sample'] : NULL,
				'present'     => array_key_exists('present', $row) ? !empty($row['present']) : TRUE,
				'role'        => $isGroup ? DiscoveredField::ROLE_GROUP : DiscoveredField::ROLE_LEAF,
				'is_terminal' => $isGroup && isset($terminals[$path]),
				'description' => trim((string) ($row['description'] ?? '')),
				'alias'       => isset($row['alias']) && trim((string) $row['alias']) !== '' ? (string) $row['alias'] : NULL,
				'data_type'   => DiscoveredField::normalizeDataType(
					(string) ($row['data_type'] ?? ($isGroup ? 'object' : 'string')),
					$isGroup ? DiscoveredField::ROLE_GROUP : DiscoveredField::ROLE_LEAF,
				),
			];
		}

		foreach ($terminals as $tp => $_) {
			$found = FALSE;

			foreach ($out as $row) {
				if ($row['path'] === $tp) {
					$found = TRUE;
					break;
				}
			}

			if (!$found) {
				$out[] = [
					'path'        => $tp,
					'label'       => $this->labelForPath($tp),
					'sample'      => NULL,
					'present'     => TRUE,
					'role'        => DiscoveredField::ROLE_GROUP,
					'is_terminal' => TRUE,
					'alias'       => DiscoveredField::aliasFromPath($tp),
					'data_type'   => 'object',
					'description' => '',
					'source_path' => '',
				];
			}
		}

		return DiscoveredField::dedupeList($out);
	}

	/**
	 * Добавляет листья карточки, которых нет в схеме списка.
	 *
	 * @param   list<array<string, mixed>>  $fields
	 * @param   array<string, string>       $flat
	 *
	 * @return list<array<string, mixed>>
	 */
	public function addMissingLeaves(array $fields, array $flat): array {
		$known = [];

		foreach ($fields as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = (string) ($row['path'] ?? '');

			if ($path !== '') {
				$known[$path] = TRUE;
			}
		}

		$extra = [];

		foreach ($flat as $path => $sample) {
			$path = (string) $path;

			if ($path === '' || isset($known[$path]) || $this->pathHasNumericSegment($path)) {
				continue;
			}

			$extra[$path] = (string) $sample;
		}

		if ($extra === []) {
			return $fields;
		}

		foreach ($this->buildFields([$extra]) as $field) {
			$row  = $field->toArray();
			$path = $row['path'];

			if (isset($known[$path])) {
				continue;
			}

			$fields[]     = $row;
			$known[$path] = TRUE;
		}

		return DiscoveredField::dedupeList($fields);
	}

	/**
	 * Терминальные пути из списка полей.
	 *
	 * @param   array  $fields  Список полей.
	 *
	 * @return array
	 */
	public function terminalPathsFromFields(array $fields): array {
		$out = [];

		foreach ($fields as $row) {
			if (!is_array($row)) {
				continue;
			}

			if (!empty($row['is_terminal']) && (string) ($row['role'] ?? '') === DiscoveredField::ROLE_GROUP) {
				$path = trim((string) ($row['path'] ?? ''));

				if ($path !== '') {
					$out[] = $path;
				}
			}
		}

		return array_values(array_unique($out));
	}

	/**
	 * Источник `{search}` для схемы.
	 *
	 * @param   string  $path  Путь в дереве ответа.
	 * @param   array   $sources
	 * @param   ?array  $prev
	 *
	 * @return string
	 */
	private function sourceFor(string $path, array $sources, ?array $prev): string {
		if (isset($sources[$path]) && $sources[$path] !== '') {
			return $sources[$path];
		}

		return trim((string) ($prev['source_path'] ?? ''));
	}

	/**
	 * Путь лежит под терминальным узлом.
	 *
	 * @param   string  $path  Путь в дереве ответа.
	 * @param   array   $terminals
	 *
	 * @return bool
	 */
	private function isUnderTerminal(string $path, array $terminals): bool {
		foreach ($terminals as $tp => $_) {
			if ($tp !== '' && str_starts_with($path, $tp . '.')) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Проверяет, содержит ли путь числовой сегмент индекса списка.
	 *
	 * @param   string  $path  Путь в данных или файловой системе.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function pathHasNumericSegment(string $path): bool {
		return preg_match('/(?:^|\.)\d+(?:\.|$)/', $path) === 1;
	}

	/**
	 * Пути предков для узла схемы.
	 *
	 * @param   string  $path  Путь в дереве ответа.
	 *
	 * @return array
	 */
	private function ancestorPaths(string $path): array {
		$parts = explode('.', $path);

		if (count($parts) < 2) {
			return [];
		}

		$out = [];
		$acc = '';

		for ($i = 0, $n = count($parts) - 1; $i < $n; $i++) {
			$acc   = $acc === '' ? $parts[$i] : $acc . '.' . $parts[$i];
			$out[] = $acc;
		}

		return $out;
	}

	/**
	 * Возвращает подпись для пути в дереве данных.
	 *
	 * @param   string  $path  Путь в данных или файловой системе.
	 *
	 * @return string Строковый результат.
	 */
	private function labelForPath(string $path): string {
		return str_replace(['.', '@'], [' → ', ' @'], $path);
	}

	/**
	 * Описание копируется только с того же пути. Чужому полю не достаётся.
	 *
	 * @param   ?array  $prev      Массив параметров.
	 * @param   bool    $keepMeta  Логический флаг.
	 *
	 * @return string Строковый результат.
	 */
	private function keptDescription(?array $prev, bool $keepMeta): string {
		if (!$keepMeta || !is_array($prev)) {
			return '';
		}

		return trim((string) ($prev['description'] ?? ''));
	}

	/**
	 * Разрешает alias поля в путь.
	 *
	 * @param   string  $path  Путь в дереве ответа.
	 * @param   ?array  $prev
	 * @param   bool    $useKeepMeta
	 *
	 * @return ?string
	 */
	private function resolveAlias(string $path, ?array $prev, bool $useKeepMeta): ?string {
		if ($useKeepMeta && is_array($prev) && isset($prev['alias']) && trim((string) $prev['alias']) !== '') {
			return (string) $prev['alias'];
		}

		if (!$useKeepMeta || !is_array($prev)) {
			return DiscoveredField::aliasFromPath($path);
		}

		return NULL;
	}

	/**
	 * Группы, у которых есть потомки-листы (один проход по путям).
	 *
	 * @param   list<string>  $leafPaths
	 *
	 * @return array<string, true>
	 */
	private function listGroupPaths(array $leafPaths): array {
		$out = [];

		foreach ($leafPaths as $leafPath) {
			$parts  = explode('.', $leafPath);
			$prefix = '';

			for ($i = 0, $n = count($parts) - 1; $i < $n; $i++) {
				$prefix       = $prefix === '' ? $parts[$i] : $prefix . '.' . $parts[$i];
				$out[$prefix] = TRUE;
			}
		}

		return $out;
	}

}
