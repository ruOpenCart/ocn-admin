<?php
// Run only via bulk.ps1 with a disposable database.
const DB_PREFIX = 'fixture_';
foreach (['engine/registry','engine/model','library/db','library/db/mysqli'] as $path) require "/system/$path.php";
require '/product.php';
require '/module/model/products.php';
require '/module/model/bulk.php';

function check(bool $ok): void {
	if (!$ok) throw new Exception('Unexpected result at line ' . debug_backtrace()[0]['line']);
}
function rejects(callable $operation, string $reason): void {
	try {
		$operation();
	} catch (RuntimeException $e) {
		check($e->getMessage() === $reason);
		return;
	}
	throw new Exception("Expected $reason");
}

$r = new Opencart\System\Engine\Registry();
$db = new Opencart\System\Library\DB('mysqli','db','fixture',getenv('BULK_DB_PASS'),'fixture','3306');
$r->set('db',$db);
$r->set('load', new class { public function model(string $name): void {} });
$r->set('cache', new class { public function delete(string $name): void { check($name === 'product'); } });
$r->set('config', new class { public function get(string $key): int { return 1; } });
$r->set('user',$user = new class {
	public int $id = 1;
	public function getId(): int { return $this->id; }
});
$r->set('model_catalog_product', new Opencart\Admin\Model\Catalog\Product($r));
$r->set('model_extension_ocn_admin_products', new Opencart\Admin\Model\Extension\OcnAdmin\Products($r));
$m = new Opencart\Admin\Model\Extension\OcnAdmin\Bulk($r);
$db->query("CREATE TABLE fixture_product (product_id INT PRIMARY KEY, price INT, status INT, date_modified DATETIME, variant TEXT, `override` TEXT, image TEXT)");
$db->query("CREATE TABLE fixture_product_description (product_id INT, language_id INT, name VARCHAR(255))");
$db->query("CREATE TABLE fixture_product_to_store (product_id INT, store_id INT)");
$db->query("CREATE TABLE fixture_product_to_category (product_id INT, category_id INT)");
foreach (range(1, 6) as $id) {
	$db->query("INSERT INTO fixture_product VALUES ($id,10,0,NOW(),'','','')");
	$db->query("INSERT INTO fixture_product_description VALUES ($id,1,'Иван &amp; $id')");
	$db->query("INSERT INTO fixture_product_to_store VALUES ($id," . (int)($id > 4) . ")");
}
rejects(fn() => $m->preview('filtered','1',[],[]),'filter');
rejects(fn() => $m->preview('selected','1',[],[]),'empty');
rejects(fn() => $m->preview('selected','1',range(1,1001),[]),'limit');
check($m->preview('filtered','0',[],['filter_status'=>'0'])['total'] === 6);
$p = $m->preview('filtered','1',[],['filter_store_id'=>'0','filter_status'=>'0','filter_no_image'=>'1']);
check($p['count'] === 4 && $p['examples'][0] === 'Иван & 1');
$ticket = $p['ticket'];
$user->id = 2;
rejects(fn() => $m->change($ticket,false,[]),'expired');
$second = $m->preview('selected','1',[1,5,5],[])['ticket'];
$user->id = 1;
$db->query('UPDATE fixture_product SET price=20 WHERE product_id=3');
$db->query('UPDATE fixture_product_to_store SET store_id=0 WHERE product_id=6');
check($m->change($ticket,false,[6]) === ['changed'=>[1,2,4],'skipped'=>[3]]);
rejects(fn() => $m->change($ticket,false,[]),'expired');
rejects(fn() => $m->change($ticket,true,[6]),'expired');
$user->id = 2;
check(!$m->history()['history']);
check($m->change($second,false,[]) === ['changed'=>[5],'skipped'=>[1]]);
$user->id = 1;
check($m->change($ticket,true,[2])['changed'] === [2]);
check(array_column($m->history()['history'][0]['items'],'id') === [1,4]);
$db->query('INSERT INTO fixture_product_to_category VALUES (1,7)');
check($m->change($ticket,true,[1,4]) === ['changed'=>[4],'skipped'=>[1]]);
check($db->query("SELECT GROUP_CONCAT(product_id ORDER BY product_id) AS ids FROM fixture_product WHERE status=1")->row['ids'] === '1,5');
$db->query('UPDATE fixture_ocn_admin_bulk SET expires=1');
rejects(fn() => $m->change($ticket,true,[1]),'expired');
check(!$m->history()['history']);
echo "Bulk product status OK\n";
