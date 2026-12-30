<?php
// Run php tests/views.php in the OCN Admin checkout. No live shop or network.
use Opencart\System\Engine;
use Opencart\Admin\Model\Extension\OcnAdmin\Views;
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Views as ViewsController;

const DB_PREFIX = 'unit_';
$core = dirname(__DIR__, 3) . '/upload/system';
require "$core/storage/vendor/autoload.php";
foreach (['registry', 'controller', 'model', 'config'] as $file) require "$core/engine/$file.php";
$base = __DIR__ . '/../ocn_admin.ocmod/admin';
require "$base/model/views.php";
require "$base/controller/event/views.php";

function verify(bool $condition, string $name): void {
	if (!$condition) throw new RuntimeException($name);
}
function denied(callable $action, string $reason): void {
	try {
		$action();
	} catch (DomainException | InvalidArgumentException $e) {
		verify($e->getMessage() === $reason, $e->getMessage() . ' instead of ' . $reason);
		return;
	}
	throw new RuntimeException('Expected rejection ' . $reason);
}

$r = new Engine\Registry();
$r->config = new Engine\Config();
$r->config->set('other_admin_status', 1);
$r->config->set('other_admin_lists', 1);
$r->user = new class {
	public int $id = 7;
	public int $group = 3;
	public bool $manage = false;
	public function getGroupId(): int { return $this->group; }
	public string $deny = '';
	public function getId(): int { return $this->id; }
	public function isLogged(): bool { return $this->id > 0; }
	public function hasPermission(string $mode, string $route): bool { return ($mode === 'access' || $this->manage) && $route !== $this->deny; }
};
// Adapt MySQL metadata, DDL and conflict syntax to the memory database.
$r->db = new class {
	private PDO $pdo;
	private int $affected = 0;
	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->exec('CREATE TABLE unit_store (store_id INTEGER PRIMARY KEY); INSERT INTO unit_store VALUES (5)');
	}
	public function escape(string $text): string { return substr($this->pdo->quote($text), 1, -1); }
	public function getLastId(): int { return (int)$this->pdo->lastInsertId(); }
	public function countAffected(): int { return $this->affected; }
	public function query(string $sql): object {
		if (str_contains($sql, 'information_schema.tables')) $sql = "SELECT 1 FROM sqlite_master WHERE name='unit_ocn_admin_views'";
		if (str_starts_with($sql, 'CREATE TABLE')) $sql = 'CREATE TABLE unit_ocn_admin_views (view_id INTEGER PRIMARY KEY, user_id INT, store_id INT, kind TEXT, name TEXT, payload TEXT, UNIQUE (user_id,store_id,kind,name))';
		$sql = str_replace('ON DUPLICATE KEY UPDATE view_id=view_id', 'ON CONFLICT DO NOTHING', $sql);
		$stmt = $this->pdo->query($sql);
		$this->affected = $stmt->rowCount();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		return (object)['num_rows' => count($rows), 'rows' => $rows, 'row' => $rows[0] ?? []];
	}
};

