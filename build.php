<?php
/**
 * Собирает ocn_admin.ocmod.zip из каталога ocn_admin.ocmod.
 * Нужен только этот каталог: общий код OCN уже встроен в пакет (system/library/kit/kit.json).
 * Рабочее дерево не меняется.
 *
 * php ocn/admin/build.php
 */

$scriptDir = realpath(__DIR__);

if ($scriptDir === false) {
	fwrite(STDERR, "Не удалось определить каталог скрипта.\n");
	exit(1);
}

$packageRoot = $scriptDir . DIRECTORY_SEPARATOR . 'ocn_admin.ocmod';
$installPath = $packageRoot . DIRECTORY_SEPARATOR . 'install.json';
$installRaw = file_get_contents($installPath);

if ($installRaw === false) {
	fwrite(STDERR, "Не удалось прочитать install.json\n");
	exit(1);
}

$install = json_decode($installRaw, true);

if (!is_array($install) || ($install['code'] ?? '') !== 'ocn_admin' || !is_string($install['version'] ?? null) || $install['version'] === '') {
	fwrite(STDERR, "В install.json нет кода ocn_admin и версии.\n");
	exit(1);
}

// SemVer 2.0, включая предварительные выпуски: 1.0.0-beta.1, 1.0.0.
if (!preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/D', $install['version'])) {
	fwrite(STDERR, "Версия {$install['version']} не по SemVer.\n");
	exit(1);
}

$compatibility = $install['compatibility'] ?? null;

if (!is_array($compatibility) || !preg_match('/^\d+(\.\d+)+$/D', (string)($compatibility['opencart_min'] ?? '')) || !preg_match('/^\d+\.\d+$/D', (string)($compatibility['php_min'] ?? '')) || !is_array($compatibility['opencart_tested'] ?? null)) {
	fwrite(STDERR, "В install.json нет блока compatibility: opencart_min, opencart_tested, php_min.\n");
	exit(1);
}

$kitFiles = verifyKit($packageRoot);

$buildRoot = $scriptDir . DIRECTORY_SEPARATOR . 'build';
$stagingDir = $buildRoot . DIRECTORY_SEPARATOR . 'staging';
$distDir = $scriptDir . DIRECTORY_SEPARATOR . 'dist';
$zipPath = $distDir . DIRECTORY_SEPARATOR . 'ocn_admin.ocmod.zip';

removeTree($buildRoot);

if (!mkdir($stagingDir, 0777, true) && !is_dir($stagingDir)) {
	fwrite(STDERR, "Не удалось создать каталог сборки.\n");
	exit(1);
}

$copied = copyPackage($packageRoot, $stagingDir);
// The theme and module updaters both allow this directory in standalone archives.
$licenses = $stagingDir . '/system/library/licenses';
if (!is_dir($licenses) && !mkdir($licenses, 0777, true) && !is_dir($licenses)) {
	throw new RuntimeException('Не удалось создать каталог лицензий.');
}
foreach (['LICENSE', 'LICENSE.ru.txt'] as $license) {
	if (!copy($scriptDir . '/' . $license, $licenses . '/' . $license)) {
		throw new RuntimeException('Не удалось добавить ' . $license);
	}
	$copied++;
}
assertSelfContained($stagingDir);

if (!is_dir($distDir) && !mkdir($distDir, 0777, true) && !is_dir($distDir)) {
	fwrite(STDERR, "Не удалось создать dist.\n");
	exit(1);
}

if (is_file($zipPath)) {
	unlink($zipPath);
}

$entries = writeZip($stagingDir, $zipPath);

