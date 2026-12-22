<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Toolbar extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/other/admin';

	public function index(string &$route, array &$data, string &$output): void {
		$nav = '<ul class="nav navbar-nav">';
		if (empty($data['logged']) || !$this->config->get('other_admin_status') ||
			!$this->user->hasPermission('access', self::ROUTE) || !str_contains($output, $nav) ||
			str_contains($output, 'id="ocn-admin-tools"') || str_contains($output, 'id="ocn-admin-search"')) {
			return;
		}

		$token = 'user_token=' . $this->session->data['user_token'];
		$parts = [];
		$actions = [];
		foreach (['product' => 'catalog/product', 'category' => 'catalog/category', 'order' => 'sale/order', 'customer' => 'customer/customer'] as $key => $target) {
			if ($this->user->hasPermission('access', $target)) {
				$parts['search'] = true;
				if ($this->user->hasPermission('modify', $target)) {
					$actions[$key] = $this->url->link($target . ($key === 'order' ? '.info' : '.form'), $token);
				}
			}
		}

		$search = $tools = $assets = '';
		if ($this->config->get('other_admin_filemanager') && $this->user->hasPermission('access', 'common/filemanager')) {
			$assets .= $this->assets('filemanager');
		}
		if ($this->config->get('other_admin_search') && isset($parts['search'])) {
			$this->load->language('extension/ocn_admin/event/search');
			$search = $this->load->view('extension/ocn_admin/event/search', [
				'search_url' => $this->url->link(self::ROUTE . '.search', $token)
			]);
			$assets .= $this->assets('search');
		}

		if ($this->config->get('other_admin_tools')) {
			$controls = ['add' => $actions, 'maintenance' => (bool)$this->config->get('config_maintenance')];
			foreach (['maintenance' => 'setting/setting', 'cache' => 'common/developer'] as $action => $permission) {
				if ($this->user->hasPermission('access', $permission) && $this->user->hasPermission('modify', $permission)) {
					$controls[$action . '_url'] = $this->url->link(self::ROUTE . '.' . $action, $token);
				}
			}
			foreach (['common/developer', 'marketplace/cron', 'tool/log'] as $permission) {
				if ($this->user->hasPermission('access', $permission)) {
					$controls['service_url'] = $this->url->link(self::ROUTE . '.service', $token);
					break;
				}
			}
			if (isset($controls['service_url']) || $actions || $controls['maintenance'] || isset($controls['maintenance_url']) || isset($controls['cache_url'])) {
				$this->load->language('extension/ocn_admin/event/tools');
				$this->load->language('extension/ocn_admin/kit/risk', 'ocn_quick');
				$tools = $this->load->view('extension/ocn_admin/event/tools', $controls);
				$assets .= $this->assets('tools');
			}
		}
		$output = str_replace(['</head>', $nav], [$assets . '</head>', $search . $nav . $tools], $output);
	}

	private function assets(string $name): string {
		$view = dirname(__DIR__, 2) . '/view/';
		$url = '../extension/ocn_admin/admin/view/';
		$css = 'stylesheet/' . $name . '.css';
		$js = 'javascript/' . $name . '.js';
		return '<link rel="stylesheet" href="' . $url . $css . '?v=' . filemtime($view . $css) . '">' .
			'<script defer src="' . $url . $js . '?v=' . filemtime($view . $js) . '"></script>';
	}
}