$m = new Views($r);
$cols = $m->page('product', '')['columns'];
$cols = ['price'=>'1', 'image'=>'0'] + $cols;
$filters = ['filter_name'=>"A&B's", 'filter_status'=>'0', 'filter_no_seo'=>'1', 'sort'=>'p.quantity', 'order'=>'DESC'];
$id = $m->save('product', '0', '<Проверка>', $filters, $cols, ['price'=>'140']);
verify($id > 0 && $m->read('product', '0', $id) === ['filters'=>$filters, 'columns'=>$cols, 'widths'=>['price'=>140]], 'product round trip');
verify($m->page('product', '0', $id)['columns'] === $cols, 'columns and order persisted');
verify($m->page('product', '0', $id)['widths'] === ['price'=>140], 'width persisted');
denied(fn() => $m->save('product', '0', 'bad width', [], $cols, ['price'=>'801']), 'invalid');
denied(fn() => $m->save('product', '0', '<Проверка>', [], $cols), 'duplicate');
foreach (['', '5'] as $shop) {
	verify($m->page('product', $shop, $id)['current'] === 0, 'scope isolation');
	denied(fn() => $m->read('product', $shop, $id), 'missing');
}
denied(fn() => $m->read('order', '0', $id), 'missing');
denied(fn() => $m->page('order', '7'), 'permission');
denied(fn() => $m->page('order', '-1'), 'invalid');
$r->user->id = 8;
denied(fn() => $m->remove('product', '0', $id), 'missing');
denied(fn() => $m->read('product', '0', $id), 'missing');
$r->user->id = 7;
foreach (['catalog/product','extension/ocn_admin/other/admin'] as $route) {
	$r->user->deny = $route;
	denied(fn() => $m->read('product', '0', $id), 'permission');
	denied(fn() => $m->page('product', '0', $id), 'permission');
}
$r->user->deny = '';
foreach (['user_token', 'route', 'filter_store_id', 'page', 'filter_source', 'order', 'sort'] as $bad) {
	denied(fn() => $m->save('product', '0', 'invalid', [$bad=>'unknown'], $cols), 'invalid');
}
denied(fn() => $m->save('product', '', 'invalid', [], ['name'=>'0'] + $cols), 'invalid');
$orders = ['filter_period'=>'7d', 'filter_source'=>'quick', 'filter_payment_method'=>'cod', 'filter_order_status'=>'1,2'];
denied(fn() => $m->save('order', '5', 'bad date', ['filter_date_from'=>'2026-02-29'], $m->page('order','5')['columns']), 'invalid');
$oid = $m->save('order', '5', 'Orders', $orders, $m->page('order', '5')['columns']);
verify($m->read('order', '5', $oid)['filters'] === $orders, 'relative filters persisted');

$r->model_extension_ocn_admin_views = $m;
$r->load = new class {
	public function model(string $route): void {}
	public function language(string $route): void {}
};
$r->language = new class {
	public function get(string $key): string { return $key; }
};
$r->response = new class {
	public array $json;
	public function addHeader(string $header): void {}
	public function setOutput(string $body): void { $this->json = json_decode($body, true, 8, JSON_THROW_ON_ERROR); }
};
$r->session = (object)['data'=>['user_token'=>'test']];
$r->request = (object)['get'=>['user_token'=>'wrong'], 'server'=>['REQUEST_METHOD'=>'POST'], 'post'=>['op'=>'apply','type'=>'product','id'=>(string)$id,'store'=>'0']];
$c = new ViewsController($r);
$c->action();
verify($r->response->json['error'] === 'view_error_permission', 'token required');
$r->request->get['user_token'] = 'test';
$r->request->server['REQUEST_METHOD'] = 'GET';
$c->action();
verify($r->response->json['error'] === 'view_error_permission', 'POST required');
$r->request->server['REQUEST_METHOD'] = 'POST';
$c->action();
verify($r->response->json['filters'] === $filters, 'apply approved query only');
$r->request->post['op'] = 'delete';
$c->action();
verify($r->response->json['error'] === 'view_error_invalid', 'delete confirmation required');
$r->request->post['ocn_risk_ack'] = '1';
$c->action();
verify($r->response->json['deleted'] === $id, 'delete confirmed');
denied(fn() => $m->read('product', '0', $id), 'missing');

denied(fn() => $m->save('product','0','Team',$filters,$cols,[],true), 'permission');
$r->user->manage = true;
$role = $m->save('product','0','Team',$filters,$cols,[],true);
$r->user->manage = false;
$r->user->id = 17;
verify($m->read('product','0',$role)['filters'] === [], 'No personal filters in team columns');
denied(fn() => $m->remove('product','0',$role), 'missing');
denied(fn() => $m->read('product','5',$role), 'missing');
$r->user->group++;
denied(fn() => $m->read('product','0',$role), 'missing');

$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader("$base/view/template"), ['autoescape'=>false, 'strict_variables'=>true]);
foreach (['ru-ru', 'en-gb'] as $locale) {
	$_ = [];
	require "$base/language/$locale/event/views.php";
	$html = $twig->render('event/views.twig', $_ + [
		'version'=>1, 'current'=>1, 'type'=>'product', 'store'=>'0', 'required'=>'name', 'columns'=>$cols,
		'items'=>[['name'=>'<Test>', 'view_id'=>1]], 'labels'=>array_combine(array_keys($cols), array_keys($cols))
	]);
	verify(str_contains($html, '&lt;Test&gt;') && !str_contains($html, '<Test>'), 'escaped option ' . $locale);
	verify(str_contains($html, $_['view_save']) && str_contains($html, $_['view_confirm']), 'translations ' . $locale);
}
echo "Saved views OK\n";
