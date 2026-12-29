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
	echo "OK: cold list, on-demand thumbnail, URL encoding, warm and stale cache, path validation\n";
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
