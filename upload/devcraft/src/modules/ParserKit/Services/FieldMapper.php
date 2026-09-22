<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\Record;

/**
 * Применение field_graph к полям новости DLE.
 */
final class FieldMapper {

	/**
	 * @param   array<string, string>  $formSnapshot  Текущие значения формы
	 * @param   list<string>           $schemaPaths   Актуальные пути схемы
	 */
	public function apply(
		FillTemplate $template,
		Record $record,
		array $formSnapshot,
		bool $confirmOverwrite,
		array $schemaPaths,
	): NewsDraft {
		$graph = $template->getFieldGraphArray();
		$mappings = is_array($graph['mappings'] ?? NULL)? $graph['mappings'] : [];
		$draft = [];
		$warnings = [];
		$conflicts = [];

		foreach($mappings as $mapping) {
			if(!is_array($mapping)) {
				continue;
			}

			$target = (string) ($mapping['target'] ?? '');

			if($target === '') {
				continue;
			}

			$expr = (string) ($mapping['expr'] ?? $mapping['value'] ?? '');
			[$value, $broken] = $this->renderExpr($expr, $record->fields, $schemaPaths);

			if($broken !== []) {
				foreach($broken as $tag) {
					$warnings[] = __('Сломанный тег «') . $tag . '» — поле «' . $target . '» пропущено';
				}
				continue;
			}

			$current = trim((string) ($formSnapshot[$target] ?? ''));

			if($current !== '' && $value !== '' && $current !== $value) {
				if(!$confirmOverwrite) {
					$conflicts[] = $target;
					continue;
				}
			}

			if($value !== '' || $current === '') {
				$draft[$target] = $value;
			}
		}

		return new NewsDraft(
			fields                 : $draft,
			warnings               : $warnings,
			needs_overwrite_confirm: $conflicts !== [] && !$confirmOverwrite,
		);
	}

	/**
	 * @param   array<string, string>  $recordFields
	 * @param   list<string>           $schemaPaths
	 *
	 * @return array{0:string,1:list<string>}
	 */
	private function renderExpr(string $expr, array $recordFields, array $schemaPaths): array {
		$broken = [];
		$out = preg_replace_callback(
			'/\[if_([a-zA-Z0-9_.@]+)\](.*?)\[\/if_\1\]/s',
			static function(array $m) use ($recordFields, $schemaPaths, &$broken): string {
				$path = $m[1];

				if(!in_array($path, $schemaPaths, true)) {
					$broken[] = $path;

					return '';
				}

				$val = trim((string) ($recordFields[$path] ?? ''));

				return $val !== ''? (string) $m[2] : '';
			},
			$expr,
		) ?? $expr;

		$out = preg_replace_callback(
			'/\{([a-zA-Z0-9_.@]+)\}/',
			static function(array $m) use ($recordFields, $schemaPaths, &$broken): string {
				$path = $m[1];

				if(!in_array($path, $schemaPaths, true)) {
					$broken[] = $path;

					return '';
				}

				return (string) ($recordFields[$path] ?? '');
			},
			$out,
		) ?? $out;

		return [trim($out), array_values(array_unique($broken))];
	}

}
