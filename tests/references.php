<?php
// php ocn/admin/tests/references.php. Exercise the real query loop using a temporary SQLite database.
use Opencart\Admin\Model\Extension\OcnAdmin\Other\References;
use Opencart\System\Engine;

const DB_PREFIX = 'test_';
const HTTP_CATALOG = 'https://test.invalid/shop/';
foreach (['registry', 'model', 'config'] as $file) {
	require dirname(__DIR__, 3) . "/upload/system/engine/$file.php";
}
require __DIR__ . '/../ocn_admin.ocmod/admin/model/other/references.php';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function fails(callable $test): void {
	try {
		$test();
	} catch (RuntimeException $error) {
		check($error->getMessage() === 'error_scan', $error->getMessage());
		return;
	}
	throw new RuntimeException('Expected error_scan');
}

$r = new Engine\Registry();
$r->config = new Engine\Config();
$r->db = new class {
	public PDO $pdo;
	public array $schema = [];
	public int $locks = 0;
	public int $queries = 0;
	public bool $conflict = false;
	private int $affected = 0;

	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
	}
	public function escape(string $value): string {
		return str_replace("'", "''", $value);
	}
	public function countAffected(): int {
		return $this->affected;
	}
	public function query(string $sql): object {
		$this->queries++;
		if (str_contains($sql, 'information_schema.COLUMNS')) {
			return (object)['rows' => $this->schema];
		}
		if (str_ends_with($sql, ' FOR UPDATE')) {
			$this->locks++;
			$sql = substr($sql, 0, -11);
		}
		$sql = str_replace(' AS BINARY)', ' AS BLOB)', $sql);
		$sql = preg_replace('~LEFT\((CAST\([^)]+\)), ([0-9]+)\)~', 'substr($1, 1, $2)', $sql);
		if (str_starts_with($sql, 'UPDATE')) {
			$this->affected = $this->conflict ? 0 : $this->pdo->exec($sql);
			return (object)[];
		}
		return (object)['rows' => $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC)];
	}
	public function table(string $table, string $field, bool $composite = false, string $engine = 'InnoDB'): void {
		$keys = $composite ? ['id', 'language_id'] : ['id'];
		$columns = implode(' INTEGER, ', $keys) . ' INTEGER, ' . $field . ' TEXT, PRIMARY KEY (' . implode(', ', $keys) . ')';
		$this->pdo->exec("CREATE TABLE $table ($columns)");
		foreach ([...$keys, $field] as $key) {
			$type = $key !== $field ? 'int' : ($key === 'image' ? 'varchar' : 'mediumtext');
			$this->schema[] = [
				'TABLE_NAME' => $table, 'COLUMN_NAME' => $key, 'DATA_TYPE' => $type,
				'COLUMN_KEY' => $key === $field ? '' : 'PRI', 'EXTRA' => '', 'ENGINE' => $engine,
				'CHARACTER_MAXIMUM_LENGTH' => $type === 'varchar' ? 255 : 16777215,
				'CHARACTER_OCTET_LENGTH' => $type === 'varchar' ? 1020 : 16777215, 'TABLE_ROWS' => 10
			];
		}
	}
};

$scan = new References($r);
$db = $r->db->pdo;
$old = 'Тест 1/photo.jpg';
$new = 'Тест 1/new.jpg';
$catalog = 'catalog/' . $old;
foreach (['product', 'category', 'manufacturer', 'product_image', 'banner_image'] as $name) {
	$r->db->table('test_' . $name, 'image');
	$db->prepare("INSERT INTO test_$name VALUES (?, ?)")->execute([1, $catalog]);
}
foreach (['test_session', 'test_order_history', 'test_api_log', 'other_product'] as $name) {
	$r->db->table($name, 'value');
	$db->prepare("INSERT INTO $name VALUES (?, ?)")->execute([1, $catalog]);
}
$r->db->table('test_product_description', 'description', true);
$r->db->table('test_setting', 'value');
$r->db->table('test_ocn_slider', 'setting');
$insert = $db->prepare('INSERT INTO test_product_description VALUES (?, ?, ?)');
for ($i = 1; $i <= 45; $i++) {
	$insert->execute([$i, 1, 'Text']);
}
for ($language = 1; $language <= 300; $language++) {
	$insert->execute([51, $language, 'Text']);
}
$encoded = str_replace('%2F', '/', rawurlencode($catalog));
$insert->execute([45, 2, '&lt;img src=&quot;https://test.invalid/shop/image/' . $encoded . '&quot; alt=&quot;Title&quot;&gt;']);
$insert->execute([46, 1, "<img src='/shop/image/$catalog'><a href=\"image/$catalog\">Link</a>"]);
$map = $scan->inspect([$old, 'photo.jpg', 'nothing.png']);
check($map[$old]['references'] === 7 && !$map['photo.jpg']['references'] && !$map['nothing.png']['references'], 'Direct paths or subdirectories');
check(!$r->db->locks, 'Unexpected read locks');

