<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

/** Read-only projection. Never send queue records, storage paths or supplier data to Twig. */
final class Workers extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/event/workers';

	public function index(): string {
		$token = $this->session->data['user_token'] ?? '';
		if (!$this->user->isLogged() || !$token || $token !== ($this->request->get['user_token'] ?? null)
			|| !$this->config->get('other_admin_status') || !$this->config->get('other_admin_tools')
			|| !$this->user->hasPermission('access', 'extension/ocn_admin/other/admin')
			|| !$this->user->hasPermission('access', 'marketplace/cron')) {
			return '';
		}

		$this->load->language(self::ROUTE);
		$rows = [];
		foreach (['backup', 'exchange'] as $module) {
			$route = "extension/ocn_$module/module/$module";
			if (!$this->user->hasPermission('access', $route)
				|| !$this->db->query("SELECT 1 FROM " . DB_PREFIX . "extension WHERE extension='ocn_$module' AND `type`='module' AND code='$module'")->num_rows) {
				continue;
			}
			if ($module === 'backup') {
				$rows += $this->backup();
			} else {
				$installed = $this->db->query("SELECT version FROM " . DB_PREFIX . "extension_install
					WHERE code='ocn_exchange' AND status=1 LIMIT 1")->row;
				if (version_compare($installed['version'] ?? '0', '1.4.0', '<')) {
					continue;
				}
				$rows['exchange'] = $this->exchange();
			}
		}
		return $rows ? $this->load->view(self::ROUTE, ['worker_rows' => $rows]) : '';
	}

	private function row(string $command, string $state, int $stamp = 0): array {
		$age = time() - $stamp;
		$label = '';
		if ($stamp > 0 && $age >= 0) {
			$label = date('d.m.Y H:i:s T', $stamp) . ' · ' . sprintf($this->language->get('worker_age'), intdiv($age, 60));
		}
		return [
			'command' => $command, 'time' => $label,
			'state' => $this->language->get('worker_' . $state),
			'warning' => in_array($state, ['late', 'failed', 'unknown'], true)
		];
	}

	/** Reject unsafe files and cap reads even if a writer replaces the file. */
	private function record(string $path): ?array {
		if (is_link($path)) {
			return null;
		}
		if (!file_exists($path)) {
			return [];
		}
		$stat = @stat($path);
		if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || $stat['size'] > 1048576) {
			return null;
		}
		$raw = @file_get_contents($path, false, null, 0, 1048577);
		if (!$raw || strlen($raw) > 1048576) {
			return null;
		}
		$data = json_decode($raw, true, 32);
		return is_array($data) && !array_is_list($data) ? $data : null;
	}

	private function backup(): array {
		$root = (string)getenv('OCN_BACKUP_DIR');
		$valid = $root !== '' && @realpath($root) === $root && is_dir($root) && is_readable($root)
			&& ($mode = @fileperms($root)) !== false && !($mode & 0077);
		$can = fn(string $right): bool => $this->user->hasPermission('modify', 'extension/ocn_backup/permission/' . $right);
		$rows = [];
		if ($can('schedule') && $can('create') && $can('delete')) {
			$schedule = $valid ? $this->record($root . '/.schedule.json') : null;
			$stamp = (int)($schedule['heartbeat'] ?? 0);
			$next = (int)($schedule['next'] ?? PHP_INT_MAX);
			foreach ((array)($schedule['rules'] ?? []) as $rule) {
				if (!empty($rule['enabled']) && isset($rule['next'])) {
					$next = min($next, (int)$rule['next']);
				}
			}
			$state = match (true) {
				$schedule === null, $stamp > time() => 'unknown',
				empty($schedule['enabled']) => 'off',
				$next <= time() - 300 => 'late',
				!$stamp => 'waiting',
				$stamp <= time() - 300 => 'late',
				default => 'active'
			};
			$rows['backup'] = $this->row('extension/ocn_backup/system/cron.php', $state, $stamp);
		}
		if ($can('create') && $this->user->hasPermission('access', 'extension/ocn_updater/other/updater')) {
			$point = $valid ? $this->record($root . '/.update-point.json') : null;
			$stamp = (int)($point['created'] ?? 0);
			$state = match ($point['state'] ?? '') {
				'queued' => $stamp <= time() - 3600 ? 'late' : 'pending',
				'failed' => 'failed',
				'ready', 'consumed' => 'done',
				default => $point === [] ? 'waiting' : 'unknown'
			};
			$rows['point'] = $this->row('extension/ocn_backup/system/update.php worker', $state, $stamp);
		}
		if ($can('cloud') && $this->user->hasPermission('modify', 'extension/ocn_backup/module/backup')) {
			$mode = getenv('OCN_CLOUD_MODE');
			$beats = [];
			$invalid = !$valid;
			if ($valid && in_array($mode, ['live', 'mock'], true)) {
				foreach (['yandex','google','dropbox'] as $provider) {
					$queue = $this->record("$root/.cloud-$mode-$provider.queue.json");
					if ($queue === null) {
						$invalid = true;
					} elseif (!empty($queue['connected'])) {
						$beats[] = (int)($queue['heartbeat'] ?? 0);
					}
				}
			}
			$stamp = $beats ? min($beats) : 0;
			$state = match (true) {
				$invalid, $stamp > time() => 'unknown',
				!$beats => 'off',
				!$stamp => 'waiting',
				$stamp <= time() - 300 => 'late',
				default => 'active'
			};
			$rows['cloud'] = $this->row('extension/ocn_backup/system/cloud.php worker', $state, $stamp);
		}
		return $rows;
	}

	private function exchange(): array {
		$command = 'extension/ocn_exchange/system/schedule.php';
		foreach (['extension/ocn_exchange/import', 'extension/ocn_exchange/profile', 'extension/ocn_exchange/schedule', 'catalog/product'] as $route) {
			if (!$this->user->hasPermission('access', $route)) {
				return $this->row($command, 'rights');
			}
		}
		if (!$this->user->hasPermission('modify', 'extension/ocn_exchange/import')
			|| !$this->user->hasPermission('modify', 'extension/ocn_exchange/schedule')) {
			return $this->row($command, 'rights');
		}
		if (!$this->config->get('module_exchange_status') || $this->config->get('config_maintenance')) {
			return $this->row($command, 'off');
		}
		$base = DIR_STORAGE . 'ocn_exchange/schedules';
		if (is_link(dirname($base)) || is_link($base)) {
			return $this->row($command, 'unknown');
		}
		$paths = @glob($base . '/*.json');
		if ($paths === false || count($paths) > 500) {
			return $this->row($command, 'unknown');
		}
		$last = 0;
		$late = $failed = $enabled = false;
		foreach ($paths as $path) {
			$id = basename($path, '.json');
			if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
				continue;
			}
			$task = $this->record($path);
			if (($task['id'] ?? '') !== $id) {
				return $this->row($command, 'unknown');
			}
			if (($task['owner'] ?? 0) !== (int)$this->user->getId() || empty($task['enabled'])) {
				continue;
			}
			$enabled = true;
			$last = max($last, (int)($task['last'] ?? 0));
			$late = $late || (int)($task['next'] ?? 0) <= time() - 300;
			$failed = $failed || ($task['status'] ?? '') === 'error';
		}
		$state = match (true) {
			!$enabled => 'empty',
			$last > time() => 'unknown',
			$late => 'late',
			$failed => 'failed',
			!$last => 'waiting',
			default => 'done'
		};
		return $this->row($command, $state, $last);
	}
}
