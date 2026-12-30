<?php
// php tests/upgrade.php [path/to/upload] - no store or database required.
declare(strict_types=1);

use Opencart\System\Engine\{Action, Registry};
use Opencart\Admin\Controller\Extension\OcnAdmin\Other\Admin;

$root = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/';
foreach (['registry', 'controller', 'action'] as $file) {
	require $root . 'system/engine/' . $file . '.php';
}
$package = dirname(__DIR__) . '/ocn_admin.ocmod/';
require $package . 'admin/controller/other/admin.php';
$meta = json_decode(file_get_contents($package . 'install.json'), true, 32, JSON_THROW_ON_ERROR);
$versions = ['1.3.0', '1.2.1', '1.2.0', '1.2.0-beta.3', '1.2.0-beta.2', '1.2.0-beta.1', '1.1.0', '1.0.0'];
foreach (range(1, 9) as $n) $versions[] = '1.1.0-beta.' . $n;
if ($meta['ocn_schema'] !== ['format' => 1, 'from' => $versions, 'tables' => []]) {
	throw new RuntimeException('Unexpected migration paths or DDL');
}

$setup = new ReflectionMethod(Admin::class, 'setup');
foreach ($versions as $version) {
	$r = new Registry();
	$r->set('load', new class {
		public function model(string $route): void {}
	});
	$r->set('event', $events = new class {
		public array $rows = [];
		public int $registered = 0;
		public function getEventByCode(string $code): array { return $this->rows[$code] ?? []; }
		public function addEvent(array $row): void {
			if (isset($this->rows[$row['code']])) throw new RuntimeException('Duplicate event');
			$this->rows[$row['code']] = $row;
		}
		public function register(string $trigger, Action $action, int $priority): void {
			if ($trigger !== 'view/common/column_left/before' || $priority !== 950) throw new RuntimeException('Trigger');
			$this->registered++;
		}
	});
	$r->set('model_setting_event', $events);
	$r->set('model_setting_setting', $settings = new class {
		public array $data = ['other_admin_search' => '0', 'other_admin_separator' => '_'];
		public int $writes = 0;
		public function getSetting(string $group, int $store): array { return $this->data; }
		public function editSetting(string $group, array $data, int $store): void {
			if ($group !== 'other_admin' || $store !== 0) throw new RuntimeException('Unexpected store or group');
			$this->writes++;
			$this->data = $data;
		}
	});
	$legacy = $version === '1.0.0';
	if (!$legacy) {
		$events->rows['ocn_admin_sidebar'] = ['status' => 0];
		$settings->data['other_admin_menu_items'] = 'ocn_slider';
		if ($version === '1.1.0-beta.1') {
			$settings->data['other_admin_menu_mode'] = 'off';
		} else {
			$settings->data['other_admin_menu_mode'] = 'all';
			$settings->data['other_admin_menu_grouped'] = '0';
		}
	}
	$controller = new Admin($r);
	$setup->invoke($controller);
	$setup->invoke($controller);
	$expected = [
		'other_admin_search' => '0', 'other_admin_separator' => '_',
		'other_admin_menu_mode' => $legacy ? 'compact' : 'all',
		'other_admin_menu_grouped' => $legacy ? '1' : '0',
		'other_admin_menu_items' => $legacy ? '' : 'ocn_slider'
	];
	if (array_replace($settings->data, $expected) !== $settings->data || $settings->writes !== 1
		|| $events->registered !== (int)$legacy || $events->rows['ocn_admin_sidebar']['status'] !== (int)$legacy) {
		throw new RuntimeException('Settings or events changed unexpectedly for ' . $version);
	}
}
echo "OK Admin upgrade settings and events, 1.0.0, 1.1.0, 1.1.0-beta.1-9, 1.2.0-beta.1-3, 1.2.0, 1.2.1 and 1.3.0\n";
