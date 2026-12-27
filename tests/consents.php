<?php
// Run in the OpenCart checkout with PHP CLI and pdo_sqlite. No connection to a store.
require __DIR__ . '/health.php';

$r->db = new class {
	public PDO $pdo;
	public int $calls = 0;
	public function __construct() {
		$this->pdo = new PDO('sqlite::memory:');
	}
	public function query(string $query): object {
		if (str_contains($query, 'test_cron')) {
			return (object)['row' => ['db_version' => '8.4', 'active_jobs' => '0', 'last_update' => null, 'late_daily' => '0']];
		}
		$this->calls++;
		return (object)['rows' => $this->pdo->query($query)->fetchAll(PDO::FETCH_ASSOC)];
	}
};
$r->user = new class {
	public bool $view = true;
	public function hasPermission(string $type, string $route): bool {
		return $route === 'setting/setting' || ($type === 'access' && $this->view && $route === 'catalog/information');
	}
};
$r->config->set('config_language_catalog', 'ru-ru');
$r->config->set('config_name', 'Shop &lt;name&gt;');
$r->config->set('config_account_id', 42);
$r->config->set('config_checkout_id', 61);
$r->config->set('config_cookie_id', 35);
$db = $r->db->pdo;
$db->exec(<<<'SQL'
CREATE TABLE test_store (store_id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE test_setting (store_id INT, "key" TEXT, value TEXT);
CREATE TABLE test_language (language_id INTEGER PRIMARY KEY, code TEXT, status INT, sort_order INT);
CREATE TABLE test_information (information_id INTEGER PRIMARY KEY, status INT);
CREATE TABLE test_information_to_store (information_id INT, store_id INT);
CREATE TABLE test_information_description (information_id INT, language_id INT, title TEXT, description TEXT);
INSERT INTO test_language VALUES (1,'ru-ru',1,1),(7,'en-gb',0,2),(8,'de-de',0,3);
INSERT INTO test_information VALUES (42,1),(61,1),(35,1);
INSERT INTO test_information_to_store VALUES (42,0),(61,0),(35,0);
INSERT INTO test_information_description VALUES
(42,1,'Регистрация','Условия регистрации'),
(61,1,'Оформление','<p>Согласие</p>'),
(35,1,'Политика','Политика обработки файлов cookie'),
(42,7,'&nbsp;','Registration terms'),
(35,7,'Cookie policy','&lt;p&gt;&amp;nbsp;&lt;br&gt;&lt;/p&gt;');
SQL);
$render = function (string $lang) use ($controller, $r, $page, $base): string {
	$r->language = new Opencart\System\Library\Language($lang);
	$r->language->addPath('extension/ocn_admin', $base . 'language/');
	$route = 'common/dashboard';
	$data = [];
	$output = $page;
	$controller->index($route, $data, $output);
	check(!str_contains($output, 'ocn_health_'), 'Untranslated diagnostic');
	return $output;
};
$output = $render('ru-ru');
check($r->db->calls === 3 && str_contains($output, 'Обязательные согласия') && !str_contains($output, 'data-ocn-consent='), 'Healthy RU store');
$db->exec('UPDATE test_language SET status=1 WHERE language_id=7');
foreach (['ru-ru' => 'Оформление заказа заблокировано', 'en-gb' => 'Checkout is blocked'] as $locale => $alert) {
	$output = $render($locale);
	check(str_contains($output, $alert) && substr_count($output, 'data-ocn-consent=') === 3, 'Inactive language included or missing issue');
	check(str_contains($output, 'data-language="en-gb" data-issue="translation"') && str_contains($output, 'information_id=61#language-7'), 'Wrong translation link');
	check(str_contains($output, 'Shop &lt;name&gt;') && str_contains($output, 'data-issue="title"') && str_contains($output, 'data-issue="body"'), 'Store escaping or empty text');
	check(!str_contains($output, 'Условия регистрации') && !str_contains($output, 'Registration terms'), 'Article text exposed');
}
$r->config->set('module_quick_order_status', 1);
$r->config->set('other_privacy_status', 1);
$r->config->set('other_privacy_consent_status', 1);
$r->config->set('other_privacy_consent_information_id', 61);
check(str_contains($render('ru-ru'), 'data-ocn-consent="quick"'), 'Missing Privacy fallback');
$r->config->set('module_quick_order_information_id', 333);
check(str_contains($render('en-gb'), 'Quick Order #333'), 'Quick Order override');
$r->config->set('module_quick_order_status', 0);
$db->exec(<<<'SQL'
INSERT INTO test_information_description VALUES (61,7,'Checkout','&lt;p&gt;Согласие&lt;/p&gt;');
INSERT INTO test_store VALUES (2,'Other shop'),(5,'Inherited');
INSERT INTO test_setting VALUES (2,'config_account_id','0'),(2,'config_checkout_id','1234'),(2,'config_cookie_id','42');
INSERT INTO test_information_to_store VALUES (42,5),(61,5),(35,5);
SQL);
$calls = $r->db->calls;
$output = $render('en-gb');
check($r->db->calls - $calls === 3, 'Query count must not scale with store count');
check(substr_count($output, 'data-issue="copy"') === 2 && str_contains($output, 'Review the translation'), 'Source copies');
check(substr_count($output, 'data-issue="unassigned"') === 2 && substr_count($output, 'data-issue="missing"') === 2, 'Incorrect store override or missing page');
check(!str_contains($output, 'data-ocn-consent="account" data-store="2"') && !str_contains($output, 'route=setting/store.form'), 'Disabled option ignored or forbidden link');
$db->exec(<<<'SQL'
UPDATE test_information SET status=0 WHERE information_id=61;
SQL);
check(substr_count($render('en-gb'), 'data-issue="disabled"') === 4, 'Disabled page');
$db->exec(<<<'SQL'
UPDATE test_information SET status=1 WHERE information_id=61;
DELETE FROM test_store;
UPDATE test_information_description SET title='Title',description='Translated content' WHERE language_id=7;
SQL);
$output = $render('en-gb');
check(!str_contains($output, 'data-ocn-consent=') && !str_contains($output, 'Checkout is blocked'), 'Freshly corrected translations');
$route = 'common/footer';
$r->request->get = ['route' => 'catalog/information.form'];
$data = ['text_version' => VERSION];
$controller->footer($route, $data);
check(str_contains($data['text_version'], 'health.js'), 'Language tabs not wired');
$r->user->view = false;
$calls = $r->db->calls;
check(!str_contains($render('ru-ru'), 'ocn-health-consents') && $r->db->calls === $calls, 'Dashboard leaked page information');
$r->user->view = true;
$r->config->set('config_checkout_id', 'invalid');
check(substr_count($render('en-gb'), 'data-issue="missing"') === 2, 'Invalid non-empty article ID');
$r->config->set('config_checkout_id', 61);
$db->exec('UPDATE test_language SET status=0');
check(str_contains($render('ru-ru'), 'Не удалось проверить статьи'), 'No active language');
$db->exec('DROP TABLE test_information');
check(str_contains($render('ru-ru'), 'Не удалось проверить статьи'), 'Failed query hid the diagnostic');
echo "Consent diagnostics passed. RU/EN, 3 stores, permissions, recovery and article links.\n";
