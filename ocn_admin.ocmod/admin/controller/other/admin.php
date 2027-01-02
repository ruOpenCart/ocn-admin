<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Other;

class Admin extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/other/admin';
	private const VIEWS = ['product_list', 'category_list', 'product_form', 'category_form'];
	private const GROUP = 'other_admin';
	private const DEFAULTS = [
		'other_admin_menu_mode' => 'compact', 'other_admin_menu_grouped' => '1', 'other_admin_menu_items' => '',
		'other_admin_status' => '1', 'other_admin_search' => '1', 'other_admin_tools' => '1',
		'other_admin_filemanager' => '1',
		'other_admin_health' => '1', 'other_admin_lists' => '1',
		'other_admin_extensions' => '1', 'other_admin_telephone' => '1',
		'other_admin_translit' => '0', 'other_admin_separator' => '-',
		'other_admin_forms' => '1', 'other_admin_links' => '1', 'other_admin_titles' => '1', 'other_admin_counts' => '1'
	];
	private const EXTRA_EVENTS = [
		'workspace' => ['admin/view/common/header/after', 'work.header'],
		'widgets' => ['admin/view/common/dashboard/before', 'work.dashboard'],
		'catalog_work' => ['admin/view/catalog/product/after', 'work.listsView'],
		'category_work' => ['admin/view/catalog/category/after', 'work.listsView'],
		'orders_work' => ['admin/view/sale/order/after', 'work.listsView'],
		'order_work' => ['admin/view/sale/order_info/after', 'work.listsView'],
		'product_revision' => ['admin/controller/catalog/product.form/before', 'work.editorStart'],
		'category_revision' => ['admin/controller/catalog/category.form/before', 'work.editorStart'],
		'product_guard' => ['admin/controller/catalog/product.save/before', 'work.guard'],
		'category_guard' => ['admin/controller/catalog/category.save/before', 'work.guard'],
		'product_result' => ['admin/controller/catalog/product.save/after', 'work.guardedResult'],
		'category_result' => ['admin/controller/catalog/category.save/after', 'work.guardedResult'],
		'order_items_before' => ['admin/controller/sale/order.call/before', 'work.orderStart'],
		'order_items_after' => ['admin/controller/sale/order.call/after', 'work.orderEnd'],
		'sidebar' => ['admin/view/common/column_left/before', 'sidebar'],
		'filemanager' => ['admin/view/common/filemanager/after', 'filemanager'],
		'toolbar' => ['admin/view/common/header/after', 'toolbar'],
		'product_editor' => ['admin/view/catalog/product_form/after', 'forms'],
		'category_editor' => ['admin/view/catalog/category_form/after', 'forms'],
		'health' => ['admin/view/common/dashboard/after', 'health'],
		'php' => ['admin/view/common/footer/before', 'health.footer'],
		'product_info' => ['admin/view/catalog/product_list/after', 'columns'],
		'order_info' => ['admin/view/sale/order_list/after', 'columns'],
		'extensions' => ['admin/view/marketplace/extension/after', 'extensions'],
		'phone_ui' => ['admin/view/setting/setting/after', 'telephone'],
		'phone_save' => ['admin/controller/setting/setting.save/before', 'telephone.save'],
		'phone_0' => ['catalog/controller/account/register/before', 'telephone'],
		'phone_1' => ['catalog/controller/account/register.register/before', 'telephone'],
		'phone_2' => ['catalog/controller/account/edit/before', 'telephone'],
		'phone_3' => ['catalog/controller/account/edit.save/before', 'telephone'],
		'phone_4' => ['catalog/controller/account/returns.add/before', 'telephone'],
		'phone_5' => ['catalog/controller/account/returns.save/before', 'telephone'],
		'phone_6' => ['catalog/controller/checkout/register/before', 'telephone'],
		'phone_7' => ['catalog/controller/checkout/register.save/before', 'telephone'],
		'phone_8' => ['catalog/controller/api/customer/before', 'telephone'],
		'products_rows' => ['admin/model/catalog/product.getProducts/before', 'products.filter'],
		'products_total' => ['admin/model/catalog/product.getTotalProducts/before', 'products.filter'],
		'products' => ['admin/view/catalog/product/after', 'products'],
		'products_table' => ['admin/view/catalog/product_list/after', 'products'],
		'products_back' => ['admin/view/catalog/product_form/before', 'products.form'],
		'orders_rows' => ['admin/model/sale/order.getOrders/before', 'orders.filter'],
		'orders_total' => ['admin/model/sale/order.getTotalOrders/before', 'orders.filter'],
		'orders' => ['admin/view/sale/order/after', 'orders'],
		'orders_table' => ['admin/view/sale/order_list/after', 'orders'],
		'orders_back' => ['admin/view/sale/order_info/before', 'orders.back'],
	];
	private const HISTORY_KIND = 'admin';
	private const HISTORY_SOURCE = ['type' => 'setting', 'group' => self::GROUP, 'stores' => false];

	public function index(): void {
		$this->load->language('extension/ocn_admin/other/admin');
		$this->load->language('extension/ocn_admin/kit/settings_history');

		if ($this->user->hasPermission('modify', self::ROUTE)) {
			// Finishes the setup after files were replaced in place: the event, the default settings, the menu.
			$this->load->model('extension/ocn_admin/kit/setup');
			$this->model_extension_ocn_admin_kit_setup->ensure();
			$this->setup();
		}

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', $token, true)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', $token . '&type=other', true)
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link(self::ROUTE, $token)
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=other');

		if ($this->canEditXml()) {
			$this->load->model('extension/ocn_admin/editor');
			$undo = $this->model_extension_ocn_admin_editor->checkpoint();
			$data['rollback_name'] = $undo['name'] ?? '';
			$data['rollback_ticket'] = $undo['ticket'] ?? '';
			foreach (['preview', 'apply', 'rollback'] as $action) {
				$data[$action . '_url'] = $this->url->link(self::ROUTE . '.' . $action, $token);
			}
			$data['xml_url'] = $this->url->link(self::ROUTE . '.xml', $token);
			$data['modifications'] = $this->db->query("SELECT modification_id, name, code FROM `" . DB_PREFIX . "modification` ORDER BY name")->rows;
			$this->document->addStyle('view/javascript/codemirror/lib/codemirror.css');
			$this->document->addScript('view/javascript/codemirror/lib/codemirror.js');
			$this->document->addScript('view/javascript/codemirror/mode/xml/xml.js');
		}

		$this->load->model('setting/setting');

		$settings = $this->migrateMenu($this->model_setting_setting->getSetting(self::GROUP, 0)) + self::DEFAULTS;

		foreach (self::DEFAULTS as $key => $default) {
			if (str_starts_with($key, 'other_admin_menu_')) {
				continue;
			}
			if ($key === 'other_admin_separator') {
				$data['separator'] = $settings[$key];
				continue;
			}
			$data['switches'][substr($key, strlen(self::GROUP) + 1)] = $settings[$key];
		}

		$this->load->model('extension/ocn_admin/kit/version');
		$data['version_panel'] = $this->model_extension_ocn_admin_kit_version->panel(self::ROUTE);

		$view = DIR_EXTENSION . 'ocn_admin/admin/view/';
		$data['script_revision'] = filemtime($view . 'javascript/admin.js');
		$data['settings_history_revision'] = filemtime($view . 'javascript/kit/settings-history.js');
		$data['settings_history_url'] = $this->url->link(self::ROUTE . '.settingsHistory', $token);
		$this->document->addStyle('../extension/ocn_admin/admin/view/stylesheet/admin.css?v=' . filemtime($view . 'stylesheet/admin.css'));
		$this->document->addStyle('../extension/ocn_admin/admin/view/stylesheet/kit/settings-history.css?v=' . filemtime($view . 'stylesheet/kit/settings-history.css'));

		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_admin/system/library/kit/notice.php')(
			(string)$this->config->get('config_language_admin'), $this->registry, self::ROUTE
		);
		$data['header'] = $this->load->controller('common/header');
		$data['header'] = str_replace('</head>', $this->load->view('extension/ocn_admin/kit/ui_assets') . '</head>', $data['header']);
		$this->config->set('ocn_admin_collect_menu', true);
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['menu_groups'] = $this->config->get('ocn_admin_menu_options') ?: [];
		$data['menu_mode'] = $settings['other_admin_menu_mode'];
		$data['menu_grouped'] = $settings['other_admin_menu_grouped'];
		$data['menu_items'] = explode(',', $settings['other_admin_menu_items']);
		$data['workspace_enabled'] = (bool)$this->config->get('other_admin_tools');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/ocn_admin/other/admin', $data));
	}

	public function files(): void {
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language('extension/ocn_admin/other/filemanager');
		$token = $this->session->data['user_token'] ?? '';
		$method = $this->request->server['REQUEST_METHOD'] ?? '';

		try {
			if (!$this->user->isLogged() || !$token || $token !== ($this->request->get['user_token'] ?? null)
				|| !$this->config->get('other_admin_status') || !$this->config->get('other_admin_filemanager')
				|| !$this->user->hasPermission('access', self::ROUTE) || !$this->user->hasPermission('access', 'common/filemanager')
				|| ($method !== 'GET' && ($method !== 'POST' || !$this->user->hasPermission('modify', 'common/filemanager')))) {
				throw new \RuntimeException('error_permission');
			}

			$params = $method === 'GET' ? $this->request->get : $this->request->post;
			$read = static function (string $key) use ($params): string {
				if (isset($params[$key]) && !is_string($params[$key])) {
					throw new \RuntimeException('error_directory');
				}
				return html_entity_decode($params[$key] ?? '', ENT_QUOTES, 'UTF-8');
			};
			$directory = $read('directory');
			$this->load->model('extension/ocn_admin/other/files');
			$files = $this->model_extension_ocn_admin_other_files;
			$mode = $read('mode');
			if ($method === 'GET' && $mode === 'catalog_thumbnail') {
				$thumb = $files->thumbnail($read('path'));
				if ($read('format') === 'json') {
					$this->response->addHeader('Content-Type: application/json');
					$this->response->setOutput(json_encode(['thumb' => $thumb], JSON_INVALID_UTF8_SUBSTITUTE));
					return;
				}
				$this->response->addHeader('Referrer-Policy: no-referrer');
				$this->response->addHeader('Location: ' . $thumb);
				$this->response->setOutput("\n");
				return;
			}
			$action = $method === 'POST' ? $read('action') : '';
			$unused = $read('unused') === '1';
			$manage = in_array($action, ['preview', 'move', 'remove', 'webp', 'restore'], true);
			if (($manage || $unused || $mode !== '') && ($this->user->getGroupId() !== 1 || !$this->user->hasPermission('modify', self::ROUTE)
				|| !$this->user->hasPermission('modify', 'common/filemanager'))) {
				throw new \RuntimeException('error_permission');
			}
			if ($manage && $action !== 'preview' && ($params['ocn_risk_ack'] ?? '') !== '1') {
				throw new \RuntimeException('error_risk');
			}
			$translit = isset($params['translit']) ? $read('translit') === '1' : (bool)$this->config->get('other_admin_translit');
			$separator = $read('separator') ?: ($this->config->get('other_admin_separator') ?: '-');
			if ($method === 'GET' && in_array($mode, ['trash', 'thumbnail'], true)) {
				$this->load->model('extension/ocn_admin/other/trash');
				$trash = $this->model_extension_ocn_admin_other_trash;
				if ($mode === 'thumbnail') {
					$image = $trash->image($read('id'));
					$content = @file_get_contents($image['file']);
					if (!$content) {
						throw new \RuntimeException('error_trash');
					}
					$this->response->addHeader('Content-Type: ' . $image['mime']);
					$this->response->addHeader('X-Content-Type-Options: nosniff');
					$this->response->setOutput($content);
					return;
				}
				$result = $trash->listing($read('search'), (int)$read('page'), (int)$read('limit'));
				foreach ($result['items'] as &$item) {
					$item['href'] = $item['thumb'] = 'index.php?route=' . self::ROUTE . '.files&mode=thumbnail&id=' . rawurlencode($item['id']) . '&user_token=' . rawurlencode($token);
				}
				unset($item);
			} elseif ($method === 'GET') {
				$result = $files->listing($directory, $read('search'), (int)$read('page'), (int)$read('limit'), $read('preferred'), $unused, $mode);
			} elseif ($action === 'restore') {
				$this->load->model('extension/ocn_admin/other/trash');
				$lock = @fopen(DIR_STORAGE . 'ocn_image.lock', 'c');
				if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
					throw new \RuntimeException('error_busy');
				}
				try {
					$path = $this->model_extension_ocn_admin_other_trash->restore($read('id'));
					$result = ['path' => $path, 'success' => $this->language->get('fm_success')];
				} finally {
					fclose($lock);
				}
			} elseif ($manage) {
				$this->load->model('extension/ocn_admin/other/organizer');
				$result = $this->model_extension_ocn_admin_other_organizer->process(
					$action, $read('mode'), $read('path'), $read('destination'), $read('name'), $translit, $separator, $read('ticket')
				);
			} elseif (in_array($action, ['upload', 'upload_tracked'], true)) {
				$this->load->model('extension/ocn_admin/other/media');
				$media = $this->model_extension_ocn_admin_other_media;
				$file = $this->request->files['file'] ?? [];
				$webp = $read('webp') === '1';
				$upload = static function () use ($files, $media, $directory, $file, $translit, $webp, $separator): string {
					$name = $media->upload($files->directory($directory), $file, $translit, $webp, $separator);
					return ($directory !== '' ? $directory . '/' : '') . $name;
				};
				if ($action === 'upload_tracked') {
					$this->load->model('extension/ocn_admin/other/upload_attempt');
					$context = [$this->user->getId(), $this->session->getId(), $directory, $file['name'] ?? '', $translit, $webp, $separator];
					$result = $this->model_extension_ocn_admin_other_upload_attempt->run($read('upload_attempt'), $context, $upload);
					$result['tracked'] = true;
					if (isset($result['error'])) {
						$result['error'] = $this->language->get('fm_' . $result['error']);
					}
				} else {
					$result = ['path' => $upload()];
				}
				if (isset($result['path'])) {
					$result['success'] = $this->language->get('fm_success');
				}
			} elseif ($action === 'folder') {
				$this->load->model('extension/ocn_admin/other/media');
				$dir = $files->directory($directory);
				$name = $this->model_extension_ocn_admin_other_media->folder($dir, $read('folder'), $translit, $separator);
				$result = ['path' => ($directory !== '' ? $directory . '/' : '') . $name, 'success' => $this->language->get('fm_success')];
			} else {
				throw new \RuntimeException('error_upload');
			}
		} catch (\RuntimeException $e) {
			$key = preg_match('/^error_[a-z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'error_write';
			$result = ['error' => $this->language->get('fm_' . $key)];
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function views(): void {
		$this->load->controller('extension/ocn_admin/event/views.action');
	}

	public function work(): void {
		$this->load->controller('extension/ocn_admin/event/work.action');
	}

	public function bulk(): void {
		$this->load->controller('extension/ocn_admin/event/bulk.action');
	}

	public function registerOrders(): void {
		$this->load->controller('extension/ocn_admin/event/order_batch.preview');
	}

	public function noticePreference(): void {
		require_once DIR_EXTENSION . 'ocn_admin/system/library/kit/notice_preference.php';
		\Opencart\System\Library\Extension\OcnAdmin\Kit\NoticePreference::respond($this->registry, self::ROUTE);
	}

	public function service(): void {
		$this->load->controller('extension/ocn_admin/event/service');
	}

	public function search(): void {
		$this->toolbar('search');
	}

	public function maintenance(): void {
		$this->toolbar('maintenance');
	}

	public function cache(): void {
		$this->toolbar('cache');
	}

	private function toolbar(string $action): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language('extension/ocn_admin/event/tools');
		$token = $this->session->data['user_token'] ?? '';
		$feature = $action === 'search' ? 'search' : 'tools';
		$permission = ['maintenance' => 'setting/setting', 'cache' => 'common/developer'][$action] ?? '';
		$result = ['error' => $this->language->get('ocn_tools_permission')];

		if ($this->user->isLogged() && $token && $token === ($this->request->get['user_token'] ?? null)
			&& ($this->request->server['REQUEST_METHOD'] ?? '') === 'POST'
			&& $this->config->get('other_admin_status') && $this->config->get('other_admin_' . $feature)
			&& $this->user->hasPermission('access', self::ROUTE)
			&& (!$permission || ($this->user->hasPermission('access', $permission) && $this->user->hasPermission('modify', $permission)))) {
			$post = $this->request->post;
			try {
				if ($action === 'search') {
					$this->load->model('extension/ocn_admin/search');
					$query = is_string($post['q'] ?? null) ? trim($post['q']) : '';
					$result = ['results' => $this->model_extension_ocn_admin_search->find($query)];
				} elseif ($action === 'cache' && ($post['clear'] ?? '') === '1') {
					$this->load->model('extension/ocn_admin/service_cache');
					$cache = $this->model_extension_ocn_admin_service_cache;
					$system = $cache->clear('system');
					$twig = $cache->clear('twig');
					$count = $system['count'] + $twig['count'];
					$bytes = $system['bytes'] + $twig['bytes'];
					$result = ['success' => sprintf($this->language->get('ocn_tools_cleared'), $count, $bytes), 'files' => $count, 'bytes' => $bytes];
				} elseif ($action === 'maintenance' && in_array($post['expected'] ?? null, ['0', '1'], true)
					&& in_array($post['enabled'] ?? null, ['0', '1'], true) && $post['enabled'] !== $post['expected']) {
					$this->load->model('extension/ocn_admin/tools');
					$active = $this->model_extension_ocn_admin_tools->maintenance((bool)$post['expected'], (bool)$post['enabled']);
					$result = ['success' => $this->language->get($active ? 'ocn_tools_enabled' : 'ocn_tools_disabled'), 'maintenance' => $active];
				}
			} catch (\Throwable $e) {
				$key = in_array($e->getMessage(), ['stale', 'unsupported'], true) ? $e->getMessage() : 'error';
				$result = ['error' => $this->language->get('ocn_tools_' . $key)];
				if ($action === 'maintenance' && $key === 'stale') {
					$this->load->model('setting/setting');
					$result['maintenance'] = (bool)$this->model_setting_setting->getValue('config_maintenance');
				}
				if ($key === 'error') {
					$this->log->write('OCN Admin ' . $action . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ' ' . $e->getLine());
				}
			}
		}
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	private function canEditXml(): bool {
		return $this->user->hasPermission('modify', self::ROUTE)
			&& $this->user->hasPermission('modify', 'marketplace/installer')
			&& $this->user->hasPermission('access', 'marketplace/modification')
			&& $this->user->hasPermission('modify', 'marketplace/modification');
	}

	public function preview(): void {
		$this->editXml('preview');
	}

	public function apply(): void {
		$this->editXml('apply');
	}

	public function rollback(): void {
		$this->editXml('rollback');
	}

	private function editXml(string $action): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language(self::ROUTE);
		$result = ['error' => $this->language->get('error_permission')];

		if ($this->canEditXml() && $this->request->server['REQUEST_METHOD'] === 'POST'
			&& preg_match('~^application/json(?:;|$)~i', $this->request->server['CONTENT_TYPE'] ?? '')
			&& isset($this->session->data['user_token']) && $this->session->data['user_token'] === ($this->request->get['user_token'] ?? '')) {
			try {
				$input = json_decode(file_get_contents('php://input', false, null, 0, 3145728), true, 8);
				if (!is_array($input) || ($action !== 'preview' && ($input['ocn_risk_ack'] ?? '') !== '1')) {
					throw new \RuntimeException('request');
				}
				if ($action === 'preview' || !isset($this->session->data['ocn_editor_key'])) {
					$this->session->data['ocn_editor_key'] = bin2hex(random_bytes(32));
				}
				$this->load->model('extension/ocn_admin/editor');
				$result = $this->model_extension_ocn_admin_editor->run($action, $input);
				if ($action !== 'preview') {
					unset($this->session->data['ocn_editor_key']);
				}
			} catch (\Throwable $e) {
				$key = $e->getMessage();
				if (!in_array($key, ['xml', 'path', 'limit', 'unsupported', 'syntax', 'conflict', 'stale', 'write', 'missing', 'empty', 'duplicate', 'request'], true)) {
					$this->log->write('OCN Admin ' . $action . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ' ' . $e->getLine());
					$key = 'write';
				}
				$result = ['error' => $this->language->get('error_ocmod_' . $key)];
			}
		}
		$this->response->setOutput(json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
	}

	public function xml(): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$result = [];

		if ($this->canEditXml()) {
			$this->load->model('setting/modification');
			$row = $this->model_setting_modification->getModification((int)($this->request->get['modification_id'] ?? 0));

			if ($row) {
				$result['xml'] = $row['xml'];
			}
		}

		$this->response->setOutput(json_encode($result));
	}

	private function migrateMenu(array $settings): array {
		if (($settings['other_admin_menu_mode'] ?? '') === 'off') {
			$settings['other_admin_menu_mode'] = 'all';
			$settings['other_admin_menu_grouped'] = '0';
		}
		$settings['other_admin_menu_grouped'] ??= '1';
		return $settings;
	}

	private function validSetting(string $key, $value): bool {
		return match ($key) {
			'other_admin_menu_mode' => in_array($value, ['compact', 'all', 'off'], true),
			'other_admin_menu_items' => is_string($value) && ($value === '' || (strlen($value) <= 8192 && preg_match('/^ocn_[a-z0-9_]+(?:,ocn_[a-z0-9_]+)*$/D', $value))),
			'other_admin_separator' => in_array($value, ['-', '_'], true),
			default => in_array($value, ['0', '1'], true)
		};
	}

	/** Only change packages offered by Kit to this user. Keep choices made by users with wider access. */
	private function menuItems(string $previous): ?string {
		$this->config->set('ocn_admin_collect_menu', true);
		$this->load->controller('common/column_left');
		$options = [];
		foreach ($this->config->get('ocn_admin_menu_options') ?: [] as $group) {
			$options += $group['items'];
		}

		$posted = $this->request->post['menu_items'] ?? [];
		if (!is_array($posted) || array_diff_key($posted, $options) || array_filter($posted, static fn($value) => $value !== '1')) {
			return null;
		}

		$selected = $previous === '' ? [] : array_flip(explode(',', $previous));
		$codes = array_keys(array_diff_key($selected, $options) + $posted);
		sort($codes);
		return implode(',', $codes);
	}

	public function save(): void {
		$this->load->language('extension/ocn_admin/other/admin');

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$settings = [];
		$post = $this->request->post;
		if (isset($post['menu_mode']) && !isset($post['menu_grouped'])) {
			// An already open beta.1 form may still submit its three-mode selector.
			$post['menu_grouped'] = $post['menu_mode'] === 'off' ? '0' : '1';
			if ($post['menu_mode'] === 'off') {
				$post['menu_mode'] = 'all';
			}
		}

		foreach (self::DEFAULTS as $key => $default) {
			$field = substr($key, strlen(self::GROUP) + 1);
			$value = $post[$field] ?? (in_array($field, ['separator', 'translit', 'health', 'lists', 'extensions', 'telephone', 'menu_mode', 'menu_grouped'], true) ? ($this->config->has($key) ? $this->config->get($key) : $default) : null);

			if ($field === 'menu_items') {
				$value = (string)$this->config->get($key);
				if (!$json && (($post['menu_mode'] ?? '') === 'compact' || isset($post['menu_items']))) {
					$value = $this->menuItems($value);
				}
			}

			if (!$this->validSetting($key, $value)) {
				$json['error']['warning'] ??= $this->language->get('error_request');
				break;
			}

			$settings[$key] = $value;
		}

		if (!$json) {
			$this->load->model('setting/setting');
			$this->load->model('extension/ocn_admin/kit/settings_history');

			$before = $this->model_extension_ocn_admin_kit_settings_history->read(self::HISTORY_KIND, 0, self::HISTORY_SOURCE);

			$this->model_setting_setting->editSetting(self::GROUP, $settings, 0);
			$this->model_extension_ocn_admin_kit_settings_history->record(self::HISTORY_KIND, 0, $before, self::HISTORY_SOURCE);

			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function settingsHistory(): void {
		$this->load->model('extension/ocn_admin/kit/settings_history');
		$this->model_extension_ocn_admin_kit_settings_history->handle(self::HISTORY_KIND, self::HISTORY_SOURCE + [
			// A restored copy must pass the same checks as the form.
			'validate' => function(array $data, int $id): array {
				// Backups made before these options were added.
				$data += array_diff_key(self::DEFAULTS, array_flip(['other_admin_status', 'other_admin_links', 'other_admin_titles']));
				foreach (self::DEFAULTS as $key => $default) {
					if (!$this->validSetting($key, $data[$key] ?? null)) {
						return [$this->language->get('error_restore')];
					}
				}

				return array_diff_key($data, self::DEFAULTS) ? [$this->language->get('error_restore')] : [];
			}
		]);
	}

	public function release(): void {
		$this->load->model('extension/ocn_admin/kit/version');
		$this->model_extension_ocn_admin_kit_version->endpoint(self::ROUTE);
	}

	/**
	 * Called by Extensions > Extensions > Other after OpenCart registered the extension and granted the route to the user's group.
	 *
	 * @return void
	 */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('extension/ocn_admin/kit/setup');
			$this->model_extension_ocn_admin_kit_setup->install();
			$this->setup();
		}
	}

	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/other')) {
			$this->load->model('setting/setting');
			$this->model_setting_setting->deleteSetting('other_admin_thumbnail');
			$this->load->model('setting/event');
			$this->model_setting_event->deleteEventByCode('ocn_admin_counts');
			$this->model_setting_event->deleteEventByCode('ocn_admin_menu_counts');
			$this->model_setting_event->deleteEventByCode('ocn_admin_appearance');
			foreach (array_keys(self::EXTRA_EVENTS) as $suffix) {
				$this->model_setting_event->deleteEventByCode('ocn_admin_' . $suffix);
			}

			foreach (self::VIEWS as $view) {
				$this->model_setting_event->deleteEventByCode('ocn_admin_' . $view);
			}

			$this->load->model('extension/ocn_admin/kit/setup');
			$this->model_extension_ocn_admin_kit_setup->uninstall();
		}
	}

	private function setup(): void {
		$this->load->model('setting/event');

		foreach (self::EXTRA_EVENTS as $suffix => [$trigger, $handler]) {
			$code = 'ocn_admin_' . $suffix;
			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Admin: ' . $trigger . ' ' . $handler,
					'trigger'     => $trigger,
					'action'      => 'extension/ocn_admin/event/' . $handler,
					'status'      => 1,
					'sort_order'  => in_array($handler, ['products', 'orders'], true) ? 30 : 950
				]);

				// On the first settings visit after a file update, startup has already loaded the old events.
				if ($suffix === 'sidebar') {
					$this->event->register('view/common/column_left/before', new \Opencart\System\Engine\Action('extension/ocn_admin/event/sidebar'), 950);
				}
			}
		}

		if (!$this->model_setting_event->getEventByCode('ocn_admin_appearance')) {
			$this->model_setting_event->addEvent([
				'code'        => 'ocn_admin_appearance',
				'description' => 'OCN Admin: light, dark and system colour modes',
				'trigger'     => 'admin/view/common/header/after',
				'action'      => 'extension/ocn_admin/event/appearance',
				'status'      => 1,
				'sort_order'  => 900
			]);
		}

		if (!$this->model_setting_event->getEventByCode('ocn_admin_menu_counts')) {
			$this->model_setting_event->addEvent([
				'code'        => 'ocn_admin_menu_counts',
				'description' => 'OCN Admin: detect standard category menu',
				'trigger'     => 'catalog/controller/common/menu/before',
				'action'      => 'extension/ocn_admin/event/counts.menu',
				'status'      => 1,
				'sort_order'  => 900
			]);
		}

		if (!$this->model_setting_event->getEventByCode('ocn_admin_counts')) {
			$this->model_setting_event->addEvent([
				'code'        => 'ocn_admin_counts',
				'description' => 'OCN Admin: storefront category counts',
				'trigger'     => 'catalog/model/catalog/product.getTotalProducts/before',
				'action'      => 'extension/ocn_admin/event/counts',
				'status'      => 1,
				'sort_order'  => 900
			]);
		}

		foreach (self::VIEWS as $view) {
			$code = 'ocn_admin_' . $view;

			if (!$this->model_setting_event->getEventByCode($code)) {
				$this->model_setting_event->addEvent([
					'code'        => $code,
					'description' => 'OCN Admin: ' . $view,
					'trigger'     => 'admin/view/catalog/' . $view . '/after',
					'action'      => 'extension/ocn_admin/event/catalog',
					'status'      => 1,
					'sort_order'  => 0
				]);
			}
		}

		$this->load->model('setting/setting');

		$settings = $this->model_setting_setting->getSetting(self::GROUP, 0);
		$updated = $this->migrateMenu($settings) + self::DEFAULTS;
		if ($updated !== $settings) {
			$this->model_setting_setting->editSetting(self::GROUP, $updated, 0);
		}
	}
}
