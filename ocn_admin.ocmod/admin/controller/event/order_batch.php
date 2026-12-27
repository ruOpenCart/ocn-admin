<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

final class OrderBatch extends \Opencart\System\Engine\Controller {
	private function allowed(): bool {
		$token = $this->request->get['user_token'] ?? '';
		return is_string($token) && $token !== '' && hash_equals((string)($this->session->data['user_token'] ?? ''), $token)
			&& $this->user->isLogged() && $this->config->get('other_admin_status') && $this->config->get('other_admin_lists')
			&& $this->user->hasPermission('access', 'sale/order') && $this->user->hasPermission('access', 'extension/ocn_admin/other/admin');
	}

	public function index(): string {
		if (!$this->allowed()) return '';
		$this->load->language('extension/ocn_admin/event/order_batch');
		$data['endpoint'] = $this->url->link('extension/ocn_admin/other/admin.registerOrders', 'user_token=' . $this->session->data['user_token']);
		$data['revision'] = filemtime(DIR_EXTENSION . 'ocn_admin/admin/view/javascript/order_batch.js');
		return $this->load->view('extension/ocn_admin/event/order_batch', $data);
	}

	public function preview(): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput('{"error":true}');
		$raw = $this->request->post['ids'] ?? null;
		if (!$this->allowed() || ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($raw) || strlen($raw) > 1500) return;
		$ids = json_decode($raw, false, 2);
		if (!is_array($ids) || !$ids || count($ids) > 100) return;
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1 || $id > 4294967295) return;
		}
		$rows = $this->db->query("SELECT o.order_id, o.store_name, o.date_added, s.name AS status, ROUND(o.total * o.currency_value, 4) AS amount, o.currency_code
			FROM `" . DB_PREFIX . "order` o LEFT JOIN `" . DB_PREFIX . "order_status` s ON s.order_status_id=o.order_status_id
			AND s.language_id=" . (int)$this->config->get('config_language_id') . " WHERE o.order_id IN (" . implode(',', $ids) . ") ORDER BY o.order_id")->rows;
		if (count($rows) === count($ids)) {
			$this->response->setOutput(json_encode(['rows' => $rows], JSON_INVALID_UTF8_SUBSTITUTE));
		}
	}
}
