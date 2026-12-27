<?php
// php ocn/admin/tests/orders.php — OpenCart event routing and isolated SQLite fixtures.
use Opencart\System\Engine;

const DB_PREFIX = 'test_';
const HTTP_SERVER = 'https://example.invalid/admin/';
$core = dirname(__DIR__, 3) . '/upload';
foreach (['registry', 'model', 'controller', 'event', 'action', 'proxy', 'config', 'factory', 'loader'] as $file) {
	require "$core/system/engine/$file.php";
}
require "$core/system/library/language.php";
require "$core/admin/model/sale/order.php";
$package = dirname(__DIR__) . '/ocn_admin.ocmod/admin/';
require $package . 'controller/event/orders.php';
require $package . 'model/other/orders.php';

function check(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

$r = new Engine\Registry();
$r->request = (object)['get' => []];
$r->user = new class {
	public bool $allowed = true;
	public function hasPermission(string $action, string $route): bool {
		return $this->allowed && $action === 'access' && $route === 'sale/order';
	}
};
$r->config = new Engine\Config();
$r->config->set('application', 'Admin');
$r->config->set('other_admin_status', 1);
$r->config->set('other_admin_lists', 1);
$r->config->set('config_language_id', 1);
$r->factory = new Engine\Factory($r);
$r->event = new Engine\Event($r);
$r->load = new Engine\Loader($r);
$r->load->model('sale/order');
$r->language = new Opencart\System\Library\Language('ru-ru');
$r->language->addPath($core . '/admin/language/');
$r->language->addPath('extension/ocn_admin', $package . 'language/');
foreach (['getOrders', 'getTotalOrders'] as $method) {
	$r->event->register("model/sale/order.$method/before", new Engine\Action('extension/ocn_admin/event/orders.filter'));
}
foreach (['order','order_list'] as $view) {
	$r->event->register("view/sale/$view/after", new Engine\Action('extension/ocn_admin/event/orders'));
}
$r->event->register('view/sale/order_info/before', new Engine\Action('extension/ocn_admin/event/orders.back'));
$r->db = new class {
	public PDO $pdo;
	public string $sql = '';
	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->sqliteCreateFunction('LOWER', fn($s) => mb_strtolower((string)$s, 'UTF-8'));
		$this->pdo->sqliteCreateFunction('CONCAT', fn(...$s) => implode('', $s));
		$this->pdo->sqliteCreateFunction('CONCAT_WS', fn($separator, ...$s) => implode($separator, $s));
		$this->pdo->sqliteCreateFunction('JSON_UNQUOTE', fn($s) => $s);
	}
	public function escape(string $value): string {
		return str_replace("'", "''", $value);
	}
	public function query(string $sql): object {
		$this->sql = $sql;
		if (str_contains($sql, 'information_schema.COLUMNS')) {
			check(str_contains($sql, "TABLE_NAME = 'test_ocn_quick_order'"), 'Only inspect Quick Order metadata');
			$sql = "SELECT COUNT(*) AS found FROM pragma_table_info('test_ocn_quick_order') WHERE name IN ('store_id', 'order_id')";
		}
		$rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		return (object)['rows' => $rows, 'row' => $rows[0] ?? []];
	}
};

