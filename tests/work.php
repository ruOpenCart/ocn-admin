<?php
// php tests/work.php - run permission, stale-write and localization checks without a live shop.
declare(strict_types=1);

use Opencart\System\Engine\{Config, Registry};
use Opencart\System\Library\Response;
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Work;
use Opencart\Admin\Model\Extension\OcnAdmin\CatalogWork;

const DB_PREFIX = 'test_';
$core = dirname(__DIR__, 3) . '/upload/system/';
foreach (['registry','model','controller','config'] as $file) require $core . 'engine/' . $file . '.php';
require $core . 'library/response.php';
$package = dirname(__DIR__) . '/ocn_admin.ocmod/admin/';
require $package . 'controller/event/work.php';
require $package . 'model/catalog_work.php';
require $package . 'model/order_work.php';

function check(bool $result, string $message): void {
	if (!$result) throw new RuntimeException($message);
}

function labels(string $filename): array {
	$_ = [];
	require $filename;
	return $_;
}

$ru = labels($package . 'language/ru-ru/event/work.php');
$en = labels($package . 'language/en-gb/event/work.php');
check(array_keys($ru) === array_keys($en), 'RU/EN keys');
check(CatalogWork::ids([6,2,6]) === [2,6], 'Sorted unique IDs');
foreach ([[0],['2'],[[2]],[],[2147483648]] as $bad) {
	try {
		CatalogWork::ids($bad);
		throw new RuntimeException('Unsafe selection');
	} catch (InvalidArgumentException $e) {}
}
check(CatalogWork::valid('price', '99999999999.9999') && !CatalogWork::valid('price', '100000000000.0000'), 'Decimal bounds');
check(!CatalogWork::valid('price', '-0.0010') && !CatalogWork::valid('sku', "A\nB"), 'Reject unsafe values');

$r = new Registry();
$r->set('config', new Config());
foreach (['status','lists','forms'] as $key) $r->get('config')->set('other_admin_' . $key, 1);
$r->set('user', $user = new class {
	public bool $write = true;
	public function isLogged(): bool { return true; }
	public function getId(): int { return 1; }
	public function hasPermission(string $mode, string $route): bool { return $mode !== 'modify' || $this->write; }
});
$r->set('request', $request = (object)['get'=>['user_token'=>'valid'], 'post'=>[], 'server'=>['REQUEST_METHOD'=>'POST']]);
$r->set('session', (object)['data'=>['user_token'=>'valid']]);
$r->set('response', $response = new Response());
$r->set('load', new class {
	public function model(string $route): void {}
	public function language(string $route, string $prefix): void {}
});
$r->set('language', new class($en) {
	public function __construct(private array $labels) {}
	public function all(string $prefix): array { return $this->labels; }
});
$r->set('model_extension_ocn_admin_catalog_work', new class {
	public string $current = 'doc-2';
	public bool $locked = false;
	public function revision(string $kind, int $id, bool $lock): string {
		$this->locked = $lock;
		return $this->current;
	}
	public function product(int $id): array { return ['id'=>$id]; }
});
$r->set('db', $db = new class {
	public array $queries = [];
	public function query(string $sql): void { $this->queries[] = $sql; }
});
$r->set('cache', new class {
	public function delete(string $key): void {}
});

$c = new Work($r);
$request->post['payload'] = '{"kind":"product","id":5,"op":"record"}';
$user->write = false;
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_denied']], 'Write permission on quick edit');
$user->write = true;
$request->get['user_token'] = 'wrong';
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_denied']], 'Token permission');
$request->get['user_token'] = 'valid';
$c->action();
check(json_decode($response->getOutput(), true) === ['id'=>5], 'Valid read for editor');
$request->server['REQUEST_METHOD'] = 'GET';
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_denied']], 'POST required');
$request->server['REQUEST_METHOD'] = 'POST';

$args = [];
$request->post = ['product_id'=>'5', 'ocn_revision'=>'doc-1'];
$route = 'catalog/product.save';
$c->guard($route, $args);
check($route === 'extension/ocn_admin/event/work.conflict' && $db->queries === ['START TRANSACTION','ROLLBACK'], 'Stale editor write rejected');
check($r->get('model_extension_ocn_admin_catalog_work')->locked, 'Authoritative revision loaded under lock');
$route = 'catalog/product.save';
$request->post['ocn_revision'] = 'doc-2';
$c->guard($route, $args);
check($route === 'catalog/product.save', 'Fresh revision proceeds to native editor');
$response->setOutput('{"success":"saved"}');
$r->get('model_extension_ocn_admin_catalog_work')->current = 'doc-3';
$unused = null;
$c->guardedResult($route, $args, $unused);
check(!$r->has('ocn_edit_guard') && end($db->queries) === 'COMMIT'
	&& json_decode($response->getOutput(), true)['ocn_revision'] === 'doc-3', 'Successful save publishes new revision');
