<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;

/**
 * Сведение плоских путей полей и пометка исчезнувших полей.
 */
final class SchemaDiscoveryService {

	/**
	 * @param   list<array<string, string>>  $recordFieldMaps
	 * @param   list<array{path:string,label:string,sample:?string,present:bool}>|null  $previous
	 *
	 * @return list<DiscoveredField>
	 */
	public function buildFields(array $recordFieldMaps, ?array $previous = NULL): array {
		$paths = [];

		foreach($recordFieldMaps as $map) {
			foreach($map as $path => $value) {
				if($path === '') {
					continue;
				}

				if(!isset($paths[$path])) {
					$paths[$path] = $value;
				} elseif($paths[$path] === '' && $value !== '') {
					$paths[$path] = $value;
				}
			}
		}

		ksort($paths);

		$previousMap = [];

		if($previous !== NULL) {
			foreach($previous as $row) {
				$p = (string) ($row['path'] ?? '');

				if($p !== '') {
					$previousMap[$p] = $row;
				}
			}
		}

		$fields = [];

		foreach($paths as $path => $sample) {
			$fields[] = new DiscoveredField(
				path   : $path,
				label  : $this->labelForPath($path),
				sample : $sample !== ''? $sample : NULL,
				present: true,
			);
		}

		foreach($previousMap as $path => $row) {
			if(isset($paths[$path])) {
				continue;
			}

			$fields[] = new DiscoveredField(
				path   : $path,
				label  : (string) ($row['label'] ?? $this->labelForPath($path)),
				sample : isset($row['sample'])? (string) $row['sample'] : NULL,
				present: false,
			);
		}

		usort($fields, static fn(DiscoveredField $a, DiscoveredField $b): int => strcmp($a->path, $b->path));

		return $fields;
	}

	private function labelForPath(string $path): string {
		return str_replace(['.', '@'], [' → ', ' @'], $path);
	}

}
