<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\FillTemplate;

/**
 * Отбор шаблонов по условиям формы новости и полям записи донора.
 *
 * Связь условий: `condition_relation` = `and`|`or` (по умолчанию `and`).
 * Источники: news / category / xfields / donor_record.
 * Значения news и xfields — из `news_context.fields` (допполе: ключ `xfields.{name}`).
 */
final class TemplateMatcher {

	/**
	 * @param   list<FillTemplate>     $templates
	 * @param   array<string, mixed>   $newsContext
	 * @param   array<string, string>  $recordFields
	 *
	 * @return list<FillTemplate>
	 */
	public function match(array $templates, array $newsContext, string $eventType, array $recordFields = []): array {
		$matched = [];

		foreach ($templates as $tpl) {
			if (!$tpl->active) {
				continue;
			}

			if (!in_array($eventType, $tpl->typeList(), TRUE)) {
				continue;
			}

			if ($this->matchesConditions($tpl, $newsContext, $recordFields)) {
				$matched[] = $tpl;
			}
		}

		return $matched;
	}

	/**
	 * @param   array<string, mixed>   $newsContext
	 * @param   array<string, string>  $recordFields
	 */
	public function matchesConditions(FillTemplate $tpl, array $newsContext, array $recordFields = []): bool {
		$conditions = $tpl->getConditionArray();

		if ($conditions === []) {
			return TRUE;
		}

		$relation = strtolower($tpl->condition_relation) === 'or' ? 'or' : 'and';
		$results  = [];

		foreach ($conditions as $cond) {
			if (!is_array($cond)) {
				continue;
			}

			$results[] = $this->evalOne($cond, $newsContext, $recordFields);
		}

		if ($results === []) {
			return TRUE;
		}

		if ($relation === 'or') {
			return in_array(TRUE, $results, TRUE);
		}

		return !in_array(FALSE, $results, TRUE);
	}

	/**
	 * @param   array<string, mixed>   $cond
	 * @param   array<string, mixed>   $newsContext
	 * @param   array<string, string>  $recordFields
	 */
	private function evalOne(array $cond, array $newsContext, array $recordFields): bool {
		$source = (string) ($cond['source'] ?? 'news');
		$name   = (string) ($cond['name'] ?? '');
		$value  = (string) ($cond['value'] ?? '');
		$op     = (string) ($cond['op'] ?? '=');

		if ($source === 'category') {
			$cats = array_map('intval', explode(',', (string) ($newsContext['category'] ?? '')));

			return in_array((int) $name, $cats, TRUE) || in_array((int) $value, $cats, TRUE);
		}

		if ($source === 'donor_record') {
			if ($name === '') {
				return TRUE;
			}

			$have = (string) ($recordFields[$name] ?? '');

			return match ($op) {
				'!='    => $have !== $value,
				'like'  => str_contains($have, $value),
				default => $have === $value,
			};
		}

		if ($name === '') {
			return TRUE;
		}

		$have = $this->formFieldValue($newsContext, $source, $name);

		return $this->compareFormValue($have, $value, $op);
	}

	/**
	 * Значение поля формы: news → fields[name], xfields → fields['xfields.' + name].
	 *
	 * @param   array<string, mixed>  $newsContext
	 */
	private function formFieldValue(array $newsContext, string $source, string $name): string {
		$fields = is_array($newsContext['fields'] ?? NULL) ? $newsContext['fields'] : [];

		if ($source === 'xfields') {
			$key = str_starts_with($name, 'xfields.') ? $name : 'xfields.' . $name;

			return trim((string) ($fields[$key] ?? ''));
		}

		return trim((string) ($fields[$name] ?? ''));
	}

	/**
	 * Для news/xfields: пустое value — поле заполнено (непустая строка после trim).
	 * Иначе сравнение по оператору = / != / like.
	 */
	private function compareFormValue(string $have, string $value, string $op): bool {
		if ($value === '') {
			return $have !== '';
		}

		return match ($op) {
			'!='    => $have !== $value,
			'like'  => str_contains($have, $value),
			default => $have === $value,
		};
	}

}
