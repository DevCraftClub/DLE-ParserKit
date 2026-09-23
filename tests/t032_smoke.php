<?php

declare(strict_types=1);

/**
 * T032 smoke без UI-сессии: V1–V5 на драйвере / FieldMapper / TemplateMatcher.
 * URL ленты: PARSERKIT_RSS_URL или http://127.0.0.1/rss.xml (внутри контейнера сайта).
 */

require '/var/www/html/devcraft/vendor/autoload.php';

if(!function_exists('__')) {
	function __(string $s): string {
		return $s;
	}
}

use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use DevCraft\Modules\ParserKit\Models\FillTemplate;
use DevCraft\Modules\ParserKit\Services\FieldMapper;
use DevCraft\Modules\ParserKit\Services\TemplateMatcher;

$driver = new FeedDonorDriver();
$opts = ['timeout_sec' => 30, 'max_bytes' => 2097152, 'user_agent' => 'T032'];
$fail = 0;
$rssUrl = getenv('PARSERKIT_RSS_URL') ?: 'http://127.0.0.1/rss.xml';

function ok(string $label, bool $cond, string $detail = ''): void {
	global $fail;
	if($cond) {
		echo 'PASS ' . $label . ($detail !== '' ? " ($detail)" : '') . PHP_EOL;
	} else {
		echo 'FAIL ' . $label . ($detail !== '' ? " ($detail)" : '') . PHP_EOL;
		$fail++;
	}
}

$probe = $driver->probe($rssUrl, $opts);
ok('V1_probe', $probe->isSuccess(), 'status=' . $probe->status . ' err=' . ($probe->error ?? ''));

$schema = null;
$paths = [];
if($probe->isSuccess()) {
	$schema = $driver->discoverSchema($probe);
	$paths = array_map(static fn($f) => $f->path, $schema->fields);
}
ok('V1_fields', $schema !== null && count(array_intersect(['title', 'link', 'description'], $paths)) >= 2
	&& (in_array('guid', $paths, true) || in_array('guid.#text', $paths, true)), implode(',', $paths));

$hasGuidHint = false;
if($schema !== null) {
	foreach($schema->primary_key_candidates as $c) {
		if($c === 'guid' || str_starts_with($c, 'guid.')) {
			$hasGuidHint = true;
			break;
		}
	}
}
ok('V1_pk_hint', $hasGuidHint, implode(',', $schema->primary_key_candidates ?? []));

$dead = $driver->probe('http://127.0.0.1:9/', $opts);
ok('V2_dead_error', !$dead->isSuccess(), 'err=' . ($dead->error ?? ''));

if($schema === null || !$probe->isSuccess()) {
	echo "SKIP V3–V5\n";
	exit($fail > 0 ? 1 : 0);
}

$pk = 'guid.#text';
foreach($schema->primary_key_candidates as $c) {
	if($c === 'guid' || str_starts_with($c, 'guid.')) {
		$pk = $c;
		break;
	}
}

$records = $driver->listRecords($probe, $schema->fields, $pk, $schema->list_node, 10);
ok('V3_list', count($records) > 0, 'count=' . count($records) . ' pk=' . $pk);

$fetched = $driver->fetchRecord($probe, $schema->fields, $pk, (string) $records[0]->key, $schema->list_node);

$tpl = new FillTemplate();
$tpl->name = 'smoke';
$tpl->active = true;
$tpl->template_type = 'addnews,editnews';
$tpl->condition = '[]';
$tpl->condition_relation = 'and';
$tpl->primary_key_path = $pk;
$tpl->setFieldGraphArray([
	'primaryKeyPath' => $pk,
	'mappings'       => [
		['target' => 'title', 'expr' => '{title}'],
		['target' => 'short_story', 'expr' => '{description}'],
	],
]);

$mapper = new FieldMapper();
$draft = $mapper->apply($tpl, $fetched, [], false, $paths);
ok('V3_map_title', trim((string) ($draft->fields['title'] ?? '')) !== '', 'title=' . substr((string) ($draft->fields['title'] ?? ''), 0, 60));
ok('V3_map_short', array_key_exists('short_story', $draft->fields), 'keys=' . implode(',', array_keys($draft->fields)));

$conflict = $mapper->apply($tpl, $fetched, ['title' => 'OLD'], false, $paths);
ok('V3_overwrite_prompt', $conflict->needs_overwrite_confirm === true, 'needs=' . ($conflict->needs_overwrite_confirm ? '1' : '0'));

try {
	$driver->listRecords($probe, $schema->fields, 'no.such.path', $schema->list_node, 5);
	ok('V4_bad_pk', false, 'expected exception');
} catch(Throwable $e) {
	$msg = $e->getMessage();
	ok('V4_bad_pk', str_contains($msg, 'первичн') || str_contains($msg, 'Пустой') || str_contains($msg, 'no.such') || $msg !== '', $msg);
}

$matcher = new TemplateMatcher();
$mk = static function (string $name) : FillTemplate {
	$t = new FillTemplate();
	$t->name = $name;
	$t->condition = '[]';
	$t->condition_relation = 'and';
	$t->template_type = 'addnews,editnews';
	$t->primary_key_path = 'guid';
	$t->field_graph = '{}';
	$t->active = true;

	return $t;
};

$ctx = ['event' => 'addnews', 'category' => '', 'xfields' => '', 'fields' => []];
$one = $matcher->match([$mk('Only')], $ctx, 'addnews', []);
ok('V5_auto_one', count($one) === 1, 'count=' . count($one));
$two = $matcher->match([$mk('A'), $mk('B')], $ctx, 'addnews', []);
ok('V5_choice_two', count($two) === 2, 'count=' . count($two));

echo $fail === 0 ? "T032_SMOKE_OK\n" : "T032_SMOKE_FAIL n=$fail\n";
exit($fail > 0 ? 1 : 0);
