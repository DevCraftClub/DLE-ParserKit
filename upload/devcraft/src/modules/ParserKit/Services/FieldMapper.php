<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Services\Dto\NewsDraft;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;
use DevCraft\Modules\ParserKit\Services\Twig\ResourceGuardVisitor;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Runtime\EscaperRuntime;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFilter;

/**
 * Применение field_graph к полям новости DLE через Twig-песочницу.
 */
final class FieldMapper {

	private const int MAX_OUTPUT = 262_144;

	private ?Environment $twig = NULL;

	/** @var array<string, array<string, mixed>>|null один раз за запрос */
	private static ?array $postXfieldsMemo = null;

	/**
	 * Возвращает описание доп. полей новости один раз за запрос (с запасной копией при сбое).
	 *
	 * @return array Массив результата.
	 */
	public static function postXfieldsOnce(): array {
		if (self::$postXfieldsMemo !== null) {
			return self::$postXfieldsMemo;
		}

		try {
			$xfields = DleDataService::postXfields();
		} catch (Throwable) {
			$xfields = [];
		}

		self::$postXfieldsMemo = is_array($xfields) ? $xfields : [];

		return self::$postXfieldsMemo;
	}

	/**
	 * Классифицирует результат заполнения поля (запись / спор / ошибка).
	 *
	 * @param   string   $current  Текущее значение в форме.
	 * @param   string   $proposed  Предлагаемое значение.
	 * @param   ?string  $error  Ошибка.
	 * @param   bool     $remoteFile  Нужна ли загрузка удалённого файла.
	 *
	 * @return string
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
	 * Подставляет авторизацию в уже собранный адрес и опции.
	 *
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   array         $twigContext  Контекст для Twig.
	 * @param   array         $formSnapshot  Снимок полей формы.
	 * @param   bool          $confirmOverwrite  Подтверждена ли перезапись.
	 *
	 * @return NewsDraft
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

		$xfields = self::postXfieldsOnce();

		$twigReady = $this->stringsForTwig($twigContext);
		$twigReady['_pk_xfields'] = $xfields;

		foreach($mappings as $mapping) {
			if(!is_array($mapping)) {
				continue;
			}

			$target = (string) ($mapping['target'] ?? '');

			if($target === '') {
				continue;
			}

			$expr = (string) ($mapping['expr'] ?? '');
			$twigReady['_pk_target'] = $target;
			[$value, $warning] = $this->renderExpr($expr, $twigReady, false);

			if($warning === NULL && $value !== '') {
				$value = $this->sanitizeProposed($target, $value, $xfields);
			}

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
	 * Накладывает запись донора на карту полей.
	 *
	 * @param   FillTemplate  $template  Шаблон заполнения.
	 * @param   Record        $record
	 * @param   array         $schemaFields
	 * @param   array         $formSnapshot  Снимок полей формы.
	 * @param   bool          $confirmOverwrite  Подтверждена ли перезапись.
	 * @param   ?array        $nestedData
	 *
	 * @return NewsDraft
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
	 * Подпись цели карты для отчёта заполнения.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   array   $xfields  Описание доп. полей новости.
	 *
	 * @return string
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
	 * Рендерит Twig-выражение карты поля.
	 *
	 * @param   string  $expr  Twig-выражение.
	 * @param   array   $twigContext  Контекст для Twig.
	 * @param   bool    $prepare
	 *
	 * @return array
	 */
	public function renderExpr(string $expr, array $twigContext, bool $prepare = true): array {
		$expr = trim($expr);

		if($expr === '') {
			return ['', NULL];
		}

		try {
			$loader  = new ArrayLoader(['expr' => $this->quoteUnsafePathSegments($expr)]);
			$context = $prepare? $this->stringsForTwig($twigContext) : $twigContext;
			$value   = trim($this->twigEnvironment($loader)->render('expr', $context));

			if(strlen($value) > self::MAX_OUTPUT) {
				return ['', __('Вывод выражения слишком большой')];
			}

			$value = str_replace(['{new_line}', '{nl}', '{br}'], "\n", $value);
			// Битый HTML от доноров: закрывающий br не бывает — это перевод строки.
			$value = preg_replace('#</br\s*>#i', '<br>', $value) ?? $value;

			return [$value, NULL];
		} catch(\Twig\Error\SyntaxError $e) {
			\DevCraft\Core\Logging\LogGenerator::for(self::class)->log(
				__('Синтаксис Twig: {msg}', ['{msg}' => $e->getMessage()]),
				'warning',
			);

			return ['', __('Ошибка выражения')];
		} catch(Throwable $e) {
			\DevCraft\Core\Logging\LogGenerator::for(self::class)->log(
				__('Сбой разбора Twig: {msg}', ['{msg}' => $e->getMessage()]),
				'warning',
			);

			return ['', __('Ошибка выражения')];
		}
	}

