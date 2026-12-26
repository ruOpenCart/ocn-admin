<?php
namespace Opencart\Admin\Controller\Extension\OcnAdmin\Event;

class Health extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/ocn_admin/event/health';

	public function footer(string &$route, array &$data): void {
		if (!empty($data['text_version']) && $this->config->get('other_admin_status') && $this->config->get('other_admin_health')
			&& $this->user->hasPermission('access', 'setting/setting') && $this->user->hasPermission('modify', 'setting/setting')) {
			$data['text_version'] .= ' · PHP ' . PHP_VERSION;
		}
	}

	public function index(string &$route, array &$data, string &$output): void {
		if ($route !== 'common/dashboard' || !$this->config->get('other_admin_status') || !$this->config->get('other_admin_health')
			|| !$this->user->hasPermission('access', 'setting/setting') || !$this->user->hasPermission('modify', 'setting/setting')
			|| str_contains($output, 'id="ocn-health"')) {
			return;
		}

		// Insert after the page header, independent of the number of dashboard rows.
		if (!preg_match('~</ol>\s*</div>\s*</div>\s*<div class="container-fluid">~', $output, $match, PREG_OFFSET_CAPTURE)) {
			return;
		}

		$this->load->language(self::ROUTE, 'ocn_health');
		$panel = $this->load->view(self::ROUTE, $this->report());
		$view = dirname(__DIR__, 2) . '/view/';
		$assets = '../extension/ocn_admin/admin/view/';
		$css = '<link rel="stylesheet" href="' . $assets . 'stylesheet/health.css?v=' . filemtime($view . 'stylesheet/health.css') . '"/>';
		$js = '<script defer src="' . $assets . 'javascript/health.js?v=' . filemtime($view . 'javascript/health.js') . '"></script>';
		$output = substr_replace($output, $panel, $match[0][1] + strlen($match[0][0]), 0);
		$output = str_replace('</head>', $css . $js . '</head>', $output);
	}

	private function text(string $key): string {
		return $this->language->get('ocn_health_' . $key);
	}

	private function report(): array {
		$groups = [];
		$warnings = 0;
		$add = function (string $group, string $label, string $value, bool $warning = false) use (&$groups, &$warnings): void {
			$groups[$this->text($group)][] = compact('label', 'value', 'warning');
			$warnings += (int)$warning;
		};

		$version = VERSION;
		if (defined('OCN_RE_VERSION')) {
			$version .= ' · Russian Edition ' . (str_starts_with(OCN_RE_VERSION, VERSION . '.') ? substr(OCN_RE_VERSION, strlen(VERSION) + 1) : OCN_RE_VERSION);
		}
		$database = $this->text('unknown');
		$cron = $this->text('unknown');
		$late = true;
		// The core updates date_modified before calling a job. It does not record success.
		try {
			$row = $this->db->query("SELECT VERSION() AS db_version, COUNT(*) AS active_jobs, MAX(date_modified) AS last_update,
				SUM(CASE WHEN cycle = 'day' AND date_modified < DATE_SUB(NOW(), INTERVAL 2 DAY) THEN 1 ELSE 0 END) AS late_daily
				FROM `" . DB_PREFIX . "cron` WHERE status = 1")->row;
			$raw = $row['db_version'];
			if (preg_match('/^(?:5\.5\.5-)?(\d+\.\d+(?:\.\d+)?)/', $raw, $number)) {
				$database = (stripos($raw, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . $number[1];
			}
			$cron = sprintf($this->text('active'), (int)$row['active_jobs']);
			$late = (int)$row['late_daily'] > 0;
			if ($row['last_update']) {
				$add('services', $this->text('last_update'), (string)$row['last_update']);
			}
			if ($late) {
				$cron .= ' · ' . sprintf($this->text('late'), (int)$row['late_daily']);
			}
		} catch (\Throwable $e) {
			// A failed diagnostic must not prevent access to the dashboard.
		}
		$add('services', 'Cron', $cron, $late);

		$engine = $this->config->get('config_mail_engine');
		$mail = match ($engine) {
			'smtp' => trim((string)$this->config->get('config_mail_smtp_hostname')) !== '' && (int)$this->config->get('config_mail_smtp_port') > 0 ? 'SMTP' : '',
			'mail' => function_exists('mail') ? 'PHP mail()' : '',
			default => ''
		};
		$add('services', $this->text('mail'), $mail ?: $this->text('mail_check'), !$mail);
		$cache = (string)$this->config->get('cache_engine');
		$add('services', $this->text('cache'), $cache . ' · ' . (int)$this->config->get('cache_expire') . ' ' . $this->text('seconds'));

		$https = !empty($this->request->server['HTTPS']);
		$add('checks', $this->text('connection'), $https ? 'HTTPS' : 'HTTP', !$https);
		$install = is_dir(DIR_OPENCART . 'install/');
		$add('checks', 'install/', $this->text($install ? 'remove' : 'absent'), $install);
		$display = !in_array(strtolower((string)ini_get('display_errors')), ['', 'off', '0', 'false', 'no'], true);
		$add('checks', 'display_errors', $this->text($display ? 'on' : 'off'), $display);
		$errors = (bool)$this->config->get('config_error_display');
		$add('checks', $this->text('errors'), $this->text($errors ? 'on' : 'off'), $errors);

		$failed = [];
		foreach (['cache' => DIR_CACHE, 'logs' => DIR_LOGS, 'image' => DIR_IMAGE, 'upload' => DIR_UPLOAD, 'download' => DIR_DOWNLOAD, 'extension' => DIR_EXTENSION] as $label => $path) {
			if (!is_dir($path) || !is_writable($path)) {
				$failed[] = $label;
			}
		}
		$add('checks', $this->text('write'), $failed ? $this->text('unwritable') . ' ' . implode(', ', $failed) : $this->text('available'), (bool)$failed);
		$logging = (bool)$this->config->get('config_error_log');
		$add('checks', $this->text('logging'), $this->text($logging ? 'on' : 'off'), !$logging);
		foreach (['errors_log' => $this->config->get('config_error_filename') ?: 'error.log', 'OCMOD' => 'ocmod.log'] as $key => $file) {
			$path = DIR_LOGS . $file;
			$safe = preg_match('/^[\w.-]+\.log$/D', $file) && !is_link($path);
			$size = $safe && is_file($path) ? @filesize($path) : false;
			$value = $size === false ? $this->text('absent') : $size . ' ' . $this->text('bytes');
			$add('services', $key === 'OCMOD' ? 'ocmod.log' : $this->text($key), $safe ? $value : $this->text('unknown'), !$safe || $size >= 10485760);
		}

		$add('server', 'OpenCart', VERSION);
		if (defined('OCN_RE_VERSION')) {
			$add('server', 'Russian Edition', OCN_RE_VERSION);
		}
		$add('server', 'PHP', PHP_VERSION, PHP_VERSION_ID < 80100);
		$add('server', $this->text('database'), $database);
		foreach (['memory_limit', 'upload_max_filesize', 'post_max_size', 'max_input_vars', 'max_execution_time'] as $key) {
			$add('server', $key, (string)ini_get($key));
		}
		$modules = ['curl', 'gd', 'openssl', 'zlib', 'zip', 'iconv', 'mbstring', 'dom'];
		$missing = array_diff($modules, get_loaded_extensions());
		$add('server', $this->text('modules'), $missing ? $this->text('missing') . ' ' . implode(', ', $missing) : implode(', ', $modules), (bool)$missing);

		$links = [];
		foreach (['settings' => 'setting/setting', 'tasks' => 'marketplace/cron', 'logs' => 'tool/log'] as $key => $target) {
			if ($this->user->hasPermission('access', $target)) {
				$links[$this->text($key)] = $this->url->link($target, ['user_token' => $this->session->data['user_token']], true);
			}
		}
		return [
			'title' => $this->text('title'),
			'summary' => $warnings ? sprintf($this->text('warnings'), $warnings) : $this->text('ok'),
			'warnings' => $warnings,
			'version' => $version,
			'php' => PHP_VERSION,
			'database' => $database,
			'groups' => $groups,
			'links' => $links,
			'note' => $this->text('note')
		];
	}
}
