<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use Throwable;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Применение field_graph к полям новости DLE через Twig-песочницу.
 */
final class FieldMapper {

	private ?Environment $twig = NULL;

	/**
	 * @param   array<string, mixed>   $twigContext   Контекст от RecordContextBuilder
	 * @param   array<string, string>  $formSnapshot  Текущие значения формы
	 */
	public function apply(
		FillTemplate $template,
		array $twigContext,
		array $formSnapshot,
		bool $confirmOverwrite,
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

			$expr = (string) ($mapping['expr'] ?? '');
			[$value, $warning] = $this->renderExpr($expr, $twigContext);

			if($warning !== NULL) {
				$warnings[] = __('Ошибка значения поля «') . $target . '»: ' . $warning;
				$value = '';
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
	 * @param   array<string, string>        $flatFields
	 * @param   list<array<string, mixed>>   $schemaFields
	 */
	public function applyRecord(
		FillTemplate $template,
		Record $record,
		array $schemaFields,
		array $formSnapshot,
		bool $confirmOverwrite,
		?array $nestedData = NULL,
	): NewsDraft {
		$context = (new RecordContextBuilder())->build($record->fields, $schemaFields, $nestedData);

		return $this->apply($template, $context, $formSnapshot, $confirmOverwrite);
	}

	/**
	 * @param   array<string, mixed>  $twigContext
	 *
	 * @return array{0:string,1:?string}
	 */
	public function renderExpr(string $expr, array $twigContext): array {
		$expr = trim($expr);

		if($expr === '') {
			return ['', NULL];
		}

		try {
			$loader = new ArrayLoader(['expr' => $expr]);
			$value = trim($this->twigEnvironment($loader)->render('expr', $this->stringsForTwig($twigContext)));

			return [$value, NULL];
		} catch(Throwable $e) {
			return ['', $e->getMessage()];
		}
	}

	private function stringsForTwig(mixed $value): mixed {
		if($value instanceof \DateTimeInterface) {
			return $value->format($value->format('H:i:s') === '00:00:00'? 'Y-m-d' : 'Y-m-d H:i:s');
		}

		if(!is_array($value)) {
			return $value;
		}

		$out = [];

		foreach($value as $key => $item) {
			$out[$key] = $this->stringsForTwig($item);
		}

		return $out;
	}

	private function twigEnvironment(ArrayLoader $loader): Environment {
		if($this->twig === NULL) {
			$twig = new Environment($loader, [
				'autoescape' => 'html',
				'debug'      => false,
			]);
			$policy = new SecurityPolicy(
				['if', 'for'],
				['escape', 'default', 'date'],
				[],
				[],
				[],
			);
			$twig->addExtension(new SandboxExtension($policy, true));
			$this->twig = $twig;
		} else {
			$this->twig->setLoader($loader);
		}

		return $this->twig;
	}

}
