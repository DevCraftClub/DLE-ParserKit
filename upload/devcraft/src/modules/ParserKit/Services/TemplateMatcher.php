<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\FillTemplate;

/**
 * Отбор шаблонов по условиям формы новости и полям записи донора.
 *
 * Связь условий: `condition_relation` = `and`|`or` (по умолчанию `and`).
 * Источники условия: news / category / xfields / donor_record.
 */
final class TemplateMatcher {

	/**
	 * @param   list<FillTemplate>      $templates
	 * @param   array<string, mixed>    $newsContext
	 * @param   array<string, string>   $recordFields
	 *
	 * @return list<FillTemplate>
	 */
	public function match(array $templates, array $newsContext, string $eventType, array $recordFields = []): array {
		$matched = [];

		foreach($templates as $tpl) {
			if(!$tpl->active) {
				continue;
			}

			if(!in_array($eventType, $tpl->typeList(), true)) {
				continue;
			}

			if($this->matchesConditions($tpl, $newsContext, $recordFields)) {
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

		if($conditions === []) {
			return true;
		}

		$relation = strtolower($tpl->condition_relation) === 'or'? 'or' : 'and';
		$results = [];

		foreach($conditions as $cond) {
			if(!is_array($cond)) {
				continue;
			}

			$results[] = $this->evalOne($cond, $newsContext, $recordFields);
		}

		if($results === []) {
			return true;
		}

		if($relation === 'or') {
			return in_array(true, $results, true);
		}

		return !in_array(false, $results, true);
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

		if($name === '') {
			return true;
		}

		if($source === 'category') {
			$cats = array_map('intval', explode(',', (string) ($newsContext['category'] ?? '')));

			return in_array((int) $name, $cats, true) || in_array((int) $value, $cats, true);
		}

		if($source === 'xfields') {
			$xf = (string) ($newsContext['xfields'] ?? '');

			return str_contains($xf, $name . '|' . $value) || ($value === '' && str_contains($xf, $name . '|'));
		}

		if($source === 'donor_record') {
			$have = (string) ($recordFields[$name] ?? '');

			return match ($op) {
				'!='    => $have !== $value,
				'like'  => str_contains($have, $value),
				default => $have === $value,
			};
		}

		$fields = is_array($newsContext['fields'] ?? NULL)? $newsContext['fields'] : $newsContext;
		$have = (string) ($fields[$name] ?? '');

		return match ($op) {
			'!='    => $have !== $value,
			'like'  => str_contains($have, $value),
			default => $have === $value,
		};
	}

}
