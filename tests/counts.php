<?php
// Run in the OpenCart checkout with PHP CLI and pdo_sqlite. No live store required.
use Opencart\System\Engine;

const DB_PREFIX = 'test_';
$core = dirname(__DIR__, 3) . '/upload';
foreach (['registry', 'config', 'controller', 'model', 'action', 'factory', 'event', 'proxy', 'loader'] as $file) {
	require "$core/system/engine/$file.php";
}
require "$core/catalog/model/catalog/product.php";
require __DIR__ . '/../ocn_admin.ocmod/catalog/controller/event/counts.php';
require __DIR__ . '/../ocn_admin.ocmod/catalog/model/catalog/counts.php';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function requestRegistry(object $db): Engine\Registry {
	$r = new Engine\Registry();
	$r->db = $db;
	$r->config = new Engine\Config();
	$r->config->set('application', 'Catalog');
	$r->config->set('config_language_id', 1);
	$r->config->set('config_store_id', 0);
	$r->config->set('config_product_count', 1);
	$r->config->set('other_admin_status', 1);
	$r->config->set('other_admin_counts', 1);
	$r->factory = new Engine\Factory($r);
	$r->event = new Engine\Event($r);
	$r->event->register('controller/common/menu/before', new Engine\Action('extension/ocn_admin/event/counts.menu'));
	$r->event->register('model/catalog/product.getTotalProducts/before', new Engine\Action('extension/ocn_admin/event/counts'));
	$r->load = new Engine\Loader($r);
	$r->load->model('catalog/product');

	return $r;
}

