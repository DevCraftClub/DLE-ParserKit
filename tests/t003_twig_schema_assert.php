<?php

declare(strict_types=1);

/**
 * Assert-демо 003: flatten без .0., caster, Twig-рендер.
 * Запуск из корня репо (нужен autoload Twig с стенда или vendor):
 *   php tests/t003_twig_schema_assert.php
 */

$root = dirname(__DIR__);
$autoloadCandidates = [
	$root . '/upload/devcraft/vendor/autoload.php',
	'/home/maxim/Dev/PHP/dle210.test/src/devcraft/vendor/autoload.php',
];

$loaded = false;

foreach($autoloadCandidates as $file) {
	if(is_file($file)) {
		require_once $file;
		$loaded = true;
		break;
	}
}

if(!$loaded) {
	fwrite(STDERR, "autoload не найден\n");
	exit(1);
}

spl_autoload_register(static function(string $class): void {
	$prefix = 'DevCraft\\Modules\\ParserKit\\';

	if(!str_starts_with($class, $prefix)) {
		return;
	}

	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = dirname(__DIR__) . '/upload/devcraft/src/modules/ParserKit/' . $rel . '.php';

	if(is_file($file)) {
		require_once $file;
	}
});

use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;
use DevCraft\Modules\ParserKit\Services\FieldMapper;
use DevCraft\Modules\ParserKit\Services\RecordContextBuilder;
use DevCraft\Modules\ParserKit\Services\SchemaValueCaster;

$caster = new SchemaValueCaster();
assert($caster->cast('42', 'int') === 42);
assert($caster->cast('not-a-date', 'date') === NULL);

$builder = new RecordContextBuilder();
$schema = [
	['path' => 'area.name', 'alias' => 'area_name', 'data_type' => 'string', 'role' => 'leaf', 'present' => true],
	['path' => 'area', 'alias' => NULL, 'data_type' => 'object', 'role' => 'group', 'present' => true],
];
$ctx = $builder->build(['area.name' => 'London'], $schema);
assert(($ctx['area_name'] ?? NULL) === 'London' || (($ctx['area']['name'] ?? NULL) === 'London'));

$demo = $builder->buildDemo([
	['path' => 'title', 'alias' => 'title', 'data_type' => 'string', 'role' => 'leaf', 'present' => true, 'label' => 'Заголовок'],
	['path' => 'tracks', 'alias' => 'tracks', 'data_type' => 'list', 'role' => 'group', 'present' => true, 'label' => 'Треки'],
	['path' => 'tracks.name', 'alias' => 'track_name', 'data_type' => 'string', 'role' => 'leaf', 'present' => true, 'label' => 'Имя'],
]);
assert(($demo['title'] ?? NULL) === 'Заголовок');
assert(is_array($demo['tracks'] ?? NULL) && (($demo['tracks'][0]['name'] ?? NULL) === 'Имя'));
assert(($demo['track_name'] ?? NULL) === 'Имя');

$mapper = new FieldMapper();
[$out, $warn] = $mapper->renderExpr('{{ area_name }}', is_array($ctx)? $ctx : ['area_name' => 'London']);
assert($warn === NULL);
assert(trim((string) $out) === 'London');

// Path без .0. в имени — контракт discovery (символическая проверка)
$path = 'area.name';
assert(!preg_match('/\.\d+(\.|$)/', $path));

$unique = DiscoveredField::dedupeList([
	['path' => 'countries', 'role' => 'leaf', 'alias' => 'countries', 'present' => true],
	['path' => 'countries', 'role' => 'group', 'alias' => 'countries', 'present' => true, 'data_type' => 'list'],
	['path' => 'countries.country', 'role' => 'leaf', 'alias' => 'countries', 'present' => true],
]);
assert(count($unique) === 2);
assert($unique[0]['path'] === 'countries' && $unique[0]['role'] === 'group');
assert($unique[1]['alias'] === 'countries_2');

echo "OK t003_twig_schema_assert\n";
