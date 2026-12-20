<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Extensions extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		$anchor = '<div id="extension">';
		if (!$this->config->get('other_admin_status') || !$this->config->get('other_admin_extensions')
			|| !str_contains($output, $anchor) || str_contains($output, 'id="ocn-extension-search"')) {
			return;
		}
		$this->load->language('extension/ocn_admin/event/management');
		$html = $this->load->view('extension/ocn_admin/event/extensions', [
			'revision' => filemtime(dirname(__DIR__, 2) . '/view/javascript/extensions.js')
		]);
		$output = str_replace($anchor, $html . $anchor, $output);
	}
}
