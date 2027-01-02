<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

use Opencart\System\Library\ReScheduler;
use OcnAdmin\ServerInfo;

require_once dirname(__DIR__, 3) . '/system/library/server_info.php';

class Service extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/other/admin';
	private const TABS = ['cache' => 'common/developer', 'cron' => 'marketplace/cron', 'logs' => 'tool/log', 'inbox' => 'tool/notification'];

	public function index(): void {
		$token = $this->session->data['user_token'] ?? '';
		$get = $this->request->get;
		$tabs = [];
		foreach (self::TABS as $key => $permission) {
			if ($this->user->hasPermission('access', $permission)) {
				$tabs[$key] = $this->url->link(self::ROUTE . '.service', 'user_token=' . $token . '&tab=' . $key);
			}
		}
		$canDemo = true;
		$viewDemo = defined('OCN_RE_VERSION');
		foreach (['tool/backup','catalog/product','catalog/category','catalog/manufacturer','design/banner','common/filemanager','extension/module','design/layout','design/seo_url'] as $permission) {
			$viewDemo = $viewDemo && $this->user->hasPermission('access', $permission);
			$canDemo = $canDemo && $this->user->hasPermission('modify', $permission);
		}
		if ($viewDemo) {
			$this->load->language('extension/ocn_admin/other/service_demo');
			$tabs['demo'] = $this->url->link(self::ROUTE . '.service', 'user_token=' . $token . '&tab=demo');
		}
		if (defined('OCN_RE_VERSION') && is_file(DIR_SYSTEM . 'library/re_index.php') && $this->user->hasPermission('access', 'setting/setting')) {
			$this->load->language('extension/ocn_admin/other/service_performance');
			$tabs['performance'] = $this->url->link(self::ROUTE . '.service', 'user_token=' . $token . '&tab=performance');
		}
		if (defined('OCN_RE_VERSION') && $this->user->hasPermission('access', 'setting/setting')) {
			$tabs['integrity'] = $this->url->link(self::ROUTE . '.service', 'user_token=' . $token . '&tab=integrity');
		}
		$tab = $get['tab'] ?? array_key_first($tabs);
		if (!$this->user->isLogged() || !$token || $token !== ($get['user_token'] ?? null)
			|| !$this->user->hasPermission('access', self::ROUTE) || !$this->config->get('other_admin_status')
			|| !$this->config->get('other_admin_tools') || !is_string($tab) || !isset($tabs[$tab])) {
			$this->response->setOutput($this->load->controller('error/permission'));
			return;
		}
		$this->response->addHeader('Cache-Control: no-store');
		$this->load->language('extension/ocn_admin/other/service');
		$this->load->language('extension/ocn_admin/kit/risk');
		$action = $tabs[$tab];
		if ($tab === 'inbox') {
			$this->load->model('extension/ocn_admin/service_inbox');
			$inbox = $this->model_extension_ocn_admin_service_inbox;
			$action = $inbox->url($get);
		}
		$data = [
			'can_performance' => $this->user->hasPermission('modify', self::ROUTE) && $this->user->hasPermission('modify', 'setting/setting'),
			'can_demo' => $canDemo, 'tabs' => $tabs, 'tab' => $tab, 'action' => $action, 'tab_url' => $action,
			'route' => self::ROUTE . '.service', 'user_token' => $token, 'index_url' => 'index.php',
			'can_read' => $this->user->hasPermission('modify', 'tool/notification'),
			'can_clear' => $this->user->hasPermission('modify', 'common/developer'),
			'can_manage' => $this->user->hasPermission('modify', 'marketplace/cron'),
			'can_refresh' => $this->user->hasPermission('access', 'marketplace/modification') && $this->user->hasPermission('modify', 'marketplace/modification'),
			'can_interval' => $this->user->hasPermission('modify', self::ROUTE) && method_exists(ReScheduler::class, 'interval'),
			'retry_supported' => method_exists(ReScheduler::class, 'retry'),
			'scheduler' => class_exists(ReScheduler::class)
		];
		$isPost = ($this->request->server['REQUEST_METHOD'] ?? '') === 'POST';
		$preview = $isPost && (($tab === 'demo' && ($this->request->post['op'] ?? '') === 'demoPreview')
			|| ($tab === 'integrity' && ($this->request->post['op'] ?? '') === 'scan'));
		if ($tab === 'demo') {
			$this->load->model('extension/ocn_admin/service_demo');
		}
		if ($isPost && !$preview) {
			try {
				$this->session->data['service_notice'] = ['success', $this->change($data, $this->request->post)];
			} catch (\Throwable $e) {
				$key = in_array($e->getMessage(), ['busy', 'stale', 'perf_stale', 'perf_thumbnail_invalid', 'disabled', 'unsupported', 'permission', 'failed','service_demo_stale','service_demo_conflict','service_demo_empty'], true) ? $e->getMessage() : 'error';
				if ($key === 'error') {
					$this->log->write('OCN Admin service ' . $tab . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ' ' . $e->getLine());
				}
				$this->session->data['service_notice'] = ['danger', $this->language->get(str_starts_with($key, 'service_demo_') ? $key : 'service_' . $key)];
			}
			$this->response->redirect($action, 303);
			return;
		}
		$data['notice'] = $this->session->data['service_notice'] ?? [];
		unset($this->session->data['service_notice']);
		$this->document->setTitle($this->language->get('service_title'));
		try {
			if ($tab === 'inbox') {
				$data += $inbox->page($get);
			} elseif ($tab === 'integrity') {
				$data['report'] = null;
				$data['directories'] = [];
				foreach (['cache' => DIR_CACHE, 'logs' => DIR_LOGS, 'image' => DIR_IMAGE, 'download' => DIR_DOWNLOAD] as $label => $path) {
					$data['directories'][$label] = is_dir($path) && is_writable($path);
				}
				$free = false;
				if (ServerInfo::active($this->config)) {
					if ($this->user->hasPermission('access', ServerInfo::ROUTE)) {
						$data['server_info_url'] = $this->url->link(ServerInfo::ROUTE, ['user_token' => $token]);
						$snapshot = ServerInfo::snapshot($this->db);
						foreach ($snapshot['disk'] ?? [] as $volume) {
							if (in_array('storage', $volume['roots'], true)) {
								$free = $volume['free'] ?? false;
								break;
							}
						}
					}
				} else {
					$free = @disk_free_space(DIR_STORAGE);
				}
				$data['disk_free'] = $free === false ? '—' : number_format($free / 1073741824, 2, '.', ' ') . ' GiB';
				if ($preview) {
					require_once DIR_EXTENSION . 'ocn_admin/system/library/integrity.php';
					$installed = $this->db->query("SELECT code, version FROM `" . DB_PREFIX . "extension_install`")->rows;
					$data['report'] = \OcnAdmin\Integrity::scan(rtrim(DIR_OPENCART, '/'), DIR_APPLICATION, array_column($installed, 'version', 'code'));
				}
			} elseif ($tab === 'performance') {
				$this->load->model('extension/ocn_admin/service_performance');
				$data['perf_states'] = $this->model_extension_ocn_admin_service_performance->states();
				$data['thumbnail'] = $this->model_extension_ocn_admin_service_performance->thumbnail();
			} elseif ($tab === 'cache') {
				$this->load->language('extension/ocn_admin/other/service_cache');
				$this->load->model('extension/ocn_admin/service_cache');
				$data['stats'] = $this->model_extension_ocn_admin_service_cache->stats();
				if ($this->user->hasPermission('access', 'marketplace/modification')) {
					$data['modifications'] = $this->url->link('marketplace/modification', 'user_token=' . $token);
				}
			} elseif ($tab === 'demo') {
				$model = $this->model_extension_ocn_admin_service_demo;
				$data['demo_pending'] = $model->interruption();
				$data['demo_backup'] = $model->latest();
				if ($preview) {
					$groups = $this->request->post['groups'] ?? [];
					if (is_array($groups) && $groups) {
						$data += $model->preview($groups);
					} else {
						$data['notice'] = ['warning', $this->language->get('service_demo_empty')];
					}
				}
				$data += ['demo_ticket'=>'', 'demo_groups'=>[], 'demo_selected'=>[]];
			} elseif ($tab === 'logs') {
				$this->load->language('extension/ocn_admin/other/service_logs');
				$this->load->model('extension/ocn_admin/service_logs');
				$data += $this->model_extension_ocn_admin_service_logs->read($get);
			} else {
				$data['stock'] = $this->url->link('marketplace/cron', 'user_token=' . $token);
				if ($data['scheduler']) {
					$data += (new ReScheduler($this->registry))->overview();
					$data['colors'] = ['idle' => 'secondary', 'success' => 'success', 'running' => 'primary', 'error' => 'danger', 'stuck' => 'warning'];
					$data['workers'] = $this->load->controller('extension/ocn_admin/event/workers');
					$errorLabel = function(array $run): string {
						return match ($run['error'] ?? '') {
							'' => '',
							'Unsupported cron action' => $this->language->get('service_err_route'),
							'PHP error' => $this->language->get('service_err_php'),
							'Controller exception' => $this->language->get('service_err_exception'),
							'Interrupted' => $this->language->get('service_err_interrupted'),
							default => $this->language->get('service_err_handler')
						};
					};
					foreach (['runs', 'jobs'] as $list) {
						foreach ($data[$list] as &$run) {
							$run['error'] = $errorLabel($run);
						}
						unset($run);
					}
					$data['clock'] = time();
					$data['zone'] = date_default_timezone_get();
					$data['command'] = "* * * * * php " . escapeshellarg(DIR_OPENCART . 'cron.php');
					foreach (['jobs' => ['last','next'], 'runs' => ['started']] as $list => $fields) {
						foreach ($data[$list] as &$row) {
							foreach ($fields as $field) {
								$row[$field . '_label'] = $row[$field] ? date('d.m.Y H:i:s', $row[$field]) : '—';
							}
						}
						unset($row);
					}
					$data['heartbeat_label'] = $data['heartbeat'] ? date('d.m.Y H:i:s', $data['heartbeat']) : '—';
				}
			}
			$data['body'] = $this->load->view('extension/ocn_admin/event/service_' . $tab, $data);
		} catch (\Throwable $e) {
			$this->log->write('OCN Admin service ' . $tab . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ' ' . $e->getLine());
			$data['notice'] = ['danger', $this->language->get('service_error')];
		}
		$data['ocn_notice'] = (require DIR_EXTENSION . 'ocn_admin/system/library/kit/notice.php')(
			(string)$this->config->get('config_language_admin'), $this->registry, self::ROUTE
		);
		$data['header'] = $this->load->controller('common/header');
		$data['header'] = str_replace('</head>', $this->load->view('extension/ocn_admin/kit/ui_assets') . '</head>', $data['header']);
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');
		$data['service_back'] = $this->url->link('common/dashboard', 'user_token=' . $token, true);
		$data['service_parents'] = [['href'=>$data['service_back'], 'text'=>$this->language->get('text_home')]];
		$this->response->setOutput($this->load->view('extension/ocn_admin/event/service', $data));
	}

	private function change(array $data, array $post): string {
		if ($data['tab'] === 'inbox' && $data['can_read']) {
			$this->model_extension_ocn_admin_service_inbox->mark($post);
			return $this->language->get('service_marked');
		}
		if (($post['ocn_risk_ack'] ?? null) !== '1') {
			throw new \RuntimeException('permission');
		}
		$op = $post['op'] ?? '';
		if ($data['tab'] === 'performance' && $op === 'performance' && $data['can_performance']) {
			$this->load->model('extension/ocn_admin/service_performance');
			$this->model_extension_ocn_admin_service_performance->change($post);
			return $this->language->get('service_perf_done');
		}
		if ($data['tab'] === 'demo' && $data['can_demo'] && in_array($op, ['demoApply','demoRestore','demoRecover'], true)) {
			$this->model_extension_ocn_admin_service_demo->change($post);
			if ($op === 'demoRecover') return $this->language->get('service_demo_recovered');
			return $this->language->get($op === 'demoApply' ? 'service_demo_done' : 'service_demo_restored');
		}
		if ($data['tab'] === 'cache' && $op === 'clear' && $data['can_clear']) {
			$this->load->model('extension/ocn_admin/service_cache');
			$result = $this->model_extension_ocn_admin_service_cache->clear((string)($post['group'] ?? ''));
			return sprintf($this->language->get('service_freed'), $result['count'], number_format($result['bytes'], 0, '.', ' '));
		}
		if ($data['tab'] === 'cache' && $op === 'refresh' && $data['can_refresh']) {
			return $this->refresh();
		}
		if ($data['tab'] !== 'cron' || !$data['can_manage'] || !$data['scheduler']
			|| !in_array($op, ['run', 'enable', 'disable', 'retry_on', 'retry_off', 'interval', 'undo_interval'], true) || !is_string($post['revision'] ?? null)
			|| !is_string($post['cron_id'] ?? null) || !ctype_digit($post['cron_id'])) {
			throw new \RuntimeException('permission');
		}
		$id = (int)$post['cron_id'];
		if (isset($post['action']) || isset($post['route'])) throw new \RuntimeException('permission');
		if ($op === 'interval' || $op === 'undo_interval') {
			if (!$data['can_interval'] || ($op === 'interval' && !is_string($post['cycle'] ?? null))) {
				throw new \RuntimeException('permission');
			}
			(new ReScheduler($this->registry))->interval($id, $post['revision'], $op === 'interval' ? $post['cycle'] : null);
		} elseif ($op === 'retry_on' || $op === 'retry_off') {
			if (!method_exists(ReScheduler::class, 'retry')) throw new \RuntimeException('unsupported');
			(new ReScheduler($this->registry))->retry($id, $post['revision'], $op === 'retry_on');
		} elseif ($op === 'run') {
			$job = $this->db->query("SELECT action FROM `" . DB_PREFIX . "cron` WHERE cron_id=$id")->row;
			if (($job['action'] ?? '') === 'extension/ocn_backup/cron/backup') throw new \RuntimeException('unsupported');
			$this->load->model('setting/store');
			$store = $this->model_setting_store->createStoreInstance();
			if (!(new ReScheduler($store))->run($id, $post['revision'])) {
				throw new \RuntimeException('failed');
			}
		} else {
			(new ReScheduler($this->registry))->toggle($id, $post['revision'], $op === 'enable');
		}
		return $this->language->get('service_done_' . $op);
	}

	/** Let the native compiler rebuild active overrides, never leave the directory intentionally empty. */
	private function refresh(): string {
		$dir = DIR_EXTENSION . 'ocmod';
		if (is_link($dir)) {
			throw new \RuntimeException('unsupported');
		}
		if (is_dir($dir)) {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
				if ($file->isLink() || !$file->isWritable()) {
					throw new \RuntimeException('unsupported');
				}
			}
		}
		$this->load->model('setting/setting');
		$before = $this->model_setting_setting->getValue('config_maintenance');
		$this->config->set('config_maintenance', $before);
		try {
			$this->load->controller('marketplace/modification.refresh');
			if (empty(json_decode($this->response->getOutput(), true)['success'])) {
				throw new \RuntimeException('write');
			}
		} finally {
			if ($this->model_setting_setting->getValue('config_maintenance') !== $before) {
				$this->model_setting_setting->editValue('config', 'config_maintenance', $before);
			}
		}
		return $this->language->get('service_refreshed');
	}
}
