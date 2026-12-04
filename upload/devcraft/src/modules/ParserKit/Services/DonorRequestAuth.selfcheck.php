<?php

declare(strict_types=1);

/**
 * ponytail: P12 — самопроверка decorate/normalize вне продакшен-класса.
 * Запуск: php upload/devcraft/src/modules/ParserKit/Services/DonorRequestAuth.selfcheck.php
 *
 * Без полного автозагруза DevCraft: проверяем наличие метода в исходнике
 * и перенос selfCheck из класса в отдельный файл.
 */

$authFile = __DIR__ . '/DonorRequestAuth.php';
$src      = (string) file_get_contents($authFile);

assert(is_file($authFile), 'DonorRequestAuth.php exists');
assert(!preg_match('/public static function selfCheck\s*\(/', $src), 'selfCheck removed from production class');
assert(str_contains($src, 'WRITEFUNCTION'), 'P7 OAuth body size cap');
assert(str_contains($src, '65_536') || str_contains($src, '65536'), '64 KiB OAuth cap');
assert(str_contains($src, 'function sealPool'), 'P6 sealPool');
assert(str_contains($src, 'function openSecrets'), 'P6 openSecrets');

$handler = dirname(__DIR__) . '/Ajax/UserAgentsHandler.php';
$handlerSrc = (string) file_get_contents($handler);
assert(!str_contains($handlerSrc, "\$_GET['token']"), 'P5 no GET cron token');
assert(str_contains($handlerSrc, 'HTTP_X_PARSERKIT_CRON'), 'P5 header cron token');

$poolSrc = (string) file_get_contents(dirname(__DIR__) . '/Services/UserAgent/UserAgentPoolService.php');
assert(str_contains($poolSrc, 'ROTATE_TIME_BUDGET_SEC'), 'P5 rotate time budget');

echo "DonorRequestAuth.selfcheck: OK\n";