$tree = [['id'=>1,'parent_id'=>0], ['id'=>2,'parent_id'=>1], ['id'=>3,'parent_id'=>2], ['id'=>4,'parent_id'=>0]];
check(iterator_to_array(CatalogWork::movedPaths($tree, 2, 4)) === [2=>[4,2],3=>[4,2,3]], 'Descendant paths');
check(iterator_to_array(CatalogWork::movedPaths($tree, 2, 0)) === [2=>[2],3=>[2,3]], 'Root move');
foreach ([2=>'cycle', 3=>'cycle', 99=>'missing', 1=>'conflict'] as $parent => $error) {
	try {
		iterator_to_array(CatalogWork::movedPaths($tree, 2, $parent));
		throw new RuntimeException('Invalid parent accepted');
	} catch (DomainException $e) {
		check($e->getMessage() === $error, 'Invalid parent reason');
	}
}
$r->set('db', $fixture = new class {
	public array $queries = [];
	public array $rows = [];
	public array $urls = [];
	public bool $collision = false;
	public function escape(string $value): string { return $value; }
	public function query(string $sql): object {
		$this->queries[] = $sql;
		if (str_contains($sql, 'information_schema')) return (object)['num_rows'=>3];
		if (str_contains($sql, 'FROM test_seo_url WHERE store_id=')) return (object)['num_rows'=>(int)$this->collision];
		if (str_contains($sql, 'FROM test_seo_url')) return (object)['rows'=>$this->urls];
		if (str_contains($sql, 'COUNT(DISTINCT product_id)')) return (object)['row'=>['total'=>4]];
		if (str_contains($sql, 'FROM test_category_to_store')) return (object)['rows'=>[['category_id'=>2,'store_id'=>0]]];
		if (str_contains($sql, 'JOIN test_language')) return (object)['rows'=>[['category_id'=>3,'code'=>'en-gb']]];
		if (str_contains($sql, 'FROM test_category c')) return (object)['rows'=>$this->rows];
		if (str_contains($sql, 'FROM `test_order`')) return (object)['row'=>['order_id'=>1,'currency_code'=>'USD','currency_value'=>1,'total'=>0]];
		return (object)['rows'=>[]];
	}
});
foreach ($tree as $row) $fixture->rows[] = $row + ['name'=>'Test','sort_order'=>0];
$catalog = new CatalogWork($r);
$r->set('model_extension_ocn_admin_catalog_work', $catalog);
$user->write = false;
$request->post = ['payload'=>'{"op":"tree","kind":"category"}'];
$c->action();
$snapshot = json_decode($response->getOutput(), true);
check(count($snapshot['rows']) === 4, 'Read-only tree');
$request->post['payload'] = json_encode(['op'=>'move','kind'=>'category','id'=>2,'parent_id'=>4,'ack'=>true,'revision'=>$snapshot['revision']]);
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_denied']], 'Read-only move denied');
$user->write = true;
$fixture->rows[0]['sort_order'] = 2;
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_conflict']] && end($fixture->queries) === 'ROLLBACK', 'Stale move');
$fixture->rows[0]['sort_order'] = 0;
$fixture->urls = [];
foreach ([[0,1,'4','new'], [0,1,'1_2','old/middle'], [0,1,'1_2_3','old/middle/end'],
	[0,2,'4','neu'], [0,2,'1_2','alt/mitte'], [1,1,'1_2','flat'], [1,1,'1_2_3','child']] as $index => $url) {
	$fixture->urls[] = ['seo_url_id'=>$index+1] + array_combine(['store_id','language_id','value','keyword'], $url);
}
$preview = $catalog->impact(2,4,$snapshot['revision']);
check($preview['total'] === 4 && count($preview['urls']) === 5 && $preview['paths'][3] === ['1_2_3','4_2_3']
	&& $preview['stores'][0]['store_id'] === 0 && $preview['missing'][0]['code'] === 'en-gb', 'Move impact including SEO translations and stores');
$fixture->collision = true;
check($catalog->impact(2,4,$snapshot['revision'])['conflict'], 'Preview flags collision');
$c->action();
check(json_decode($response->getOutput(), true) === ['error'=>$en['error_seo_conflict']] && end($fixture->queries) === 'ROLLBACK', 'SEO collision aborts move');
$fixture->collision = false;
$c->action();
check(json_decode($response->getOutput(), true) === ['success'=>true] && end($fixture->queries) === 'COMMIT', 'Fresh move');
$updates = array_values(array_filter($fixture->queries, fn($sql) => str_starts_with($sql, 'UPDATE test_seo_url')));
check(count($updates) === 5 && str_contains($updates[0], "'4_2',keyword='new/middle'")
	&& str_contains($updates[1], "'4_2_3',keyword='new/middle/end'") && str_contains($updates[2], "keyword='neu/mitte'")
	&& str_contains($updates[3], "keyword='flat'") && str_contains($updates[4], "keyword='child'"), 'SEO paths across stores and languages');
check(!str_contains(implode("\n", $fixture->queries), 'date_modified'), 'OpenCart 4.1 category columns');
check(str_contains(implode("\n", $fixture->queries), 'FOR UPDATE') && str_contains(implode("\n", $fixture->queries), '(3,4,0),(3,2,1),(3,3,2)'), 'Locked path replacement');
$orders = new Opencart\Admin\Model\Extension\OcnAdmin\OrderWork($r);
$r->set('currency', new class { public function format(float $amount): string { return (string)$amount; } });
check($orders->read(1)['metadata']['priority'] === 'normal', 'Default priority');
$orders->metadata(1, 0, 'test', 'urgent');
check(str_contains(end($fixture->queries), '"priority":"urgent"'), 'Stored priority');
try {
	$orders->metadata(1, 0, 'test', 'pending');
	throw new RuntimeException('Invalid priority accepted');
} catch (InvalidArgumentException $e) {}
echo "OCN Admin work checks passed\n";
