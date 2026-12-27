<?php
// php tests/thumbnails.php [path/to/upload]. No writes to a store.
declare(strict_types=1);

use Opencart\System\Engine;
use Opencart\Admin\Model\Extension\OcnAdmin\ServicePerformance;

const DB_PREFIX = 'unit_';
$core = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/system/';
require $core . 'storage/vendor/autoload.php';
foreach (['registry', 'model', 'config'] as $file) require $core . 'engine/' . $file . '.php';
$base = __DIR__ . '/../ocn_admin.ocmod/admin';
require $base . '/model/service_performance.php';

function check(bool $ok, string $why): void {
	if (!$ok) throw new RuntimeException($why);
}

$r = new Engine\Registry();
$r->config = new Engine\Config();
$r->load = new class {
	public function model(string $name): void {
		check($name === 'setting/setting', $name);
	}
};
$r->db = $r->model_setting_setting = new class {
	public array $rows = [];
	public function query(string $sql): object {
		return $this;
	}
	public function editSetting(string $group, array $data, int $store): void {
		check($group === 'other_admin_thumbnail' && !$store, 'wrong scope');
		$this->rows = [];
		foreach ($data as $key => $value) $this->rows[] = compact('key', 'value');
	}
};
$model = new ServicePerformance($r);
check(!$model->thumbnail()['ready'], 'original OpenCart');
define('OCN_RE_VERSION', '4.1.0.4.RE3');
define('DIR_SYSTEM', $core);
$r->config->set('other_admin_status', 1);
$state = $model->thumbnail();
check($state['format'] === 'original' && $state['quality'] === '80' && $state['enabled'], 'defaults');
$state['ready'] = true;
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($base . '/view/template/event'));
foreach (['ru-ru', 'en-gb'] as $lang) {
	$_ = [];
	require $base . '/language/' . $lang . '/other/service_performance.php';
	foreach ([true, false] as $can) {
		$html = $twig->render('service_performance.twig', ['thumbnail' => $state, 'can_performance' => $can] + $_);
		check(str_contains($html, $_['perf_thumbnail_help']), 'help ' . $lang);
		check(str_contains($html, 'type="submit"') === $can, 'permission ' . $lang);
		check(str_contains($html, 'value="original:80"'), 'current state');
	}
}
if (!$model->thumbnail()['ready']) {
	echo "Thumbnail UI passed, RE3 backend absent\n";
	exit;
}
$post = ['target' => 'thumbnail', 'state' => 'original:80', 'thumbnail_format' => 'original', 'thumbnail_quality' => '100'];
foreach (['0', '101', '10.5', '1e2', [], 80] as $value) {
	try {
		$model->change(['thumbnail_quality' => $value] + $post);
		throw new RuntimeException('bad quality accepted');
	} catch (RuntimeException $e) {
		check($e->getMessage() === 'perf_thumbnail_invalid', $e->getMessage());
	}
}
foreach ($state['codecs'] + ['jpeg' => false] as $code => $available) {
	$r->db->rows = [];
	try {
		$model->change(['thumbnail_format' => $code] + $post);
		check($available, 'unsupported codec accepted');
	} catch (RuntimeException $e) {
		check(!$available && $e->getMessage() === 'perf_thumbnail_invalid', $e->getMessage());
	}
}
$model->change($post);
check(array_column($r->db->rows, 'value', 'key')['other_admin_thumbnail_quality'] === '100', 'save');
try {
	$model->change($post);
	throw new RuntimeException('stale write accepted');
} catch (RuntimeException $e) {
	check($e->getMessage() === 'perf_stale', $e->getMessage());
}
echo "Thumbnail settings OK\n";
