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
			'updates' => $this->updates(),
			'revision' => filemtime(dirname(__DIR__, 2) . '/view/javascript/extensions.js')
		]);
		$output = str_replace($anchor, $html . $anchor, $output);
	}

	/** Optional local Updater cache. Never initialise tables or contact GitHub from this page. */
	private function updates(): ?array {
		if (!$this->user->hasPermission('access', 'extension/ocn_updater/other/updater')) {
			return null;
		}

		$p = DB_PREFIX;
		try {
			if ($this->db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
				AND table_name IN ('{$p}ocn_releases','{$p}ocn_snapshots')")->num_rows !== 2) {
				return null;
			}
			$rows = $this->db->query("SELECT i.code, i.version, r.report FROM {$p}extension_install i
				JOIN {$p}ocn_releases r ON r.code=CAST(i.code AS BINARY)
				LEFT JOIN {$p}ocn_snapshots s ON s.code=CAST(i.code AS BINARY) AND s.slot='pending'
				WHERE i.status=1 AND s.code IS NULL")->rows;
		} catch (\Throwable $e) {
			return null;
		}

		$updates = null;
		foreach ($rows as $row) {
			$code = $row['code'];
			$release = json_decode($row['report'], true, 8);
			$latest = $release['version'] ?? '';
			if (!preg_match('/^ocn_[a-z0-9_]+$/D', $code) || $code === 'ocn_updater'
				|| !is_string($latest) || !$latest || isset($release['error'])) {
				continue;
			}
			$updates ??= [];
			if (!is_string($release['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/iD', $release['sha256'])) {
				continue;
			}
			if ($code === 'ocn_language_russian') {
				$pattern = '/^' . preg_quote(VERSION, '/') . '\.RE([1-9][0-9]*)$/D';
				$newer = preg_match($pattern, $row['version'], $from) && preg_match($pattern, $latest, $to) && $to[1] > $from[1];
			} else {
				$newer = preg_match('/^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)\.\d+)?$/iD', $row['version'])
					&& preg_match('/^\d+\.\d+\.\d+$/D', $latest) && version_compare($row['version'], $latest, '<');
			}
			if ($newer) {
				$updates[] = $code;
			}
		}
		return $updates;
	}
}
