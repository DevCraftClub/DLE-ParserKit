<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Поле схемы донора (лист или группа).
 */
final class DiscoveredField {

	public const string ROLE_LEAF  = 'leaf';

	public const string ROLE_GROUP = 'group';

	/** @var list<string> */
	public const array DATA_TYPES = [
		'string',
		'int',
		'float',
		'bool',
		'date',
		'datetime',
		'list',
		'object',
	];

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		public readonly string  $path,
		public readonly string  $label,
		public readonly ?string $sample = NULL,
		public readonly bool    $present = TRUE,
		public readonly string  $role = self::ROLE_LEAF,
		public readonly bool    $is_terminal = FALSE,
		public readonly ?string $alias = NULL,
		public readonly string  $data_type = 'string',
		public readonly string  $description = '',
		public readonly string  $source_path = '',
	) {}

	/**
	 * Представление объекта массивом.
	 *
	 * @return array
	 */
	public function toArray(): array {
		return [
			'path'        => $this->path,
			'label'       => $this->label,
			'sample'      => $this->sample,
			'present'     => $this->present,
			'role'        => $this->role === self::ROLE_GROUP ? self::ROLE_GROUP : self::ROLE_LEAF,
			'is_terminal' => $this->is_terminal,
			'alias'       => $this->alias !== NULL && $this->alias !== '' ? $this->alias : NULL,
			'data_type'   => self::normalizeDataType($this->data_type, $this->role),
			'description' => $this->description,
			'source_path' => $this->source_path,
		];
	}

	/**
	 * Создаёт DTO из массива.
	 *
	 * @param   array  $row  Строка данных.
	 *
	 * @return self
	 */
	public static function fromArray(array $row): self {
		$role  = (string) ($row['role'] ?? self::ROLE_LEAF);
		$role  = $role === self::ROLE_GROUP ? self::ROLE_GROUP : self::ROLE_LEAF;
		$alias = isset($row['alias']) ? trim((string) $row['alias']) : '';

		return new self(
			path       : (string) ($row['path'] ?? ''),
			label      : (string) ($row['label'] ?? $row['path'] ?? ''),
			sample     : isset($row['sample']) ? (string) $row['sample'] : NULL,
			present    : array_key_exists('present', $row) ? !empty($row['present']) : TRUE,
			role       : $role,
			is_terminal: !empty($row['is_terminal']),
			alias      : $alias !== '' ? $alias : NULL,
			data_type  : self::normalizeDataType((string) ($row['data_type'] ?? 'string'), $role),
			description: trim((string) ($row['description'] ?? '')),
			source_path: trim((string) ($row['source_path'] ?? '')),
		);
	}

	/**
	 * Проверяет alias поля схемы.
	 *
	 * @param   string  $alias
	 *
	 * @return bool
	 */
	public static function isValidAlias(string $alias): bool {
		return $alias === '' || (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias);
	}

	/**
	 * Один путь — одна строка. Непустое имя не повторяется: к занятому добавляется _2, _3…
	 *
	 * @param   list<array<string, mixed>>  $rows
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function dedupeList(array $rows): array {
		$byPath = [];

		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}

			$path = trim((string) ($row['path'] ?? ''));

			if ($path === '') {
				continue;
			}

			$row['path'] = $path;

			if (!isset($byPath[$path])) {
				$byPath[$path] = $row;
				continue;
			}

			$byPath[$path] = self::preferField($byPath[$path], $row);
		}

		$out = array_values($byPath);
		usort($out, static fn (array $a, array $b): int => strcmp((string) $a['path'], (string) $b['path']));

		$used = [];

		foreach ($out as $index => $row) {
			$alias = trim((string) ($row['alias'] ?? ''));

			if ($alias === '') {
				$out[$index]['alias'] = NULL;
				continue;
			}

			$base = $alias;
			$n    = 2;

			while (isset($used[$alias])) {
				$alias = $base . '_' . $n;
				$n++;
			}

			$used[$alias]         = TRUE;
			$out[$index]['alias'] = $alias;
		}

		return $out;
	}

	/**
	 * Предпочтительное поле из кандидатов.
	 *
	 * @param   array  $keep
	 * @param   array  $other
	 *
	 * @return array
	 */
	private static function preferField(array $keep, array $other): array {
		$keepGroup  = ($keep['role'] ?? '') === self::ROLE_GROUP;
		$otherGroup = ($other['role'] ?? '') === self::ROLE_GROUP;
		$winner     = $keep;
		$loser      = $other;

		if (!$keepGroup && $otherGroup) {
			$winner = $other;
			$loser  = $keep;
		} elseif ($keepGroup === $otherGroup) {
			$keepPresent  = !array_key_exists('present', $keep) || !empty($keep['present']);
			$otherPresent = !array_key_exists('present', $other) || !empty($other['present']);

			if (!$keepPresent && $otherPresent) {
				$winner = $other;
				$loser  = $keep;
			}
		}

		if (trim((string) ($winner['description'] ?? '')) === '' && trim((string) ($loser['description'] ?? '')) !== '') {
			$winner['description'] = $loser['description'];
		}

		if (trim((string) ($winner['alias'] ?? '')) === '' && trim((string) ($loser['alias'] ?? '')) !== '') {
			$winner['alias'] = $loser['alias'];
		}

		if (trim((string) ($winner['source_path'] ?? '')) === '' && trim((string) ($loser['source_path'] ?? '')) !== '') {
			$winner['source_path'] = $loser['source_path'];
		}

		$winnerSample = $winner['sample'] ?? NULL;

		if ($winnerSample === NULL || $winnerSample === '') {
			$loserSample = $loser['sample'] ?? NULL;

			if ($loserSample !== NULL && $loserSample !== '') {
				$winner['sample'] = $loserSample;
			}
		}

		return $winner;
	}

	/**
	 * Короткий alias из path (sanitize).
	 *
	 * @param   string  $path  Путь в данных.
	 *
	 * @return string Строковый результат.
	 */
	public static function aliasFromPath(string $path): string {
		$raw = preg_replace('/[^A-Za-z0-9_]+/', '_', $path) ?? '';
		$raw = trim($raw, '_');

		if ($raw === '') {
			return 'field';
		}

		if (preg_match('/^[0-9]/', $raw)) {
			$raw = 'f_' . $raw;
		}

		return $raw;
	}

	/**
	 * Нормализует тип данных поля схемы.
	 *
	 * @param   string  $type  Тип.
	 * @param   string  $role
	 *
	 * @return string
	 */
	public static function normalizeDataType(string $type, string $role = self::ROLE_LEAF): string {
		$type = strtolower(trim($type));

		if ($role === self::ROLE_GROUP) {
			return in_array($type, ['list', 'object'], TRUE) ? $type : 'object';
		}

		return in_array($type, self::DATA_TYPES, TRUE) ? $type : 'string';
	}

	/**
	 * Эвристический тип данных по образцу.
	 *
	 * @param   ?string  $sample
	 * @param   string   $role
	 * @param   bool     $isListGroup
	 *
	 * @return string
	 */
	public static function heuristicDataType(?string $sample, string $role, bool $isListGroup = FALSE): string {
		if ($role === self::ROLE_GROUP) {
			return $isListGroup ? 'list' : 'object';
		}

		if ($sample === NULL || $sample === '') {
			return 'string';
		}

		$s = trim($sample);

		if (in_array(strtolower($s), ['true', 'false', '1', '0', 'yes', 'no'], TRUE)) {
			return 'bool';
		}

		if (preg_match('/^-?\d+$/', $s)) {
			return 'int';
		}

		if (preg_match('/^-?\d+\.\d+$/', $s)) {
			return 'float';
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
			return 'date';
		}

		if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $s)) {
			return 'datetime';
		}

		return 'string';
	}

}
