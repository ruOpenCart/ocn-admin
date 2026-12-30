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
echo "OCN Admin work checks passed\n";
