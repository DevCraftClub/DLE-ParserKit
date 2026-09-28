<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use RuntimeException;

/**
 * Заполнение формы новости из донора.
 */
final class FillService {

	public function __construct(
		private readonly DonorProbeCoordinator $coordinator = new DonorProbeCoordinator(),
		private readonly TemplateMatcher $matcher = new TemplateMatcher(),
		private readonly FieldMapper $mapper = new FieldMapper(),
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
	 * @return list<array<string, mixed>>
	 */
	public function listRecords(Donor $donor, FillTemplate $template): array {
		$this->assertTemplateReady($donor, $template);
		$options = $this->coordinator->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$probe = $driver->probe($donor->url, $options);
		$records = $driver->listRecords(
			$probe,
			$donor->getSchemaFields(),
			$template->primary_key_path,
			$donor->list_node,
			$options['max_items'],
		);

		return array_map(static fn(Record $r): array => $r->toListArray(), $records);
	}

	public function fetchRecord(Donor $donor, FillTemplate $template, string $key): Record {
		$this->assertTemplateReady($donor, $template);
		$options = $this->coordinator->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$probe = $driver->probe($donor->url, $options);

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
	): NewsDraft {
		$record = $this->fetchRecord($donor, $template, $key);
		$schemaPaths = $this->presentPaths($donor);

		return $this->mapper->apply($template, $record, $formSnapshot, $confirmOverwrite, $schemaPaths);
	}

	/**
	 * @return list<array{id:int,name:string}>
	 */
	public function activeDonors(DonorRepository $repo): array {
		return array_map(static fn(Donor $d): array => [
			'id'   => $d->id(),
			'name' => $d->name,
		], $repo->findActiveWithSchema());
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
