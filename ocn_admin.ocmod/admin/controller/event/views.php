<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

final class Views extends \Opencart\System\Engine\Controller {
	private function validToken(): bool {
		$token = $this->request->get['user_token'] ?? null;
		return is_string($token) && $token !== '' && hash_equals((string)($this->session->data['user_token'] ?? ''), $token);
	}

	public function index(string $type = ''): string {
		if (!$this->validToken() || !in_array($type, ['order', 'product'], true)) return '';
		$store = $this->request->get['filter_store_id'] ?? '';
		if (!is_string($store)) return '';
		$this->load->model('extension/ocn_admin/views');
		try {
			$data = $this->model_extension_ocn_admin_views->page($type, $store, (int)($this->request->get['ocn_view'] ?? 0));
		} catch (\InvalidArgumentException | \DomainException $e) {
			return '';
		} catch (\Throwable $e) {
			// A damaged preference must not prevent order processing.
			$this->load->language('extension/ocn_admin/event/views');
			return '<div class="alert alert-warning" role="alert">' . $this->language->get('view_error_failed') . '</div>';
		}
		$this->load->language('extension/ocn_admin/event/views');
		foreach ($data['columns'] as $key => $visible) {
			$data['labels'][$key] = $this->language->get('view_column_' . ($key === 'extra' ? $type : $key));
		}
		$data['role_save'] = $this->user->hasPermission('modify', 'extension/ocn_admin/other/admin');
		$data['type'] = $type;
		$data['store'] = $store;
		$data['required'] = $type === 'product' ? 'name' : 'order_id';
		$data['version'] = filemtime(DIR_EXTENSION . 'ocn_admin/admin/view/javascript/views.js');
		return $this->load->view('extension/ocn_admin/event/views', $data);
	}

	private function decode(mixed $value): string {
		if (!is_string($value)) throw new \InvalidArgumentException('invalid');
		return html_entity_decode($value, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function execute(array $post): array {
		if (!$this->validToken() || ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
			throw new \DomainException('permission');
		}
		$this->load->model('extension/ocn_admin/views');
		$model = $this->model_extension_ocn_admin_views;
		$type = $this->decode($post['type'] ?? '');
		$store = $this->decode($post['store'] ?? '');
		$raw = $this->decode($post['id'] ?? '');
		if (($post['op'] ?? '') !== 'save' && !preg_match('/^[1-9][0-9]{0,9}$/D', $raw)) throw new \InvalidArgumentException('invalid');
		$id = (int)$raw;
		switch ($post['op'] ?? '') {
			case 'save':
				if (!is_array($post['filters'] ?? []) || !is_array($post['columns'] ?? null)) throw new \InvalidArgumentException('invalid');
				$filters = array_map([$this, 'decode'], $post['filters'] ?? []);
				$id = $model->save($type, $store, trim($this->decode($post['name'] ?? '')), $filters, $post['columns'], $post['widths'] ?? [], ($post['role'] ?? '') === '1');
				break;
			case 'apply':
				break;
			case 'delete':
				if (($post['ocn_risk_ack'] ?? '') !== '1') throw new \InvalidArgumentException('invalid');
				$model->remove($type, $store, $id);
				return ['deleted' => $id];
			default:
				throw new \InvalidArgumentException('invalid');
		}
		return ['id' => $id, 'filters' => $model->read($type, $store, $id)['filters']];
	}

	public function action(): void {
		$this->load->language('extension/ocn_admin/event/views');
		try {
			$result = $this->execute($this->request->post);
		} catch (\DomainException | \InvalidArgumentException $e) {
			$result = ['error' => $this->language->get('view_error_' . $e->getMessage())];
		} catch (\Throwable $e) {
			$result = ['error' => $this->language->get('view_error_failed')];
		}
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($result, JSON_THROW_ON_ERROR));
	}
}