foreach (array_merge([
	'admin/controller/event/appearance.php',
	'admin/controller/event/catalog.php',
	'admin/controller/event/forms.php',
	'admin/controller/event/toolbar.php',
	'admin/controller/event/work.php',
	'admin/model/catalog_work.php',
	'admin/model/order_work.php',
	'admin/view/javascript/work.js',
	'admin/view/javascript/workspace.js',
	'admin/view/stylesheet/workspace.css',
	'admin/view/template/event/workspace.twig',
	'admin/language/en-gb/event/work.php',
	'admin/language/ru-ru/event/work.php',
	'admin/controller/other/admin.php',
	'admin/language/en-gb/event/appearance.php',
	'admin/language/en-gb/event/catalog.php',
	'admin/language/en-gb/event/forms.php',
	'admin/language/en-gb/event/search.php',
	'admin/language/en-gb/event/tools.php',
	'admin/language/en-gb/other/admin.php',
	'admin/language/ru-ru/event/appearance.php',
	'admin/language/ru-ru/event/catalog.php',
	'admin/language/ru-ru/event/forms.php',
	'admin/language/ru-ru/event/search.php',
	'admin/language/ru-ru/event/tools.php',
	'admin/language/ru-ru/other/admin.php',
	'admin/model/catalog.php',
	'admin/model/editor.php',
	'admin/model/preview.php',
	'admin/model/search.php',
	'admin/model/tools.php',
	'admin/language/en-gb/other/service_demo.php',
	'admin/language/en-gb/other/service_performance.php',
	'admin/language/ru-ru/other/service_demo.php',
	'admin/language/ru-ru/other/service_performance.php',
	'admin/model/demo_images.php',
	'admin/model/demo_manifest.php',
	'admin/model/service_demo.php',
	'admin/model/service_performance.php',
	'admin/view/template/event/service_demo.twig',
	'admin/view/template/event/service_performance.twig',
	'admin/controller/event/service.php',
	'admin/language/en-gb/other/service.php',
	'admin/language/en-gb/other/service_cache.php',
	'admin/language/en-gb/other/service_logs.php',
	'admin/language/ru-ru/other/service.php',
	'admin/language/ru-ru/other/service_cache.php',
	'admin/language/ru-ru/other/service_logs.php',
	'admin/model/service_cache.php',
	'admin/model/service_logs.php',
	'admin/view/template/event/service.twig',
	'admin/view/template/event/service_cache.twig',
	'admin/view/template/event/service_cron.twig',
	'admin/view/template/event/service_logs.twig',
	'admin/view/javascript/admin.js',
	'admin/view/javascript/appearance.js',
	'catalog/controller/event/telephone.php',
	'admin/controller/event/telephone.php',
	'admin/controller/event/extensions.php',
	'admin/view/javascript/telephone.js',
	'admin/view/javascript/extensions.js',
	'admin/view/template/event/extensions.twig',
	'admin/view/template/event/health.twig',
	'admin/model/products.php',
	'admin/model/other/orders.php',
	'admin/controller/event/health.php',
	'admin/controller/event/columns.php',
	'admin/view/javascript/health.js',
	'admin/view/stylesheet/health.css',
	'admin/controller/event/orders.php',
	'admin/view/javascript/orders.js',
	'admin/view/stylesheet/orders.css',
	'admin/controller/event/products.php',
	'admin/view/javascript/products.js',
	'admin/view/stylesheet/products.css',
	'admin/language/en-gb/event/management.php',
	'admin/language/en-gb/event/health.php',
	'admin/language/en-gb/event/orders.php',
	'admin/language/en-gb/event/products.php',
	'admin/language/ru-ru/event/management.php',
	'admin/language/ru-ru/event/health.php',
	'admin/language/ru-ru/event/orders.php',
	'admin/language/ru-ru/event/products.php',
	'admin/controller/event/filemanager.php',
	'admin/model/other/media.php',
	'admin/model/other/upload_attempt.php',
	'admin/model/other/files.php',
	'admin/model/other/organizer.php',
	'admin/model/other/trash.php',
	'admin/model/other/references.php',
	'admin/view/template/other/filemanager.twig',
	'admin/language/en-gb/other/filemanager.php',
	'admin/language/ru-ru/other/filemanager.php',
	'admin/view/javascript/filemanager.js',
	'admin/view/stylesheet/filemanager.css',
	'admin/view/javascript/forms.js',
	'admin/view/javascript/search.js',
	'admin/view/javascript/tools.js',
	'admin/view/stylesheet/admin.css',
	'admin/view/stylesheet/appearance.css',
	'admin/view/stylesheet/forms.css',
	'admin/view/stylesheet/search.css',
	'admin/view/stylesheet/tools.css',
	'admin/view/template/event/search.twig',
	'admin/view/template/event/tools.twig',
	'admin/view/template/other/admin.twig',
	'catalog/controller/event/counts.php',
	'catalog/model/catalog/counts.php',
	'install.json',
	'system/library/kit/kit.json'
], $kitFiles) as $required) {
	if (!in_array($required, $entries, true)) {
		fwrite(STDERR, "В zip нет {$required}\n");
		exit(1);
	}
}

