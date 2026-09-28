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

	public function __construct(
		private readonly ProbeService $probeService = new ProbeService(),
		private readonly SchemaDiscoveryService $schemaDiscovery = new SchemaDiscoveryService(),
		private readonly PrimaryKeyHintService $primaryKeyHints = new PrimaryKeyHintService(),
	) {}

	public function code(): string {
		return 'feed';
	}

	public function meta(): array {
		return [
			'name'    => 'feed',
			'title'   => __('Лента RSS/Atom/XML/JSON'),
			'version' => '1.0',
		];
	}

	public function probe(string $url, array $options): ProbeResult {
		return $this->probeService->fetch($url, $options);
	}

	public function discoverSchema(ProbeResult $probe, ?string $listNode = NULL): SchemaSnapshot {
		if(!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка опроса'));
		}

		$parsed = $this->parseBody($probe->body, $probe->format);
		$candidates = $this->detectListNodeCandidates($parsed);
		$node = $listNode !== NULL && $listNode !== ''? $listNode : ($candidates[0] ?? 'item');
		$items = $this->extractItems($parsed, $node, 100);
		$maps = [];

		foreach($items as $item) {
			$maps[] = $this->flatten($item);
		}

		$fields = $this->schemaDiscovery->buildFields($maps);

		return new SchemaSnapshot(
			list_node              : $node,
			fields                 : $fields,
			list_node_candidates   : $candidates,
			primary_key_candidates : $this->primaryKeyHints->rank($fields),
		);
	}

	public function listRecords(
		ProbeResult $probe,
		array $schemaFields,
		string $primaryKeyPath,
		?string $listNode = NULL,
		int $maxItems = 100,
	): array {
		if(!$probe->isSuccess()) {
			throw new RuntimeException($probe->error ?? __('Ошибка опроса'));
		}

		if($primaryKeyPath === '') {
			throw new RuntimeException(__('Не задан путь первичного ключа'));
		}

		$parsed = $this->parseBody($probe->body, $probe->format);
		$node = $listNode !== NULL && $listNode !== ''? $listNode : $this->defaultListNode($parsed);
		$items = $this->extractItems($parsed, $node, $maxItems);
		$records = [];

		foreach($items as $item) {
			$fields = $this->flatten($item);
			$key = trim((string) ($fields[$primaryKeyPath] ?? ''));

			if($key === '') {
				throw new RuntimeException(
					__('Пустой первичный ключ у записи списка (поле «') . $primaryKeyPath . '»)',
				);
			}

			$records[] = new Record($key, $fields);
		}

		return $records;
	}

	public function fetchRecord(
		ProbeResult $probe,
		array $schemaFields,
		string $primaryKeyPath,
		string $primaryKeyValue,
		?string $listNode = NULL,
	): Record {
		foreach($this->listRecords($probe, $schemaFields, $primaryKeyPath, $listNode) as $record) {
			if($record->key === $primaryKeyValue) {
				return $record;
			}
		}

		throw new RuntimeException(__('Запись с ключом «') . $primaryKeyValue . __('» не найдена'));
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parseBody(string $body, string $format): array {
		return match ($format) {
			'json'  => $this->parseJson($body),
			default => $this->parseXml($body),
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parseJson(string $body): array {
		$decoded = json_decode($body, true);

		if(!is_array($decoded)) {
			throw new RuntimeException(__('Некорректный JSON'));
		}

		return ['__format' => 'json', '__root' => $decoded];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function parseXml(string $body): array {
		$prev = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NOCDATA);

		if($xml === false) {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
			throw new RuntimeException(__('Некорректный XML'));
		}

		libxml_use_internal_errors($prev);

		return ['__format' => 'xml', '__root' => $this->xmlToArray($xml)];
	}

	private function xmlToArray(SimpleXMLElement $xml): mixed {
		$children = $xml->children();
		$attrs = [];

		foreach($xml->attributes() as $name => $value) {
			$attrs['@' . $name] = (string) $value;
		}

		if(count($children) === 0) {
			$text = trim((string) $xml);

			if($attrs === []) {
				return $text;
			}

			if($text !== '') {
				$attrs['#text'] = $text;
			}

			return $attrs;
		}

		$result = $attrs;

		foreach($children as $name => $child) {
			$value = $this->xmlToArray($child);
			$key = (string) $name;

			if(isset($result[$key])) {
				if(!is_array($result[$key]) || !array_is_list($result[$key])) {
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
	 * @param   array<string, mixed>  $parsed
	 *
	 * @return list<string>
	 */
	private function detectListNodeCandidates(array $parsed): array {
		if(($parsed['__format'] ?? '') === 'json') {
			return $this->jsonListCandidates($parsed['__root'] ?? []);
		}

		$root = is_array($parsed['__root'] ?? NULL)? $parsed['__root'] : [];
		$candidates = [];

		foreach(['item', 'entry'] as $name) {
			if($this->hasListNode($root, $name)) {
				$candidates[] = $name;
			}
		}

		if($candidates === []) {
			$candidates[] = 'item';
		}

		return array_values(array_unique($candidates));
	}

	/**
	 * @return list<string>
	 */
	private function jsonListCandidates(mixed $root): array {
		if(!is_array($root)) {
			return ['items'];
		}

		if(array_is_list($root)) {
			return [''];
		}

		foreach(['items', 'entries', 'data', 'results', 'channel'] as $key) {
			if(isset($root[$key]) && is_array($root[$key])) {
				return [$key];
			}
		}

		return ['items'];
	}

	/**
	 * @param   array<string, mixed>  $parsed
	 */
	private function defaultListNode(array $parsed): string {
		$candidates = $this->detectListNodeCandidates($parsed);

		return $candidates[0] ?? 'item';
	}

	/**
	 * @param   array<string, mixed>  $parsed
	 *
	 * @return list<array<string, mixed>>
	 */
	private function extractItems(array $parsed, string $listNode, int $maxItems): array {
		$maxItems = max(1, min(1000, $maxItems));

		if(($parsed['__format'] ?? '') === 'json') {
			return $this->extractJsonItems($parsed['__root'] ?? [], $listNode, $maxItems);
		}

		$root = is_array($parsed['__root'] ?? NULL)? $parsed['__root'] : [];
		$items = $this->resolveListNode($root, $listNode);

		return array_slice($items, 0, $maxItems);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function extractJsonItems(mixed $root, string $listNode, int $maxItems): array {
		if(!is_array($root)) {
			return [];
		}

		if($listNode === '' && array_is_list($root)) {
			return array_slice(array_values(array_filter($root, 'is_array')), 0, $maxItems);
		}

		if(isset($root[$listNode]) && is_array($root[$listNode])) {
			$list = $root[$listNode];

			if(array_is_list($list)) {
				return array_slice(array_values(array_filter($list, 'is_array')), 0, $maxItems);
			}
		}

		if(array_is_list($root)) {
			return array_slice(array_values(array_filter($root, 'is_array')), 0, $maxItems);
		}

		return [];
	}

	/**
	 * @param   array<string, mixed>  $root
	 */
	private function hasListNode(array $root, string $node): bool {
		if(isset($root[$node])) {
			return true;
		}

		if(isset($root['channel']) && is_array($root['channel']) && isset($root['channel'][$node])) {
			return true;
		}

		if(isset($root['feed']) && is_array($root['feed']) && isset($root['feed'][$node])) {
			return true;
		}

		return false;
	}

	/**
	 * @param   array<string, mixed>  $root
	 *
	 * @return list<array<string, mixed>>
	 */
	private function resolveListNode(array $root, string $node): array {
		$bases = [$root];

		foreach(['channel', 'feed', 'rss'] as $wrap) {
			if(isset($root[$wrap]) && is_array($root[$wrap])) {
				$bases[] = $root[$wrap];
			}
		}

		foreach($bases as $base) {
			if(!isset($base[$node])) {
				continue;
			}

			$list = $base[$node];

			if(is_array($list) && array_is_list($list)) {
				return array_values(array_filter($list, 'is_array'));
			}

			if(is_array($list)) {
				return [$list];
			}
		}

		return [];
	}

	/**
	 * @param   array<string, mixed>  $data
	 *
	 * @return array<string, string>
	 */
	private function flatten(array $data, string $prefix = ''): array {
		$out = [];

		foreach($data as $key => $value) {
			if($key === '' || is_int($key)) {
				continue;
			}

			$path = $prefix === ''? (string) $key : $prefix . '.' . $key;

			if(is_array($value)) {
				if($value === []) {
					$out[$path] = '';
					continue;
				}

				if(array_is_list($value)) {
					$out[$path] = implode(', ', array_map(
						static fn(mixed $v): string => is_scalar($v)? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE),
						$value,
					));
					continue;
				}

				$out += $this->flatten($value, $path);
				continue;
			}

			$out[$path] = is_scalar($value)? trim((string) $value) : '';
		}

		return $out;
	}

}
