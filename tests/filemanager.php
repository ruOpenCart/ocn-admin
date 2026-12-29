<?php
// Run with php tests/filemanager.php. All images and thumbnails live in a temporary directory.
use Opencart\Admin\Model\Extension\OcnAdmin\Other\Files;
use Opencart\System\Engine\Registry;

if (PHP_SAPI !== 'cli') {
	exit;
}
foreach (['engine/registry', 'engine/model', 'library/image'] as $file) {
	require dirname(__DIR__, 3) . "/upload/system/$file.php";
}
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/files.php';

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

$root = sys_get_temp_dir() . '/ocn-files-' . bin2hex(random_bytes(8)) . '/';
define('DIR_IMAGE', $root . 'image/');
define('HTTP_CATALOG', 'https://example.invalid/');
$catalog = DIR_IMAGE . 'catalog/';
$file = 'goods/Photo & #%.PNG';
$source = $catalog . $file;
$cache = DIR_IMAGE . 'cache/catalog/goods/Photo & #%-120x120.PNG';
$cacheUrl = HTTP_CATALOG . 'image/cache/catalog/goods/Photo%20%26%20%23%25-120x120.PNG';
check(mkdir($catalog . 'goods', 0700, true), 'Fixture directory');
$files = new Files(new Registry());

try {
	$image = imagecreatetruecolor(360, 240);
	imagefill($image, 0, 0, 0x204060);
	check(imagepng($image, $source), 'Fixture image');
	$items = $files->listing('goods', '', 1, 24)['items'];
	check(count($items) === 1 && $items[0]['path'] === $file && $items[0]['thumb'] === '', 'Listing must mark a cold image without rendering');
	check(!is_dir(DIR_IMAGE . 'cache'), 'Listing generated a cache directory');
	check($files->thumbnail($file) === $cacheUrl, 'Thumbnail URL encoding');
	$info = getimagesize($cache);
	check($info[0] === 120 && $info[1] === 120 && $info[2] === IMAGETYPE_PNG, 'Published thumbnail dimensions and format');
	check($files->listing('goods', '', 1, 24)['items'][0]['thumb'] === $cacheUrl, 'Warm listing should return the static URL');
	check(touch($cache, filemtime($source) - 10), 'Mark cache stale');
	clearstatcache();
	check($files->listing('goods', '', 1, 24)['items'][0]['thumb'] === '', 'Stale cache must be deferred');
	check($files->thumbnail($file) === $cacheUrl && filemtime($cache) >= filemtime($source), 'Stale cache is regenerated on demand');
	check(count(scandir(dirname($cache))) === 3, 'Temporary images must be removed');

	file_put_contents($catalog . 'goods/invalid.png', 'invalid image');
	check($files->thumbnail('goods/invalid.png') === HTTP_CATALOG . 'image/catalog/goods/invalid.png', 'Original URL fallback');
	foreach (['../outside.png', 'goods/../outside.png', '/outside.png', 'missing.png', 'goods/icon.svg'] as $path) {
		try {
			$files->thumbnail($path);
		} catch (RuntimeException $e) {
			check(in_array($e->getMessage(), ['error_file_type', 'error_directory'], true), 'Expected thumbnail path rejection');
			continue;
		}
		throw new RuntimeException('Invalid thumbnail path accepted');
	}

	$search = $catalog . 'search/';
	check(mkdir($search . 'nested', 0700, true), 'Search fixture directories');
	for ($i = 1; $i <= 16000; $i++) {
		$folder = $i <= 8000 ? $search : $search . 'nested/';
		$suffix = $i % 10 === 0 ? 'HIT' : 'item';
		check(touch($folder . sprintf('asset-%05d-%s.png', $i, $suffix)), 'Search fixture file');
	}
	$first = $files->listing('search', '-hit', 1, 96);
	check($first['total'] === 1600 && !$first['truncated'], 'Search must include all 1600 matches');
	check($first['items'][0]['path'] === 'search/asset-00010-HIT.png', 'First result uses natural ordering');
	$last = $files->listing('search', '-hit', 99, 96);
	check($last['total'] === 1600 && $last['page'] === 17 && count($last['items']) === 64, 'Full search result remains paginated');
	check(end($last['items'])['path'] === 'search/nested/asset-16000-HIT.png', 'Search includes nested files on the last page');
	try {
		$files->listing('search', '-hit', 1, 24, '', false, 'webp');
		throw new RuntimeException('WebP scan should retain its limit');
	} catch (RuntimeException $e) {
		check($e->getMessage() === 'error_limit', 'Expected special scan limit');
	}
	echo "OK: thumbnail cache, path validation, complete recursive search and pagination, special scan limit\n";
} finally {
	$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($entries as $entry) {
		if ($entry->isDir()) {
			rmdir($entry->getPathname());
		} else {
			unlink($entry->getPathname());
		}
	}
	rmdir($root);
}
