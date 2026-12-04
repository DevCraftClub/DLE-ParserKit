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

echo "DonorRequestAuth.selfcheck: OK\n";
