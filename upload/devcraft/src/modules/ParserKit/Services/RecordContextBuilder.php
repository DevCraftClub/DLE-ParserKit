<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

/**
 * Дерево записи и плоские alias для Twig-контекста.
 */
final class RecordContextBuilder {

	public function __construct(
		private readonly SchemaValueCaster $caster = new SchemaValueCaster(),
	) {}

	/**
	 * @param   array<string, string>        $flatFields
	 * @param   list<array<string, mixed>>   $schemaFields
	 * @param   array<string, mixed>|null    $nestedData
	 *
	 * @return array<string, mixed>
	 */
	public function build(array $flatFields, array $schemaFields, ?array $nestedData = NULL): array {
		if($nestedData !== NULL && $nestedData !== []) {
			$tree = $this->castNested($nestedData, '', $this->typeMap($schemaFields));
		} else {
			$tree = $this->buildTreeFromFlat($flatFields, $schemaFields);
		}

		$listPaths = $this->listPathSet($schemaFields);
		$tree = $this->hoistBareItem($tree, $schemaFields, $listPaths);
		$this->wrapAssocLists($tree, $listPaths);

		return $this->withAliases($tree, $schemaFields, $listPaths);
	}

	/**
	 * @param   array<string, string>       $flatFields
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	public function buildFromFlat(array $flatFields, array $schemaFields): array {
		return $this->build($flatFields, $schemaFields);
	}

	/**
	 * @param   array<string, mixed>        $nestedData
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	public function buildFromNested(array $nestedData, array $schemaFields): array {
		return $this->build([], $schemaFields, $nestedData);
	}

	/**
	 * Примерный контекст по типам схемы, если образца записи нет.
	 *
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	public function buildDemo(array $schemaFields): array {
		$listPaths = [];

		foreach($schemaFields as $field) {
			if(!is_array($field) || empty($field['present'])) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path !== '' && ($field['data_type'] ?? '') === 'list') {
				$listPaths[$path] = true;
			}
		}

		$tree = [];

		foreach($schemaFields as $field) {
			if(!is_array($field) || empty($field['present'])) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path === '') {
				continue;
			}

			$type = (string) ($field['data_type'] ?? 'string');
			$role = (string) ($field['role'] ?? 'leaf');

			if($type === 'list' || $type === 'object' || $role === 'group') {
				$this->ensureDemoPath($tree, $path, isset($listPaths[$path]), $listPaths);
				continue;
			}

			$label = trim((string) ($field['label'] ?? ''));
			$this->setDemoValue($tree, $path, $this->demoScalar($type, $label !== '' ? $label : $path), $listPaths);
		}

		return $this->demoLeafUnderList($this->withAliases($tree, $schemaFields), $schemaFields);
	}

	/**
	 * Короткое имя листа внутри списка смотрит на первый элемент.
	 * Общий разбор живой записи сюда не заходит.
	 *
	 * @param   array<string, mixed>        $context
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	private function demoLeafUnderList(array $context, array $schemaFields): array {
		$listPaths = [];

		foreach($schemaFields as $field) {
			if(!is_array($field)) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path !== '' && ($field['data_type'] ?? '') === 'list') {
				$listPaths[$path] = true;
			}
		}

		foreach($schemaFields as $field) {
			if(!is_array($field)) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');
			$type = (string) ($field['data_type'] ?? 'string');
			$role = (string) ($field['role'] ?? 'leaf');

			if($path === '' || $type === 'list' || $type === 'object' || $role === 'group') {
				continue;
			}

			if($this->parentListPath($path, $listPaths) === NULL) {
				continue;
			}

			$value = $this->valueUnderLists($context, $path, $listPaths);

			if($value === NULL || is_array($value)) {
				continue;
			}

			$alias = trim((string) ($field['alias'] ?? ''));
			$context[$alias !== '' ? $alias : $path] = $value;
		}

		return $context;
	}

	/**
	 * @param   array<string, true>  $listPaths
	 */
	private function parentListPath(string $path, array $listPaths): ?string {
		foreach(array_keys($listPaths) as $listPath) {
			if(str_starts_with($path, $listPath . '.')) {
				return $listPath;
			}
		}

		return NULL;
	}

