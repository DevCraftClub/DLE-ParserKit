<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Application;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;

/**
 * Сверка маппинга шаблона со схемой донора (Twig-expr, alias и path).
 */
final class BrokenTagService {

	/**
	 * Пересчитывает сломанные ссылки у донора.
	 *
	 * @param   Donor  $donor  Параметр метода.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function refreshForDonor(Donor $donor): void {
		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);

		foreach ($repo->findByDonor($donor->id()) as $template) {
			$broken = $this->hasBrokenTags($template, $donor->getSchemaFields());

			if ($template->has_broken_tags !== $broken) {
				$template->has_broken_tags = $broken;
				$repo->saveEntity($template);
			}
		}
	}

	/**
	 * Пересчитывает сломанные ссылки шаблона.
	 *
	 * @param   FillTemplate  $template  Текст шаблона Twig.
	 * @param   Donor         $donor     Параметр метода.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function refreshTemplate(FillTemplate $template, Donor $donor): bool {
		$broken                    = $this->hasBrokenTags($template, $donor->getSchemaFields());
		$template->has_broken_tags = $broken;

		return $broken;
	}

	/**
	 * Есть ли в шаблоне сломанные ссылки на поля.
	 *
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   array         $schemaFieldsOrPaths
	 *
	 * @return bool
	 */
	public function hasBrokenTags(FillTemplate $template, array $schemaFieldsOrPaths): bool {
		return $this->listBrokenNames($template, $schemaFieldsOrPaths) !== [];
	}

	/**
	 * Цели карты со сломанными ссылками.
	 *
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   array         $schemaFieldsOrPaths
	 *
	 * @return array
	 */
	public function listBrokenTargets(FillTemplate $template, array $schemaFieldsOrPaths): array {
		$valid    = $this->validNames($schemaFieldsOrPaths);
		$broken   = [];
		$graph    = $template->getFieldGraphArray();
		$mappings = is_array($graph['mappings'] ?? NULL) ? $graph['mappings'] : [];

		foreach ($mappings as $mapping) {
			if (!is_array($mapping)) {
				continue;
			}

			$target = trim((string) ($mapping['target'] ?? ''));

			if ($target === '') {
				continue;
			}

			$expr = (string) ($mapping['expr'] ?? $mapping['value'] ?? '');

			foreach ($this->extractNamesFromExpr($expr) as $name) {
				if (!$this->isNameValid($name, $valid)) {
					$broken[] = $target;
					break;
				}
			}
		}

		return array_values(array_unique($broken));
	}

	/**
	 * Сломан ли путь первичного ключа.
	 *
	 * @param   FillTemplate  $template             Текст шаблона Twig.
	 * @param   array         $schemaFieldsOrPaths  Массив параметров.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function isPrimaryKeyBroken(FillTemplate $template, array $schemaFieldsOrPaths): bool {
		return FALSE;
	}

	/**
	 * Имена сломанных полей в шаблоне.
	 *
	 * @param   FillTemplate  $template             Текст шаблона Twig.
	 * @param   array         $schemaFieldsOrPaths  Массив параметров.
	 *
	 * @return array Массив результата.
	 */
	public function listBrokenNames(FillTemplate $template, array $schemaFieldsOrPaths): array {
		$valid  = $this->validNames($schemaFieldsOrPaths);
		$broken = [];

		$graph    = $template->getFieldGraphArray();
		$mappings = is_array($graph['mappings'] ?? NULL) ? $graph['mappings'] : [];

		foreach ($mappings as $mapping) {
			if (!is_array($mapping)) {
				continue;
			}

			$expr = (string) ($mapping['expr'] ?? $mapping['value'] ?? '');

			foreach ($this->extractNamesFromExpr($expr) as $name) {
				if (!$this->isNameValid($name, $valid)) {
					$broken[] = $name;
				}
			}
		}

		return array_values(array_unique($broken));
	}

	/**
	 * Схема ссылается на query-префикс.
	 *
	 * @param   array  $schemaFieldsOrPaths
	 *
	 * @return bool
	 */
	private function schemaUsesQuery(array $schemaFieldsOrPaths): bool {
		foreach ($schemaFieldsOrPaths as $field) {
			$path = is_array($field) ? (string) ($field['path'] ?? '') : (string) $field;

			if (str_starts_with($path, 'query.')) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Допустимые имена полей/алиасов.
	 *
	 * @param   array  $schemaFieldsOrPaths
	 *
	 * @return array
	 */
	private function validNames(array $schemaFieldsOrPaths): array {
		if ($schemaFieldsOrPaths !== [] && is_string($schemaFieldsOrPaths[0])) {
			return [
				'paths'   => array_values(array_filter(
					$schemaFieldsOrPaths,
					static fn (mixed $path): bool => is_string($path) && $path !== '',
				)),
				'aliases' => [],
			];
		}

		$paths   = [];
		$aliases = [];

		foreach ($schemaFieldsOrPaths as $field) {
			if (!is_array($field) || empty($field['present'])) {
				continue;
			}

			$path = (string) ($field['path'] ?? '');

			if ($path !== '') {
				$paths[] = $path;
			}

			$alias = trim((string) ($field['alias'] ?? ''));

			if ($alias !== '') {
				$aliases[] = $alias;
			}
		}

		return [
			'paths'   => $paths,
			'aliases' => $aliases,
		];
	}

	/**
	 * Допустимо ли имя/alias поля.
	 *
	 * @param   string  $name  Имя.
	 * @param   array   $valid
	 *
	 * @return bool
	 */
	private function isNameValid(string $name, array $valid): bool {
		return in_array($name, $valid['paths'], TRUE) || in_array($name, $valid['aliases'], TRUE);
	}

	/**
	 * Имена полей, упомянутые в Twig-выражении.
	 *
	 * @param   string  $expr  Twig-выражение.
	 *
	 * @return array
	 */
	private function extractNamesFromExpr(string $expr): array {
		if (trim($expr) === '') {
			return [];
		}

		$loopVars = [];
		$names    = [];

		if (preg_match_all('/\{%\s*for\s+([a-zA-Z_][a-zA-Z0-9_]*)\s+in\s+/u', $expr, $loopMatch)) {
			$loopVars = $loopMatch[1];
		}

		if (preg_match_all(
			'/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*)\s*(?:\|[^}]*)?\s*\}\}/u',
			$expr,
			$printMatch,
		)
		) {
			$names = array_merge($names, $printMatch[1]);
		}

		if (preg_match_all(
			'/\{%\s*for\s+[a-zA-Z_][a-zA-Z0-9_]*\s+in\s+([a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*)\s*%\}/u',
			$expr,
			$forMatch,
		)
		) {
			$names = array_merge($names, $forMatch[1]);
		}

		if (preg_match_all(
			'/\{%\s*(?:if|elseif)\s+([a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*)/u',
			$expr,
			$ifMatch,
		)
		) {
			$names = array_merge($names, $ifMatch[1]);
		}

		$filtered = [];

		foreach (array_unique($names) as $name) {
			$root = explode('.', $name)[0];

			if (in_array($root, $loopVars, TRUE)) {
				continue;
			}

			$filtered[] = $name;
		}

		return array_values($filtered);
	}

}
