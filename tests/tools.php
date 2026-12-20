<?php
// php tests/tools.php — in-memory settings, isolated temporary files, no running store.
use Opencart\Admin\Model\Extension\OcnAdmin\Tools;
use Opencart\System\Engine;

const DB_PREFIX = 'test_';
$core = dirname(__DIR__, 3) . '/upload/system/engine';
foreach (['registry', 'config', 'model'] as $file) {
	require "$core/$file.php";
}
require __DIR__ . '/../ocn_admin.ocmod/admin/model/tools.php';

function check(bool $condition, string $message): void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function rejects(callable $callback, string $reason): void {
	try {
		$callback();
	} catch (RuntimeException $error) {
		check($error->getMessage() === $reason, "Expected $reason, got " . $error->getMessage());
		return;
	}

	throw new RuntimeException("Expected $reason");
}

$registry = new Engine\Registry();
$registry->config = new Engine\Config();
$registry->db = new class {
	public PDO $pdo;
	public bool $race = false;
	private int $affected = 0;

	public function query(string $sql): object {
		if ($this->race && str_starts_with($sql, 'UPDATE')) {
			$this->pdo->exec("UPDATE test_setting SET value='1' WHERE setting_id=1");
		}
		$query = $this->pdo->query($sql);
		$this->affected = $query->rowCount();

		return (object)['rows' => $query->fetchAll(PDO::FETCH_ASSOC)];
	}

	public function countAffected(): int {
		return $this->affected;
	}
};

$db = $registry->db->pdo = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE test_setting (setting_id INTEGER PRIMARY KEY, store_id INT, code TEXT, key TEXT, value TEXT, serialized INT);
	INSERT INTO test_setting VALUES
	(1,0,'config','config_maintenance','0',0),
	(2,1,'config','config_maintenance','0',0),
	(3,0,'config','config_name','Demo',0),
	(4,0,'other','config_maintenance','0',0)");
$tools = new Tools($registry);
$values = fn() => $db->query('SELECT value FROM test_setting ORDER BY setting_id')->fetchAll(PDO::FETCH_COLUMN);
check($tools->maintenance(false, true), 'Enable failed');
check($values() === ['1', '0', 'Demo', '0'], 'Changed unrelated settings');
rejects(fn() => $tools->maintenance(false, true), 'stale');
check($tools->maintenance(true, true), 'No-op failed');
check(!$tools->maintenance(true, false), 'Disable failed');
check($values() === ['0', '0', 'Demo', '0'], 'Wrong settings after disabling');
$registry->db->race = true;
rejects(fn() => $tools->maintenance(false, true), 'stale');
$db->exec("DELETE FROM test_setting WHERE setting_id=1");
rejects(fn() => $tools->maintenance(false, true), 'unsupported');
$db->exec('DROP TABLE test_setting');
rejects(fn() => $tools->maintenance(false, true), 'write');
echo "Maintenance checks passed.\n";

$tmp = realpath(sys_get_temp_dir()) . '/ocn-tools-' . bin2hex(random_bytes(8));
check(mkdir($tmp, 0700), 'Cannot prepare temporary directory');
define('DIR_CACHE', $tmp . '/cache/');
$folders = ['cache', 'cache/template', 'cache/template/ab', 'cache/ocn_yml', 'session', 'upload', 'ocmod'];
$cache = ['cache/cache.test.1234567890', 'cache/cache.a_b-c.foo.9876543210', 'cache/template/ab/ab' . str_repeat('0', 30) . '.php'];
$keep = ['cache/index.html', 'cache/cache.manual.txt', 'cache/template/ab/index.php', 'cache/ocn_yml/feed.xml',
	'session/cache.test.1234567890', 'upload/file.txt', 'ocmod/test.php'];
$link = DIR_CACHE . 'template/cd';
$file_link = DIR_CACHE . 'cache.link.1234567890';
try {
	foreach ($folders as $folder) {
		check(mkdir("$tmp/$folder"), 'Cannot create fixture directory');
	}
	foreach (array_merge($cache, $keep) as $file) {
		check(file_put_contents("$tmp/$file", 'fixture') === 7, 'Cannot create fixture file');
	}
	$registry->config->set('cache_engine', 'redis');
	rejects(fn() => $tools->clear(), 'unsupported');
	$registry->config->set('cache_engine', 'file');
	if (@symlink("$tmp/upload", $link)) {
		rejects(fn() => $tools->clear(), 'unsupported');
		PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
	} else {
		echo "SKIP directory symlink (unavailable on this host).\n";
	}
	if (@symlink("$tmp/upload/file.txt", $file_link)) {
		rejects(fn() => $tools->clear(), 'unsupported');
		unlink($file_link);
	} else {
		echo "SKIP file symlink (unavailable on this host).\n";
	}
	check($tools->clear() === count($cache), 'Unexpected file count');
	check($tools->clear() === 0, 'Repeated clear was not empty');
	foreach ($cache as $file) {
		check(!file_exists("$tmp/$file"), 'Cache file survived');
	}
	foreach ($keep as $file) {
		check(file_get_contents("$tmp/$file") === 'fixture', "Changed unrelated file $file");
	}
	echo "Cache checks passed.\n";
} finally {
	if (is_link($link)) {
		PHP_OS_FAMILY === 'Windows' ? rmdir($link) : unlink($link);
	}
	if (is_link($file_link)) {
		unlink($file_link);
	}
	foreach (array_merge($cache, $keep) as $file) {
		if (is_file("$tmp/$file")) {
			unlink("$tmp/$file");
		}
	}
	foreach (array_reverse($folders) as $folder) {
		if (is_dir("$tmp/$folder")) {
			rmdir("$tmp/$folder");
		}
	}
	rmdir($tmp);
}
