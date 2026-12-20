<?php
// php tests/search.php — run with pdo_sqlite, no shop or network required.
use Opencart\System\Engine\Registry;
use Opencart\Admin\Model\Extension\OcnAdmin\Search;
const DB_PREFIX = 'demo_';
$root = dirname(__DIR__, 3) . '/upload/system/engine/';
require $root . 'registry.php';
require $root . 'model.php';
require __DIR__ . '/../ocn_admin.ocmod/admin/model/search.php';

function verify(bool $condition, string $case): void {
	if (!$condition) {
		throw new RuntimeException($case);
	}
}

$r = new Registry();
$r->db = new class {
	public PDO $connection;
	public int $count = 0;
	public function escape(string $value): string {
		return substr($this->connection->quote($value), 1, -1);
	}
	public function query(string $sql): object {
		$this->count++;
		return (object)['rows' => $this->connection->query($sql)->fetchAll(PDO::FETCH_ASSOC)];
	}
};
$db = $r->db->connection = new PDO('sqlite::memory:');
$db->sqliteCreateFunction('CONCAT_WS', fn($separator, ...$parts) => implode($separator, $parts));
$db->exec("
	CREATE TABLE demo_product(product_id INTEGER, master_id INTEGER, model TEXT);
	INSERT INTO demo_product VALUES (1,0,'Model-100'), (2,1,'OCN-200');
	CREATE TABLE demo_product_description(product_id INTEGER, language_id INTEGER, name TEXT);
	INSERT INTO demo_product_description VALUES (1,1,'Test 100%'),(2,1,'Variant'),(2,2,'Other language');
	CREATE TABLE demo_product_code(product_id INTEGER, code TEXT, value TEXT);
	INSERT INTO demo_product_code VALUES (2,'SKU','OCN_01'),(2,'SKU','OCN_01'),(1,'EAN','OCN_01');
	CREATE TABLE demo_category(category_id INTEGER, parent_id INTEGER);
	INSERT INTO demo_category VALUES (2,1);
	CREATE TABLE demo_category_description(category_id INTEGER, language_id INTEGER, name TEXT);
	INSERT INTO demo_category_description VALUES (2,1,'Test category'),(1,1,'Parent');
	CREATE TABLE demo_order(order_id INTEGER, firstname TEXT, lastname TEXT, order_status_id INTEGER);
	INSERT INTO demo_order VALUES (7,'Test','Order',1), (8,'Test','Draft',0);
	CREATE TABLE demo_customer(customer_id INTEGER, firstname TEXT, lastname TEXT, email TEXT);
	INSERT INTO demo_customer VALUES (1,'Test','Customer','demo@example.invalid');
");
$r->session = (object)['data' => ['user_token' => 'test']];
$r->load = $r->user = $r->language = $r->config = $r->url = new class {
	public array $routes = [];
	public function isLogged(): bool { return true; }
	public function language(string $file): void {}
	public function get(string $key): string { return $key === 'config_language_id' ? '1' : $key; }
	public function hasPermission(string $type, string $route): bool {
		return $type === 'access' && in_array($route, $this->routes, true);
	}
	public function link(string $route, array $args): string {
		unset($args['user_token']);
		return $route . '?' . http_build_query($args);
	}
};
$search = new Search($r);
verify(!$search->find('test') && !$r->db->count, 'No queries for inaccessible sections');
$r->user->routes = ['catalog/category'];
$results = $search->find('test');
verify(count($results) === 1 && $r->db->count === 1 && $results[0]['detail'] === 'Parent · #2', 'Category scope');
$r->user->routes = ['catalog/product', 'catalog/category', 'customer/customer', 'sale/order'];
verify(count($search->find('Test')) === 4, 'All sections');
verify($search->find('#7')[0]['label'] === '#7' && !$search->find('#8'), 'Order number and draft');
verify($search->find('demo@')[0]['label'] === 'Test Customer', 'Customer email');
verify(!$search->find('%%') && !$search->find('___') && !$search->find('Other language'), 'Wildcards and locale');
$sku = $search->find('OCN_01');
verify(count($sku) === 1 && str_contains($sku[0]['href'], 'master_id=1'), 'SKU and variant link');
verify(!$search->find('x') && !$search->find(str_repeat('a', 81)), 'Length');
echo "Search checks passed.\n";
