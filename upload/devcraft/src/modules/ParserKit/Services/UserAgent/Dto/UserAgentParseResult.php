<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\UserAgent\Dto;

/**
 * Результат локального разбора User-Agent.
 */
final class UserAgentParseResult {

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(
		public readonly string $raw,
		public readonly bool $valid,
		public readonly string $browser = '',
		public readonly string $browser_version = '',
		public readonly string $os = '',
		public readonly string $os_version = '',
		public readonly string $device = '',
		public readonly string $device_type = '',
		public readonly string $invalid_reason = '',
	) {
	}

	/**
	 * @return array{
	 *     raw:string,valid:bool,browser:string,browser_version:string,
	 *     os:string,os_version:string,device:string,device_type:string,invalid_reason:string
	 * }
	 */
	public function toArray(): array {
		return [
			'raw'             => $this->raw,
			'valid'           => $this->valid,
			'browser'         => $this->browser,
			'browser_version' => $this->browser_version,
			'os'              => $this->os,
			'os_version'      => $this->os_version,
			'device'          => $this->device,
			'device_type'     => $this->device_type,
			'invalid_reason'  => $this->invalid_reason,
		];
	}

}
