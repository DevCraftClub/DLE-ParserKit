<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\ProxyRepository;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;

/**
 * Запись пула прокси (`{prefix}_parserkit_proxies`).
 */
#[Entity(role: 'parserkit_proxy', repository: ProxyRepository::class, table: 'parserkit_proxies')]
class Proxy extends AbstractEntity {

	#[Column(type: 'string(255)')]
	public string $host = '';

	#[Column(type: 'integer')]
	public int $port = 0;

	/** http|https|socks4|socks5|socks4a */
	#[Column(type: 'string(16)', default: 'http')]
	public string $type = 'http';

	#[Column(type: 'string(150)', nullable: TRUE)]
	public ?string $username = NULL;

	#[Column(type: 'string(255)', nullable: TRUE)]
	public ?string $password = NULL;

	#[Column(type: 'boolean', default: TRUE)]
	public bool $active = TRUE;

	public function __construct() {
		$this->createdAt = new DateTimeImmutable();
	}

	/**
	 * Нормализует тип прокси.
	 */
	public static function normalizeType(mixed $raw): string {
		$type = strtolower(trim((string) $raw));

		return in_array($type, DonorRequestContext::PROXY_TYPES, TRUE) ? $type : 'http';
	}

	/**
	 * Краткая подпись для списков.
	 */
	public function label(): string {
		$auth = $this->username !== NULL && $this->username !== '' ? $this->username . '@' : '';

		return sprintf('%s://%s%s:%d', $this->type, $auth, $this->host, $this->port);
	}

	/**
	 * @return array{
	 *     id:int,
	 *     host:string,
	 *     port:int,
	 *     type:string,
	 *     username:?string,
	 *     password:?string,
	 *     active:bool,
	 *     label:string,
	 *     created_at:string
	 * }
	 */
	public function toListRow(): array {
		return [
			'id'         => $this->id(),
			'host'       => $this->host,
			'port'       => $this->port,
			'type'       => $this->type,
			'username'   => $this->username,
			'password'   => $this->password,
			'active'     => $this->active,
			'label'      => $this->label(),
			'created_at' => $this->createdAt?->format('Y-m-d H:i:s') ?? '',
		];
	}

	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'       => $this->id(),
			'host'     => $this->host,
			'port'     => $this->port,
			'type'     => $this->type,
			'username' => $this->username,
			'password' => $this->password,
			'active'   => $this->active,
			default    => parent::getColumnVal($name),
		};
	}

}
