<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Результат HTTP-опроса URL донора.
 */
final class ProbeResult {

	/**
	 * @param   array<string, mixed>|null  $decoded  уже разобранный JSON (без повторного json_decode)
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $format = 'unknown',
		public readonly string $body = '',
		public readonly ?string $error = NULL,
		public readonly int $elapsed_ms = 0,
		public readonly int $http_code = 0,
		public readonly ?array $decoded = NULL,
	) {}

	/**
	 * Публичный метод `isSuccess`.
	 */
	public function isSuccess(): bool {
		return $this->status === 'success';
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'status'     => $this->status,
			'format'     => $this->format,
			'body'       => $this->body,
			'error'      => $this->error,
			'elapsed_ms' => $this->elapsed_ms,
		];
	}

}
