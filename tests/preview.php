<?php
// php tests/preview.php [/path/to/OpenCart/upload] — read-only checks against OpenCart 4.1.0.4.
declare(strict_types=1);

use Opencart\Admin\Model\Extension\OcnAdmin\Preview;
use Opencart\System\Engine\Registry;

$root = realpath($argv[1] ?? dirname(__DIR__, 3) . '/upload');

if (!$root || !is_file($root . '/system/engine/model.php')) {
	throw new RuntimeException('Pass the OpenCart upload directory as the first argument.');
}

define('DIR_APPLICATION', $root . '/admin/');
define('DIR_CATALOG', $root . '/catalog/');
define('DIR_EXTENSION', $root . '/extension/');
define('DIR_SYSTEM', $root . '/system/');

require DIR_SYSTEM . 'helper/general.php';
require DIR_SYSTEM . 'engine/model.php';
require DIR_SYSTEM . 'engine/registry.php';
require dirname(__DIR__) . '/ocn_admin.ocmod/admin/model/preview.php';

const HOME = 'catalog/view/template/common/home.twig';
const PRODUCT = 'catalog/view/template/product/product.twig';
const NEW_ID = 2147483647;

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new LogicException($message);
	}
}

function operation(string $find, string $add, string $position = 'replace', string $attrs = '', string $error = '', int $offset = 0): string {
	return '<operation error="' . $error . '"><search ' . $attrs . '><![CDATA[' . $find . ']]></search><add position="' . $position . '" offset="' . $offset . '"><![CDATA[' . $add . ']]></add></operation>';
}

function row(string $path, string $ops, int $id = NEW_ID): array {
	return ['modification_id' => $id, 'xml' => '<modification><name>Test</name><code>test</code><file path="' . $path . '">' . $ops . '</file></modification>'];
}

$preview = new Preview(new Registry());
$home = file_get_contents($root . '/' . HOME);
$original = str_replace("\r\n", "\n", $home);
$first = row(HOME, operation('common-home', 'home-first'), 0);
$second = row(HOME, operation('home-first', 'home-second'), 5);
$third = row(HOME, operation('home-second', 'home-third'));
$result = $preview->compile([$first, $second, $third], NEW_ID);
check($result['originals'][HOME] === $original, 'Original text');
check($result['files'][HOME] === str_replace('common-home', 'home-third', $original), 'Modification order');
check(count($result['operations']) === 1 && $result['operations'][0] === ['file' => HOME, 'matches' => 1, 'changes' => 1, 'line' => 2, 'status' => 'changed'], 'Candidate report');
check(!$preview->compile([$first, $second], -1)['operations'], 'Baseline');
check(!$preview->compile([], -1)['files'], 'Empty baseline');

$single = static fn(string $ops, string $path = HOME): array => $preview->compile([row($path, $ops)], NEW_ID);
$r = $single(operation('{{ header }}', 'AFTER', 'after') . operation('{{ footer }}', 'BEFORE', 'before'), HOME . '|' . PRODUCT);
foreach ([HOME, PRODUCT] as $path) {
	check(str_contains($r['files'][$path], "{{ header }}\nAFTER\n") && str_contains($r['files'][$path], "BEFORE\n{{ footer }}"), 'Insertion in ' . $path);
}

$r = $single(operation('div', 'X', 'replace', 'index="1"'));
check($r['operations'][0]['matches'] > 1 && $r['operations'][0]['changes'] === 1 && $r['operations'][0]['line'] === 3, 'Index');
$r = $single(operation('  COMMON-HOME ', 'x'));
check($r['operations'][0]['status'] === 'unchanged' && $r['files'][HOME] === $original, 'Case-sensitive replacement');
$r = $single(operation('common-home', 'marker', 'after', '', '', 1));
check(str_contains($r['files'][HOME], "{{ column_left }}\nmarker\n"), 'Offset');
$r = $single(operation('common-home', 'new', 'replace', '', '', -1));
check(str_starts_with($r['files'][HOME], '<div id="new"'), 'Negative offset');
$r = $single(str_replace('<search ', '<ignoreif>common-home</ignoreif><search ', operation('common-home', 'wrong')));
check($r['operations'][0]['status'] === 'skipped' && $r['files'][HOME] === $original, 'Ignoreif');
$r = $single(operation('not-found', 'x') . operation('{{ header }}', 'bad'));
check(count($r['operations']) === 1 && $r['operations'][0]['changes'] === 0 && $r['files'][HOME] === $original, 'Missing');
$r = $single(operation('not-found', 'x', 'replace', '', 'skip') . operation('{{ header }}', 'ok'));
check(str_starts_with($r['files'][HOME], 'ok'), 'Skip');
$r = $single(operation('common-home', 'bad') . operation('not-found', 'x', 'replace', '', 'abort'));
check($r['files'][HOME] === $original && $r['operations'][0]['changes'] === 0, 'Abort');
$r = $single(operation('hello', 'x'), 'catalog/view/template/common/missing.twig');
check($r['operations'][0]['status'] === 'missing', 'Missing file');
$r = $single(operation('{{ header }}', 'x'), 'catalog/view/template/common/{home,header}.twig');
check(count($r['files']) === 2, 'Brace expansion');
$r = $single(operation('class Product extends', '// TEST', 'before'), 'catalog/controller/product/product.php');
check(str_contains($r['files']['catalog/controller/product/product.php'], "// TEST\nclass Product"), 'Valid PHP');

$reject = static function(string $expected, array $rows) use ($preview): void {
	try {
		$preview->compile($rows, NEW_ID);
	} catch (RuntimeException $e) {
		check($e->getMessage() === $expected, 'Expected ' . $expected . ', got ' . $e->getMessage());
		return;
	}

	throw new LogicException('Expected failure: ' . $expected);
};

foreach (['../admin/config.php', 'admin/config.php', 'system/library/../config.php', 'system/storage/vendor/a.php', 'extension/ocmod/catalog/controller/a.php', 'extension/ocn_admin/admin/controller/other/admin.php', 'catalog/controller/*/a.php', 'admin/model/config.php', 'system/library/vendor/a.php', 'catalog/controller/a.php|admin/config.php'] as $path) {
	$reject('path', [row($path, operation('test', 'x'))]);
}

$reject('xml', [['modification_id' => NEW_ID, 'xml' => '<!DOCTYPE modification><modification/>']]);
$reject('xml', [row(HOME, '<operation/>')]);
$reject('unsupported', [row(HOME, operation('/test/', 'x', 'replace', 'regex="true"'))]);
$reject('syntax', [row('catalog/controller/product/product.php', operation('class Product extends', 'class !'))]);
$reject('conflict', [row(HOME, operation('missing', 'x'), 1), $first]);
$reject('conflict', [$first]);
$reject('limit', [row(HOME, operation('div', str_repeat('x', 131073)))]);
$reject('limit', [row(HOME, str_repeat(operation('a', 'b'), 513))]);
check(file_get_contents($root . '/' . HOME) === $home, 'Source was modified');
echo "Preview tests passed\n";