	/**
	 * @param   array<string, mixed>  $tree
	 * @param   array<string, true>   $listPaths
	 */
	private function valueUnderLists(array $tree, string $path, array $listPaths): mixed {
		$current = $tree;
		$acc     = '';

		foreach(explode('.', $path) as $seg) {
			$acc = $acc === '' ? $seg : $acc . '.' . $seg;

			if(!is_array($current)) {
				return NULL;
			}

			if(isset($listPaths[$acc])) {
				if(!isset($current[$seg][0]) || !is_array($current[$seg][0])) {
					return NULL;
				}

				$current = $current[$seg][0];
				continue;
			}

			if(!array_key_exists($seg, $current)) {
				return NULL;
			}

			$current = $current[$seg];
		}

		return $current;
	}

	private function demoScalar(string $type, string $label): mixed {
		return match ($type) {
			'int'      => 1,
			'float'    => 1.5,
			'bool'     => true,
			'date'     => '2024-01-15',
			'datetime' => '2024-01-15 12:00:00',
			default    => $label,
		};
	}

	/**
	 * @param   array<string, string>       $flatFields
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	private function buildTreeFromFlat(array $flatFields, array $schemaFields): array {
		$typeMap = $this->typeMap($schemaFields);
		$tree = [];

		foreach($flatFields as $path => $value) {
			$path = (string) $path;

			if($path === '') {
				continue;
			}

			$dataType = $typeMap[$path] ?? 'string';
			$this->setNested($tree, explode('.', $path), $this->caster->cast($value, $dataType));
		}

		return $tree;
	}

	/**
	 * @param   array<string, mixed>  $tree
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * @param   list<array<string, mixed>>  $schemaFields
	 * @param   array<string, true>         $listPaths
	 */
	private function withAliases(array $tree, array $schemaFields, array $listPaths = []): array {
		$context = $tree;

		foreach($schemaFields as $field) {
			if(!is_array($field) || empty($field['present'])) {
				continue;
			}

			$alias = trim((string) ($field['alias'] ?? ''));

			if($alias === '') {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path === '') {
				continue;
			}

			if(isset($listPaths[$path])) {
				$value = $this->getNested($tree, explode('.', $path));
			} else {
				$value = $listPaths === []
					? $this->getNested($tree, explode('.', $path))
					: $this->valueUnderLists($tree, $path, $listPaths);
			}

			if($value !== NULL) {
				$context[$alias] = $value;
			}
		}

		return $context;
	}

	/**
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, true>
	 */
	private function listPathSet(array $schemaFields): array {
		$set = [];

		foreach($schemaFields as $field) {
			if(!is_array($field)) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path !== '' && ($field['data_type'] ?? '') === 'list') {
				$set[$path] = true;
			}
		}

