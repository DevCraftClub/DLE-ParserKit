<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use Throwable;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Runtime\EscaperRuntime;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\Sandbox\SecurityPolicy;

/**
 * Применение field_graph к полям новости DLE через Twig-песочницу.
 */
final class FieldMapper {

	private ?Environment $twig = NULL;

	/**
	 * Ошибка важнее пустого разбора. Файловый адрес не пишется сразу:
	 * пустая форма ждёт загрузку, занятая другим значением — спор.
	 */
	public static function classify(string $current, string $proposed, ?string $error, bool $remoteFile): string {
		if($error !== NULL && $error !== '') {
			return 'error';
		}

		if($remoteFile) {
			if($current !== '' && $current !== $proposed) {
				return 'conflict';
			}

			return 'pending';
		}

		if($proposed === '') {
			return 'empty';
		}

		if($current !== '' && $current !== $proposed) {
			return 'conflict';
		}

		return 'written';
	}

	/**
	 * @param   array<string, mixed>   $twigContext
	 * @param   array<string, string>  $formSnapshot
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
		$rows = [];
		$conflicts = false;

		try {
			$xfields = DleDataService::postXfields();
		} catch(Throwable) {
			$xfields = [];
		}

		if(!is_array($xfields)) {
			$xfields = [];
		}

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
			$remote = $warning === NULL && RemoteFileIngest::isRemoteFileValue($target, $value, $xfields);
			$current = trim((string) ($formSnapshot[$target] ?? ''));
			$status = self::classify($current, $value, $warning, $remote);

			if($confirmOverwrite && $status === 'conflict' && !$remote) {
				$status = 'written';
			}

			if($warning !== NULL) {
				$warnings[] = __('Ошибка значения поля «') . $target . '»: ' . $warning;
			}

			if($status === 'conflict') {
				$conflicts = true;
			}

			if($status === 'written') {
				$draft[$target] = $value;
			}

			$rows[] = [
				'target'   => $target,
				'label'    => $this->labelFor($target, $xfields),
				'status'   => $status,
				'proposed' => $status === 'error'? '' : $value,
				'detail'   => $warning ?? '',
				'file'     => $remote,
			];
		}

		return new NewsDraft(
			fields                 : $draft,
			warnings               : $warnings,
			needs_overwrite_confirm: $conflicts && !$confirmOverwrite,
			rows                   : $rows,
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
	 * @param   array<string, mixed>  $xfields
	 */
	private function labelFor(string $target, array $xfields): string {
		$known = [
			'title'       => __('Заголовок'),
			'category'    => __('Категория'),
			'short_story' => __('Краткое описание'),
			'full_story'  => __('Полный текст'),
			'tags'        => __('Теги'),
			'keywords'    => __('Ключевые слова'),
			'descr'       => __('Описание'),
			'alt_name'    => __('ЧПУ'),
		];

		if(isset($known[$target])) {
			return $known[$target];
		}

		if(str_starts_with($target, 'xfields.')) {
			$name = substr($target, 8);
			$meta = $xfields[$name] ?? NULL;

			if(is_array($meta)) {
				$label = trim((string) ($meta['description'] ?? $meta['title'] ?? ''));

				if($label !== '') {
					return $label;
				}
			}

			return $name;
		}

		return $target;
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
			$loader = new ArrayLoader(['expr' => $this->quoteUnsafePathSegments($expr)]);
			$value = trim($this->twigEnvironment($loader)->render('expr', $this->stringsForTwig($twigContext)));
			$value = str_replace(['{new_line}', '{nl}', '{br}'], "\n", $value);

			return [$value, NULL];
		} catch(Throwable $e) {
			return ['', $e->getMessage()];
		}
	}

	/**
	 * Имена с @, # или дефисом Twig не читает через точку. В разбор уходит скобка, текст выражения не меняется.
	 */
	private function quoteUnsafePathSegments(string $expr): string {
		$length = strlen($expr);
		$out = '';
		$i = 0;
		$state = 'code';

		while($i < $length) {
			$char = $expr[$i];

			if($state === 'comment') {
				$out .= $char;

				if($char === '#' && ($expr[$i + 1] ?? '') === '}') {
					$out .= '}';
					$i += 2;
					$state = 'code';
					continue;
				}

				$i++;
				continue;
			}

			if($state === 'sq' || $state === 'dq') {
				$quote = $state === 'sq'? "'" : '"';
				$out .= $char;

				if($char === '\\' && isset($expr[$i + 1])) {
					$out .= $expr[$i + 1];
					$i += 2;
					continue;
				}

				if($char === $quote) {
					$state = 'code';
				}

				$i++;
				continue;
			}

			if($char === '{' && ($expr[$i + 1] ?? '') === '#') {
				$out .= '{#';
				$i += 2;
				$state = 'comment';
				continue;
			}

			if($char === "'") {
				$out .= $char;
				$i++;
				$state = 'sq';
				continue;
			}

			if($char === '"') {
				$out .= $char;
				$i++;
				$state = 'dq';
				continue;
			}

			if($char === '.' && $this->isPathChar($expr, $i + 1)) {
				$end = $i + 1;

				while($this->isPathChar($expr, $end)) {
					$end++;
				}

				$segment = substr($expr, $i + 1, $end - $i - 1);

				if(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) === 1) {
					$out .= '.' . $segment;
				} else {
					$out .= "['" . str_replace(['\\', "'"], ['\\\\', "\\'"], $segment) . "']";
				}

				$i = $end;
				continue;
			}

			$out .= $char;
			$i++;
		}

		return $out;
	}

	private function isPathChar(string $expr, int $offset): bool {
		if($offset >= strlen($expr)) {
			return false;
		}

		return preg_match('/^[\p{L}\p{N}_@#:\-]/u', substr($expr, $offset)) === 1;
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

	public static function flattenPrintedList(array $value): string {
		$parts = [];

		foreach($value as $item) {
			if(is_array($item)) {
				$text = self::flattenPrintedList($item);
			} elseif(is_scalar($item) || $item instanceof \Stringable) {
				$text = trim((string) $item);
			} else {
				continue;
			}

			if($text !== '') {
				$parts[] = $text;
			}
		}

		return implode(', ', $parts);
	}

	private function twigEnvironment(ArrayLoader $loader): Environment {
		if($this->twig === NULL) {
			$twig = new Environment($loader, [
				'autoescape' => 'html',
				'debug'      => false,
			]);
			$policy = new SecurityPolicy(
				['if', 'for', 'set'],
				['escape', 'default', 'date'],
				[],
				[],
				[],
			);
			$twig->addExtension(new SandboxExtension($policy, true));
			$twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
				public function load(string $class): ?object {
					if($class !== EscaperRuntime::class) {
						return NULL;
					}

					return new class(new EscaperRuntime()) {
						public function __construct(private readonly EscaperRuntime $inner) {}

						public function escape(mixed $string, string $strategy = 'html', ?string $charset = NULL, bool $autoescape = false) {
							if(is_array($string)) {
								$string = FieldMapper::flattenPrintedList($string);
							}

							return $this->inner->escape($string, $strategy, $charset, $autoescape);
						}
					};
				}
			});
			$this->twig = $twig;
		} else {
			$this->twig->setLoader($loader);
		}

		return $this->twig;
	}

}
