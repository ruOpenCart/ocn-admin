<?php
// php ocn/admin/tests/extensions.php
use Opencart\System\Engine\Registry;
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Extensions;

const VERSION = '4.1.0.4';
const DB_PREFIX = 'demo_';
$root = dirname(__DIR__, 3) . '/upload/system';
$admin = dirname(__DIR__) . '/ocn_admin.ocmod/admin';
require "$root/storage/vendor/autoload.php";
require "$root/engine/registry.php";
require "$root/engine/controller.php";
require "$admin/controller/event/extensions.php";
function check(bool $pass, string $test): void {
	if (!$pass) throw new RuntimeException($test);
}

$r = new Registry();
$r->set('user', $user = new class {
	public bool $access = false;
	public function hasPermission(string $key, string $route): bool {
		return $this->access && $key === 'access' && $route === 'extension/ocn_updater/other/updater';
	}
});
$r->set('db', $db = new class {
	public array $rows = [];
	public bool $installed = false;
	public int $reads = 0;
	public function query(string $sql): object {
		$this->reads++;
		check(str_starts_with($sql, 'SELECT'), 'Read-only');
		if (str_contains($sql, 'information_schema')) return (object)['num_rows' => $this->installed ? 2 : 0];
		check(str_contains($sql, "s.slot='pending'") && str_contains($sql, 's.code IS NULL'), 'Recovery exclusion');
		return (object)['rows' => $this->rows];
	}
});
$controller = new Extensions($r);
$method = new ReflectionMethod($controller, 'updates');
$read = static fn() => $method->invoke($controller);
check($read() === null && !$db->reads, 'No access');
$user->access = true;
check($read() === null, 'No updater');
$db->installed = true;
check($read() === null, 'Empty cache');
foreach ([
	['ocn_current','1.0.0','1.0.0'],
	['ocn_next','1.0.1-beta.1','1.0.1'],
	['ocn_future','1.1.0','1.0.0'],
	['ocn_language_russian','4.1.0.4.RE9','4.1.0.4.RE11'],
	['ocn_updater','1.0.0','2.0.0'],
	['ocn_unverified','1.0.0','2.0.0'],
	['other','1.0.0','2.0.0']
] as [$code,$version,$latest]) {
	$report = json_encode(['version'=>$latest,'sha256'=>$code === 'ocn_unverified' ? '' : str_repeat('f',64)]);
	$db->rows[] = compact('code','version','report');
}
check($read() === ['ocn_next','ocn_language_russian'], 'Available releases');
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader("$admin/view/template"), ['strict_variables'=>true,'autoescape'=>false]);
foreach (['en-gb','ru-ru'] as $lang) {
	$_ = [];
	require "$admin/language/$lang/event/management.php";
	foreach ([null,$read()] as $updates) {
		$html = $twig->render('event/extensions.twig', $_ + ['revision'=>1,'updates'=>$updates]);
		check(str_contains($html, ' disabled') === ($updates === null), 'Disabled without checks');
		check($updates === null || str_contains($html, 'data-packages="ocn_next ocn_language_russian"'), 'Safe attributes');
	}
}
echo "OK extension filter permissions, cache, versions, RU/EN Twig\n";