$preview = $scan->inspect([$old], $new)[$old];
check(!$preview['blocked'] && $preview['references'] === 7, 'Preview');
$db->beginTransaction();
$actual = $scan->inspect([$old], $new, true)[$old];
check($actual === $preview && $r->db->locks > 0, 'Fingerprint or locks');
check($scan->inspect([$new])[$new]['references'] === 7, 'Updated references');
check(!$scan->inspect([$old])[$old]['references'], 'Old references remain');
check($db->query('SELECT description FROM test_product_description WHERE id=45 AND language_id=2')->fetchColumn() === '&lt;img src=&quot;https://test.invalid/shop/image/' . str_replace('photo.jpg', 'new.jpg', $encoded) . '&quot; alt=&quot;Title&quot;&gt;', 'Encoded absolute URL');
$db->rollBack();

$setting = $db->prepare('INSERT INTO test_setting VALUES (1, ?)');
foreach ([
	json_encode(['path' => $catalog]), rawurlencode($catalog), urlencode($catalog),
	serialize(['image' => $catalog]), 'image/cache/catalog/Тест 1/photo-200x300.jpg',
	str_repeat('a', 33000) . ' ' . $catalog, "catalog/foo.jpg image/$catalog",
	'image/cache/catalog/Тест 1/photo-200x300.webp', 'catalog/Тест 1/photo&#46;jpg',
	'catalog\\Тест 1\\photo.jpg', 'catalog/Тест 1/photo\u002ejpg'
] as $extra) {
	$setting->execute([$extra]);
	$unsafe = $scan->inspect([$old], $new, true)[$old];
	check($unsafe['references'] === 8 && $unsafe['blocked'] && $unsafe['fingerprint'] !== $preview['fingerprint'], 'Missed ' . $extra);
	check($db->query('SELECT image FROM test_product')->fetchColumn() === $catalog, 'Partial write');
	$db->exec('DELETE FROM test_setting');
}
$db->prepare('INSERT INTO test_ocn_slider VALUES (?, ?)')->execute([1, json_encode(['image' => $catalog])]);
check($scan->inspect([$old], $new)[$old]['blocked'], 'OCN settings');
$db->exec('DELETE FROM test_ocn_slider');
foreach (['<img src="https://other.invalid/image/' . $catalog . '">', '<img src="image/' . $catalog . '?v=1">', serialize('<img src="image/' . $catalog . '">')] as $html) {
	$insert->execute([50, 1, $html]);
	check($scan->inspect([$old], $new)[$old]['blocked'], 'Unsafe HTML');
	$db->exec('DELETE FROM test_product_description WHERE id = 50');
}
$many = array_map(fn($id) => "example-$id.jpg", range(1, 1999));
$r->db->queries = 0;
check($scan->inspect([...$many, $old])[$old]['references'] === 7 && $r->db->queries < 20, 'Not batched by table');
$r->db->conflict = true;
fails(fn() => $scan->inspect([$old], $new, true));
$r->db->conflict = false;
$setting->execute([str_repeat('a', 524289)]);
fails(fn() => $scan->inspect([$old]));
$db->exec('DELETE FROM test_setting');
$r->db->schema[1]['ENGINE'] = 'MyISAM';
check($scan->inspect([$old], $new)[$old]['blocked'], 'Unsafe engine');
$r->db->schema[1]['TABLE_ROWS'] = 1000000;
fails(fn() => $scan->inspect([$old]));
echo "OK: media references, paging, HTML URLs, blocking, batch, rollback, conflict and budget\n";