	/**
	 * Текст новости — HTML по allowlist; обычные поля — без тегов.
	 *
	 * @param   string  $target   Строковое значение.
	 * @param   string  $value    Значение для преобразования.
	 * @param   array   $xfields  Массив параметров.
	 *
	 * @return string Строковый результат.
	 */
	private function sanitizeProposed(string $target, string $value, array $xfields): string {
		if($this->allowsHtml($target, $xfields)) {
			$allowed = '<p><br><br/><b><strong><i><em><u><ul><ol><li><a><h2><h3><h4><blockquote><span><div>';

			return trim($this->scrubHtmlAttributes(strip_tags($value, $allowed)));
		}

		// Сначала сущности, потом теги — иначе &lt;img…&gt; снова станет разметкой.
		$plain = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim(strip_tags($plain));
	}

	/**
	 * Пересобирает теги: чужие атрибуты (on*, formaction, style…) сбрасываются.
	 *
	 * @param   string  $html  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	private function scrubHtmlAttributes(string $html): string {
		return preg_replace_callback(
			'/<(\/?)([a-z0-9]+)([^>]*)>/iu',
			function(array $m): string {
				$name = strtolower($m[2]);
				$closing = $m[1] === '/';

				if($closing) {
					return '</' . $name . '>';
				}

				if($name === 'br') {
					return '<br>';
				}

				$attrs = '';

				if($name === 'a') {
					$href = $this->extractSafeHref($m[3] ?? '');

					if($href !== NULL) {
						$attrs = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
					}
				}

				return '<' . $name . $attrs . '>';
			},
			$html,
		) ?? $html;
	}

	/**
	 * Достаёт и проверяет href из сырой строки атрибутов тега.
	 *
	 * @param   string  $attrChunk  Строковое значение.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private function extractSafeHref(string $attrChunk): ?string {
		if(preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/iu', $attrChunk, $hm) !== 1) {
			return NULL;
		}

		$raw = ($hm[1] ?? '') !== ''? $hm[1] : (($hm[2] ?? '') !== ''? $hm[2] : ($hm[3] ?? ''));
		$val = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

		if($val === '' || preg_match('~^\s*(javascript|vbscript|data)\s*:~i', $val) === 1) {
			return NULL;
		}

		// http(s) только с ://; не принимать //host как путь.
		$safeScheme = preg_match('~^(https?://|mailto:|#|\./)~i', $val) === 1
			|| preg_match('~^/(?!/)~', $val) === 1;
		$safeRel = preg_match('~^[A-Za-z0-9][A-Za-z0-9_./?#&=%-]*$~', $val) === 1;

		if(!$safeScheme && !$safeRel) {
			return NULL;
		}

		return $val;
	}

	/**
	 * Разрешён ли HTML в целевом поле.
	 *
	 * @param   string  $target  Цель карты полей.
	 * @param   array   $xfields  Описание доп. полей новости.
	 *
	 * @return bool
	 */
	private function allowsHtml(string $target, array $xfields): bool {
		if(in_array($target, ['short_story', 'full_story', 'descr'], true)) {
			return true;
		}

		if(!str_starts_with($target, 'xfields.')) {
			return false;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if(!is_array($meta)) {
			return false;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		return $type === 'textarea' || $type === 'htmljs';
	}

	/**
	 * Имена с @, # или дефисом Twig не читает через точку. В разбор уходит скобка, текст выражения не меняется.
	 *
	 * @param   string  $expr  Строковое значение.
	 *
	 * @return string Строковый результат.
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

	/**
	 * Проверяет, допустим ли символ в пути JSON/XML.
	 *
	 * @param   string  $expr    Строковое значение.
	 * @param   int     $offset  Целое число.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function isPathChar(string $expr, int $offset): bool {
		if($offset < 0 || $offset >= strlen($expr)) {
			return false;
		}

		// \G + offset: без копирования хвоста строки (substr).
		return preg_match('/\G[\p{L}\p{N}_@#:\-]/u', $expr, $m, 0, $offset) === 1;
	}

	/**
	 * Готовит словарь строк для подстановки в Twig.
	 *
	 * @param   mixed  $value  Значение для преобразования.
	 *
	 * @return mixed Значение типа mixed.
	 */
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

	/**
	 * Twig |formatDate: разобрать строку даты и вывести в нужном виде.
	 *
	 * @param   mixed    $value       Значение для преобразования.
	 * @param   ?string  $format      Строковое значение.
	 * @param   ?string  $fromFormat  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	public static function twigFormatDate(mixed $value, ?string $format = NULL, ?string $fromFormat = NULL): string {
		if($value instanceof DateTimeInterface) {
			$dt = DateTimeImmutable::createFromInterface($value);
		} elseif(is_int($value) || (is_string($value) && ctype_digit($value))) {
			$dt = (new DateTimeImmutable())->setTimestamp((int) $value);
		} elseif(is_string($value) && trim($value) !== '') {
			$raw = trim($value);
			$from = $fromFormat !== NULL? trim($fromFormat) : '';
			$dt = NULL;

			if($from !== '') {
				$parsed = DateTimeImmutable::createFromFormat('!' . ltrim($from, '!'), $raw);

				if($parsed !== false) {
					$errors = DateTimeImmutable::getLastErrors();

					if(!is_array($errors) || (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0)) {
						$dt = $parsed;
					}
				}
			}

			if($dt === NULL) {
				$dt = SchemaValueCaster::parseDateString($raw);
			}

			if($dt === NULL) {
				return '';
			}
		} else {
			return '';
		}

		$out = $format !== NULL? trim($format) : '';

		if($out === '') {
			$out = self::defaultDateFormat();
		}

		return $dt->format($out);
	}

	/**
	 * Возвращает формат даты новостей DLE из конфигурации.
	 *
	 * @return string Строковый результат.
	 */
	public static function defaultDateFormat(): string {
		global $config;

		$fromConfig = '';

		if(is_array($config ?? NULL)) {
			$fromConfig = trim((string) ($config['timestamp_active'] ?? ''));
		}

		return $fromConfig !== ''? $fromConfig : 'j-m-Y, H:i';
	}

	/**
	 * Плоская строка из вложенного списка для вывода.
	 *
	 * @param   array  $value  Значение атрибута value.
	 *
	 * @return string
	 */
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

	/**
	 * Создаёт и настраивает окружение Twig модуля.
	 *
	 * @param   ArrayLoader  $loader  Параметр метода.
	 *
	 * @return Environment Экземпляр Environment.
	 */
	private function twigEnvironment(ArrayLoader $loader): Environment {
		if($this->twig === NULL) {
			// Без автоэкранирования: описание донора часто с <br>/<p> для TinyMCE.
			// Песочница режет опасные теги/фильтры; при нужде — явный |escape.
			$twig = new Environment($loader, [
				'autoescape' => false,
				'debug'      => false,
			]);
			$policy = new SecurityPolicy(
				['if', 'for', 'set', 'split', 'break'],
				['escape', 'e', 'default', 'date', 'formatDate'],
				[],
				[],
				[],
			);
			$twig->addExtension(new SandboxExtension($policy, true));
			$twig->addNodeVisitor(new ResourceGuardVisitor());
			$twig->addTokenParser(new SplitTokenParser());
			$twig->addTokenParser(new BreakTokenParser());
			$twig->addFilter(new TwigFilter('formatDate', [self::class, 'twigFormatDate']));
			$twig->addRuntimeLoader(new class implements RuntimeLoaderInterface {
	/**
	 * Загружает конфигурацию / данные.
	 *
	 * @param   string  $class
	 *
	 * @return ?object
	 */
	public function load(string $class): ?object {
					if($class !== EscaperRuntime::class) {
						return NULL;
					}

					return new class(new EscaperRuntime()) {
	/**
	 * Создаёт экземпляр класса.
	 *
	 * @param   private readonly EscaperRuntime  $inner  Параметр метода.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function __construct(private readonly EscaperRuntime $inner) {}

	/**
	 * Экранирует строку для безопасного вывода.
	 *
	 * @param   mixed    $string      Параметр метода.
	 * @param   string   $strategy    Строковое значение.
	 * @param   ?string  $charset     Строковое значение.
	 * @param   bool     $autoescape  Логический флаг.
	 *
	 * @return void Ничего не возвращает.
	 */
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