$db = $r->db->pdo;
$db->exec("
	CREATE TABLE test_order_status(order_status_id INT, language_id INT, name TEXT);
	INSERT INTO test_order_status VALUES (1,1,'New'),(1,2,'Other'),(2,1,'Done');
	CREATE TABLE test_order(order_id INTEGER PRIMARY KEY, firstname TEXT, lastname TEXT, order_status_id INT,
		store_name TEXT, custom_field TEXT, payment_method TEXT, payment_custom_field TEXT, shipping_method TEXT,
		shipping_custom_field TEXT, total REAL, currency_code TEXT, currency_value REAL, date_added TEXT, date_modified TEXT,
		store_id INT, customer_id INT, telephone TEXT, email TEXT)");
$insert = $db->prepare("INSERT INTO test_order VALUES (?, 'Test', 'Buyer', ?, 'Shop', '{}', ?, '{}', ?, '{}',
	100, 'RUB', 1, '2025-01-07', '2025-02-03', ?, 7, ?, ?)");
$payment = json_encode(['name' => 'Карта банка', 'code' => 'card.method']);
$shipping = json_encode(['name' => 'Курьер', 'code' => 'flat.flat', 'cost' => 9988]);
$insert->execute([11,1,$payment,$shipping,0,'+7 (000) 000-00-11','test_1@example.invalid']);
$insert->execute([12,2,$payment,$shipping,1,'+7 000 000 00 12','testX1@example.invalid']);
$insert->execute([13,0,$payment,$shipping,0,'+7 000 000 00 13','test3@example.invalid']);
$insert->execute([14,1,'legacy','',0,'none','other@example.invalid']);
$data = ['start' => 0, 'limit' => 1, 'sort' => 'o.order_id', 'order' => 'DESC', 'filter_order_status_id' => ''];
$order = $r->model_sale_order;
foreach ([
	['filter_payment_method','КАРТА',2,12],
	['filter_shipping_method','курь',2,12],
	['filter_shipping_method','flat.flat',2,12],
	['filter_shipping_method','9988',0,null],
	['filter_email','TEST_1@',1,11],
	['filter_email',"%' OR 1=1 --",0,null],
	['filter_telephone','7 (000) 0000011',1,11],
	['filter_telephone','abc',0,null],
	['filter_payment_method','legacy',1,14]
] as [$key,$term,$total,$id]) {
	$r->request->get = ['route' => 'sale/order.list', $key => $term];
	$rows = $order->getOrders($data);
	check(($rows[0]['order_id'] ?? null) === $id && count($rows) <= 1, "Page $key / $term");
	check($order->getTotalOrders($data) === $total, "Count $key / $term");
}
$r->request->get = ['route'=>'sale/order','filter_telephone'=>'000','filter_email'=>'example','filter_payment_method'=>'card','filter_shipping_method'=>'flat'];
check($order->getOrders(['start'=>1] + $data)[0]['payment_method']['name'] === 'Карта банка', 'Offset and JSON');
check($order->getTotalOrders(['filter_store_id'=>0,'filter_customer'=>'Buyer','filter_date_from'=>'2025-01-07','filter_total'=>'100'] + $data) === 1, 'Native filters');
check($order->getTotalOrders(['filter_order_status_id'=>0] + $data) === 1, 'Missing status');
check($order->getTotalOrders(['filter_order_status'=>'1,2'] + $data) === 2, 'Multiple statuses');
check($order->getTotalOrders(['filter_date_modified_to'=>'2025-01-01'] + $data) === 0, 'Modified date');
check($order->getTotalOrders(['filter_customer_id'=>42] + $data) === 0, 'Customer ID');
check($order->getTotalOrders() === 3, 'Dashboard call must stay native');
$r->request->get['route'] = 'report/order';
check($order->getTotalOrders($data) === 3, 'Unrelated route');
$r->request->get['route'] = 'sale/order';
$r->user->allowed = false;
check($order->getTotalOrders($data) === 3, 'Permission guard');
$r->user->allowed = true;
foreach (['other_admin_status', 'other_admin_lists'] as $switch) {
	$r->config->set($switch, 0);
	check($order->getTotalOrders($data) === 3, 'Disabled switch');
	$r->config->set($switch, 1);
}
$r->request->get = ['route'=>'sale/order.list', 'filter_source'=>'quick'];
check(!$order->getOrders($data) && !$order->getTotalOrders($data), 'Quick Order not installed');
$r->request->get['filter_source'] = 'regular';
check($order->getTotalOrders($data) === 3, 'All orders regular without Quick Order');
$db->exec("CREATE TABLE test_ocn_quick_order(store_id INT, order_id INT);
	INSERT INTO test_ocn_quick_order VALUES (0,11),(0,11),(0,12),(0,13)");
check($order->getTotalOrders($data) === 2 && $order->getOrders(['start'=>1]+$data)[0]['order_id'] === 12, 'Order ID from a different store');
$r->request->get['filter_source'] = 'quick';
check($order->getTotalOrders($data) === 1 && $order->getOrders($data)[0]['order_id'] === 11, 'Source does not multiply orders');
check($order->getTotalOrders(['filter_store_id'=>'0']+$data) === 1 && !$order->getTotalOrders(['filter_store_id'=>1]+$data), 'Store zero and second store');
check($order->getTotalOrders(['filter_order_status_id'=>0]+$data) === 1, 'Quick Order missing status');
$today = new DateTimeImmutable('today');
$set = $db->prepare("UPDATE test_order SET date_added = ? WHERE order_id = ?");
foreach (['today'=>0,'yesterday'=>-1,'7d'=>-6,'30d'=>-29,'month'=>1-(int)$today->format('j')] as $period => $days) {
	$r->request->get = ['route'=>'sale/order.list','filter_period'=>$period];
	$set->execute([$today->modify("$days days")->format('Y-m-d 00:00:00'),11]);
	$set->execute([$today->modify("$days days")->modify('-1 second')->format('Y-m-d H:i:s'),12]);
	$end = $period === 'yesterday' ? $today : $today->modify('+1 day');
	$set->execute([$end->format('Y-m-d 00:00:00'),14]);
	check($order->getTotalOrders($data) === 1 && $order->getOrders($data)[0]['order_id'] === 11, "Half-open range $period");
	$set->execute([$end->modify('-1 second')->format('Y-m-d H:i:s'),14]);
	check($order->getTotalOrders($data) === 2, "Last second $period");
	$r->request->get += ['filter_source'=>'quick','filter_shipping_method'=>'flat','filter_payment_method'=>'card'];
	check($order->getTotalOrders($data) === 1, "Combined $period");
}
$r->request->get = ['route'=>'sale/order','ocn_view'=>'17','filter_source'=>'quick','filter_period'=>'7d','filter_email'=>'a+b@example.invalid','filter_payment_method'=>'&quot;&gt;&lt;abc','filter_date_modified_from'=>'2025-01-01'];
$base = HTTP_SERVER . 'index.php?route=';
$route = 'sale/order_list';
$view = ['pagination'=>'<ul class="pagination"><li><a href="' . $base . 'sale/order.list&amp;page=2">2</a></li></ul>', 'results'=>'1–20'];
$view['orders'] = [
	['payment_method'=>['name'=>'Card'], 'shipping_method'=>'"><Express>'],
	['payment_method'=>['name'=>'Card'], 'shipping_method'=>'']
];
$html = '<form id="form-order" data-oc-load="' . $base . 'sale/order.list"><div class="table-responsive"><a href="' . $base . 'sale/order.info&amp;order_id=11">Order</a></div>' . $view['pagination'] . '</form>';
$r->event->trigger("view/$route/after", [&$route,&$view,&$html]);
check(substr_count($html, 'class="pagination"') === 2 && substr_count($html, 'filter_email=a%2Bb%40example.invalid') === 4, 'Pagination and links');
check(substr_count($html, 'ocn_view=17') === 4 && substr_count($html, 'filter_source=quick') === 4 && substr_count($html, 'filter_period=7d') === 4, 'Pagination retains quick filters and view ID');
check(substr_count($html, 'value="Card"') === 1 && str_contains($html, '&quot;&gt;&lt;Express&gt;'), 'Escape and deduplicate method suggestions');
check(str_contains($html, 'order_id=11') && str_contains($html,'page=2'), 'Native URL parameters');
$route = 'sale/order_info';
$view = ['back'=>$base . 'sale/order&amp;page=2','breadcrumbs'=>[['href'=>$base . 'common/dashboard'],['href'=>$base . 'sale/order']]];
$r->event->trigger("view/$route/before", [&$route,&$view]);
check(str_contains($view['back'], 'ocn_view=17') && str_contains($view['back'], 'filter_source=quick') && str_contains($view['back'], 'filter_period=7d'), 'Return retains quick filters and view ID');
check(str_contains($view['back'], 'filter_date_modified_from=2025-01-01') && str_contains($view['breadcrumbs'][1]['href'], 'filter_email=') && !str_contains($view['breadcrumbs'][0]['href'], 'filter_email='), 'Return links');
$route = 'sale/order';
$view = ['add'=>$base . 'sale/order.info'];
$html = '<head></head>' . file_get_contents($core . '/admin/view/template/sale/order.twig');
$r->event->trigger("view/$route/after", [&$route,&$view,&$html]);
check(str_contains($html, 'class="ocn-orders-grid"') && str_contains($html, 'Телефон') && str_contains($html,'value="&quot;&gt;&lt;abc"'), 'Fields, translation and escaping');
check(str_contains($html,'col-12 d-none d-lg-block') && !str_contains($html,'col-lg-9 col-md-12'), 'Full-width list and native mobile toggle');
check(str_contains($html,'id="button-invoice"') && str_contains($html,'id="button-shipping"') && str_contains($html,'formaction="{{ delete }}"'), 'Stock controls');
check(str_contains($html, 'value="quick" selected') && str_contains($html, 'value="7d" selected') && str_contains($html, 'list="ocn-payment_method"'), 'Selected filters');
$r->request->get = ['route'=>'sale/order','ocn_view'=>'2'];
$route = 'sale/order_list';
$html = '<form id="form-order" data-oc-load="' . $base . 'sale/order.list"><a href="' . $base . 'sale/order.info&amp;order_id=7"></a></form>';
$r->event->trigger("view/$route/after", [&$route,&$view,&$html]);
check(substr_count($html, 'ocn_view=2') === 2, 'Column-only view ID without filters');
$r->request->get = ['route'=>'sale/order','ocn_view'=>'1&bad','filter_source'=>'1','filter_period'=>['today']];
$view = ['back'=>$base . 'sale/order'];
$route = 'sale/order_info';
$r->event->trigger("view/$route/before", [&$route,&$view]);
check($view['back'] === $base . 'sale/order', 'Ignore invalid view, source and period');
echo "OK: order filters, paired totals, permissions scope, return links and pagination\n";
