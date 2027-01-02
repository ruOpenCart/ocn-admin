<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

final class Work extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/other/admin';
	private const EVENT = 'extension/ocn_admin/event/work';
	private const TARGET = ['product'=>'catalog/product', 'category'=>'catalog/category', 'order'=>'sale/order'];
	private const PAGES = [
		'common/dashboard', 'catalog/product', 'catalog/product.form', 'catalog/category', 'catalog/category.form',
		'sale/order', 'sale/order.info', 'customer/customer', 'catalog/manufacturer', 'catalog/attribute',
		'extension/ocn_admin/other/admin', 'extension/ocn_admin/other/admin.service'
	];

	private function active(string $route, bool $modify = false): bool {
		$token = $this->request->get['user_token'] ?? '';
		return $this->config->get('other_admin_status') && $this->user->isLogged()
			&& is_string($token) && $token !== '' && hash_equals((string)($this->session->data['user_token'] ?? ''), $token)
			&& $this->user->hasPermission('access', self::ROUTE)
			&& $this->user->hasPermission('access', $route)
			&& (!$modify || $this->user->hasPermission('modify', $route));
	}

	private function lists(string $kind): bool {
		return $this->config->get('other_admin_lists') && $this->active(self::TARGET[$kind]);
	}

	private function asset(string $name, array $options): string {
		$file = 'admin/view/javascript/' . $name . '.js';
		$json = htmlspecialchars(json_encode($options, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8');
		return '<script defer data-ocn-work="' . $json . '" src="../extension/ocn_admin/' . $file . '?v='
			. filemtime(DIR_EXTENSION . 'ocn_admin/' . $file) . '"></script>';
	}

	private function translations(): array {
		$this->load->language(self::EVENT, 'work');
		return $this->language->all('work');
	}

	private function workspacePages(): array {
		// OpenCart's startup/permission exempts the dashboard from its route ACL.
		return array_values(array_filter(self::PAGES, fn(string $page): bool =>
			$page === 'common/dashboard' || $this->user->hasPermission('access', explode('.', $page)[0])
		));
	}

	public function header(string &$route, array &$data, string &$output): void {
		if (empty($data['logged']) || !$this->active(self::ROUTE) || !$this->config->get('other_admin_tools')
			|| str_contains($output, 'data-ocn-workspace-quick')) return;
		$labels = $this->translations();
		$asset = $this->asset('workspace', [
			'labels'=>$labels, 'pages'=>$this->workspacePages(), 'user'=>(int)$this->user->getId()
		]);
		$style = 'admin/view/stylesheet/workspace.css';
		$asset = '<link rel="stylesheet" href="../extension/ocn_admin/' . $style . '?v=' . filemtime(DIR_EXTENSION . 'ocn_admin/' . $style) . '">' . $asset;
		$nav = '<ul class="nav navbar-nav">';
		$quick = $this->load->view('extension/ocn_admin/event/workspace', ['label'=>$labels['workspace_quick']]);
		$output = str_replace(['</head>', $nav], [$asset . '</head>', $nav . $quick], $output);
	}

	public function dashboard(string &$route, array &$data): void {
		if (!$this->active(self::ROUTE) || !$this->config->get('other_admin_tools') || !isset($data['rows'])) return;
		foreach ($data['rows'] as &$row) {
			foreach ($row as &$item) {
				$code = htmlspecialchars((string)($item['code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				$item['output'] = '<span hidden data-ocn-widget="' . $code . '"></span>' . $item['output'];
			}
		}
	}

	public function listsView(string &$route, array &$data, string &$output): void {
		$kind = match ($route) {
			'catalog/product' => 'product',
			'catalog/category' => 'category',
			'sale/order','sale/order_info' => 'order',
			default => ''
		};
		if (!$kind || !$this->lists($kind) || !str_contains($output, '</head>')) return;
		$options = ['kind'=>$kind, 'manage'=>$this->active(self::ROUTE, true), 'modify'=>$this->active(self::TARGET[$kind], true), 'user'=>(int)$this->user->getId(), 'labels'=>$this->translations()];
		if ($kind === 'order') {
			$options['shops'] = [0=>(string)$this->config->get('config_name')];
			if ($this->user->hasPermission('access', 'extension/ocn_activity/other/activity')) {
				$this->load->model('setting/extension');
				if (($this->model_setting_extension->getExtensionByCode('other','activity')['extension'] ?? '') === 'ocn_activity') {
					$options['activity'] = html_entity_decode($this->url->link('extension/ocn_activity/other/activity',
						'user_token=' . $this->session->data['user_token'] . '&kind=order'), ENT_QUOTES, 'UTF-8');
				}
			}
			foreach ($this->db->query("SELECT store_id,name FROM " . DB_PREFIX . "store ORDER BY name")->rows as $shop) {
				$options['shops'][$shop['store_id']] = $shop['name'];
			}
		}
		$options['url'] = html_entity_decode($this->url->link(self::ROUTE . '.work', 'user_token=' . $this->session->data['user_token']), ENT_QUOTES, 'UTF-8');
		$kit = 'extension/ocn_admin/kit/';
		$dialog = $this->load->view($kit . 'ui_dialog', [
			'id'=>'ocn-work', 'size'=>$kind === 'order' ? 'mobile' : '',
			'close_label'=>$options['labels']['close'],
			'body'=>'<div data-ocn-work-body></div>',
			'actions'=>'<div class="ocn-ui-actions" data-ocn-work-actions></div>'
		]);
		$output = str_replace('</head>', $this->load->view($kit . 'ui_assets') . $this->asset('work', $options) . '</head>', $output);
		$output = str_replace('</body>', $dialog . '</body>', $output);
	}

	private function json(array $data): void {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
	}

	private function data(): array {
		$body = $this->request->post['payload'] ?? null;
		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($body) || strlen($body) > 32768) {
			throw new \DomainException('denied');
		}
		$data = json_decode(html_entity_decode($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), true, 8, JSON_THROW_ON_ERROR);
		if (!is_array($data)) throw new \InvalidArgumentException('invalid');
		return $data;
	}

	public function action(): void {
		$labels = $this->translations();
		try {
			$data = $this->data();
			$kind = $data['kind'] ?? '';
			$op = $data['op'] ?? '';
			if (!is_string($kind) || !isset(self::TARGET[$kind]) || !$this->lists($kind)) throw new \DomainException('denied');
			$read = ($kind === 'order' && in_array($op, ['record','statuses','inbox'], true))
				|| ($kind === 'category' && $op === 'tree');
			if (!$read && !$this->active(self::TARGET[$kind], true)) throw new \DomainException('denied');
			$id = $data['id'] ?? 0;
			if (!is_int($id) || $id < 0 || $id > 2147483647) throw new \InvalidArgumentException('invalid');
			$this->load->model('extension/ocn_admin/catalog_work');
			$result = $kind === 'order' ? $this->order($op, $id, $data) : $this->catalog($kind, $op, $id, $data);
		} catch (\DomainException | \InvalidArgumentException $e) {
			$result = ['error'=>$labels['error_' . $e->getMessage()] ?? $labels['error_invalid']];
		} catch (\Throwable $e) {
			$result = ['error'=>$labels['error_invalid']];
		}
		$this->json($result);
	}

	private function catalog(string $kind, string $op, int $id, array $data): array {
		$model = $this->model_extension_ocn_admin_catalog_work;
		if ($kind === 'category') {
			if ($op === 'tree') return $model->tree();
			if ($op === 'impact') return $model->impact($id, $data['parent_id'], $data['revision']);
			if ($op === 'move') {
				$parent = $data['parent_id'] ?? null;
				if (($data['ack'] ?? false) !== true || !$id || !is_int($parent) || $parent < 0 || $parent > 2147483647
					|| !is_string($data['revision'] ?? null)) throw new \InvalidArgumentException('invalid');
				$model->moveCategory($id, $parent, $data['revision']);
				return ['success'=>true];
			}
			return match ($op) {
				'record' => $model->category($id),
				'save' => $model->category($id, $data['before'], $data['after']),
				default => throw new \InvalidArgumentException('invalid')
			};
		}
		return match ($op) {
			'record' => $model->product($id),
			'save' => $model->inline($id, $data['before'], $data['after']),
			'duplicate' => ($data['ack'] ?? false) === true ? ['id'=>$model->duplicate($id, $data['groups'])] : throw new \InvalidArgumentException('invalid'),
			'choices' => $model->choices(),
			'audit' => ['rows'=>$model->recent()],
			'undo' => ($data['ack'] ?? false) === true ? $model->undoPrices($id) : throw new \DomainException('denied'),
			'preview' => $this->catalogPreview($data),
			'apply' => $this->catalogApply($data),
			default => throw new \InvalidArgumentException('invalid')
		};
	}

	private function plan(string $type, array $rows, mixed $target): string {
		$ticket = bin2hex(random_bytes(16));
		$this->session->data['ocn_admin_work_' . $type] = [
			'ticket'=>$ticket, 'user'=>(int)$this->user->getId(), 'expires'=>time()+900, 'rows'=>$rows, 'target'=>$target
		];
		return $ticket;
	}

	private function consume(string $type, array $data): array {
		$key = 'ocn_admin_work_' . $type;
		$plan = $this->session->data[$key] ?? [];
		if (($data['ack'] ?? false) !== true || !$plan || $plan['expires'] < time() || $plan['user'] !== (int)$this->user->getId()
			|| !is_string($data['ticket'] ?? null) || !hash_equals($plan['ticket'], $data['ticket'])) {
			throw new \DomainException('expired');
		}
		unset($this->session->data[$key]);
		return $plan;
	}

	private function catalogPreview(array $data): array {
		$ids = \Opencart\Admin\Model\Extension\OcnAdmin\CatalogWork::ids($data['ids'] ?? null);
		$model = $this->model_extension_ocn_admin_catalog_work;
		$spec = $model->bulkSpec($data);
		$rows = $model->bulkPreview($ids, $spec);
		$ticket = $rows ? $this->plan('product', $rows, $spec) : '';
		$items = [];
		foreach ($rows as $row) {
			unset($row['revision']);
			if ($spec['op'] === 'attribute') {
				$row['before'] = $row['before'] === null ? null : html_entity_decode($row['before'], ENT_QUOTES, 'UTF-8');
				$row['after'] = html_entity_decode($row['after'], ENT_QUOTES, 'UTF-8');
			}
			$items[] = $row;
		}
		return ['ticket'=>$ticket, 'rows'=>$items];
	}

	private function catalogApply(array $data): array {
		$plan = $this->consume('product', $data);
		return $this->model_extension_ocn_admin_catalog_work->bulkApply($plan['rows'], $plan['target']);
	}

	private function order(string $op, int $id, array $data): array {
		$this->load->model('extension/ocn_admin/order_work');
		$model = $this->model_extension_ocn_admin_order_work;
		switch ($op) {
			case 'inbox':
			case 'deadline':
				$store = $data['store'] ?? 0;
				$hours = $op === 'deadline' ? ($data['hours'] ?? false) : null;
				if (!is_int($store) || ($hours !== null && !is_int($hours))) throw new \InvalidArgumentException('invalid');
				return $model->inbox($store, $data['view'], $hours, min(100000, max(1,(int)($data['page'] ?? 1))));
			case 'record':
				return $model->read($id);
			case 'statuses':
				return ['statuses'=>$model->statuses()];
			case 'note':
				$model->note($id, $data['note']);
				return $model->read($id);
			case 'metadata':
				$manager = $data['manager'] ?? null;
				if (!is_int($manager) || $manager < 0) throw new \InvalidArgumentException('invalid');
				if (!is_int($data['revision'] ?? null)) throw new \InvalidArgumentException('invalid');
				$model->assign($id, $manager, $data['tags'], $data['priority'], $data['revision']);
				return $model->read($id);
			case 'preview':
				$status = $data['status'] ?? null;
				$statuses = $model->statuses();
				if (!is_int($status) || !isset($statuses[$status]) || !$status) throw new \InvalidArgumentException('invalid');
				$rows = $items = [];
				foreach (\Opencart\Admin\Model\Extension\OcnAdmin\CatalogWork::ids($data['ids'] ?? null, 100) as $orderId) {
					$row = $model->summary($orderId);
					if ((int)$row['order_status_id'] === 0 || (int)$row['order_status_id'] === $status) {
						$items[] = [$orderId,$row['store_name'],$row['status'],$this->translations()['skipped']];
						continue;
					}
					$rows[$orderId] = $row;
					$items[] = [$orderId, $row['store_name'], $row['status'], $statuses[$status]];
				}
				return ['ticket'=>$rows ? $this->plan('order', $rows, $status) : '', 'rows'=>$items];
			case 'apply':
				$plan = $this->consume('order', $data);
				$result = $model->applyStatus($plan['rows'], $plan['target']);
				return $result + ['target'=>$plan['target'], 'author'=>(int)$this->user->getId(), 'time'=>gmdate('c')];
			default:
				throw new \InvalidArgumentException('invalid');
		}
	}

	public function editorStart(string &$route, array &$args): void {
		$kind = $route === 'catalog/product.form' ? 'product' : 'category';
		$id = $this->recordId($this->request->get[$kind . '_id'] ?? '');
		if (!$id || !$this->forms($kind)) return;
		$this->load->model('extension/ocn_admin/catalog_work');
		try {
			$this->registry->set('ocn_edit_revision', (object)['value'=>$this->model_extension_ocn_admin_catalog_work->revision($kind, $id)]);
		} catch (\Throwable $e) {
			$this->registry->set('ocn_edit_revision', (object)['value'=>'unavailable']);
		}
	}

	private function recordId(mixed $id): int {
		return is_string($id) && preg_match('/^[1-9]\d{0,9}$/D', $id) && (int)$id <= 2147483647 ? (int)$id : 0;
	}

	private function forms(string $kind): bool {
		return $this->config->get('other_admin_forms') && $this->active(self::TARGET[$kind], true);
	}

	public function guard(string &$route, array &$args): void {
		$kind = $route === 'catalog/product.save' ? 'product' : 'category';
		$revision = $this->request->post['ocn_revision'] ?? null;
		if (!$this->forms($kind) || $revision === null || ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') return;
		$id = $this->recordId($this->request->post[$kind . '_id'] ?? '');
		if (!$id) return;
		$this->load->model('extension/ocn_admin/catalog_work');
		try {
			$this->db->query('START TRANSACTION');
			if (!is_string($revision) || !hash_equals($this->model_extension_ocn_admin_catalog_work->revision($kind, $id, true), $revision)) {
				throw new \DomainException('conflict');
			}
			$this->registry->set('ocn_edit_guard', (object)compact('kind','id'));
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			$route = self::EVENT . '.conflict';
		}
	}

	public function conflict(): void {
		$this->json(['error'=>['warning'=>$this->translations()['error_conflict']]]);
	}

	public function guardedResult(string &$route, array &$args, mixed &$output): void {
		$guard = $this->registry->get('ocn_edit_guard');
		if (!$guard && $route === 'catalog/category.save' && !empty(json_decode($this->response->getOutput(), true)['success'])) {
			$this->cache->delete('product.ocn_admin.counts');
		}
		if (!$guard) {
			$kind = $route === 'catalog/product.save' ? 'product' : 'category';
			if ($route !== self::TARGET[$kind] . '.save' || !$this->forms($kind)) return;
			$data = json_decode($this->response->getOutput(), true);
			$id = (int)($data[$kind . '_id'] ?? 0);
			if ($id && !empty($data['success'])) {
				$this->load->model('extension/ocn_admin/catalog_work');
				try {
					$data['ocn_revision'] = $this->model_extension_ocn_admin_catalog_work->revision($kind, $id);
					$this->json($data);
				} catch (\Throwable $e) {
					$this->log->write('OCN Admin: cannot read new catalog revision.');
				}
			}
			return;
		}
		$this->registry->unset('ocn_edit_guard');
		try {
			$data = json_decode($this->response->getOutput(), true, 10, JSON_THROW_ON_ERROR);
			if (empty($data['success'])) {
				$this->db->query('ROLLBACK');
				return;
			}
			$data['ocn_revision'] = $this->model_extension_ocn_admin_catalog_work->revision($guard->kind, $guard->id, true);
			$this->db->query('COMMIT');
			$this->cache->delete($guard->kind);
			if ($guard->kind === 'category') $this->cache->delete('product.ocn_admin.counts');
			$this->json($data);
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			$this->conflict();
		}
	}

	public function orderStart(string &$route, array &$args): void {
		if (($this->request->get['call'] ?? '') !== 'confirm' || !$this->lists('order')
			|| !$this->active('sale/order', true) || ($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') return;
		$id = $this->recordId($this->request->post['order_id'] ?? '');
		if (!$id) return;
		$this->load->model('extension/ocn_admin/order_work');
		try {
			$before = $this->model_extension_ocn_admin_order_work->products($id);
			$this->registry->set('ocn_order_before', (object)compact('id','before'));
		} catch (\Throwable $e) {
			$this->log->write('OCN Admin: cannot read order composition before edit.');
		}
	}

	public function orderEnd(string &$route, array &$args, mixed &$output): void {
		$before = $this->registry->get('ocn_order_before');
		if (!$before) return;
		$this->registry->unset('ocn_order_before');
		$result = json_decode($this->response->getOutput(), true);
		if (empty($result['success'])) return;
		try {
			$this->model_extension_ocn_admin_order_work->recordItems($before->id, $before->before);
		} catch (\Throwable $e) {
			$this->log->write('OCN Admin: cannot record order composition after edit.');
		}
	}
}
