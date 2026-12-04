<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\UserAgentRepository;

/**
 * Запись пула User-Agent (`{prefix}_parserkit_user_agents`).
 */
#[Entity(role: 'parserkit_user_agent', repository: UserAgentRepository::class, table: 'parserkit_user_agents')]
class UserAgent extends AbstractEntity {

	/** @var list<string> */
	public const SOURCES = ['apininja', 'apilayer', 'local', 'custom'];

	#[Column(type: 'text')]
	public string $operating_system = '[]';

	#[Column(type: 'text')]
	public string $browser = '[]';

	#[Column(type: 'text')]
	public string $device = '[]';

	#[Column(type: 'text', nullable: true)]
	public ?string $additional_info = NULL;

	#[Column(type: 'string(32)')]
	public string $ua_source = 'custom';

	#[Column(type: 'boolean', default: false)]
	public bool $auto_renew = false;

	/**
	 * @return list<string>
	 */
	public function getOperatingSystems(): array {
		return $this->decodeList($this->operating_system);
	}

	/**
	 * @param   list<string>|array<int|string, mixed>  $values
	 */
	public function setOperatingSystems(array $values): void {
		$this->operating_system = $this->encodeList($values);
	}

	/**
	 * @return list<string>
	 */
	public function getBrowsers(): array {
		return $this->decodeList($this->browser);
	}

	/**
	 * @param   list<string>|array<int|string, mixed>  $values
	 */
	public function setBrowsers(array $values): void {
		$this->browser = $this->encodeList($values);
	}

	/**
	 * @return list<string>
	 */
	public function getDevices(): array {
		return $this->decodeList($this->device);
	}

	/**
	 * @param   list<string>|array<int|string, mixed>  $values
	 */
	public function setDevices(array $values): void {
		$this->device = $this->encodeList($values);
	}

	/**
	 * Собирает строку из всех полей сущности.
	 */
	public function generateUaString(): string {
		$parts = [];

		foreach([$this->getOperatingSystems(), $this->getBrowsers(), $this->getDevices()] as $list) {
			foreach($list as $item) {
				$item = trim((string) $item);

				if($item !== '') {
					$parts[] = $item;
				}
			}
		}

		$extra = trim((string) ($this->additional_info ?? ''));

		if($extra !== '') {
			$parts[] = $extra;
		}

		return implode(' ', $parts);
	}

	/**
	 * Значение колонки для списков и фильтров.
	 */
	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'                => $this->id(),
			'operating_system'  => $this->operating_system,
			'browser'           => $this->browser,
			'device'            => $this->device,
			'additional_info'   => $this->additional_info,
			'ua_source'         => $this->ua_source,
			'auto_renew'        => $this->auto_renew,
			default             => parent::getColumnVal($name),
		};
	}

	/**
	 * @return list<string>
	 */
	private function decodeList(string $json): array {
		if($json === '') {
			return [];
		}

		$decoded = json_decode($json, true);

		if(!is_array($decoded)) {
			return [];
		}

		$out = [];

		foreach($decoded as $item) {
			$item = trim((string) $item);

			if($item !== '') {
				$out[] = $item;
			}
		}

		return array_values(array_unique($out));
	}

	/**
	 * @param   array<int|string, mixed>  $values
	 */
	private function encodeList(array $values): string {
		$out = [];

		foreach($values as $item) {
			$item = trim((string) $item);

			if($item !== '') {
				$out[] = $item;
			}
		}

		return (string) json_encode(array_values(array_unique($out)), JSON_UNESCAPED_UNICODE);
	}

}
