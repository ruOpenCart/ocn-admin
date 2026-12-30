<?php
// Loaded by bulk.php in the disposable MariaDB fixture.
$r->set('cache', new class { public function delete(string $name): void {} });
$db->query("CREATE TABLE fixture_category (category_id INT PRIMARY KEY, parent_id INT, sort_order INT, status INT)");
$db->query("CREATE TABLE fixture_category_description (category_id INT, language_id INT, name TEXT)");
$db->query("CREATE TABLE fixture_language (language_id INT, code TEXT, status INT)");
$db->query("INSERT INTO fixture_language VALUES (1,'ru-ru',1),(2,'en-gb',1)");
$db->query("CREATE TABLE fixture_category_path (category_id INT, path_id INT, level INT, PRIMARY KEY(category_id,path_id))");
foreach (['filter','to_layout','to_store'] as $suffix) $db->query("CREATE TABLE fixture_category_$suffix (category_id INT, store_id INT)");
$db->query("CREATE TABLE fixture_seo_url (seo_url_id INT AUTO_INCREMENT PRIMARY KEY, store_id INT, language_id INT, `key` VARCHAR(64), value VARCHAR(255), keyword VARCHAR(768))");
$db->query("INSERT INTO fixture_category VALUES (1,0,0,1),(2,1,0,1),(3,2,0,1)");
$db->query("INSERT INTO fixture_category_path VALUES (1,1,0),(2,1,0),(2,2,1),(3,1,0),(3,2,1),(3,3,2)");
foreach ([0,1] as $store) {
	$db->query("INSERT INTO fixture_category_to_store VALUES (1,$store),(2,$store),(3,$store)");
	foreach ([1=>'ru',2=>'en'] as $lang=>$prefix) {
		$paths = $store ? ['a','b','c'] : ['a','a/b','a/b/c'];
		foreach (['1','1_2','1_2_3'] as $i=>$value) {
			$db->query("INSERT INTO fixture_seo_url VALUES (NULL,$store,$lang,'path','$value','$prefix-$paths[$i]')");
		}
	}
}
$snapshot = fn() => [
	$db->query("SELECT * FROM fixture_category ORDER BY category_id")->rows,
	$db->query("SELECT * FROM fixture_category_path ORDER BY category_id,level")->rows,
	$db->query("SELECT * FROM fixture_seo_url ORDER BY seo_url_id")->rows
];
$move = fn(int $parent) => $catalog->moveCategory(2,$parent,$catalog->tree()['revision']);
$before = $snapshot();
$move(0);
$markers = fn() => $db->query("SELECT * FROM fixture_ocn_admin_flat_url ORDER BY store_id,language_id")->rows;
$saved = $markers();
check(count($saved) === 2);
$preview = $catalog->impact(2,1,$catalog->tree()['revision']);
check(!$preview['conflict'] && in_array([1,1,'ru-b','ru-b'],$preview['urls'],true));
check(in_array([0,2,'b','en-a/b'],$preview['urls'],true) && $markers() === $saved);
$db->query("INSERT INTO fixture_seo_url VALUES (NULL,1,2,'path','1_2_3','collision')");
$blocked = $snapshot();
try {
	$move(1);
	throw new Exception('Second store collision accepted');
} catch (DomainException $e) {
	check($e->getMessage() === 'seo_conflict' && $snapshot() === $blocked && $markers() === $saved);
}
$db->query("DELETE FROM fixture_seo_url WHERE keyword='collision'");
$move(1);
$after = $snapshot();
foreach ($before[2] as $i=>$url) {
	if ($url !== $after[2][$i]) echo json_encode([$url,$after[2][$i]]) . "\n";
}
check($before === $after && !$markers());
echo "RU/EN flat and hierarchical branch round trip and second-store collision rollback OK\n";

$other = new Opencart\System\Library\DB('mysqli','db','fixture',getenv('BULK_DB_PASS'),'fixture','3306');
foreach (['1_2','1_2_3','1_20'] as $path) {
	foreach ([1,2] as $lang) {
		$revision = $catalog->revision('category',2);
		$other->query("INSERT INTO fixture_seo_url VALUES (NULL,2,$lang,'path','$path','new-$lang-$path')");
		$db->query('START TRANSACTION');
		check(($revision !== $catalog->revision('category',2,true)) === ($path !== '1_20'));
		$db->query('ROLLBACK');
	}
}
echo "RU/EN concurrent category and child SEO edits detected, unrelated sibling ignored\n";

require '/system/library/cart/currency.php';
$db->query("ALTER TABLE fixture_user ADD username VARCHAR(32)");
$db->query("CREATE TABLE fixture_currency (currency_id INT, title TEXT, code TEXT, symbol_left TEXT, symbol_right TEXT, decimal_place INT, value DECIMAL(15,8))");
$db->query("INSERT INTO fixture_currency VALUES (1,'Dollar','USD','$','',2,7)");
$db->query("CREATE TABLE fixture_order_product (order_id INT, order_product_id INT, product_id INT, name TEXT, model TEXT, quantity INT, price INT, total INT, tax INT)");
$db->query("CREATE TABLE fixture_order_option (order_id INT, order_product_id INT, order_option_id INT, name TEXT, value TEXT, type TEXT)");
$db->query("INSERT INTO fixture_order_product VALUES (1,1,1,'Item','Demo',3,10,30,2)");
$db->query("UPDATE fixture_order SET total=30 WHERE order_id=1");
$r->set('config', $config = new class {
	public int $tax = 0;
	public function get(string $key): int { return $key === 'config_tax' ? $this->tax : 1; }
});
foreach (['ru-ru'=>',','en-gb'=>'.'] as $locale=>$decimal) {
	$r->set('language', new class($decimal) {
		public function __construct(private string $decimal) {}
		public function get(string $key): string { return $key === 'decimal_point' ? $this->decimal : ' '; }
	});
	$r->set('currency', new Opencart\System\Library\Cart\Currency($r));
	$config->tax = 0;
	$record = $order->read(1);
	check($record['order']['total'] === '$45'.$decimal.'00');
	$item = $record['products'][0];
	check((int)$item['quantity'] === 3 && $item['price'] === '$15'.$decimal.'00' && $item['total'] === '$45'.$decimal.'00');
	$config->tax = 1;
	$item = $order->read(1)['products'][0];
	check($item['price'] === '$18'.$decimal.'00' && $item['total'] === '$54'.$decimal.'00');
	check((float)$order->products(1)[0]['price'] === 10.0);
	echo "$locale saved exchange rate 1.5 vs current 7, tax on/off and raw amounts OK\n";
}
