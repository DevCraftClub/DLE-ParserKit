<?php

declare(strict_types=1);

/**
 * Файл настроек: без ключей, замена ключ не трогает, свободное имя.
 *   php tests/t_config_exchange_assert.php
 */

$root = dirname(__DIR__);
$stand = '/home/maxim/Dev/PHP/dle210.test/src/devcraft';
$autoload = is_file($stand . '/vendor/autoload.php')
	? $stand . '/vendor/autoload.php'
	: $root . '/upload/devcraft/vendor/autoload.php';

if(is_file($autoload)) {
	require_once $autoload;
}

$src = is_file($stand . '/src/modules/ParserKit/Services/ConfigExchange.php')
	? $stand . '/src/modules/ParserKit/'
	: $root . '/upload/devcraft/src/modules/ParserKit/';

if(!function_exists('__')) {
	function __(string $text): string {
		return $text;
	}
}

spl_autoload_register(static function(string $class) use ($src): void {
	$prefix = 'DevCraft\\Modules\\ParserKit\\';

	if(!str_starts_with($class, $prefix)) {
		return;
	}

	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = $src . $rel . '.php';

	if(is_file($file)) {
		require_once $file;
	}
});

use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Services\ConfigExchange;

$exchange = new ConfigExchange();
$donor = new Donor();
$donor->name = 'Кино';
$donor->url = 'https://example.test/list';
$donor->setAuth([
	'type'         => 'header',
	'header_name'  => 'X-API-KEY',
	'header_value' => 'secret-key',
]);

$file = $exchange->donorFile($donor);
assert($file['kind'] === ConfigExchange::KIND_DONOR);
assert($file['auth']['header_name'] === 'X-API-KEY');
assert($file['auth']['header_value'] === '');

$incoming = $file;
$incoming['auth']['header_value'] = 'from-file';
$incoming['name'] = 'Кино 2';
$exchange->fillDonor($donor, $incoming, true);
assert($donor->name === 'Кино 2');
assert($donor->getAuth()['header_value'] === 'secret-key');

$fresh = new Donor();
$exchange->fillDonor($fresh, $incoming, false);
assert($fresh->getAuth()['header_value'] === '');

$taken = ['Кино' => true];
$free = $exchange->freeName('Кино', static fn(string $name): bool => isset($taken[$name]));
assert($free === 'Кино (2)');

assert($exchange->read($file)['kind'] === ConfigExchange::KIND_DONOR);

echo "OK t_config_exchange_assert\n";
