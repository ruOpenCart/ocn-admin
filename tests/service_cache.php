<?php
// php tests/service_cache.php — only touches a dedicated temporary directory.
use Opencart\Admin\Model\Extension\OcnAdmin\ServiceCache;
use Opencart\System\Engine;

$system = dirname(__DIR__, 3) . '/upload/system';
foreach (['registry', 'config', 'model'] as $file) {
	require "$system/engine/$file.php";
}
$admin = __DIR__ . '/../ocn_admin.ocmod/admin';
require "$admin/model/service_cache.php";

function verify(bool $ok, string $name): void {
	if (!$ok) {
		throw new RuntimeException($name);
	}
}

$registry = new Engine\Registry();
$registry->config = new Engine\Config();
$registry->config->set('cache_engine', 'file');
$cache = new ServiceCache($registry);
$tmp = str_replace('\\', '/', realpath(sys_get_temp_dir())) . '/ocn-service-' . bin2hex(random_bytes(8));
define('DIR_IMAGE', "$tmp/image/");
define('DIR_EXTENSION', "$tmp/extension/");
define('DIR_CACHE', "$tmp/cache/");
$dirs = ['cache', 'cache/template', 'cache/template/aa', 'image', 'image/catalog', 'image/cache', 'image/cache/catalog', 'image/cache/.trash', 'extension', 'extension/ocmod', 'extension/ocmod/admin'];
$candidates = [
	'system' => 'cache/cache.product.1.12345',
	'twig' => 'cache/template/aa/' . str_repeat('a', 32) . '.php',
	'images' => 'image/cache/catalog/photo-20x30.jpg'
];
$keep = [
	'cache/index.html', 'cache/cache.user.php', 'cache/template/aa/' . str_repeat('b', 32) . '.php',
	'image/catalog/photo.jpg', 'image/cache/catalog/photo.jpg', 'image/cache/catalog/missing-20x30.jpg',
	'image/cache/.trash/photo-20x30.jpg', 'extension/ocmod/index.html', 'extension/ocmod/admin/example.php'
];
$link = DIR_CACHE . 'cache.sym.12345';
verify(mkdir($tmp), 'Temp directory');
try {
	foreach ($dirs as $dir) {
		verify(mkdir("$tmp/$dir"), $dir);
	}
	foreach (array_merge($candidates, $keep) as $file) {
		verify(file_put_contents("$tmp/$file", 'test') === 4, $file);
	}
	$linked = @symlink(DIR_IMAGE . 'catalog/photo.jpg', $link);
	if (!$linked) {
		echo "SKIP symlink unavailable\n";
	}
	foreach ($cache->stats() as $group => $stats) {
		verify($stats === ['count' => 1, 'bytes' => 4, 'available' => true], $group);
	}
	$registry->config->set('cache_engine', 'redis');
	verify(!$cache->stats()['system']['available'], 'Redis');
	foreach (['system', 'modifications', '../cache'] as $group) {
		try {
			$cache->clear($group);
			throw new LogicException("Unexpected clear of $group");
		} catch (RuntimeException $e) {
			verify($e->getMessage() === 'unsupported', $group);
		}
	}
	$registry->config->set('cache_engine', 'file');
	foreach ($candidates as $group => $file) {
		verify($cache->clear($group) === ['count' => 1, 'bytes' => 4], $group);
		verify(!file_exists("$tmp/$file") && $cache->stats()[$group]['count'] === 0, $file);
		verify($cache->clear($group) === ['count' => 0, 'bytes' => 0], 'Repeat ' . $group);
	}
	foreach ($keep as $file) {
		verify(file_get_contents("$tmp/$file") === 'test', $file);
	}
	verify(!$linked || is_link($link), 'Link removed');
	$keys = [];
	foreach (['ru-ru', 'en-gb'] as $lang) {
		$_ = [];
		require "$admin/language/$lang/other/service_cache.php";
		verify(!$keys || $keys === array_keys($_), 'Translation mismatch');
		$keys = array_keys($_);
	}
	echo "OK: cache sizes, selective removal, preserved originals and overrides, RU/EN\n";
} finally {
	if (is_link($link)) {
		unlink($link);
	}
	foreach (array_merge($candidates, $keep) as $file) {
		if (is_file("$tmp/$file")) {
			unlink("$tmp/$file");
		}
	}
	foreach (array_reverse($dirs) as $dir) {
		if (is_dir("$tmp/$dir")) {
			rmdir("$tmp/$dir");
		}
	}
	rmdir($tmp);
}
