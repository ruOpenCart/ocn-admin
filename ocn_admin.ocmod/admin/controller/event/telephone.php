<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Telephone extends \Opencart\System\Engine\Controller {
	private function enabled(): bool {
		return $this->config->get('other_admin_status') && $this->config->get('other_admin_telephone');
	}

	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->enabled() || !str_contains($output, 'id="input-telephone-required"')) {
			return;
		}
		$this->load->language('extension/ocn_admin/event/management');
		$label = htmlspecialchars($this->language->get('ocn_phone_help'), ENT_QUOTES, 'UTF-8');
		$file = 'javascript/telephone.js';
		$src = '../extension/ocn_admin/admin/view/' . $file . '?v=' . filemtime(dirname(__DIR__, 2) . '/view/' . $file);
		$output = str_replace('</head>', '<script defer src="' . $src . '" data-phone-help="' . $label . '"></script></head>', $output);
	}

	public function save(string &$route, array &$args): void {
		if ($this->enabled() && empty($this->request->post['config_telephone_display'])) {
			$this->request->post['config_telephone_required'] = '0';
		}
	}
}
