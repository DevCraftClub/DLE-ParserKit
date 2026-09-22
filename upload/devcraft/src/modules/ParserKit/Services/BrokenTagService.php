<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Application;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;

/**
 * Сверка маппинга шаблона со схемой донора.
 */
final class BrokenTagService {

	public function refreshForDonor(Donor $donor): void {
		/** @var FillTemplateRepository $repo */
		$repo = Application::instance()->database()->repository(FillTemplate::class);
		$schemaPaths = $this->schemaPaths($donor);

		foreach($repo->findByDonor($donor->id()) as $template) {
			$broken = $this->hasBrokenTags($template, $schemaPaths);

			if($template->has_broken_tags !== $broken) {
				$template->has_broken_tags = $broken;
				$repo->saveEntity($template);
			}
		}
	}

	public function refreshTemplate(FillTemplate $template, Donor $donor): bool {
		$broken = $this->hasBrokenTags($template, $this->schemaPaths($donor));
		$template->has_broken_tags = $broken;

		return $broken;
	}

	/**
	 * @param   list<string>  $schemaPaths
	 */
	public function hasBrokenTags(FillTemplate $template, array $schemaPaths): bool {
		if($template->primary_key_path !== '' && !in_array($template->primary_key_path, $schemaPaths, true)) {
			return true;
		}

		$graph = $template->getFieldGraphArray();
		$mappings = is_array($graph['mappings'] ?? NULL)? $graph['mappings'] : [];

		foreach($mappings as $mapping) {
			if(!is_array($mapping)) {
				continue;
			}

			$source = (string) ($mapping['source'] ?? '');

			if($source !== '' && $source !== 'literal' && !in_array($source, $schemaPaths, true)) {
				return true;
			}

			$expr = (string) ($mapping['expr'] ?? $mapping['value'] ?? '');

			if(preg_match_all('/\{([a-zA-Z0-9_.@]+)\}/', $expr, $m)) {
				foreach($m[1] as $path) {
					if(!in_array($path, $schemaPaths, true)) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * @return list<string>
	 */
	private function schemaPaths(Donor $donor): array {
		$paths = [];

		foreach($donor->getSchemaFields() as $field) {
			if(!empty($field['present']) && ($field['path'] ?? '') !== '') {
				$paths[] = (string) $field['path'];
			}
		}

		return $paths;
	}

}
