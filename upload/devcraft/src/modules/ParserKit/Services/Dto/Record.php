<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Dto;

/**
 * Запись донора (элемент списка или полная карточка).
 */
final class Record {

	/**
	 * @param   array<string, string>  $fields
	 */
	public function __construct(
		public readonly string $key,
		public readonly array $fields,
	) {}

	/**
	 * @return array{key:string,fields:array<string,string>,title?:string}
	 */
	public function toListArray(): array {
		$row = [
			'key'    => $this->key,
			'fields' => $this->fields,
		];

		foreach(['title', 'name'] as $titlePath) {
			if(isset($this->fields[$titlePath]) && $this->fields[$titlePath] !== '') {
				$row['title'] = $this->fields[$titlePath];
				break;
			}
		}

		$preview = [];

		foreach(array_slice($this->fields, 0, 3, true) as $path => $value) {
			if($value !== '') {
				$preview[] = $path . ': ' . mb_substr($value, 0, 80);
			}
		}

		if($preview !== []) {
			$row['fields_preview'] = implode(' · ', $preview);
		}

		return $row;
	}

	/**
	 * @return array{key:string,fields:array<string,string>}
	 */
	public function toArray(): array {
		return [
			'key'    => $this->key,
			'fields' => $this->fields,
		];
	}

}
