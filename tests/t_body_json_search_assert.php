<?php

declare(strict_types=1);

/**
 * Проверка подстановки {search} в JSON-строках тела (кавычки и голый токен).
 */

if(!function_exists('__')) {
	function __(string $s): string {
		return $s;
	}
}

$root = dirname(__DIR__) . '/upload/devcraft/src/modules/ParserKit/Services';
require_once $root . '/DonorUrlBuilder.php';
require_once $root . '/DonorUserAgent.php';
require_once $root . '/DonorRequestBuilder.php';

use DevCraft\Modules\ParserKit\Services\DonorRequestBuilder;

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

$builder = new DonorRequestBuilder();
$method = (new ReflectionClass($builder))->getMethod('bodyJsonValue');
$method->setAccessible(true);

$quoted = $method->invoke($builder, '{"query":"{search}"}', 'Игра "престолов"');
ok('quoted_string', is_array($quoted) && ($quoted['query'] ?? NULL) === 'Игра "престолов"', json_encode($quoted, JSON_UNESCAPED_UNICODE));

$bare = $method->invoke($builder, '{"showId":{search},"withEpisodes":true}', '42');
ok('bare_number', is_array($bare) && ($bare['showId'] ?? NULL) === 42 && ($bare['withEpisodes'] ?? NULL) === true, json_encode($bare));

$bareText = $method->invoke($builder, '{"showId":{search}}', 'abc');
ok('bare_text', is_array($bareText) && ($bareText['showId'] ?? NULL) === 'abc');

try {
	$method->invoke($builder, '{"broken":', 'x');
	ok('invalid_throws', false);
} catch(RuntimeException) {
	ok('invalid_throws', true);
}

exit($fail > 0? 1 : 0);
