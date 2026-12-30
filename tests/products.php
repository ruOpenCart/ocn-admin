<?php
// php tests/products.php [/path/to/upload]  (PDO SQLite, Twig from OpenCart)
declare(strict_types=1);

use Opencart\System\Engine\{Action, Event, Factory, Loader, Registry};
use Opencart\System\Library\Language;

$root = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/';
$admin = dirname(__DIR__) . '/ocn_admin.ocmod/admin/';
define('DB_PREFIX', 'test_');
require $root . 'system/storage/vendor/autoload.php';
require $root . 'system/helper/general.php';
require $root . 'system/library/language.php';
foreach (['registry', 'model', 'controller', 'loader', 'action', 'event', 'factory', 'proxy'] as $engine) {
	require $root . 'system/engine/' . $engine . '.php';
}
require $root . 'admin/model/catalog/product.php';
require $admin . 'controller/event/products.php';
require $admin . 'model/products.php';

function checkProducts(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}

$r = new Registry();
$r->set('factory', new Factory($r));
$r->set('event', new Event($r));
$r->set('load', new Loader($r));
$r->set('config', new class {
	public bool $enabled = true;
	public function get($key) {
		return match ($key) {
			'application' => 'Admin',
			'config_language_id' => 1,
			'config_product_search_admin' => 'and',
			default => $this->enabled
		};
	}
});
$r->set('user', new class {
	public bool $allowed = true;
	public function hasPermission($type, $route): bool { return $this->allowed && $type === 'access' && $route === 'catalog/product'; }
});
$db = new class {
	public PDO $pdo;
	public function escape(string $value): string { return substr($this->pdo->quote($value), 1, -1); }
	public function query(string $sql): object {
		$rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
		return (object)['rows' => $rows, 'row' => $rows[0] ?? []];
	}
};
$db->pdo = new PDO('sqlite::memory:');
$db->pdo->sqliteCreateFunction('LCASE', 'mb_strtolower', 1);
$db->pdo->sqliteCreateFunction('regexp', static fn($pattern, $subject) => preg_match('~' . $pattern . '~u', $subject), 2);
$db->pdo->exec("CREATE TABLE test_store(store_id INTEGER, name TEXT);
CREATE TABLE test_product(product_id INTEGER, manufacturer_id INTEGER, model TEXT, price REAL, quantity INTEGER, status INTEGER, image TEXT, variant TEXT, override TEXT);
CREATE TABLE test_product_description(product_id INTEGER, language_id INTEGER, name TEXT, description TEXT);
CREATE TABLE test_product_code(product_code_id INTEGER PRIMARY KEY, product_id INTEGER, code TEXT, value TEXT);
CREATE TABLE test_product_to_category(product_id INTEGER, category_id INTEGER);
CREATE TABLE test_product_to_store(product_id INTEGER, store_id INTEGER);
CREATE TABLE test_seo_url(store_id INTEGER, language_id INTEGER, key TEXT, value TEXT, keyword TEXT);
INSERT INTO test_product VALUES (1,4,'A',1,0,0,'','[]','[]'),(2,4,'B',2,0,0,NULL,'[]','[]'),(3,4,'C',3,1,1,'demo.jpg','[]','[]');
INSERT INTO test_product_description VALUES (1,1,'Red item','&lt;p&gt;&amp;nbsp;&lt;/p&gt;'),(2,1,'Red item',''),(3,1,'Black item','Description'),(1,2,'Test','Other');
INSERT INTO test_product_to_category VALUES (1,9),(2,9),(3,10);
INSERT INTO test_product_code VALUES (1,1,'SKU','ABC01'),(2,1,'UPC','ABC02'),(3,2,'SKU','ABC03');
INSERT INTO test_product_to_store VALUES (1,0),(1,1),(2,0),(3,0);
INSERT INTO test_seo_url VALUES (0,1,'product_id','1','red'),(1,2,'product_id','1','other'),(0,1,'product_id','3','black')");
$r->set('db', $db);
$r->set('request', (object)['get' => ['route'=>'catalog/product.list','filter_no_image'=>'1','filter_no_description'=>'1','filter_no_seo'=>'1','sort'=>'p.price','order'=>'ASC']]);
foreach (['getProducts', 'getTotalProducts'] as $method) {
	$r->get('event')->register('model/catalog/product.' . $method . '/before', new Action('extension/ocn_admin/event/products.filter'));
}
$r->get('load')->model('catalog/product');
$model = $r->get('model_catalog_product');
$options = ['filter_name'=>'red item','filter_category_id'=>'9','filter_manufacturer_id'=>'4','filter_model'=>'ABC','filter_price_from'=>'1','filter_price_to'=>'2','filter_quantity_from'=>'0','filter_quantity_to'=>'0','filter_status'=>'0','sort'=>'p.price','order'=>'ASC','start'=>1,'limit'=>1];
checkProducts($model->getTotalProducts($options) === 2, 'Total across stores');
checkProducts(array_column($model->getProducts($options), 'product_id') === [2], 'Page and distinct SKU matches');
$r->get('request')->get['filter_store_id'] = '1';
checkProducts($model->getTotalProducts($options) === 1, 'Additional store');
$r->get('request')->get['filter_store_id'] = '0';
checkProducts($model->getTotalProducts($options) === 2, 'Default store');
unset($r->get('request')->get['filter_store_id']);
$options['filter_price_to'] = '1';
checkProducts($model->getTotalProducts($options) === 1, 'Price range');
$options['filter_category_id'] = 10;
checkProducts($model->getTotalProducts($options) === 0, 'Category');
$general = ['filter_name'=>'','filter_model'=>'','filter_price_from'=>'','start'=>0,'limit'=>10];
$r->get('request')->get = ['route'=>'catalog/product','filter_no_sku'=>'1'];
checkProducts(array_column($model->getProducts($general), 'product_id') === [3], 'Missing SKU across catalogue');
$db->pdo->exec("INSERT INTO test_product_code VALUES (4,3,'SKU','ABC01')");
$r->get('request')->get = ['route'=>'catalog/product','filter_no_duplicate_sku'=>'1'];
checkProducts(array_column($model->getProducts($general), 'product_id') === [3,1], 'Ignore other code types and find duplicate SKU');
$r->get('request')->get = ['route'=>'catalog/product.list','filter_no_image'=>'1','filter_no_description'=>'1','filter_no_seo'=>'1','sort'=>'p.price','order'=>'ASC'];
$event = new Opencart\Admin\Controller\Extension\OcnAdmin\Event\Products($r);
foreach (['permissions', 'disabled', 'autocomplete', 'default'] as $test) {
	$r->get('user')->allowed = $test !== 'permissions';
	$r->get('config')->enabled = $test !== 'disabled';
	$r->get('request')->get['route'] = $test === 'autocomplete' ? 'catalog/product.autocomplete' : 'catalog/product';
	$route = 'catalog/product.getProducts';
	$args = [$options];
	$prior = $r->get('request')->get;
	if ($test === 'default') $r->get('request')->get = ['route'=>'catalog/product'];
	$event->filter($route, $args);
	checkProducts($route === 'catalog/product.getProducts', 'Unexpected interception: ' . $test);
	$r->get('request')->get = $prior;
}
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($root . 'admin/view/template'), ['autoescape'=>false]);
foreach (['ru-ru','en-gb'] as $lang) {
	$language = new Language($lang);
	$language->addPath('extension/ocn_admin', $admin . 'language/');
	$r->set('language', $language);
	$list = 'index.php?route=catalog/product.list&amp;user_token=test';
	$edit = 'index.php?route=catalog/product.form&amp;user_token=test';
	$data = ['action'=>$list, 'sort_name'=>$list . '&amp;sort=pd.name', 'pagination'=>'<ul class="pagination"><li><a href="' . $list . '&amp;page=2">2</a></li></ul>', 'results'=>'1/2', 'products'=>[['edit'=>$edit, 'product_id'=>1]]];
	$route = 'catalog/product_list';
	$html = $twig->render($route . '.twig', $data);
	$event->index($route, $data, $html);
	checkProducts(substr_count($html, 'class="pagination"') === 2 && substr_count($html,'filter_no_image=1') >= 5 && str_contains($html,'name="selected[]"'), 'Pagination and mass actions');
	$data = ['list'=>$html,'add'=>$edit,'header'=>'<head></head>'];
	$route = 'catalog/product';
	$html = $twig->render($route . '.twig', $data);
	$event->index($route, $data, $html);
	checkProducts(substr_count($html,'name="filter_no_') === 5 && str_contains($html,'products.js') && str_contains($html,'form="form-product"'), 'Header');
	checkProducts(str_contains($html,$lang === 'ru-ru' ? 'Без описания' : 'No description'), 'Language');
	$route = 'catalog/product_form';
	$data = ['back'=>'index.php?route=catalog/product&amp;user_token=test'];
	$event->form($route, $data);
	checkProducts(str_contains($data['back'],'filter_no_seo=1'), 'Back link');
}
echo "Product list tests passed\n";
