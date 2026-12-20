<?php
// php ocn/admin/tests/trash.php. All images and backups are isolated CLI fixtures.
use Opencart\Admin\Model\Extension\OcnAdmin\Other\Files;
use Opencart\Admin\Model\Extension\OcnAdmin\Other\Trash;
use Opencart\System\Engine;

if (PHP_SAPI !== 'cli') {
	exit;
}
foreach (['registry', 'model'] as $file) {
	require dirname(__DIR__, 3) . "/upload/system/engine/$file.php";
}
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/files.php';
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/trash.php';

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function rejects(callable $operation, string $message): void {
	try {
		$operation();
	} catch (RuntimeException $e) {
		check($e->getMessage() === $message, 'Expected ' . $message . ', got ' . $e->getMessage());
		return;
	}
	throw new RuntimeException('Expected ' . $message);
}

function backup(string $path, string $bytes, string $stamp = '20261005-120102'): string {
	$id = $stamp . '-' . bin2hex(random_bytes(16)) . '.bin';
	$json = json_encode(['path' => $path, 'sha256' => hash('sha256', $bytes)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	file_put_contents(ARCHIVE . $id . '.json', $json);
	file_put_contents(ARCHIVE . $id, $bytes);
	return $id;
}

$root = sys_get_temp_dir() . '/ocn-trash-' . bin2hex(random_bytes(8)) . '/';
define('DIR_STORAGE', $root . 'storage/');
define('DIR_IMAGE', $root . 'image/');
const ARCHIVE = DIR_STORAGE . 'ocn_image_trash/';
const CATALOG = DIR_IMAGE . 'catalog/';
mkdir(DIR_STORAGE, 0700, true);
mkdir(CATALOG . 'goods', 0700, true);
$registry = new Engine\Registry();
$registry->load = new class {
	public function model(string $route): void {
		check($route === 'extension/ocn_admin/other/files', 'Expected Files model');
	}
};
$registry->model_extension_ocn_admin_other_files = new Files($registry);
$trash = new Trash($registry);
try {
	$empty = $trash->listing('', 50, 8);
	check($empty['mode'] === 'trash' && $empty['page'] === 1 && $empty['limit'] === 24 && $empty['total'] === 0, 'Empty archive');
	mkdir(ARCHIVE, 0700);
	$fixture = imagecreatetruecolor(12, 10);
	ob_start();
	imagepng($fixture);
	$png = ob_get_clean();
	$path = 'goods/Лампа 2.PNG';
	$id = backup($path, $png);
	$bin = ARCHIVE . $id;
	$broken = backup('broken.png', $png);
	file_put_contents(ARCHIVE . $broken . '.json', '{');
	$orphan = backup('orphan.png', $png);
	unlink(ARCHIVE . $orphan . '.json');
	check($trash->listing('', 1, 24)['total'] === 1, 'Invalid metadata must not hide valid records');
	rejects(fn() => $trash->image($broken), 'error_trash');
	rejects(fn() => $trash->restore($orphan), 'error_trash');
	$entry = $trash->listing('лампа', 1, 48)['items'][0];
	check($entry === [
		'id' => $id, 'name' => 'Лампа 2.PNG', 'path' => $path, 'bytes' => strlen($png),
		'deleted' => '2026-10-05 12:01:02', 'type' => 'image'
	], 'Listing fields');
	check($trash->image($id) === ['file' => $bin, 'mime' => 'image/png'], 'Verified image');
	rejects(fn() => $trash->image('../' . $id), 'error_trash');
	rejects(fn() => $trash->image($id . '.json'), 'error_trash');
	file_put_contents($bin, $png . 'altered');
	rejects(fn() => $trash->image($id), 'error_trash');
	rejects(fn() => $trash->restore($id), 'error_trash');
	file_put_contents($bin, $png);
	file_put_contents(CATALOG . $path, 'existing');
	rejects(fn() => $trash->restore($id), 'error_exists');
	check(file_get_contents(CATALOG . $path) === 'existing' && is_file($bin), 'Overwrote existing file');
	unlink(CATALOG . $path);
	check($trash->restore($id) === $path && file_get_contents(CATALOG . $path) === $png, 'Restoration');
	check(!file_exists($bin) && !file_exists($bin . '.json') && !$trash->listing('', 1, 48)['total'], 'Backup not retired');
	rejects(fn() => $trash->restore($id), 'error_trash');

	foreach (['../outside.png', '/abs.png', 'a/../../x.png', '.hidden.png', 'a\\b.png', 'a//x.png', 'evil.php.png', 'bad.jpg', 'test.php', 'abc.png:foo'] as $name) {
		$bad = backup($name, $png);
		rejects(fn() => $trash->image($bad), 'error_trash');
		rejects(fn() => $trash->restore($bad), 'error_trash');
		check(is_file(ARCHIVE . $bad), 'Lost invalid backup');
	}
	foreach (['test.png' => '<svg/>', 'bad.svg' => '<svg/>', 'oops.png' => substr($png, 0, 28)] as $name => $content) {
		$bad = backup($name, $content);
		rejects(fn() => $trash->image($bad), 'error_trash');
		rejects(fn() => $trash->restore($bad), 'error_trash');
	}
	$missing = backup('missing/one.png', $png);
	rejects(fn() => $trash->restore($missing), 'error_restore');
	check(!is_dir(CATALOG . 'missing') && is_file(ARCHIVE . $missing), 'Missing folder was created');
	$icon = pack('vvvCCCCvvVV', 0, 1, 1, 12, 10, 0, 0, 1, 32, strlen($png), 22) . $png;
	$ico = backup('favicon.ico', $icon);
	check($trash->image($ico)['mime'] === image_type_to_mime_type(IMAGETYPE_ICO), 'ICO preview');
	check($trash->restore($ico) === 'favicon.ico' && file_get_contents(CATALOG . 'favicon.ico') === $icon, 'ICO restore');

	$symlinks = false;
	if (@symlink(CATALOG . 'goods', CATALOG . 'linked')) {
		$symlinks = true;
		$link = backup('linked/other.png', $png);
		rejects(fn() => $trash->restore($link), 'error_restore');
		check(!file_exists(CATALOG . 'goods/other.png'), 'Followed a linked folder');
		if (PHP_OS_FAMILY === 'Windows') {
			rmdir(CATALOG . 'linked');
		} else {
			unlink(CATALOG . 'linked');
		}
		foreach (['', '.json'] as $suffix) {
			$linked = backup('link.png', $png);
			$file = ARCHIVE . $linked . $suffix;
			rename($file, $file . '.saved');
			check(symlink($file . '.saved', $file), 'Fixture symlink');
			rejects(fn() => $trash->image($linked), 'error_trash');
		}
	}

	for ($i = 1; $i <= 26; $i++) {
		backup('goods/number-' . $i . '.png', $png, '20261005-1201' . sprintf('%02d', $i));
	}
	$list = $trash->listing('number-', 1, 24);
	check($list['total'] === 26 && count($list['items']) === 24 && $list['items'][0]['name'] === 'number-26.png', 'Sort and search');
	$list = $trash->listing('number-', 100, 24);
	check($list['page'] === 2 && count($list['items']) === 2, 'Last page');
	echo 'OK: trash listing, SHA-256, raster checks, restore, duplicates, missing folders. Symlinks ' . ($symlinks ? 'checked' : 'unavailable') . PHP_EOL;
} finally {
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		if ($file->isDir() && (!$file->isLink() || PHP_OS_FAMILY === 'Windows')) {
			rmdir($file->getPathname());
		} else {
			unlink($file->getPathname());
		}
	}
	rmdir($root);
}
