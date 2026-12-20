<?php
// Run with PHP CLI in the OpenCart checkout. No live database or store needed.
use Opencart\System\Engine;
use Opencart\System\Library;
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Health;

const DB_PREFIX = 'test_';
const VERSION = '4.1.0.4';
define('DIR_OPENCART', dirname(__DIR__, 3) . '/upload/');
$base = __DIR__ . '/../ocn_admin.ocmod/admin/';
foreach (['CACHE', 'LOGS', 'UPLOAD', 'DOWNLOAD', 'IMAGE', 'EXTENSION'] as $name) {
	define('DIR_' . $name, __DIR__ . '/');
}
require DIR_OPENCART . 'system/storage/vendor/autoload.php';
foreach (['registry', 'config', 'controller', 'event', 'loader'] as $name) {
	require DIR_OPENCART . 'system/engine/' . $name . '.php';
}
require DIR_OPENCART . 'system/library/language.php';
require DIR_OPENCART . 'system/library/url.php';
require $base . 'controller/event/health.php';

function check(bool $value, string $message): void {
	if (!$value) {
		throw new RuntimeException($message);
	}
}

$r = new Engine\Registry();
$r->config = new Engine\Config();
$r->event = new Engine\Event($r);
$r->load = new Engine\Loader($r);
$r->url = new Library\Url('https://store.invalid/admin/');
$r->session = (object)['data' => ['user_token' => 'fixture']];
$r->request = (object)['server' => ['HTTPS' => true]];
$r->db = new class {
	public int $calls = 0;
	public bool $fail = false;
	public function query(string $sql): object {
		$this->calls++;
		if ($this->fail) {
			throw new RuntimeException('private-db-error');
		}
		return (object)['row' => ['db_version' => '8.4.13-private-build', 'active_jobs' => '2', 'last_update' => '2020-01-01 00:00:00', 'late_daily' => '1']];
	}
};
$r->user = new class {
	public bool $allow = true;
	public function hasPermission(string $type, string $route): bool {
		return $route === 'setting/setting' && ($type === 'access' || $this->allow);
	}
};
$r->template = new class($base) {
	private Twig\Environment $twig;
	public function __construct(string $base) {
		$this->twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($base . 'view/template'), ['autoescape' => false, 'strict_variables' => true]);
	}
	public function render(string $route, array $data): string {
		return $this->twig->render(str_replace('extension/ocn_admin/', '', $route) . '.twig', $data);
	}
};
$r->config->set('config_mail_engine', 'smtp');
$r->config->set('config_mail_smtp_hostname', 'private-host');
$r->config->set('config_mail_smtp_port', 25);
$r->config->set('config_mail_smtp_password', 'private-password');
$r->config->set('config_error_filename', '../private-log');
$r->config->set('other_admin_status', 1);
$r->config->set('other_admin_health', 1);
$controller = new Health($r);
$route = 'common/dashboard';
$data = [];
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader(DIR_OPENCART . 'admin/view/template'), ['autoescape' => false]);
$page = $twig->render('common/dashboard.twig', ['header' => '<html><head></head><body>', 'security' => '<aside>security</aside>']);
foreach (['other_admin_status', 'other_admin_health', 'permission'] as $switch) {
	$r->user->allow = $switch !== 'permission';
	$r->config->set($switch, 0);
	$output = $page;
	$controller->index($route, $data, $output);
	check($output === $page && !$r->db->calls, 'Unexpected privileged access');
	$r->config->set($switch, 1);
}
$r->user->allow = true;
foreach (['en-gb' => 'System health', 'ru-ru' => 'Состояние системы'] as $locale => $title) {
	$r->language = new Library\Language($locale);
	$r->language->addPath('extension/ocn_admin', $base . 'language/');
	$output = $page;
	$controller->index($route, $data, $output);
	$controller->index($route, $data, $output);
	check(substr_count($output, 'id="ocn-health"') === 1 && str_contains($output, $title), 'Dashboard insertion failed');
	check(str_contains($output, '<aside>security</aside>') && str_contains($output, 'SMTP'), 'Dashboard content missing');
	check(!str_contains($output, 'private-') && !str_contains($output, 'route=tool/log') && !str_contains($output, 'route=marketplace/cron'), 'Information disclosure');
	if (!defined('OCN_RE_VERSION')) {
		check(str_contains($output, 'MySQL 8.4.13') && !str_contains($output, 'Russian Edition'), 'Vanilla version mismatch');
		define('OCN_RE_VERSION', '4.1.0.4.RE1');
		$r->db->fail = true;
	} else {
		check(str_contains($output, OCN_RE_VERSION), 'RE version missing');
	}
}
check($r->db->calls === 2, 'Unexpected diagnostic queries');
echo "Dashboard health checks passed.\n";