fwrite(STDOUT, 'Версия: ' . $install['version'] . PHP_EOL);
fwrite(STDOUT, 'OpenCart: от ' . $compatibility['opencart_min'] . ', проверено: ' . (implode(', ', $compatibility['opencart_tested']) ?: 'нет') . '; PHP: от ' . $compatibility['php_min'] . PHP_EOL);
fwrite(STDOUT, 'Файлов пакета: ' . $copied . PHP_EOL);
fwrite(STDOUT, 'Архив: ' . $zipPath . PHP_EOL);

/**
 * Встроенная копия ocn-kit не правится вручную: каждый файл из kit.json на месте и совпадает по SHA-256
 * (переводы строк не учитываются). Обновление копии: php ocn/kit/embed.php ocn/admin/ocn_admin.ocmod.
 *
 * @return list<string>
 */
function verifyKit(string $packageRoot): array {
	$lock = json_decode(str_replace("\r\n", "\n", (string)@file_get_contents($packageRoot . '/system/library/kit/kit.json')), true);

	if (!is_array($lock) || ($lock['package'] ?? '') !== 'ocn_admin' || !is_array($lock['files'] ?? null) || !$lock['files']) {
		fwrite(STDERR, "Нет встроенной копии ocn-kit: php ocn/kit/embed.php ocn/admin/ocn_admin.ocmod\n");
		exit(1);
	}

	foreach ($lock['files'] as $relative => $hash) {
		$content = @file_get_contents($packageRoot . '/' . $relative);

		if ($content === false || !hash_equals((string)$hash, hash('sha256', str_replace("\r\n", "\n", $content)))) {
			fwrite(STDERR, "Файл ocn-kit изменён или отсутствует: {$relative}. Правьте ocn-kit и встраивайте заново.\n");
			exit(1);
		}
	}

	fwrite(STDOUT, 'ocn-kit: ' . ($lock['version'] ?? '?') . ', файлов: ' . count($lock['files']) . PHP_EOL);

	return array_keys($lock['files']);
}

/** Allow only the explicitly optional Server Info snapshot reader. */
function assertSelfContained(string $stagingDir): void {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS));

	foreach ($iterator as $item) {
		if (!$item->isFile()) {
			continue;
		}

		$content = (string)file_get_contents($item->getPathname());
		$relative = str_replace('\\', '/', substr($item->getPathname(), strlen($stagingDir) + 1));
		if ($relative === 'system/library/server_info.php') {
			$content = str_replace("DIR_EXTENSION . 'ocn_server_info/system/library/monitor.php'", '', $content);
		}

		if (preg_match('~ocn_theme_ai_simple|DIR_EXTENSION\s*\.\s*[\'"](?!ocn_admin/|ocmod[\'"])[a-z]~', $content, $match)) {
			fwrite(STDERR, 'Ссылка на чужой пакет: ' . $match[0] . ' в ' . $relative . PHP_EOL);
			exit(1);
		}
	}
}

function removeTree(string $dir): void {
	if (!file_exists($dir)) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ($iterator as $item) {
		if ($item->isDir()) {
			rmdir($item->getPathname());
		} else {
			unlink($item->getPathname());
		}
	}

	rmdir($dir);
}

