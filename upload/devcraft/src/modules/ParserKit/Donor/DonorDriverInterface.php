<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Donor;

use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;
use DevCraft\Modules\ParserKit\Services\Dto\Record;
use DevCraft\Modules\ParserKit\Services\Dto\SchemaSnapshot;

/**
 * Контракт драйвера разбора донора.
 */
interface DonorDriverInterface {

	/**
	 * Код драйвера (v1: feed).
	 */
	public function code(): string;

	/**
	 * Возвращает имя, заголовок и версию драйвера донора.
	 *
	 * @return array{name:string,title:string,version:string} Метаданные драйвера.
	 */
	public function meta(): array;

	/**
	 * HTTP-опрос URL (без записи в БД).
	 *
	 * @param   array<string, mixed>  $options
	 */
	public function probe(string $url, array $options): ProbeResult;

	/**
	 * Обнаружение схемы полей.
	 */
	public function discoverSchema(ProbeResult $probe, ?string $listNode = NULL): SchemaSnapshot;

	/**
	 * Список записей; пустой ключ у любой записи — исключение.
	 *
	 * @return list<Record>
	 */
	public function listRecords(
		ProbeResult $probe,
		array       $schemaFields,
		string      $primaryKeyPath,
		?string     $listNode = NULL,
		int         $maxItems = 100,
	): array;

	/**
	 * Полная запись по значению первичного ключа.
	 */
	public function fetchRecord(
		ProbeResult $probe,
		array       $schemaFields,
		string      $primaryKeyPath,
		string      $primaryKeyValue,
		?string     $listNode = NULL,
	): Record;

}
