<?php

declare(strict_types=1);

/**
 * Проверка RequestSchemaLegacyCopy::splitBase — одинаковые URL не должны давать хвост пути.
 * Без composer: подключаем только файл класса (splitBase не тянет Application).
 */

require_once dirname(__DIR__) . '/upload/devcraft/src/modules/ParserKit/Services/RequestSchemaLegacyCopy.php';

use DevCraft\Modules\ParserKit\Services\RequestSchemaLegacyCopy;

$fail = 0;

function ok(string $label, bool $cond, string $detail = ''): void {
	global $fail;
	if($cond) {
		echo 'PASS ' . $label . ($detail !== ''? " ($detail)" : '') . PHP_EOL;
	} else {
		echo 'FAIL ' . $label . ($detail !== ''? " ($detail)" : '') . PHP_EOL;
		$fail++;
	}
}

$same = RequestSchemaLegacyCopy::splitBase(
	'https://api.myshows.me/v2/rpc/',
	'https://api.myshows.me/v2/rpc/',
);
ok('same_base', $same['base'] === 'https://api.myshows.me/v2/rpc/', $same['base']);
ok('same_query_empty', $same['query'] === '', $same['query']);
ok('same_single_empty', $same['single'] === '', (string) $same['single']);

$emptyRecord = RequestSchemaLegacyCopy::splitBase('https://example.com/feed', '');
ok('empty_single_null', $emptyRecord['single'] === NULL);
ok('empty_query', $emptyRecord['query'] === '');

$split = RequestSchemaLegacyCopy::splitBase(
	'https://api.example.com/v1/list',
	'https://api.example.com/v1/item/{key}',
);
ok('diff_base', $split['base'] === 'https://api.example.com/v1', $split['base']);
ok('diff_query', $split['query'] === 'list', $split['query']);
ok('diff_single', $split['single'] === 'item/{search}', (string) $split['single']);

exit($fail > 0? 1 : 0);