		return $set;
	}

	/**
	 * Образец одной строки без узла списка кладётся в этот список.
	 * Иначе {% for p in query %} не видит запись.
	 *
	 * @param   array<string, mixed>        $tree
	 * @param   list<array<string, mixed>>  $schemaFields
	 * @param   array<string, true>         $listPaths
	 *
	 * @return array<string, mixed>
	 */
	private function hoistBareItem(array $tree, array $schemaFields, array $listPaths): array {
		if($tree === []) {
			return $tree;
		}

		$matches = [];

		foreach(array_keys($listPaths) as $name) {
			// Вложенные списки (query.network и т.п.) не мешают: после обёртки wrapAssocLists
			// приведёт их к виду списка. Раньше containsNestedList блокировал hoist → alias пустые.
			if(str_contains($name, '.') || array_key_exists($name, $tree)) {
				continue;
			}

			$childKeys = [];
			$prefix = $name . '.';

			foreach($schemaFields as $field) {
				if(!is_array($field)) {
					continue;
				}

				$path = (string) ($field['path'] ?? '');

				if(!str_starts_with($path, $prefix)) {
					continue;
				}

				$rest = substr($path, strlen($prefix));

				if($rest !== '' && !str_contains($rest, '.')) {
					$childKeys[$rest] = true;
				}
			}

			if($childKeys === []) {
				continue;
			}

			$fits = true;

			foreach(array_keys($tree) as $key) {
				if(!isset($childKeys[(string) $key])) {
					$fits = false;
					break;
				}
			}

			if($fits) {
				$matches[] = $name;
			}
		}

		if(count($matches) !== 1) {
			return $tree;
		}

		return [$matches[0] => [$tree]];
	}

	/**
	 * @param   array<string, true>  $listPaths
	 */
	private function containsNestedList(string $path, array $listPaths): bool {
		$prefix = $path . '.';

		foreach(array_keys($listPaths) as $other) {
			if(str_starts_with($other, $prefix)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Узел списка в схеме — список объектов. Один объект оборачивается в список из одной строки.
	 *
	 * @param   array<string, mixed>  $tree
	 * @param   array<string, true>   $listPaths
	 */
	private function wrapAssocLists(array &$tree, array $listPaths): void {
		$paths = array_keys($listPaths);
		usort($paths, static fn(string $a, string $b): int => substr_count($a, '.') <=> substr_count($b, '.'));

		// Сначала короткие пути (query), потом вложенные (query.network).
		// Раньше containsNestedList пропускал родителя → assoc вместо списка → alias NULL.
		foreach($paths as $path) {
			$this->wrapAssocAt($tree, explode('.', $path));
		}
	}

	/**
	 * @param   array<string, mixed>  $node
	 * @param   list<string>          $segments
	 */
	private function wrapAssocAt(array &$node, array $segments): void {
		if($segments === []) {
			return;
		}

		$key = array_shift($segments);

		if($key === NULL || !isset($node[$key]) || !is_array($node[$key])) {
			return;
		}

		if($segments === []) {
			if($node[$key] !== [] && !array_is_list($node[$key])) {
				$node[$key] = [$node[$key]];
			}

			return;
		}

		if(array_is_list($node[$key])) {
			if(isset($node[$key][0]) && is_array($node[$key][0])) {
				$this->wrapAssocAt($node[$key][0], $segments);
			}

			return;
		}

		$this->wrapAssocAt($node[$key], $segments);
	}

	/**
	 * @param   array<string, mixed>  $data
	 * @param   array<string, string>  $typeMap
	 */
	private function castNested(mixed $data, string $path, array $typeMap): mixed {
		if(!is_array($data)) {
			$dataType = $typeMap[$path] ?? 'string';

			return $this->caster->cast($data, $dataType);
		}

		if($data === []) {
			return [];
		}

		if(array_is_list($data)) {
			$out = [];

			foreach($data as $item) {
				if(is_array($item)) {
					$out[] = $this->castNestedObject($item, $path, $typeMap);
				} else {
					$dataType = $typeMap[$path] ?? 'string';
					$out[] = $this->caster->cast($item, $dataType);
				}
			}

			return $out;
		}

		return $this->castNestedObject($data, $path, $typeMap);
	}

	/**
	 * @param   array<string, mixed>  $data
	 * @param   array<string, string>  $typeMap
	 *
	 * @return array<string, mixed>
	 */
	private function castNestedObject(array $data, string $path, array $typeMap): array {
		$out = [];

		foreach($data as $key => $value) {
			if(is_int($key)) {
				continue;
			}

			$key = (string) $key;
			$childPath = $path === ''? $key : $path . '.' . $key;
			$out[$key] = $this->castNested($value, $childPath, $typeMap);
		}

		return $out;
	}

	/**
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return array<string, string>
	 */
	private function typeMap(array $schemaFields): array {
		$map = [];

		foreach($schemaFields as $field) {
			if(!is_array($field)) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if($path === '') {
				continue;
			}

			$map[$path] = (string) ($field['data_type'] ?? 'string');
		}

		return $map;
	}

	/**
	 * @param   array<string, mixed>  $tree
	 * @param   list<string>          $segments
	 */
	/**
	 * @param   array<string, true>  $listPaths
	 */
	private function ensureDemoPath(array &$tree, string $path, bool $asList, array $listPaths): void {
		if($asList) {
			$this->setDemoValue($tree, $path, [], $listPaths);

			return;
		}

		$segments = explode('.', $path);
		$cursor = &$tree;
		$acc = '';

		foreach($segments as $seg) {
			$acc = $acc === '' ? $seg : $acc . '.' . $seg;

			if(isset($listPaths[$acc])) {
				if(!isset($cursor[$seg]) || !is_array($cursor[$seg]) || !array_is_list($cursor[$seg])) {
					$cursor[$seg] = [[]];
				}

				if(!isset($cursor[$seg][0]) || !is_array($cursor[$seg][0])) {
					$cursor[$seg][0] = [];
				}

				$cursor = &$cursor[$seg][0];
				continue;
			}

			if(!isset($cursor[$seg]) || !is_array($cursor[$seg]) || array_is_list($cursor[$seg])) {
				$cursor[$seg] = [];
			}

			$cursor = &$cursor[$seg];
		}
	}

	/**
	 * @param   array<string, true>  $listPaths
	 */
	private function setDemoValue(array &$tree, string $path, mixed $value, array $listPaths): void {
		$segments = explode('.', $path);
		$cursor = &$tree;
		$acc = '';
		$last = count($segments) - 1;

		foreach($segments as $i => $seg) {
			$acc = $acc === '' ? $seg : $acc . '.' . $seg;

			if($i === $last) {
				if(isset($listPaths[$acc])) {
					if(!isset($cursor[$seg]) || !is_array($cursor[$seg]) || !array_is_list($cursor[$seg])) {
						$cursor[$seg] = [];
					}

					if($value !== []) {
						$cursor[$seg][] = $value;
					}

					return;
				}

				$cursor[$seg] = $value;

				return;
			}

			if(isset($listPaths[$acc])) {
				if(!isset($cursor[$seg]) || !is_array($cursor[$seg]) || !array_is_list($cursor[$seg])) {
					$cursor[$seg] = [[]];
				}

				if(!isset($cursor[$seg][0]) || !is_array($cursor[$seg][0])) {
					$cursor[$seg][0] = [];
				}

				$cursor = &$cursor[$seg][0];
				continue;
			}

			if(!isset($cursor[$seg]) || !is_array($cursor[$seg]) || array_is_list($cursor[$seg])) {
				$cursor[$seg] = [];
			}

			$cursor = &$cursor[$seg];
		}
	}

	private function setNested(array &$tree, array $segments, mixed $value): void {
		if($segments === []) {
			return;
		}

		$key = array_shift($segments);

		if($key === NULL || $key === '') {
			return;
		}

		if($segments === []) {
			$tree[$key] = $value;

			return;
		}

		if(!isset($tree[$key]) || !is_array($tree[$key])) {
			$tree[$key] = [];
		}

		$this->setNested($tree[$key], $segments, $value);
	}

	/**
	 * @param   array<string, mixed>  $tree
	 * @param   list<string>          $segments
	 */
	private function getNested(array $tree, array $segments): mixed {
		$current = $tree;

		foreach($segments as $segment) {
			if($segment === '' || !is_array($current) || !array_key_exists($segment, $current)) {
				return NULL;
			}

			$current = $current[$segment];
		}

		return $current;
	}

}