$db = new class {
	public PDO $pdo;
	public int $queries = 0;

	public function query(string $sql): object {
		$this->queries++;
		$rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

		return (object)['rows' => $rows, 'row' => $rows[0] ?? []];
	}
};
$db->pdo = new PDO('sqlite::memory:');
$db->pdo->sqliteCreateFunction('NOW', fn() => '2025-01-01', 0);
$db->pdo->exec("
	CREATE TABLE test_category_to_store(category_id INT, store_id INT);
	INSERT INTO test_category_to_store VALUES (1,0),(1,1),(2,0),(3,1),(4,0);
	CREATE TABLE test_category_path(category_id INT, path_id INT);
	INSERT INTO test_category_path VALUES (1,1),(2,1),(2,2),(3,1),(3,3),(4,4);
	CREATE TABLE test_product(product_id INT, status INT, date_available TEXT, manufacturer_id INT);
	INSERT INTO test_product VALUES (1,1,'2020',1),(2,1,'2020',2),(3,0,'2020',1),(4,1,'2030',1),(5,1,'2020',1),(6,1,'2020',1);
	CREATE TABLE test_product_to_category(product_id INT, category_id INT);
	INSERT INTO test_product_to_category VALUES (1,1),(1,2),(2,2),(3,2),(4,2),(5,3),(6,1);
	CREATE TABLE test_product_to_store(product_id INT, store_id INT);
	INSERT INTO test_product_to_store VALUES (1,0),(2,0),(3,0),(4,0),(5,0),(5,1),(6,1);
	CREATE TABLE test_product_description(product_id INT, language_id INT);
	INSERT INTO test_product_description VALUES (1,1),(2,1),(2,2),(3,1),(4,1),(5,1),(6,1);
");

$r = requestRegistry($db);
$native = new Opencart\Catalog\Model\Catalog\Product($r);
$menu = ['filter_category_id' => '1', 'filter_sub_category' => true];
$route = 'common/menu';
$args = [];
$r->model_catalog_product->getTotalProducts($menu);
$r->model_catalog_product->getTotalProducts($menu);
check($db->queries === 2, 'Standalone module should not batch the whole catalogue');
$r->event->trigger('controller/common/menu/before', [&$route, &$args]);

foreach ([[0, 1], [0, 2], [1, 1]] as [$store, $language]) {
	$r->config->set('config_store_id', $store);
	$r->config->set('config_language_id', $language);
	$start = $db->queries;
	foreach ([true, false] as $subtree) {
		foreach (['1', 2, 3, 4, 99] as $id) {
			$data = ['filter_category_id' => $id, 'filter_sub_category' => $subtree];
			$expected = $native->getTotalProducts($data);
			check($r->model_catalog_product->getTotalProducts($data) === $expected, "Mismatch for $store/$language/$id/$subtree");
		}
	}
	check($db->queries - $start === 16, 'Expected ten references, five direct counts and one batch');
}

$r->config->set('config_store_id', 0);
$start = $db->queries;
check($r->model_catalog_product->getTotalProducts($menu + ['filter_manufacturer_id' => 1]) === 1, 'Manufacturer filter ignored');
foreach (['config_product_count', 'other_admin_status', 'other_admin_counts'] as $key) {
	$r->config->set($key, 0);
	check($r->model_catalog_product->getTotalProducts($menu) === 2, "Incorrect total with $key disabled");
	$r->config->set($key, 1);
}
check($db->queries - $start === 4, 'Filtered or disabled request bypassed native model');
$route = 'extension/vendor/catalog/product.getTotalProducts';
$args = [$menu];
$r->event->trigger('model/catalog/product.getTotalProducts/before', [&$route, &$args]);
check($route === 'extension/vendor/catalog/product.getTotalProducts', 'Another extension was overridden');
$db->pdo->exec('UPDATE test_product SET status = 0 WHERE product_id = 1');
check(requestRegistry($db)->model_catalog_product->getTotalProducts($menu) === 1, 'Stale count across requests');
echo "OK: category totals, one batch per store/language, filters, switches, route and request isolation\n";

require "$core/system/library/cache/file.php";
require "$core/system/library/cache.php";
define('DIR_CACHE', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ocn-counts-' . bin2hex(random_bytes(8)) . DIRECTORY_SEPARATOR);
if (!mkdir(DIR_CACHE, 0700)) throw new RuntimeException('Cannot create cache fixture');
$cache = new Opencart\System\Library\Cache('file');
$lookup = static function (array $options = [], string $currency = 'RUB') use ($db,$menu,$cache): int {
	$r = requestRegistry($db);
	$r->cache = $cache;
	$r->session = (object)['data'=>['currency'=>$currency]];
	foreach ($options + ['cache_engine'=>'file'] as $name=>$value) $r->config->set($name,$value);
	$route = 'common/menu';
	$args = [];
	$r->event->trigger('controller/common/menu/before', [&$route,&$args]);
	return $r->model_catalog_product->getTotalProducts($menu);
};
try {
	$start = $db->queries;
	check($lookup() === 1 && $lookup() === 1 && $db->queries === $start+1, 'Miss then hit across registries');
	$file = glob(DIR_CACHE . 'cache.product.ocn_admin.counts.*')[0];
	$value = json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
	check($value['expires'] > time() && $value['expires'] <= time()+60, 'Bounded expiry');
	$value['expires'] = time()-1;
	file_put_contents($file,json_encode($value));
	check($lookup() === 1 && $db->queries === $start+2, 'Ignore stale envelope');
	$start = $db->queries;
	check($lookup(['config_store_id'=>1]) === 2 && $lookup(['config_language_id'=>2]) === 1, 'Store and language cache isolation');
	$lookup(['config_tax'=>1]);
	$lookup(['config_customer_group_id'=>2]);
	$lookup([], 'EUR');
	check($db->queries === $start+5, 'Separate contexts');
	$lookup(['re_catalog_fast'=>0]);
	$lookup(['other_admin_counts'=>0]);
	$lookup(['cache_engine'=>'redis']);
	check($db->queries === $start+8, 'Switches and exact-key adapters');
	$db->pdo->exec('UPDATE test_product SET status=1 WHERE product_id=1');
	$cache->delete('product');
	check($lookup() === 2 && $db->queries === $start+9, 'Product invalidation');
	$cache->delete('product.ocn_admin.counts');
	check($lookup() === 2 && $db->queries === $start+10, 'Category invalidation');
	$lookup(['config_store_id'=>99]);
	$lookup(['config_store_id'=>99]);
	check($db->queries === $start+12, 'Do not cache an empty result');
} finally {
	$cache->clear();
	unset($cache,$lookup);
	rmdir(DIR_CACHE);
}
echo "OK: real file cache, cross-request hit, expiry, contexts, switches, invalidation and empty responses\n";
