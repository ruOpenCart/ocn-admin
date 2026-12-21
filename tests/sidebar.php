<?php
// php tests/sidebar.php [path/to/upload]
declare(strict_types=1);

use Opencart\System\Engine\{Config, Registry};
use Opencart\Admin\Controller\Extension\OcnAdmin\Event\Sidebar;
use Opencart\Admin\Controller\Extension\OcnAdmin\Other\Admin;

$root = rtrim($argv[1] ?? dirname(__DIR__, 3) . '/upload', '/\\') . '/';
$admin = dirname(__DIR__) . '/ocn_admin.ocmod/admin/';
require $root . 'system/storage/vendor/autoload.php';
foreach (['registry', 'controller', 'config'] as $file) {
	require $root . 'system/engine/' . $file . '.php';
}
require $admin . 'controller/event/sidebar.php';
require $admin . 'controller/other/admin.php';

function expectMenu(bool $ok, string $label): void {
	if (!$ok) throw new RuntimeException($label);
}

$r = new Registry();
$r->set('config', $config = new Config());
$r->set('session', (object)['data' => ['user_token' => true]]);
$r->set('request', $request = (object)['post' => []]);
$r->set('language', new class {
	public function get($key) { return substr($key, strlen('ocn_sidebar_menu_')); }
});
$r->set('load', new class {
	public function language(...$args) {}
	public function controller($route) {}
});
$sidebar = new Sidebar($r);
$run = function(array $items) use ($sidebar): array {
	$route = 'common/column_left';
	$data = ['menus' => [['id' => 'menu-catalog'], ['id' => 'menu-ocn', 'children' => $items]]];
	$sidebar->index($route, $data);
	expectMenu($data['menus'][0] === ['id' => 'menu-catalog'], 'Unrelated menu');
	return $data['menus'][1]['children'] ?? [];
};
$link = fn($code) => ['id' => 'menu-ocn_' . $code, 'name' => $code, 'href' => '/' . $code, 'children' => []];
$theme = ['name' => 'AI Simple', 'href' => 'index.php?route=extension/ocn_theme_ai_simple/theme/ai_simple&amp;store_id=0', 'children' => []];
$privacy = ['name' => 'Privacy', 'href' => 'index.php?route=extension/ocn_privacy/other/privacy', 'children' => []];
$slider = ['id' => 'menu-ocn_slider', 'name' => '<span>Slider &amp; photo</span>', 'href' => '', 'children' => [$link('first'), $link('add')]];
$main = [$theme, $link('admin'), $link('exchange'), $link('seo')];
$items = [$slider, $privacy, $link('future'), ...array_reverse($main)];
expectMenu($run($items) === $items, 'Disabled');
$config->set('other_admin_status', '1');
$config->set('ocn_admin_collect_menu', true);
expectMenu($run($items) === $main, 'Compact defaults');
$config->set('other_admin_menu_items', 'ocn_slider,ocn_search');
expectMenu($run([$privacy]) === [], 'No inaccessible entries added');
$shown = $run($items);
expectMenu(count($shown) === 5 && $shown[4]['children'] === [$slider], 'Selected with instance links');
$config->set('other_admin_menu_mode', 'off');
expectMenu($run($items) === $items, 'Original Kit menu');
$config->set('other_admin_menu_mode', 'all');
$shown = $run($items);
expectMenu(count($shown) === 7 && $shown[5]['children'] === [$privacy] && $shown[6]['children'] === [$link('future')], 'All with future packages');
$config->set('other_admin_menu_grouped', '0');
expectMenu($run($items) === $items, 'All flat in original order');
$config->set('other_admin_menu_mode', 'compact');
expectMenu($run($items) === [$slider, ...array_reverse($main)], 'Selected flat in original order');
$config->set('other_admin_menu_grouped', '1');
expectMenu($run($items)[4]['children'] === [$slider], 'Selected grouped');
$config->set('other_admin_menu_mode', 'all');
expectMenu($run($items) === $shown, 'All grouped');
$groups = $config->get('ocn_admin_menu_options');
$icon = '<i class="fa-solid fa-list float-end lh-base" aria-hidden="true"></i>';
$long = $link('exchange');
$long['name'] = 'Import and export ' . $icon;
expectMenu($run([$long])[0]['name'] === str_replace('float-end', 'float-end ms-2', $icon) . 'Import and export', 'Keep space before the right-hand icon');
$config->set('ocn_admin_menu_options', $groups);
$settings = new Admin($r);
$migrate = new ReflectionMethod($settings, 'migrateMenu');
foreach (['compact', 'all', 'off'] as $legacy) {
	$value = $migrate->invoke($settings, ['other_admin_menu_mode' => $legacy, 'other_admin_menu_items' => 'ocn_slider']);
	expectMenu($value['other_admin_menu_mode'] === ($legacy === 'off' ? 'all' : $legacy), 'Migrate mode');
	expectMenu($value['other_admin_menu_grouped'] === ($legacy === 'off' ? '0' : '1'), 'Migrate grouping');
	expectMenu($value['other_admin_menu_items'] === 'ocn_slider' && $migrate->invoke($settings, $value) === $value, 'Stable upgrade');
}
$merge = new ReflectionMethod($settings, 'menuItems');
foreach (['all', 'off', 'compact'] as $mode) {
	$config->set('other_admin_menu_mode', $mode);
	$run($items);
	$request->post = ['menu_mode' => $mode, 'menu_items' => ['ocn_slider' => '1']];
	expectMenu($merge->invoke($settings, 'ocn_slider') === 'ocn_slider', 'Keep checkbox: ' . $mode);
}
$request->post = ['menu_items' => ['ocn_privacy' => '1']];
expectMenu($merge->invoke($settings, 'ocn_slider,ocn_search') === 'ocn_privacy,ocn_search', 'Preserve restricted packages');
foreach ([['ocn_exchange' => '1'], ['ocn_search' => '1'], ['ocn_slider' => []], 'junk'] as $bad) {
	$request->post = ['menu_items' => $bad];
	expectMenu($merge->invoke($settings, '') === null, 'Invalid selection rejected');
}
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader([$admin . 'view/template', $root . 'admin/view/template']), ['autoescape' => false]);
$nav = $twig->render('common/column_left.twig', ['menus' => [['id' => 'menu-ocn', 'children' => $shown]]]);
expectMenu(substr_count($nav, 'href="/first"') === 1 && substr_count($nav, 'href="/add"') === 1, 'Native fourth level');
foreach (['ru-ru', 'en-gb'] as $language) {
	$_ = [];
	require $admin . 'language/' . $language . '/other/admin.php';
	$html = $twig->render('other/admin.twig', $_ + ['menu_grouped' => '1', 'menu_mode' => 'compact', 'menu_items' => ['ocn_slider'], 'menu_groups' => $groups]);
	expectMenu(str_contains($html, 'col-xxl-3') && str_contains($html, 'aria-describedby="help-menu-grouped" checked') && !str_contains($html, 'value="off"'), 'Independent grouping and layout');
	expectMenu(str_contains($html, $_['tab_menu']) && str_contains($html, 'name="menu_items[ocn_slider]" value="1" checked') && str_contains($html, 'Slider &amp; photo'), $language . ' selection');
}
echo "Sidebar checks passed\n";
