<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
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

	public function __construct(
		private readonly DonorProbeCoordinator $coordinator = new DonorProbeCoordinator(),
		private readonly DonorUrlBuilder $urlBuilder = new DonorUrlBuilder(),
		private readonly TemplateMatcher $matcher = new TemplateMatcher(),
		private readonly FieldMapper $mapper = new FieldMapper(),
		private readonly RecordContextBuilder $contextBuilder = new RecordContextBuilder(),
	) {}

	/**
	 * @param   array<string, mixed>  $newsContext
	 *
	 * @return array{items:list<array{id:int,name:string}>,auto_id:?int}
	 */
	public function resolveTemplates(
		FillTemplateRepository $repo,
		int $donorId,
		array $newsContext,
		array $recordFields = [],
	): array {
		$event = (string) ($newsContext['event'] ?? 'addnews');
		$matched = $this->matcher->match(
			$repo->findActiveByDonor($donorId),
			$newsContext,
			$event,
			$recordFields,
		);

		$items = array_map(static fn(FillTemplate $t): array => [
			'id'   => $t->id(),
			'name' => $t->name,
		], $matched);

		$autoId = count($matched) === 1? $matched[0]->id() : NULL;

		return ['items' => $items, 'auto_id' => $autoId];
	}

	/**
	 * @return array{records:list<array<string, mixed>>,sample_tree:?array<string, mixed>}
	 */
	public function listRecords(Donor $donor, FillTemplate $template, ?string $search = NULL): array {
		$this->assertTemplateReady($donor, $template);
		$probe = $this->fetchProbe($donor, $search);
		$options = $this->coordinator->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$records = $driver->listRecords(
			$probe,
			$donor->getSchemaFields(),
			$template->primary_key_path,
			$donor->list_node,
			$options['max_items'],
		);

		$sampleTree = NULL;

		if($driver instanceof FeedDonorDriver) {
			$sampleTree = $driver->extractFirstItemTree($probe, $donor->list_node);
		}

		return [
			'records'     => $this->presentList($records, $template, $donor),
			'sample_tree' => $sampleTree,
		];
	}

	/**
	 * Пустое выражение не кладёт title. Успешный пустой текст — title равен "". Ошибка — title нет.
	 *
	 * @param   list<Record>  $records
	 *
	 * @return list<array<string, mixed>>
	 */
	private function presentList(array $records, FillTemplate $template, Donor $donor): array {
		$expr = trim($template->list_label_expr);
		$schema = $donor->getSchemaFields();
		$out = [];

		foreach($records as $record) {
			$row = $record->toListArray();

			if($expr !== '') {
				$context = $this->contextBuilder->build($record->fields, $schema);
				[$value, $error] = $this->mapper->renderExpr($expr, $context);

				if($error === NULL) {
					$row['title'] = $value;
				}
			}

			$out[] = $row;
		}

		return $out;
	}

	public function fetchRecord(Donor $donor, FillTemplate $template, string $key, ?string $search = NULL): Record {
		$this->assertTemplateReady($donor, $template);
		$recordUrl = trim((string) ($donor->record_url ?? ''));

		if($recordUrl !== '') {
			return $this->fetchCardRecord($donor, $key);
		}

		$probe = $this->fetchProbe($donor, $search);
		$driver = DonorDriverRegistry::get($donor->parse_type);

		return $driver->fetchRecord(
			$probe,
			$donor->getSchemaFields(),
			$template->primary_key_path,
			$key,
			$donor->list_node,
		);
	}

	/**
	 * @param   array<string, string>  $formSnapshot
	 */
	public function applyDraft(
		Donor $donor,
		FillTemplate $template,
		string $key,
		array $formSnapshot,
		bool $confirmOverwrite,
		?string $search = NULL,
	): NewsDraft {
		$record = $this->fetchRecord($donor, $template, $key, $search);
		$schemaFields = $donor->getSchemaFields();
		$sample = trim((string) ($donor->record_url ?? '')) !== ''? NULL : $donor->getSampleRecord();
		$twigContext = $sample !== NULL
			? $this->contextBuilder->buildFromNested($sample, $schemaFields)
			: $this->contextBuilder->build($record->fields, $schemaFields);

		return $this->mapper->apply($template, $twigContext, $formSnapshot, $confirmOverwrite);
	}

	/**
	 * @return list<array{id:int,name:string,needs_search:bool,search_default:?string}>
	 */
	public function activeDonors(DonorRepository $repo): array {
		return array_map(function(Donor $d): array {
			$params = $d->getRequestParams();

			return [
				'id'              => $d->id(),
				'name'            => $d->name,
				'needs_search'    => $this->urlBuilder->needsSearchPhrase($params, (string) $d->url),
				'search_default'  => $d->search_default,
			];
		}, $repo->findActiveWithSchema());
	}

	private function fetchProbe(Donor $donor, ?string $search): ProbeResult {
		$params = $donor->getRequestParams();
		$searchPhrase = '';

		if($this->urlBuilder->needsSearchPhrase($params, $donor->url)) {
			$searchPhrase = trim((string) ($search ?? ''));

			if($searchPhrase === '') {
				$searchPhrase = trim((string) ($donor->search_default ?? ''));
			}

			if($searchPhrase === '') {
				throw new RuntimeException(__('Укажите поисковую фразу для параметров с {search}'));
			}
		}

		$fetchUrl = $this->urlBuilder->buildUrl($donor->url, $params, $searchPhrase);
		$prepared = $this->coordinator->prepareFetch($donor, $fetchUrl, $this->coordinator->moduleOptions());
		$driver = DonorDriverRegistry::get($donor->parse_type);

		return $driver->probe($prepared['url'], $prepared['options']);
	}

	private function fetchCardRecord(Donor $donor, string $key): Record {
		$recordUrl = trim((string) ($donor->record_url ?? ''));
		$cardUrl = $this->urlBuilder->buildRecordUrl($recordUrl, $key);
		$prepared = $this->coordinator->prepareFetch($donor, $cardUrl, $this->coordinator->moduleOptions());
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$probe = $driver->probe($prepared['url'], $prepared['options']);

		if(!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка загрузки карточки'));
		}

		if(!$driver instanceof FeedDonorDriver) {
			throw new RuntimeException(__('Карточка доступна только для ленты'));
		}

		$tree = $driver->treeFromRoot($probe, $donor->list_node);

		if($tree === NULL) {
			throw new RuntimeException(__('Карточка не разобрана'));
		}

		return new Record($key, $driver->flattenRecord($tree));
	}

	private function assertTemplateReady(Donor $donor, FillTemplate $template): void {
		if($template->primary_key_path === '') {
			throw new RuntimeException(__('Шаблон не настроен: не выбран первичный ключ'));
		}

		$paths = $this->presentPaths($donor);

		if(!in_array($template->primary_key_path, $paths, true)) {
			throw new RuntimeException(__('Первичный ключ шаблона отсутствует в схеме донора'));
		}

		if(!$donor->active || !$template->active) {
			throw new RuntimeException(__('Донор или шаблон отключены'));
		}
	}

	/**
	 * @return list<string>
	 */
	private function presentPaths(Donor $donor): array {
		$paths = [];

		foreach($donor->getSchemaFields() as $field) {
			if(!empty($field['present']) && ($field['path'] ?? '') !== '') {
				$paths[] = (string) $field['path'];
			}
		}

		return $paths;
	}

}
