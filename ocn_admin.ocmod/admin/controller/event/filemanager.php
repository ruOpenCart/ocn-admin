<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Filemanager extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$data, string &$output): void {
		if (!$this->config->get('other_admin_status') || !$this->config->get('other_admin_filemanager')
			|| !$this->user->hasPermission('access', 'extension/ocn_admin/other/admin')
			|| !$this->user->hasPermission('access', 'common/filemanager')) {
			return;
		}

		$this->load->language('extension/ocn_admin/other/filemanager');
		foreach (['target', 'thumb', 'ckeditor'] as $key) {
			$data[$key] = is_string($data[$key] ?? null) ? html_entity_decode($data[$key], ENT_QUOTES, 'UTF-8') : '';
		}

		$data['user_id'] = $this->user->getId();
		$data['upload_issued'] = time();
		$data['can_modify'] = $this->user->hasPermission('modify', 'common/filemanager');
		$data['can_manage'] = $data['can_modify'] && $this->user->getGroupId() === 1 && $this->user->hasPermission('modify', 'extension/ocn_admin/other/admin');
		$data['translit'] = (bool)$this->config->get('other_admin_translit');
		$data['separator'] = $this->config->get('other_admin_separator') === '_' ? '_' : '-';
		$data['can_webp'] = function_exists('imagewebp') && (imagetypes() & IMG_WEBP);
		$output = $this->load->view('extension/ocn_admin/other/filemanager', $data);
	}
}
