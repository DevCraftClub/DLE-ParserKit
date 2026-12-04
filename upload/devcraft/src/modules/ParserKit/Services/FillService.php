<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use RuntimeException;

/**
 * Заполнение формы новости из донора.
 */
final class FillService {

	/** Сколько схем (список + карточки) максимум тянуть за одно заполнение. */
	private const MAX_APPLY_PREFIXES = 5;

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		private readonly DonorProbeCoordinator $coordinator = new DonorProbeCoordinator(),
		private readonly DonorRequestBuilder   $requestBuilder = new DonorRequestBuilder(),
		private readonly TemplateMatcher       $matcher = new TemplateMatcher(),
		private readonly FieldMapper           $mapper = new FieldMapper(),
		private readonly RecordContextBuilder  $contextBuilder = new RecordContextBuilder(),
	) {}

	/**
	 * Шаблоны, подходящие донору и условиям.
	 *
	 * @param   FillTemplateRepository  $repo
	 * @param   int                     $donorId  Id донора.
	 * @param   array                   $newsContext
	 * @param   array                   $recordFields
	 *
	 * @return array
	 */
	public function resolveTemplates(
		FillTemplateRepository $repo,
		int                    $donorId,
		array                  $newsContext,
		array                  $recordFields = [],
	): array {
		$event   = (string) ($newsContext['event'] ?? '');
		$matched = $this->matcher->match(
			$repo->findActiveByDonor($donorId),
			$newsContext,
			$event,
			$recordFields,
		);

		$items = array_map(static fn (FillTemplate $t): array => [
			'id'   => $t->id(),
			'name' => $t->name,
		], $matched);

		$autoId = count($matched) === 1 ? $matched[0]->id() : NULL;

		return ['items' => $items, 'auto_id' => $autoId];
	}

	/**
	 * Список записей из ответа донора.
	 *
	 * @param   Donor         $donor  Донор.
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   ?string       $search  Поисковая фраза.
	 * @param   array         $formFields  Поля формы новости.
	 * @param   string        $prefix  Префикс путей.
	 *
	 * @return array
	 */
	public function listRecords(
		Donor        $donor,
		FillTemplate $template,
		?string      $search = NULL,
		array        $formFields = [],
		string       $prefix = RequestSchema::PREFIX_QUERY,
	): array {
		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix($prefix !== '' ? $prefix : RequestSchema::PREFIX_QUERY);

		if ($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$probe = $this->fetchProbe($donor, $search, $formFields, $schema);

		if (!$probe->isSuccess()) {
			throw new RuntimeException((string) ($probe->error ?? __('Запрос не выполнен')));
		}

		$options = $this->coordinator->moduleOptions();
		$driver  = DonorDriverRegistry::get($donor->parse_type);
		$fields  = $schema->schemaFields();
		$keyPath = trim($schema->primary_key_path ?? '');

		if (!$schema->isMany()) {
			$phrase = trim($search ?? '');

			if ($phrase === '') {
				$phrase = trim($schema->search_default ?? '');
			}

			if ($phrase === '') {
				throw new RuntimeException(__('Записей нет'));
			}

			$record = $driver->fetchRecord($probe, $fields, $keyPath, $phrase, '');

			return [
				'records'     => $this->presentList([$record], $template, $donor, $fields),
				'sample_tree' => NULL,
			];
		}

		$listNode = $schema->list_node;
		$records  = $driver->listRecords(
			$probe,
			$fields,
			$keyPath,
			$listNode,
			$options['max_items'],
		);

		$sampleTree = $this->sampleFromList($records, $donor, $fields);

		if ($sampleTree === NULL && $driver instanceof FeedDonorDriver) {
			$sampleTree = $driver->extractFirstItemTree($probe, $listNode);
		}

		return [
			'records'     => $this->presentList($records, $template, $donor, $fields),
			'sample_tree' => $sampleTree,
		];
	}

	/**
	 * Пример для превью: все строки списка под именем узла query.
	 * Карточка single из прошлого примера не затирается.
	 *
	 * @param   list<Record>  $records
	 *
	 * @return array<string, mixed>|null
	 */
	private function sampleFromList(array $records, Donor $donor, ?array $fieldRows = NULL): ?array {
		$schema   = $fieldRows ?? $donor->getSchemaFields();
		$hasQuery = FALSE;

		foreach ($schema as $field) {
			if (is_array($field) && str_starts_with((string) ($field['path'] ?? ''), 'query.')) {
				$hasQuery = TRUE;
				break;
			}
		}

		if (!$hasQuery) {
			return NULL;
		}

		$items = [];

		foreach ($records as $record) {
			$tree  = $this->contextBuilder->build($record->fields, $schema);
			$query = $tree['query'] ?? NULL;

			if (is_array($query) && array_is_list($query) && isset($query[0]) && is_array($query[0])) {
				$items[] = $query[0];
			} elseif (is_array($query) && $query !== [] && !array_is_list($query)) {
				$items[] = $query;
			}
		}

		if ($items === []) {
			return NULL;
		}

		$sample      = ['query' => $items];
		$querySchema = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);
		$prev        = $querySchema?->sampleTree();

		if (is_array($prev) && isset($prev['single']) && is_array($prev['single'])) {
			$sample['single'] = $prev['single'];
		}

		return $sample;
	}

	/**
	 * Пустое выражение не кладёт title. Успешный пустой текст — title равен "". Ошибка — title нет.
	 *
	 * @param   list<Record>  $records
	 *
	 * @return list<array<string, mixed>>
	 */
	private function presentList(array $records, FillTemplate $template, Donor $donor, ?array $fieldRows = NULL): array {
		$expr   = trim($template->list_label_expr);
		$schema = $fieldRows ?? $donor->getSchemaFields();
		$out    = [];

		foreach ($records as $record) {
			$row = $record->toListArray();

			if ($expr !== '') {
				$context = $this->contextBuilder->build($record->fields, $schema);
				[$value, $error] = $this->mapper->renderExpr($expr, $context);

				if ($error === NULL) {
					$row['title'] = $value;
				}
			}

			$out[] = $row;
		}

		return $out;
	}

	/**
	 * Одна запись по ключу.
	 */
	public function fetchRecord(
		Donor        $donor,
		FillTemplate $template,
		string       $key,
		?string      $search = NULL,
		array        $formFields = [],
		string       $prefix = RequestSchema::PREFIX_QUERY,
	): Record {
		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix($prefix !== '' ? $prefix : RequestSchema::PREFIX_QUERY);

		if ($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$phrase = $this->searchPhraseForSchema($schema, $key, $search, $formFields);
		$probe  = $this->fetchProbe($donor, $phrase, $formFields, $schema);
		$driver = DonorDriverRegistry::get($donor->parse_type);

		return $driver->fetchRecord(
			$probe,
			$schema->schemaFields(),
			trim($schema->primary_key_path ?? ''),
			$key,
			$schema->isMany() ? $schema->list_node : '',
		);
	}

	/**
	 * Применяет черновик заполнения к полям формы.
	 *
	 * @param   Donor         $donor  Донор.
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   string        $key  Ключ кэша.
	 * @param   array         $formSnapshot  Снимок полей формы.
	 * @param   bool          $confirmOverwrite  Подтверждена ли перезапись.
	 * @param   ?string       $search  Поисковая фраза.
	 * @param   array         $formFields  Поля формы новости.
	 * @param   string        $prefix  Префикс путей.
	 *
	 * @return NewsDraft
	 */
	public function applyDraft(
		Donor        $donor,
		FillTemplate $template,
		string       $key,
		array        $formSnapshot,
		bool         $confirmOverwrite,
		?string      $search = NULL,
		array        $formFields = [],
		string       $prefix = RequestSchema::PREFIX_QUERY,
	): NewsDraft {
		if ($formFields === []) {
			$formFields = $formSnapshot;
		}

		$prefix = $prefix !== '' ? $prefix : RequestSchema::PREFIX_QUERY;
		$this->assertTemplateReady($donor, $template);
		$prefixes = $this->prefixesForApply($donor, $template, $prefix, $formFields);
		$flat     = [];

		foreach ($prefixes as $applyPrefix) {
			$schema      = $donor->schemaByPrefix($applyPrefix);
			$applySearch = $this->searchPhraseForSchema($schema, $key, $search, $formFields);
			$record      = $this->fetchRecordUnchecked($donor, $key, $applySearch, $formFields, $applyPrefix);
			$flat        = array_merge($flat, $record->fields);
		}

		$twigContext = $this->contextBuilder->build($flat, $donor->getSchemaFields());

		return $this->mapper->apply($template, $twigContext, $formSnapshot, $confirmOverwrite);
	}

	/**
	 * Запись без повторного assertTemplateReady (уже проверен в applyDraft).
	 *
	 * @param   array<string, string>  $formFields
	 */
	private function fetchRecordUnchecked(
		Donor   $donor,
		string  $key,
		?string $search,
		array   $formFields,
		string  $prefix,
	): Record {
		$schema = $donor->schemaByPrefix($prefix !== '' ? $prefix : RequestSchema::PREFIX_QUERY);

		if ($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$phrase = $this->searchPhraseForSchema($schema, $key, $search, $formFields);
		$probe  = $this->fetchProbe($donor, $phrase, $formFields, $schema);
		$driver = DonorDriverRegistry::get($donor->parse_type);

		return $driver->fetchRecord(
			$probe,
			$schema->schemaFields(),
			trim($schema->primary_key_path ?? ''),
			$key,
			$schema->isMany() ? $schema->list_node : '',
		);
	}

	/**
	 * Какие схемы тянуть при заполнении.
	 * Явно выбранная карточка — только она.
	 * Список — он (если нужен шаблону) плюс все карточные профили, чьи поля есть в карте:
	 * с цепочкой от этого списка, или с фразой уже в поле формы.
	 *
	 * @param   array<string, string>  $formFields
	 *
	 * @return list<string>
	 */
	public function prefixesForApply(
		Donor        $donor,
		FillTemplate $template,
		string       $selectedPrefix,
		array        $formFields = [],
	): array {
		$selectedPrefix = $selectedPrefix !== '' ? $selectedPrefix : RequestSchema::PREFIX_QUERY;
		$selected       = $donor->schemaByPrefix($selectedPrefix);

		if ($selected === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		if (!$selected->isMany()) {
			return [$selectedPrefix];
		}

		$cards = [];

		foreach ($donor->requestSchemas as $schema) {
			if (!$schema instanceof RequestSchema || $schema->isMany()) {
				continue;
			}

			if (!$this->templateUsesPrefix($template, $schema->prefix)) {
				continue;
			}

			$fromSchema = trim($schema->search_schema_prefix);

			if ($fromSchema === $selectedPrefix) {
				$cards[] = $schema->prefix;
				continue;
			}

			if ($fromSchema !== '') {
				continue;
			}

			$source = trim($schema->search_source);

			if ($source !== '' && trim($formFields[$source] ?? '') !== '') {
				$cards[] = $schema->prefix;
			}
		}

		if ($cards === []) {
			return [$selectedPrefix];
		}

		if ($this->templateUsesPrefix($template, $selectedPrefix)) {
			$cards = array_values(array_merge([$selectedPrefix], $cards));
		}

		if (count($cards) > self::MAX_APPLY_PREFIXES) {
			throw new RuntimeException(
				__('Слишком много схем для одного заполнения (максимум ') . self::MAX_APPLY_PREFIXES . ')',
			);
		}

		return $cards;
	}

	/**
	 * Фраза `{search}` для схемы.
	 *
	 * @param   ?RequestSchema  $schema  Схема запроса.
	 * @param   string          $key  Ключ кэша.
	 * @param   ?string         $search  Поисковая фраза.
	 * @param   array           $formFields  Поля формы новости.
	 *
	 * @return ?string
	 */
	private function searchPhraseForSchema(
		?RequestSchema $schema,
		string         $key,
		?string        $search,
		array          $formFields,
	): ?string {
		if ($schema === NULL) {
			return $search;
		}

		if (!$schema->isMany() && trim($schema->search_schema_prefix) !== '') {
			return $key;
		}

		if (!$schema->isMany()) {
			$source = trim($schema->search_source);

			if ($source !== '') {
				$fromForm = trim((string) ($formFields[$source] ?? ''));

				if ($fromForm !== '') {
					return $fromForm;
				}
			}
		}

		return $search;
	}

	/**
	 * Есть ли в выражениях шаблона псевдонимы/пути выбранного префикса.
	 *
	 * @param   FillTemplate  $template  Текст шаблона Twig.
	 * @param   string        $prefix    Префикс имени поля.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function templateUsesPrefix(FillTemplate $template, string $prefix): bool {
		$prefix = trim($prefix);

		if ($prefix === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $prefix)) {
			return FALSE;
		}

		$graph    = $template->getFieldGraphArray();
		$mappings = is_array($graph['mappings'] ?? NULL) ? $graph['mappings'] : [];
		// Границы токена: alias prefix_… или путь prefix.… — не подстрока внутри другого имени.
		$pattern = '/(?<![A-Za-z0-9_])' . preg_quote($prefix, '/') . '(_[A-Za-z0-9_]+|\.)/';

		foreach ($mappings as $row) {
			if (!is_array($row)) {
				continue;
			}

			$expr = (string) ($row['expr'] ?? '');

			if ($expr !== '' && preg_match($pattern, $expr) === 1) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Цель карты — файловое доп. поле.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   array   $xfields  Описание доп. полей новости.
	 *
	 * @return bool
	 */
	private function isFileTarget(string $target, array $xfields): bool {
		if (!str_starts_with($target, 'xfields.')) {
			return FALSE;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if (!is_array($meta)) {
			return FALSE;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		return in_array($type, ['image', 'imagegalery', 'file', 'video', 'audio'], TRUE);
	}

	/**
	 * Копит куски без повторной склейки (склейка — в finishAccumulated).
	 *
	 * @param   array   $&$bag     Массив параметров.
	 * @param   string  $target    Строковое значение.
	 * @param   string  $proposed  Строковое значение.
	 * @param   array   $xfields   Массив параметров.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function accumulateApplyPart(array &$bag, string $target, string $proposed, array $xfields): void {
		if ($this->joinByLine($target, $xfields)) {
			$bag['lines'][] = $proposed;

			return;
		}

		if (!isset($bag['tokens']) || !is_array($bag['tokens'])) {
			$bag['tokens'] = [];
		}

		foreach (explode(',', $proposed) as $piece) {
			$piece = trim($piece);

			if ($piece !== '' && !isset($bag['tokens'][$piece])) {
				$bag['tokens'][$piece] = TRUE;
			}
		}
	}

	/**
	 * Завершает накопление узлов ResourceGuard.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   array   $bag
	 * @param   array   $xfields  Описание доп. полей новости.
	 *
	 * @return string
	 */
	private function finishAccumulated(string $target, array $bag, array $xfields): string {
		if (isset($bag['lines']) && is_array($bag['lines'])) {
			/** @var list<string> $lines */
			$lines = array_values(array_filter(
				$bag['lines'],
				static fn (mixed $line): bool => is_string($line) && $line !== '',
			));

			return $this->joinParts($target, $lines, $xfields);
		}

		if (isset($bag['tokens']) && is_array($bag['tokens']) && $bag['tokens'] !== []) {
			$pieces = array_keys($bag['tokens']);

			if ($target === 'category') {
				return implode(',', $pieces);
			}

			return implode(', ', $pieces);
		}

		return '';
	}

	/**
	 * Склеивает куски значения поля с учётом типа цели.
	 *
	 * @param   string  $target   Строковое значение.
	 * @param   array   $parts    Ассоциативный массив или список.
	 * @param   array   $xfields  Ассоциативный массив или список.
	 *
	 * @return string Строковый результат.
	 */
	private function joinParts(string $target, array $parts, array $xfields): string {
		$parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

		if ($parts === []) {
			return '';
		}

		if ($target === 'category') {
			$ids = [];

			foreach ($parts as $part) {
				foreach (explode(',', $part) as $id) {
					$id = trim($id);

					if ($id !== '' && !in_array($id, $ids, TRUE)) {
						$ids[] = $id;
					}
				}
			}

			return implode(',', $ids);
		}

		if ($this->joinByLine($target, $xfields)) {
			return implode("\n", $parts);
		}

		$unique = [];

		foreach ($parts as $part) {
			foreach (explode(',', $part) as $piece) {
				$piece = trim($piece);

				if ($piece !== '' && !in_array($piece, $unique, TRUE)) {
					$unique[] = $piece;
				}
			}
		}

		return implode(', ', $unique);
	}

	/**
	 * Склеивает строки через перевод строки.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   array   $xfields  Описание доп. полей новости.
	 *
	 * @return bool
	 */
	private function joinByLine(string $target, array $xfields): bool {
		if ($target === 'short_story' || $target === 'full_story') {
			return TRUE;
		}

		if (!str_starts_with($target, 'xfields.')) {
			return FALSE;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if (!is_array($meta)) {
			return FALSE;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		return $type === 'textarea' || $type === 'htmljs';
	}

	/**
	 * Шаблон по каждой строке списка, склейка в одну новость. Карточка не открывается.
	 *
	 * @param   array<string, string>  $formSnapshot
	 * @param   array<string, string>  $formFields
	 */
	public function applyAll(
		Donor        $donor,
		FillTemplate $template,
		array        $formSnapshot,
		bool         $confirmOverwrite,
		?string      $search = NULL,
		array        $formFields = [],
	): NewsDraft {
		if (!$donor->allow_all_records) {
			throw new RuntimeException(__('Донор не разрешает заполнение всеми записями'));
		}

		if ($formFields === []) {
			$formFields = $formSnapshot;
		}

		$this->assertTemplateReady($donor, $template);
		$schema = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);

		if ($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$probe = $this->fetchProbe($donor, $search, $formFields, $schema);

		if (!$probe->isSuccess()) {
			throw new RuntimeException((string) ($probe->error ?? __('Запрос не выполнен')));
		}

		$options    = $this->coordinator->moduleOptions();
		$driver     = DonorDriverRegistry::get($donor->parse_type);
		$fields     = $schema->schemaFields();
		$keyPath    = trim($schema->primary_key_path ?? '');
		$recordWalk = $driver instanceof FeedDonorDriver
			? $driver->eachRecord($probe, $fields, $keyPath, $schema->list_node, $options['max_items'])
			: $driver->listRecords($probe, $fields, $keyPath, $schema->list_node, $options['max_items']);

		try {
			$xfields = DleDataService::postXfields();
		} catch (\Throwable) {
			$xfields = [];
		}

		if (!is_array($xfields)) {
			$xfields = [];
		}

		$schemaFields = $fields;
		$buckets      = [];
		$labels       = [];
		$seenAny      = FALSE;

		foreach ($recordWalk as $record) {
			$seenAny = TRUE;
			$context = $this->contextBuilder->build($record->fields, $schemaFields);
			$one     = $this->mapper->apply($template, $context, [], TRUE);

			foreach ($one->rows as $row) {
				$target = (string) ($row['target'] ?? '');

				if ($target === '') {
					continue;
				}

				$labels[$target] = (string) ($row['label'] ?? $target);

				if ($this->isFileTarget($target, $xfields)) {
					$buckets[$target]['file'] = TRUE;

					continue;
				}

				if (($row['status'] ?? '') === 'error') {
					$buckets[$target]['error'] = (string) ($row['detail'] ?? '');

					continue;
				}

				$proposed = trim((string) ($row['proposed'] ?? ''));

				if ($proposed === '') {
					continue;
				}

				$this->accumulateApplyPart($buckets[$target], $target, $proposed, $xfields);
			}
		}

		if (!$seenAny) {
			throw new RuntimeException(__('Записей нет'));
		}

		$draft     = [];
		$rows      = [];
		$conflicts = FALSE;

		foreach ($buckets as $target => $bag) {
			$label = $labels[$target] ?? $target;

			if (!empty($bag['file'])) {
				$rows[] = [
					'target'   => $target,
					'label'    => $label,
					'status'   => 'error',
					'proposed' => '',
					'detail'   => __('Для «Все записи» файл пропускается'),
					'file'     => FALSE,
				];

				continue;
			}

			$joined = $this->finishAccumulated($target, $bag, $xfields);

			if (isset($bag['error']) && $joined === '') {
				$rows[] = [
					'target'   => $target,
					'label'    => $label,
					'status'   => 'error',
					'proposed' => '',
					'detail'   => (string) $bag['error'],
					'file'     => FALSE,
				];

				continue;
			}
			$current = trim($formSnapshot[$target] ?? '');
			$status  = FieldMapper::classify($current, $joined, NULL, FALSE);

			if ($confirmOverwrite && $status === 'conflict') {
				$status = 'written';
			}

			if ($status === 'conflict') {
				$conflicts = TRUE;
			}

			if ($status === 'written') {
				$draft[$target] = $joined;
			}

			$rows[] = [
				'target'   => $target,
				'label'    => $label,
				'status'   => $status,
				'proposed' => $joined,
				'detail'   => '',
				'file'     => FALSE,
			];
		}

		return new NewsDraft(
			fields                 : $draft,
			warnings               : [],
			needs_overwrite_confirm: $conflicts && !$confirmOverwrite,
			rows                   : $rows,
		);
	}

	/**
	 * Скачивает удалённый файл в хранилище DLE.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   string  $value  Значение атрибута value.
	 *
	 * @return array
	 */
	public function storeRemoteFile(string $target, string $value): array {
		return (new RemoteFileIngest())->storeField($target, $value, $this->coordinator->moduleOptions());
	}

	/**
	 * Список активных доноров для заполнения.
	 *
	 * @param   DonorRepository  $repo
	 *
	 * @return array
	 */
	public function activeDonors(DonorRepository $repo): array {
		return array_map(function (Donor $d): array {
			$query   = $d->schemaByPrefix(RequestSchema::PREFIX_QUERY);
			$source  = NewsFormFieldCatalog::normalizeSearchSource($query?->search_source ?? 'title');
			$schemas = [];

			foreach ($d->requestSchemas as $schema) {
				$schemas[] = [
					'prefix'               => $schema->prefix,
					'title'                => $schema->title !== '' ? $schema->title : $schema->prefix,
					'search_schema_prefix' => $schema->search_schema_prefix,
					'search_source'        => $schema->search_source,
					'many'                 => $schema->isMany(),
				];
			}

			return [
				'id'                => $d->id(),
				'name'              => $d->name,
				'needs_search'      => $this->requestBuilder->needsSearchPhrase($d),
				'search_default'    => $query?->search_default,
				'search_source'     => $source,
				'search_label'      => NewsFormFieldCatalog::label($source),
				'allow_all_records' => $d->allow_all_records,
				'schemas'           => $schemas,
			];
		}, $repo->findActiveWithSchema());
	}

	/**
	 * Выполняет пробный HTTP-запрос к донору.
	 *
	 * @param   Donor           $donor       Параметр метода.
	 * @param   ?string         $search      Строковое значение.
	 * @param   array           $formFields  Список значений.
	 * @param   ?RequestSchema  $schema      Параметр метода.
	 *
	 * @return ProbeResult Экземпляр ProbeResult.
	 */
	private function fetchProbe(Donor $donor, ?string $search, array $formFields = [], ?RequestSchema $schema = NULL): ProbeResult {
		if ($schema === NULL) {
			throw new RuntimeException(__('Схема запроса не найдена'));
		}

		$phrase = trim($search ?? '');

		if ($phrase === '') {
			$phrase = trim($schema->search_default ?? '');
		}

		return $this->coordinator->fetchSchema($donor, $schema, $phrase, $formFields)['probe'];
	}

	/**
	 * Проверяет, что шаблон можно разобрать Twig без ошибок.
	 *
	 * @param   Donor         $donor     Параметр метода.
	 * @param   FillTemplate  $template  Текст шаблона Twig.
	 *
	 * @return void Ничего не возвращает.
	 */
	private function assertTemplateReady(Donor $donor, FillTemplate $template): void {
		$query = $donor->schemaByPrefix(RequestSchema::PREFIX_QUERY);

		if ($query === NULL) {
			throw new RuntimeException(__('У донора нет схемы запроса списка'));
		}

		if (!$donor->active || !$template->active) {
			throw new RuntimeException(__('Донор или шаблон отключены'));
		}
	}

	/**
	 * Пути полей, отмеченных как present.
	 *
	 * @param   Donor  $donor  Донор.
	 *
	 * @return array
	 */
	private function presentPaths(Donor $donor): array {
		$paths = [];

		foreach ($donor->getSchemaFields() as $field) {
			if (!empty($field['present']) && ($field['path'] ?? '') !== '') {
				$paths[] = (string) $field['path'];
			}
		}

		return $paths;
	}

}
