<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Bulk extends \Opencart\System\Engine\Controller {
	private function allowed(): bool {
		$token = $this->session->data['user_token'] ?? '';
		return $token && $token === ($this->request->get['user_token'] ?? null)
			&& $this->config->get('other_admin_status') && $this->config->get('other_admin_lists')
			&& $this->user->isLogged() && $this->user->hasPermission('access', 'extension/ocn_admin/other/admin')
			&& $this->user->hasPermission('access', 'catalog/product') && $this->user->hasPermission('modify', 'catalog/product');
	}

	public function index(): string {
		if (!$this->allowed()) return '';
		$this->load->language('extension/ocn_admin/event/bulk', 'ocnbulk');
		$data['texts'] = $this->language->all('ocnbulk');
		$data['bulk_url'] = $this->url->link('extension/ocn_admin/other/admin.bulk', 'user_token=' . $this->session->data['user_token']);
		$data['mtime'] = filemtime(DIR_EXTENSION . 'ocn_admin/admin/view/javascript/bulk.js');
		return $this->load->view('extension/ocn_admin/event/bulk', $data);
	}

	private function decode(string $key): array {
		$value = $this->request->post[$key] ?? '[]';
		if (!is_string($value) || strlen($value) > 65535) throw new \RuntimeException('invalid');
		$data = json_decode(html_entity_decode($value, ENT_COMPAT, 'UTF-8'), true, 5, JSON_THROW_ON_ERROR);
		if (!is_array($data)) throw new \RuntimeException('invalid');
		return $data;
	}

	public function action(): void {
		$this->load->language('extension/ocn_admin/event/bulk', 'ocnbulk');
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		try {
			if (!$this->allowed() || ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
				throw new \RuntimeException('denied');
			}
			$this->load->model('extension/ocn_admin/bulk');
			$model = $this->model_extension_ocn_admin_bulk;
			$post = $this->request->post;
			$op = $post['op'] ?? '';
			if ($op === 'preview') {
				$data = $model->preview($post['scope'] ?? '', $post['status'] ?? '', $this->decode('ids'), $this->request->clean($this->decode('filters')));
			} elseif ($op === 'history') {
				$data = $model->history();
			} elseif (in_array($op, ['apply','undo'], true) && ($post['ocn_risk_ack'] ?? '') === '1') {
				$data = $model->change($post['ticket'] ?? '', $op === 'undo', $this->decode('ids'));
			} else {
				throw new \RuntimeException('invalid');
			}
		} catch (\Throwable $e) {
			$key = $e->getMessage();
			$errors = $this->language->all('ocnbulk_error');
			$data = ['error'=>$errors[$key] ?? $errors['invalid']];
		}
		$this->response->setOutput(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
