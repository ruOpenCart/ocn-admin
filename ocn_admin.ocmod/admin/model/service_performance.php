<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

use Opencart\System\Library\ReIndex;

class ServicePerformance extends \Opencart\System\Engine\Model {
	private const FLAGS = ['catalog' => 're_catalog_fast', 'sessions' => 're_skip_empty_sessions'];

	private function flag(string $key, bool $lock = false): string {
		$sql = "SELECT store_id, code, value, serialized FROM " . DB_PREFIX . "setting WHERE `key`='$key'";
		$rows = $this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->rows;
		if (!$rows) return 'on';
		if (count($rows) !== 1 || $rows[0]['code'] !== 're_performance' || (int)$rows[0]['store_id']
				|| $rows[0]['serialized'] || (string)$rows[0]['value'] !== '0') return 'conflict';
		return 'off';
	}

	public function states(): array {
		$states = ['index' => (new ReIndex($this->db, DB_PREFIX))->state()];
		foreach (self::FLAGS as $id => $key) $states[$id] = $this->flag($key);
		return $states;
	}

	public function change(array $post): void {
		$id = $post['target'] ?? null;
		$from = $post['state'] ?? null;
		if ($id === 'index' && in_array($from, ['managed', 'missing'], true)) {
			$index = new ReIndex($this->db, DB_PREFIX);
			if ($index->state() !== $from) throw new \RuntimeException('perf_stale');
			$result = $index->set($from === 'missing');
			if (!in_array($result, $from === 'missing' ? ['managed'] : ['missing', 'external'], true)) {
				throw new \RuntimeException('perf_stale');
			}
			return;
		}
		if (!is_string($id) || !isset(self::FLAGS[$id]) || !in_array($from, ['on','off'], true)) {
			throw new \RuntimeException('permission');
		}
		$key = self::FLAGS[$id];
		$table = DB_PREFIX . 'setting';
		$this->db->query('START TRANSACTION');
		try {
			if ($this->flag($key, true) !== $from) throw new \RuntimeException('perf_stale');
			if ($from === 'on') {
				$this->db->query("INSERT INTO $table SET store_id=0, code='re_performance', `key`='$key', value='0', serialized=0");
			} else {
				$this->db->query("DELETE FROM $table WHERE store_id=0 AND code='re_performance' AND `key`='$key' AND value='0' AND serialized=0");
			}
			if ($this->flag($key, true) !== ($from === 'on' ? 'off' : 'on')) throw new \RuntimeException('perf_stale');
			$this->db->query('COMMIT');
		} catch (\Throwable $e) {
			$this->db->query('ROLLBACK');
			throw $e;
		}
	}
}
