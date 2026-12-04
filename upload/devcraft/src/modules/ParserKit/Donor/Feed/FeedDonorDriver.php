<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Donor\Feed;

use DevCraft\Modules\ParserKit\Donor\DonorDriverInterface;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use DevCraft\Modules\ParserKit\Services\Dto\SchemaSnapshot;
use DevCraft\Modules\ParserKit\Services\PrimaryKeyHintService;
use DevCraft\Modules\ParserKit\Services\ProbeService;
use DevCraft\Modules\ParserKit\Services\SchemaDiscoveryService;
use RuntimeException;
use SimpleXMLElement;

/**
 * Драйвер лент RSS/Atom/XML/JSON (без догрузки HTML по link).
 */
final class FeedDonorDriver implements DonorDriverInterface {

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		private readonly ProbeService           $probeService = new ProbeService(),
		private readonly SchemaDiscoveryService $schemaDiscovery = new SchemaDiscoveryService(),
		private readonly PrimaryKeyHintService  $primaryKeyHints = new PrimaryKeyHintService(),
	) {}

	/**
	 * Код драйвера донора.
	 *
	 * @return string Строковый результат.
	 */
	public function code(): string {
		return 'feed';
	}

	/**
	 * Возвращает метаданные драйвера донора.
	 *
	 * @return array Массив результата.
	 */
	public function meta(): array {
		return [
			'name'    => 'feed',
			'title'   => __('Лента RSS/Atom/XML/JSON'),
			'version' => '1.0',
		];
	}

	/**
	 * Опрос URL донора.
	 *
	 * @param   string  $url      URL для проверки или запроса.
	 * @param   array   $options  Дополнительные опции.
	 *
	 * @return ProbeResult Значение типа ProbeResult.
	 */
	public function probe(string $url, array $options): ProbeResult {
		return $this->probeService->fetch($url, $options);
	}

	/**
	 * Обнаруживает пути полей в теле ответа.
	 *
	 * @param   ProbeResult  $probe  Результат опроса.
	 * @param   ?string      $listNode
	 * @param   array        $terminalPaths
	 * @param   ?array       $previousFields
	 * @param   string       $schemaMerge
	 * @param   string       $pathPrefix
	 *
	 * @return SchemaSnapshot
	 */
	public function discoverSchema(
		ProbeResult $probe,
		?string     $listNode = NULL,
		array       $terminalPaths = [],
		?array      $previousFields = NULL,
		string      $schemaMerge = 'keep',
		string      $pathPrefix = '',
	): SchemaSnapshot {
		if (!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка опроса'));
		}

		$parsed     = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$candidates = $this->detectListNodeCandidates($parsed);
		$node       = $listNode !== NULL ? $listNode : $this->defaultListNode($parsed);
		$items      = $this->extractItems($parsed, $node, 100);
		$maps       = [];
		$sources    = [];
		$first      = TRUE;
		$sourceRoot = $node !== '' ? $node . '.0' : '';

		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$rich = $this->flattenRich($item);
			$map  = [];

			foreach ($rich as $path => $row) {
				$map[$path] = $row['sample'];

				if ($first) {
					$sources[$path] = $sourceRoot !== '' ? $sourceRoot . '.' . $row['source'] : $row['source'];
				}
			}

			$maps[] = $map;
			$first  = FALSE;
		}

		if ($pathPrefix !== '') {
			[$maps, $sources] = $this->prefixLeafMaps($maps, $sources, $pathPrefix);
		}

		$fields = $this->schemaDiscovery->buildFields($maps, $previousFields, $terminalPaths, $schemaMerge, $sources);

		return new SchemaSnapshot(
			list_node             : $node,
			fields                : $fields,
			list_node_candidates  : $candidates,
			primary_key_candidates: $this->primaryKeyHints->rank($fields),
		);
	}

	/**
	 * Список записей из ответа.
	 */
	public function listRecords(
		ProbeResult $probe,
		array       $schemaFields,
		string      $primaryKeyPath,
		?string     $listNode = NULL,
		int         $maxItems = 100,
	): array {
		return iterator_to_array(
			$this->eachRecord($probe, $schemaFields, $primaryKeyPath, $listNode, $maxItems),
			FALSE,
		);
	}

	/**
	 * Записи списка по одной (без полного массива Record[]).
	 *
	 * @param   list<array<string, mixed>>  $schemaFields
	 *
	 * @return \Generator<int, Record>
	 */
	public function eachRecord(
		ProbeResult $probe,
		array       $schemaFields,
		string      $primaryKeyPath,
		?string     $listNode = NULL,
		int         $maxItems = 100,
	): \Generator {
		if (!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка опроса'));
		}

		if ($primaryKeyPath === '') {
			throw new RuntimeException(__('Не задан путь первичного ключа'));
		}

		$parsed = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$node   = $listNode !== NULL ? $listNode : $this->defaultListNode($parsed);
		$seen   = [];

		foreach ($this->eachListItem($parsed, $node, $maxItems) as $item) {
			$fields = $this->flatten($item);
			$lookup = str_starts_with($primaryKeyPath, 'query.') ? substr($primaryKeyPath, 6) : $primaryKeyPath;
			$key    = trim((string) ($fields[$lookup] ?? ''));

			if ($key === '' || isset($seen[$key])) {
				continue;
			}

			if (str_starts_with($primaryKeyPath, 'query.')) {
				$fields = $this->prefixFlat($fields, 'query');
			}

			$seen[$key] = TRUE;

			yield new Record($key, $fields);
		}
	}

	/**
	 * Корень карточки: объект ответа, без узла списка.
	 *
	 * @param   ProbeResult  $probe  Результат пробного опроса.
	 *
	 * @return ?array Значение типа array или null.
	 */
	public function cardRoot(ProbeResult $probe): ?array {
		if (!$probe->isSuccess()) {
			return NULL;
		}

		$parsed = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$root   = $parsed['__root'] ?? NULL;

		if (!is_array($root)) {
			return NULL;
		}

		if (array_is_list($root)) {
			$first = $root[0] ?? NULL;

			return is_array($first) ? $first : NULL;
		}

		return $root;
	}

	/**
	 * Поля карточки с приставкой single. и исходными путями.
	 *
	 * @param   list<array<string, mixed>>|null  $previousFields
	 * @param   list<string>                     $terminalPaths
	 */
	public function discoverCardSchema(
		ProbeResult $probe,
		array       $terminalPaths = [],
		?array      $previousFields = NULL,
		string      $schemaMerge = 'keep',
	): ?SchemaSnapshot {
		$tree = $this->cardRoot($probe);

		if ($tree === NULL) {
			return NULL;
		}

		$rich    = $this->flattenRich($tree);
		$map     = [];
		$sources = [];

		foreach ($rich as $path => $row) {
			$map['single.' . $path]     = $row['sample'];
			$sources['single.' . $path] = $row['source'];
		}

		$fields = $this->schemaDiscovery->buildFields([$map], $previousFields, $terminalPaths, $schemaMerge, $sources);

		return new SchemaSnapshot(
			list_node             : '',
			fields                : $fields,
			list_node_candidates  : [],
			primary_key_candidates: [],
		);
	}

	/**
	 * Добавляет префикс к плоским путям записи.
	 *
	 * @param   array   $flat  Плоский словарь.
	 * @param   string  $head
	 *
	 * @return array
	 */
	public function prefixFlat(array $flat, string $head): array {
		$out = [];

		foreach ($flat as $path => $value) {
			$out[$head . '.' . $path] = $value;
		}

		return $out;
	}

	/**
	 * Корень карточки с тем же префиксом, что у записи списка.
	 *
	 * @param   ProbeResult  $probe     Результат пробного опроса.
	 * @param   ?string      $listNode  Путь к списку записей.
	 *
	 * @return ?array Значение типа array или null.
	 */
	public function treeFromRoot(ProbeResult $probe, ?string $listNode = NULL): ?array {
		if (!$probe->isSuccess()) {
			return NULL;
		}

		$parsed = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$root   = $parsed['__root'] ?? NULL;

		if (!is_array($root)) {
			return NULL;
		}

		$node   = trim((string) $listNode);
		$prefix = $node === '' ? '' : $this->folderRecordName($node);

		if ($prefix !== '' && isset($root[$prefix]) && is_array($root[$prefix]) && !array_is_list($root[$prefix])) {
			$tree = [$prefix => $root[$prefix]];
		} elseif ($node === '' || str_contains($node, '.')) {
			$tree = $root;
		} else {
			$tree = [$prefix !== '' ? $prefix : $node => $root];
		}

		return $tree;
	}

	/**
	 * Плоский словарь путей из дерева записи.
	 *
	 * @param   array  $data  Массив данных.
	 *
	 * @return array
	 */
	public function flattenRecord(array $data): array {
		return $this->flatten($data);
	}

	/**
	 * Дерево первой записи списка.
	 *
	 * @param   ProbeResult  $probe  Результат опроса.
	 * @param   ?string      $listNode
	 *
	 * @return ?array
	 */
	public function extractFirstItemTree(ProbeResult $probe, ?string $listNode = NULL): ?array {
		$items = $this->extractItemTrees($probe, $listNode, 1);

		return $items[0] ?? NULL;
	}

	/**
	 * Строки списка для примера. Не больше $maxItems.
	 *
	 * @param   ProbeResult  $probe     Результат пробного опроса.
	 * @param   ?string      $listNode  Путь к списку записей.
	 * @param   int          $maxItems  Максимум записей в выборке.
	 *
	 * @return array Массив результата.
	 */
	public function extractItemTrees(ProbeResult $probe, ?string $listNode = NULL, int $maxItems = 100): array {
		if (!$probe->isSuccess()) {
			return [];
		}

		$parsed = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$node   = $listNode !== NULL ? $listNode : $this->defaultListNode($parsed);
		$items  = $this->extractItems($parsed, $node, $maxItems);
		$out    = [];

		foreach ($items as $item) {
			if (is_array($item)) {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * Одна запись по ключу.
	 */
	public function fetchRecord(
		ProbeResult $probe,
		array       $schemaFields,
		string      $primaryKeyPath,
		string      $primaryKeyValue,
		?string     $listNode = NULL,
		int         $maxItems = 100,
	): Record {
		if (!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка опроса'));
		}

		if ($primaryKeyPath === '') {
			throw new RuntimeException(__('Не задан путь первичного ключа'));
		}

		// Пустая строка = карточка (один объект ответа), null = узел списка по умолчанию.
		if ($listNode === '') {
			return $this->fetchCardRecord($probe, $primaryKeyPath, $primaryKeyValue);
		}

		$parsed = $this->parseBody($probe->body, $probe->format, $probe->decoded);
		$node   = $listNode !== NULL ? $listNode : $this->defaultListNode($parsed);
		$prefix = $this->pathHead($primaryKeyPath);
		$seen   = [];

		foreach ($this->eachListItem($parsed, $node, $maxItems) as $item) {
			$fields = $this->flatten($item);
			$lookup = $prefix !== '' && str_starts_with($primaryKeyPath, $prefix . '.')
				? substr($primaryKeyPath, strlen($prefix) + 1)
				: $primaryKeyPath;
			$key    = trim($fields[$lookup] ?? '');

			if ($key === '' || isset($seen[$key])) {
				continue;
			}

			$seen[$key] = TRUE;

			if ($key !== $primaryKeyValue) {
				continue;
			}

			if ($prefix !== '') {
				$fields = $this->prefixFlat($fields, $prefix);
			}

			return new Record($key, $fields);
		}

		throw new RuntimeException(__('Запись с ключом «{key}» не найдена', ['{key}' => $primaryKeyValue]));
	}

	/**
	 * Карточка: корень ответа + префикс пути ключа (single / kp / …).
	 *
	 * @param   ProbeResult  $probe            Результат пробного опроса.
	 * @param   string       $primaryKeyPath   Путь к первичному ключу.
	 * @param   string       $primaryKeyValue  Значение первичного ключа.
	 *
	 * @return Record Значение типа Record.
	 */
	private function fetchCardRecord(ProbeResult $probe, string $primaryKeyPath, string $primaryKeyValue): Record {
		$root = $this->cardRoot($probe);

		if ($root === NULL) {
			throw new RuntimeException(__('Запись с ключом «{key}» не найдена', ['{key}' => $primaryKeyValue]));
		}

		$fields = $this->flatten($root);
		$prefix = $this->pathHead($primaryKeyPath);

		if ($prefix !== '') {
			$fields = $this->prefixFlat($fields, $prefix);
		}

		return new Record($primaryKeyValue, $fields);
	}

	/**
	 * Возвращает первый сегмент пути.
	 *
	 * @param   string  $path  Путь в данных или файловой системе.
	 *
	 * @return string Строковый результат.
	 */
	private function pathHead(string $path): string {
		$dot = strpos($path, '.');

		return $dot === FALSE ? '' : substr($path, 0, $dot);
	}

	/**
	 * Разбирает сырое тело ответа (JSON/XML/…).
	 *
	 * @param   string  $body  Тело запроса или ответа.
	 * @param   string  $format  Формат тела.
	 * @param   ?array  $decoded  Уже разобранный JSON.
	 *
	 * @return array
	 */
	private function parseBody(string $body, string $format, ?array $decoded = NULL): array {
		return match ($format) {
			'json'  => $this->parseJson($body, $decoded),
			default => $this->parseXml($body),
		};
	}

	/**
	 * Разбирает JSON-тело.
	 *
	 * @param   string  $body  Тело запроса или ответа.
	 * @param   ?array  $decoded  Уже разобранный JSON.
	 *
	 * @return array
	 */
	private function parseJson(string $body, ?array $decoded = NULL): array {
		if ($decoded === NULL) {
			$decoded = json_decode($body, TRUE);
		}

		if (!is_array($decoded)) {
			throw new RuntimeException(__('Некорректный JSON'));
		}

		return ['__format' => 'json', '__root' => $decoded];
	}

	/** Предел глубины XML при разборе в массив. */
	private const int MAX_XML_DEPTH = 32;

	/** Предел числа узлов XML при разборе (защита памяти/стека). */
	private const int MAX_XML_NODES = 5000;

	/**
	 * Разбирает XML-тело ответа в массив без сетевых сущностей.
	 *
	 * @param   string  $body  Тело ответа или запроса.
	 *
	 * @return array Массив результата.
	 */
	private function parseXml(string $body): array {
		$prev  = libxml_use_internal_errors(TRUE);
		$flags = LIBXML_NOCDATA|LIBXML_NONET;
		$xml   = simplexml_load_string($body, SimpleXMLElement::class, $flags);

		if ($xml === FALSE) {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
			throw new RuntimeException(__('Некорректный XML'));
		}

		libxml_use_internal_errors($prev);
		$nodes = 0;

		return ['__format' => 'xml', '__root' => $this->xmlToArray($xml, 0, $nodes)];
	}

	/**
	 * Преобразует XML-узел в ассоциативный массив.
	 *
	 * @param   SimpleXMLElement  $xml      Параметр метода.
	 * @param   int               $depth    Целое число.
	 * @param   int               $&$nodes  Целое число.
	 *
	 * @return mixed Значение типа mixed.
	 */
	private function xmlToArray(SimpleXMLElement $xml, int $depth = 0, int &$nodes = 0): mixed {
		if ($depth > self::MAX_XML_DEPTH || $nodes >= self::MAX_XML_NODES) {
			return [];
		}

		$nodes++;
		$children = $xml->children();
		$attrs    = [];

		foreach ($xml->attributes() as $name => $value) {
			$attrs['@' . $name] = (string) $value;
		}

		if (count($children) === 0) {
			$text = trim((string) $xml);

			if ($attrs === []) {
				return $text;
			}

			if ($text !== '') {
				$attrs['#text'] = $text;
			}

			return $attrs;
		}

		$result = $attrs;

		foreach ($children as $name => $child) {
			if ($nodes >= self::MAX_XML_NODES) {
				break;
			}

			$value = $this->xmlToArray($child, $depth + 1, $nodes);
			$key   = $name;

			if (isset($result[$key])) {
				if (!is_array($result[$key]) || !array_is_list($result[$key])) {
					$result[$key] = [$result[$key]];
				}
				$result[$key][] = $value;
			} else {
				$result[$key] = $value;
			}
		}

		return $result;
	}

	/**
	 * Кандидаты узла списка в ответе.
	 *
	 * @param   array  $parsed
	 *
	 * @return array
	 */
	private function detectListNodeCandidates(array $parsed): array {
		if (($parsed['__format'] ?? '') === 'json') {
			return $this->jsonListCandidates($parsed['__root'] ?? []);
		}

		$root       = is_array($parsed['__root'] ?? NULL) ? $parsed['__root'] : [];
		$candidates = [''];

		foreach (['item', 'entry', 'artist', 'release', 'recording', 'work', 'event', 'place'] as $name) {
			if ($this->hasListNode($root, $name)) {
				$candidates[] = $name;
			}
		}

		foreach ($this->scanArrayKeys($root) as $key) {
			$candidates[] = $key;
		}

		return $this->orderCandidates($candidates);
	}

	/**
	 * Кандидаты списков в JSON.
	 *
	 * @param   mixed  $root  Корень дерева.
	 *
	 * @return array
	 */
	private function jsonListCandidates(mixed $root): array {
		if (!is_array($root)) {
			return [''];
		}

		if (array_is_list($root)) {
			return [''];
		}

		$candidates = [''];

		foreach (['items', 'entries', 'data', 'results', 'channel', 'item', 'entry'] as $key) {
			if (isset($root[$key]) && is_array($root[$key])) {
				$candidates[] = $key;
			}
		}

		foreach ($this->scanArrayKeys($root) as $key) {
			$candidates[] = $key;
		}

		return $this->orderCandidates($candidates);
	}

	/**
	 * Обход ключей массива с ограничением глубины.
	 *
	 * @param   array  $root  Корень дерева.
	 * @param   int    $depth  Глубина вложенности.
	 *
	 * @return array
	 */
	private function scanArrayKeys(array $root, int $depth = 0): array {
		if ($depth > 3) {
			return [];
		}

		$found = [];

		foreach ($root as $key => $value) {
			if (!is_string($key) || $key === '' || str_starts_with($key, '@') || $key === '#text') {
				continue;
			}

			if (is_array($value) && array_is_list($value) && $value !== [] && is_array($value[0] ?? NULL)) {
				$found[] = $key;
				continue;
			}

			if (is_array($value) && !array_is_list($value)) {
				foreach ($this->scanArrayKeys($value, $depth + 1) as $child) {
					$found[] = $key . '.' . $child;
				}
			}
		}

		return $found;
	}

	/**
	 * Узел списка по умолчанию для ответа.
	 *
	 * @param   array  $parsed
	 *
	 * @return string
	 */
	private function defaultListNode(array $parsed): string {
		$candidates = $this->detectListNodeCandidates($parsed);

		foreach ($candidates as $c) {
			if ($c !== '') {
				return $c;
			}
		}

		return $candidates[0] ?? '';
	}

	/**
	 * Извлекает элементы списка из разобранного тела.
	 *
	 * @param   array   $parsed
	 * @param   string  $listNode
	 * @param   int     $maxItems
	 *
	 * @return array
	 */
	private function extractItems(array $parsed, string $listNode, int $maxItems): array {
		return iterator_to_array($this->eachListItem($parsed, $listNode, $maxItems), FALSE);
	}

	/**
	 * Элементы списка по одному (ранний выход у вызывающего — без полного массива).
	 *
	 * @param   array<string, mixed>  $parsed
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	private function eachListItem(array $parsed, string $listNode, int $maxItems): \Generator {
		$maxItems = max(1, min(1000, $maxItems));
		$n        = 0;

		if (($parsed['__format'] ?? '') === 'json') {
			foreach ($this->eachJsonItem($parsed['__root'] ?? [], $listNode) as $item) {
				yield $item;
				$n++;

				if ($n >= $maxItems) {
					return;
				}
			}

			return;
		}

		$root = is_array($parsed['__root'] ?? NULL) ? $parsed['__root'] : [];

		if ($listNode === '') {
			yield $root;

			return;
		}

		foreach ($this->resolveListNode($root, $listNode) as $item) {
			if (!is_array($item)) {
				continue;
			}

			yield $item;
			$n++;

			if ($n >= $maxItems) {
				return;
			}
		}
	}

	/**
	 * Извлекает элементы из JSON.
	 *
	 * @param   mixed   $root  Корень дерева.
	 * @param   string  $listNode
	 * @param   int     $maxItems
	 *
	 * @return array
	 */
	private function extractJsonItems(mixed $root, string $listNode, int $maxItems): array {
		$out = [];
		$n   = 0;

		foreach ($this->eachJsonItem($root, $listNode) as $item) {
			$out[] = $item;
			$n++;

			if ($n >= $maxItems) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Обходит элементы JSON-списка.
	 *
	 * @param   mixed   $root  Корень дерева.
	 * @param   string  $listNode
	 *
	 * @return \Generator
	 */
	private function eachJsonItem(mixed $root, string $listNode): \Generator {
		if (!is_array($root)) {
			return;
		}

		if ($listNode === '') {
			if (array_is_list($root)) {
				foreach ($root as $row) {
					if (is_array($row)) {
						yield $row;
					}
				}

				return;
			}

			yield $root;

			return;
		}

		$target = $this->resolvePath($root, $listNode);

		if (is_array($target)) {
			foreach ($this->recordsFromNode($target, $listNode) as $row) {
				if (is_array($row)) {
					yield $row;
				}
			}

			return;
		}

		if (array_is_list($root)) {
			foreach ($root as $row) {
				if (is_array($row)) {
					yield $row;
				}
			}
		}
	}

	/**
	 * Значение по пути в дереве.
	 *
	 * @param   array   $root  Корень дерева.
	 * @param   string  $path  Путь в дереве ответа.
	 *
	 * @return mixed
	 */
	private function resolvePath(array $root, string $path): mixed {
		if ($path === '') {
			return $root;
		}

		if (isset($root[$path])) {
			return $root[$path];
		}

		$cur = $root;

		foreach (explode('.', $path) as $seg) {
			if (!is_array($cur) || !array_key_exists($seg, $cur)) {
				return NULL;
			}

			$cur = $cur[$seg];
		}

		return $cur;
	}

	/**
	 * Задан ли узел списка в схеме.
	 *
	 * @param   array   $root  Корень дерева.
	 * @param   string  $node  Узел Twig или дерева.
	 *
	 * @return bool
	 */
	private function hasListNode(array $root, string $node): bool {
		if (isset($root[$node])) {
			return TRUE;
		}

		if (isset($root['channel']) && is_array($root['channel']) && isset($root['channel'][$node])) {
			return TRUE;
		}

		if (isset($root['feed']) && is_array($root['feed']) && isset($root['feed'][$node])) {
			return TRUE;
		}

		if (isset($root['metadata']) && is_array($root['metadata']) && isset($root['metadata'][$node])) {
			return TRUE;
		}

		return FALSE;
	}

	/**
	 * Итоговый путь узла списка.
	 *
	 * @param   array   $root  Корень дерева.
	 * @param   string  $node  Узел Twig или дерева.
	 *
	 * @return array
	 */
	private function resolveListNode(array $root, string $node): array {
		if (str_contains($node, '.')) {
			$resolved = $this->resolvePath($root, $node);

			if (is_array($resolved)) {
				return $this->recordsFromNode($resolved, $node);
			}
		}

		$bases = [$root];

		foreach (['channel', 'feed', 'rss', 'metadata'] as $wrap) {
			if (isset($root[$wrap]) && is_array($root[$wrap])) {
				$bases[] = $root[$wrap];
			}
		}

		foreach ($bases as $base) {
			if (!isset($base[$node])) {
				continue;
			}

			$list = $base[$node];

			if (is_array($list)) {
				return $this->recordsFromNode($list, $node);
			}
		}

		return [];
	}

	/**
	 * Список карточек как есть. Папка без своих текстовых полей раскрывается в дочерний набор.
	 *
	 * @param   array<mixed>  $node
	 *
	 * @return list<array<string, mixed>>
	 */
	private function recordsFromNode(array $node, string $nodeName): array {
		if (array_is_list($node)) {
			return array_values(array_filter($node, 'is_array'));
		}

		if (!$this->isListFolder($node)) {
			return [$node];
		}

		$sets = $this->cardSets($node);

		if ($sets === []) {
			return [];
		}

		if (count($sets) === 1) {
			$name = (string) array_key_first($sets);

			return $this->prefixedCards($name, $sets[$name]);
		}

		$name = $this->folderRecordName($nodeName);

		return $this->prefixedCards($name, $sets[$name] ?? []);
	}

	/**
	 * Карточка остаётся записью, а путь поля сохраняет имя набора: artist.@id, не @id.
	 *
	 * @param   list<array<string, mixed>>  $cards
	 *
	 * @return list<array<string, mixed>>
	 */
	private function prefixedCards(string $name, array $cards): array {
		$out = [];

		foreach ($cards as $card) {
			if (!is_array($card)) {
				continue;
			}

			$out[] = [$name => $card];
		}

		return $out;
	}

	/**
	 * Узел — папка списка без собственного значения.
	 *
	 * @param   array  $node  Узел Twig или дерева.
	 *
	 * @return bool
	 */
	private function isListFolder(array $node): bool {
		foreach ($node as $key => $value) {
			if (!is_string($key) || $key === '' || str_starts_with($key, '@') || $key === '#text') {
				continue;
			}

			if (!is_array($value)) {
				return FALSE;
			}
		}

		return TRUE;
	}

	/**
	 * Наборы полей карточки из ответа.
	 *
	 * @param   array  $node  Узел Twig или дерева.
	 *
	 * @return array
	 */
	private function cardSets(array $node): array {
		$sets = [];

		foreach ($node as $key => $value) {
			if (!is_string($key) || $key === '' || str_starts_with($key, '@') || $key === '#text' || !is_array($value)) {
				continue;
			}

			if (array_is_list($value)) {
				if ($this->isScalarList($value)) {
					continue;
				}

				$cards = array_values(array_filter($value, 'is_array'));

				if ($cards !== []) {
					$sets[$key] = $cards;
				}

				continue;
			}

			$sets[$key] = [$value];
		}

		return $sets;
	}

	/**
	 * Строит имя записи каталога из сегмента пути.
	 *
	 * @param   string  $node  Узел XML или DOM.
	 *
	 * @return string Строковый результат.
	 */
	private function folderRecordName(string $node): string {
		$base = $node;

		if (str_contains($node, '.')) {
			$parts = explode('.', $node);
			$base  = (string) end($parts);
		}

		if (str_ends_with($base, '-list')) {
			return substr($base, 0, -5);
		}

		return $base;
	}

	/**
	 * Плоские leaf-path → sample. Объекты не схлопываются в JSON-строку.
	 *
	 * @param   array<string, mixed>  $data
	 *
	 * @return array<string, string>
	 */
	private function flatten(array $data, string $prefix = ''): array {
		$out = [];

		foreach ($this->flattenRich($data, $prefix, $prefix) as $path => $row) {
			$out[$path] = $row['sample'];
		}

		return $out;
	}

	/**
	 * Короткий путь и исходный путь первой записи (индекс 0 на месте списка).
	 *
	 * @param   array<string, mixed>  $data
	 *
	 * @return array<string, array{sample:string,source:string}>
	 */
	private function flattenRich(array $data, string $prefix = '', string $sourcePrefix = '', int $depth = 0, int &$nodes = 0): array {
		$out = [];

		if ($depth > self::MAX_XML_DEPTH || $nodes >= self::MAX_XML_NODES) {
			return $out;
		}

		foreach ($data as $key => $value) {
			if ($nodes >= self::MAX_XML_NODES) {
				break;
			}

			if (is_int($key) || (is_string($key) && ctype_digit($key))) {
				continue;
			}

			$key = (string) $key;

			if ($key === '') {
				continue;
			}

			$nodes++;
			$path   = $prefix === '' ? $key : $prefix . '.' . $key;
			$source = $sourcePrefix === '' ? $key : $sourcePrefix . '.' . $key;

			if (!is_array($value)) {
				$out[$path] = [
					'sample' => is_scalar($value) ? trim((string) $value) : '',
					'source' => $source,
				];
				continue;
			}

			if ($value === []) {
				$out[$path] = ['sample' => '', 'source' => $source];
				continue;
			}

			if (array_is_list($value)) {
				if ($this->isScalarList($value)) {
					$out[$path] = [
						'sample' => implode(', ',
							array_map(
								static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
								$value,
							)),
						'source' => $source,
					];
					continue;
				}

				$out[$path] = ['sample' => '', 'source' => $source];
				$first      = TRUE;

				foreach ($value as $item) {
					if (!is_array($item)) {
						continue;
					}

					if ($first) {
						foreach ($this->flattenRich($item, $path, $source . '.0', $depth + 1, $nodes) as $leaf => $row) {
							if (!isset($out[$leaf])) {
								$out[$leaf] = $row;
							}
						}

						$first = FALSE;
						continue;
					}

					foreach ($this->flatten($item, $path) as $leaf => $text) {
						$text = trim($text);

						if ($text === '' || !isset($out[$leaf])) {
							continue;
						}

						if ($out[$leaf]['sample'] === '') {
							$out[$leaf]['sample'] = $text;
							continue;
						}

						if (is_numeric($out[$leaf]['sample']) && is_numeric($text)) {
							continue;
						}

						$parts = array_map(trim(...), explode(', ', $out[$leaf]['sample']));

						if (!in_array($text, $parts, TRUE)) {
							$out[$leaf]['sample'] .= ', ' . $text;
						}
					}
				}

				continue;
			}

			$out[$path] = ['sample' => '', 'source' => $source];
			$out        += $this->flattenRich($value, $path, $source, $depth + 1, $nodes);
		}

		return $out;
	}

	/**
	 * Карты листьев по префиксам схем.
	 *
	 * @param   array   $maps
	 * @param   array   $sources
	 * @param   string  $head
	 *
	 * @return array
	 */
	private function prefixLeafMaps(array $maps, array $sources, string $head): array {
		$prefixedMaps = [];

		foreach ($maps as $map) {
			$next = [];

			foreach ($map as $path => $sample) {
				$next[$head . '.' . $path] = $sample;
			}

			$prefixedMaps[] = $next;
		}

		$prefixedSources = [];

		foreach ($sources as $path => $source) {
			$prefixedSources[$head . '.' . $path] = $source;
		}

		return [$prefixedMaps, $prefixedSources];
	}

	/**
	 * Упорядочивает кандидатов пути списка: непустые сначала, корень в конце.
	 *
	 * @param   array  $candidates  Массив параметров.
	 *
	 * @return array Массив результата.
	 */

	private function orderCandidates(array $candidates): array {
		$candidates = array_values(array_unique($candidates));
		$nonEmpty   = array_values(array_filter($candidates, static fn (string $c): bool => $c !== ''));
		$hasRoot    = in_array('', $candidates, TRUE);

		return $hasRoot ? array_merge($nonEmpty, ['']) : $nonEmpty;
	}

	/**
	 * Проверяет, что список состоит только из скаляров.
	 *
	 * @param   array  $list  Список значений.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	private function isScalarList(array $list): bool {
		foreach ($list as $item) {
			if (is_array($item)) {
				return FALSE;
			}
		}

		return TRUE;
	}

}
