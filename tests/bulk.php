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
	public bool $manage = true;
	public function hasPermission(string $mode, string $route): bool {return $this->manage;}
	public function getId(): int { return $this->id; }
});
$r->set('model_catalog_product', new Opencart\Admin\Model\Catalog\Product($r));
$r->set('model_extension_ocn_admin_products', new Opencart\Admin\Model\Extension\OcnAdmin\Products($r));
$m = new Opencart\Admin\Model\Extension\OcnAdmin\Bulk($r);
$db->query("CREATE TABLE fixture_product (product_id INT PRIMARY KEY, price INT, status INT, date_modified DATETIME, variant TEXT, `override` TEXT, image TEXT, model TEXT, manufacturer_id INT)");
$db->query("CREATE TABLE fixture_product_description (product_id INT, language_id INT, name VARCHAR(255))");
$db->query("CREATE TABLE fixture_product_to_store (product_id INT, store_id INT)");
$db->query("CREATE TABLE fixture_product_to_category (product_id INT, category_id INT)");
foreach (range(1, 6) as $id) {
	$db->query("INSERT INTO fixture_product VALUES ($id,10,0,NOW(),'','','','model',0)");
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

require '/module/model/order_work.php';
require '/module/model/catalog_work.php';
$db->query("CREATE TABLE fixture_order (order_id INT PRIMARY KEY, store_id INT, order_status_id INT, date_added DATETIME, date_modified DATETIME, total INT, store_name TEXT, language_code TEXT, currency_code TEXT, currency_value DECIMAL(15,8))");
$db->query("CREATE TABLE fixture_order_status (order_status_id INT, language_id INT, name TEXT)");
$db->query("CREATE TABLE fixture_order_history (order_id INT, order_history_id INT)");
$db->query("CREATE TABLE fixture_user (user_id INT PRIMARY KEY, status INT)");
$db->query("INSERT INTO fixture_user VALUES (1,1),(2,1)");
$db->query("CREATE TABLE fixture_store (store_id INT PRIMARY KEY)");
$db->query("INSERT INTO fixture_store VALUES (1)");
foreach ([[1,0,1],[2,0,1],[3,1,1],[4,0,2]] as [$id,$store,$status]) {
	$db->query("INSERT INTO fixture_order VALUES ($id,$store,$status,'2026-01-01 06:00:00',NOW(),10,'Demo','ru-ru','USD',1.5)");
}
$r->set('model_setting_setting',new class {
	private array $data = [];
	public function getSetting(string $code,int $store): array {
		return $code === 'config' ? ['config_order_status_id'=>1,'config_timezone'=>'Asia/Tokyo'] : ($this->data[$store] ?? []);
	}
	public function editSetting(string $code,array $data,int $store): void { $this->data[$store]=$data; }
});
$order = new Opencart\Admin\Model\Extension\OcnAdmin\OrderWork($r);
$order->assign(1,1,'','urgent',0);
$user->id = 2;
try { $order->assign(1,2,'','low',0); throw new Exception('Expected stale assignment'); }
catch (DomainException $e) { check($e->getMessage()==='conflict'); }
check(!$order->inbox(0,'mine')['rows']);
check(count($order->inbox(0,'free')['rows'])===1);
check(count($order->inbox(0,'urgent')['rows'])===1);
check(count($order->inbox(0,'late')['rows'])===2);
$user->manage=false;
try { $order->inbox(0,'alerts',10); throw new Exception('Expected permissions'); }
catch (DomainException $e) { check($e->getMessage()==='denied'); }
$user->id=1;
$user->manage=true;
check($order->inbox(0,'alerts',10)['rows'][0]['due']==='2026-01-01 16:00 JST');
check($order->inbox(1,'late')['hours']===24);
$db->query('ALTER TABLE fixture_product MODIFY price DECIMAL(15,4)');
$catalog = new Opencart\Admin\Model\Extension\OcnAdmin\CatalogWork($r);
$spec = ['op'=>'amount','value'=>'5'];
$rows = $catalog->bulkPreview([1,2,3],$spec);
$db->query('UPDATE fixture_product SET price=9 WHERE product_id=3');
check($catalog->bulkApply($rows,$spec)['skipped']===[3]);
$db->query('UPDATE fixture_product SET price=11 WHERE product_id=2');
$batch = $catalog->recent()[0];
check((int)$batch['total']===2);
check($catalog->undoPrices((int)$batch['batch_id'])['changed']===[1]);
check((int)$db->query('SELECT price FROM fixture_product WHERE product_id=2')->row['price']===11);
echo "Queue, stale assignments, roles, stores and safe price restore OK\n";
require '/work_db.php';
