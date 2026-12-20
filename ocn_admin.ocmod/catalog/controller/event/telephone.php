<?php
namespace Opencart\Catalog\Controller\Extension\OcnAdmin\Event;

class Telephone extends \Opencart\System\Engine\Controller {
	public function index(string &$route, array &$args): void {
		// Older installations may already have both flags in an inconsistent state.
		if ($this->config->get('other_admin_status') && $this->config->get('other_admin_telephone')
			&& !$this->config->get('config_telephone_display')) {
			$this->config->set('config_telephone_required', false);
		}
	}
}