function copyPackage(string $packageRoot, string $stagingDir): int {
	$count = 0;
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($packageRoot, FilesystemIterator::SKIP_DOTS)
	);

	foreach ($iterator as $item) {
		if (!$item->isFile()) {
			continue;
		}

		$relative = substr(str_replace('\\', '/', $item->getPathname()), strlen(str_replace('\\', '/', rtrim($packageRoot, '/\\'))) + 1);

		foreach (explode('/', $relative) as $part) {
			if ($part === '.git' || $part === 'node_modules' || $part === 'vendor') {
				continue 2;
			}
		}

		$destination = $stagingDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
		$directory = dirname($destination);

		if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
			fwrite(STDERR, "Не удалось создать каталог.\n");
			exit(1);
		}

		if (!copy($item->getPathname(), $destination)) {
			fwrite(STDERR, "Не удалось скопировать файл.\n");
			exit(1);
		}

		$count++;
	}

	if ($count === 0) {
		fwrite(STDERR, "Пакет пуст.\n");
		exit(1);
	}

	return $count;
}

function writeZip(string $stagingDir, string $zipPath): array {
	$names = [];

	if (class_exists(ZipArchive::class)) {
		$zip = new ZipArchive();

		if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			fwrite(STDERR, "Не удалось создать zip.\n");
			exit(1);
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS)
		);

		foreach ($iterator as $item) {
			if (!$item->isFile()) {
				continue;
			}

			$relative = substr(str_replace('\\', '/', $item->getPathname()), strlen(str_replace('\\', '/', rtrim($stagingDir, '/\\'))) + 1);

			if (!$zip->addFile($item->getPathname(), $relative)) {
				fwrite(STDERR, "Не удалось добавить файл в zip.\n");
				exit(1);
			}

			$names[] = $relative;
		}

		$zip->close();

		return $names;
	}

	$builder = new ZipBuilder();
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($stagingDir, FilesystemIterator::SKIP_DOTS)
	);

	foreach ($iterator as $item) {
		if (!$item->isFile()) {
			continue;
		}

		$relative = substr(str_replace('\\', '/', $item->getPathname()), strlen(str_replace('\\', '/', rtrim($stagingDir, '/\\'))) + 1);
		$contents = file_get_contents($item->getPathname());

		if ($contents === false) {
			fwrite(STDERR, "Не удалось прочитать файл пакета.\n");
			exit(1);
		}

		$builder->addFile($relative, $contents);
		$names[] = $relative;
	}

	$builder->save($zipPath);

	return $names;
}

final class ZipBuilder {
	/** @var list<array{name:string,method:int,crc:int,size:int,compSize:int,data:string}> */
	private array $files = [];

	public function addFile(string $name, string $contents): void {
		$name = str_replace('\\', '/', $name);
		$size = strlen($contents);
		$deflated = gzdeflate($contents, 9);

		if ($deflated === false || strlen($deflated) >= $size) {
			$method = 0;
			$stored = $contents;
		} else {
			$method = 8;
			$stored = $deflated;
		}

		$this->files[] = [
			'name'     => $name,
			'method'   => $method,
			'crc'      => crc32($contents),
			'size'     => $size,
			'compSize' => strlen($stored),
			'data'     => $stored,
		];
	}

	public function save(string $path): void {
		$now = getdate();
		$dosTime = ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2);
		$dosDate = (($now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
		$local = '';
		$central = '';
		$offset = 0;

		foreach ($this->files as $file) {
			$nameLen = strlen($file['name']);
			$header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $file['method'], $dosTime, $dosDate, $file['crc'], $file['compSize'], $file['size'], $nameLen, 0);
			$local .= $header . $file['name'] . $file['data'];
			$central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $file['method'], $dosTime, $dosDate, $file['crc'], $file['compSize'], $file['size'], $nameLen, 0, 0, 0, 0, 0100644 << 16, $offset);
			$central .= $file['name'];
			$offset += strlen($header) + $nameLen + $file['compSize'];
		}

		$eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->files), count($this->files), strlen($central), $offset, 0);

		if (file_put_contents($path, $local . $central . $eocd) === false) {
			fwrite(STDERR, "Не удалось записать zip.\n");
			exit(1);
		}
	}
}
