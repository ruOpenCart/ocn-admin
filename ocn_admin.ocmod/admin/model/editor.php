<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class Editor extends \Opencart\System\Engine\Model {
	private const NEW_ID = 2147483647;
	private const TABLE = DB_PREFIX . 'ocn_admin_undo';

	public function checkpoint(): array {
		if (!$this->db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . self::TABLE . "'")->num_rows) {
			return [];
		}

		return $this->db->query("SELECT name, ticket FROM " . self::TABLE . " WHERE id = 1")->row;
	}

	public function run(string $action, array $input): array {
		if ($action === 'preview') {
			return $this->plan($input)['report'];
		}

		if (!in_array($action, ['apply', 'rollback'], true) || !is_string($input['ticket'] ?? null) || !$input['ticket']) {
			throw new \RuntimeException('stale');
		}

		// Serialize writers, including the first apply before a checkpoint exists.
		$this->db->query("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (id TINYINT PRIMARY KEY, name VARCHAR(64), ticket CHAR(64), snapshot MEDIUMBLOB) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$this->db->query("START TRANSACTION");
		$written = [];

		try {
			$undo = $this->db->query("SELECT * FROM " . self::TABLE . " WHERE id = 1 FOR UPDATE")->row;
			$this->db->query("SELECT modification_id FROM " . DB_PREFIX . "modification FOR UPDATE");

			if ($action === 'apply') {
				$plan = $this->plan($input);
				if (!hash_equals($plan['report']['ticket'], $input['ticket'])) {
					throw new \RuntimeException('stale');
				}

				$id = $this->saveRow($plan['row']);
				$from = $plan['from'];
				$to = $plan['to'];
				$snapshot = [
					'id' => $id, 'previous' => $plan['previous'], 'from' => $from,
					'hash' => $this->fingerprint($to)
				];
				$bytes = base64_encode(gzcompress(serialize($snapshot)));
				if (strlen($bytes) > 3000000) {
					throw new \RuntimeException('limit');
				}

				$this->db->query("REPLACE INTO " . self::TABLE . " SET id=1, name='" . $this->db->escape($plan['row']['name']) . "', ticket='" . bin2hex(random_bytes(32)) . "', snapshot='" . $bytes . "'");
			} else {
				if (!$undo || !hash_equals($undo['ticket'], $input['ticket'])) {
					throw new \RuntimeException('stale');
				}

				$snapshot = unserialize(gzuncompress(base64_decode($undo['snapshot'])), ['allowed_classes' => false]);
				$to = $snapshot['from'];
				$from = [];
				foreach ($to as $file => $content) {
					$from[$file] = $this->readCache($file);
				}
				if ($snapshot['hash'] !== $this->fingerprint($from)) {
					throw new \RuntimeException('stale');
				}

				if ($snapshot['previous']) {
					$this->saveRow($snapshot['previous']);
				} else {
					$this->db->query("DELETE FROM " . DB_PREFIX . "modification WHERE modification_id = " . (int)$snapshot['id']);
				}
				$this->db->query("DELETE FROM " . self::TABLE . " WHERE id=1");
			}

			foreach ($to as $file => $content) {
				if ($this->readCache($file) !== $from[$file]) {
					throw new \RuntimeException('stale');
				}
				$this->writeCache($file, $content);
				$written[] = $file;
			}
			$this->db->query("COMMIT");
		} catch (\Throwable $e) {
			$failed = false;
			foreach (array_reverse($written) as $file) {
				try {
					$this->writeCache($file, $from[$file]);
				} catch (\Throwable $ignored) {
					$failed = true;
				}
			}
			$this->db->query("ROLLBACK");
			if ($failed) {
				throw new \RuntimeException('write');
			}
			throw $e;
		}

		return ['success' => $this->language->get('text_ocmod_' . ($action === 'apply' ? 'applied' : 'restored'))];
	}

	private function saveRow(array $row): int {
		$fields = [];
		foreach (['name', 'code', 'description', 'author', 'version', 'link', 'xml', 'status'] as $key) {
			$fields[] = $key . "='" . $this->db->escape($row[$key]) . "'";
		}
		$set = implode(', ', $fields);
		$table = DB_PREFIX . 'modification';
		$id = (int)$row['modification_id'];
		if ($id === self::NEW_ID) {
			$this->db->query("INSERT INTO $table SET extension_install_id=0, date_added=NOW(), $set");
			return (int)$this->db->getLastId();
		}

		$this->db->query("UPDATE $table SET $set WHERE modification_id=$id");
		return $id;
	}

	private function metadata(string $xml, int $id): array {
		if (!$xml || strlen($xml) > 2097152 || !mb_check_encoding($xml, 'UTF-8') || preg_match('~<!DOCTYPE|<!ENTITY|</textarea|\x00~i', $xml)) {
			throw new \RuntimeException('xml');
		}

		$dom = new \DOMDocument();
		if (!@$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype || $dom->documentElement->nodeName !== 'modification') {
			throw new \RuntimeException('xml');
		}

		$row = ['xml' => $xml, 'status' => '1', 'modification_id' => $id];
		$xpath = new \DOMXPath($dom);
		foreach (['name' => 64, 'code' => 64, 'author' => 64, 'version' => 32, 'link' => 255, 'description' => 8192] as $key => $max) {
			$value = trim($xpath->evaluate('string(/modification/' . $key . ')'));
			if (mb_strlen($value) > $max || strpbrk($value, '<>') !== false) {
				throw new \RuntimeException('xml');
			}
			$row[$key] = $value;
		}
		if (!$row['name'] || !preg_match('/^[a-z0-9_.-]+$/iD', $row['code']) || ($row['link'] && !preg_match('~^https?://[^\s"\'<>]+$~iD', $row['link']))) {
			throw new \RuntimeException('xml');
		}
		return $row;
	}

	private function systemRows(): array {
		$rows = [];
		foreach (glob(DIR_SYSTEM . '*.ocmod.xml') ?: [] as $path) {
			if (is_link($path) || filesize($path) > 2097152) {
				throw new \RuntimeException('path');
			}
			$rows[] = ['modification_id' => 0, 'xml' => file_get_contents($path)];
		}
		return $rows;
	}

	private function fingerprint(array $cache): string {
		$rows = $this->db->query("SELECT * FROM " . DB_PREFIX . "modification ORDER BY modification_id")->rows;
		$sources = [];
		foreach (array_keys($cache) as $file) {
			$this->cachePath($file);
			[$prefix, $relative] = explode('/', $file, 2);
			$root = ['admin' => DIR_APPLICATION, 'catalog' => DIR_CATALOG, 'system' => DIR_SYSTEM, 'extension' => DIR_EXTENSION][$prefix];
			$sources[$file] = @hash_file('sha256', $root . $relative);
			if (!$sources[$file]) {
				throw new \RuntimeException('stale');
			}
		}
		return hash('sha256', serialize([$rows, $this->systemRows(), $cache, $sources]));
	}

	private function plan(array $input): array {
		$id = (int)($input['modification_id'] ?? 0) ?: self::NEW_ID;
		$row = $this->metadata($input['xml'] ?? '', $id);
		$name = $this->db->escape($row['name']);
		$code = $this->db->escape($row['code']);
		// Use the store's collation, not PHP lexical order, to place the new XML.
		$rows = $this->db->query("SELECT *, name < '$name' AS earlier, name = '$name' AS same_name, code = '$code' AS same_code FROM " . DB_PREFIX . "modification ORDER BY name")->rows;
		$previous = [];
		$current = $next = $this->systemRows();
		$inserted = false;
		foreach ($rows as $item) {
			if ($item['status']) {
				$current[] = $item;
			}
			if ((int)$item['modification_id'] === $id) {
				$previous = $item;
				continue;
			}
			if ($item['same_code'] || ($item['status'] && $item['same_name'])) {
				throw new \RuntimeException('duplicate');
			}
			if (!$item['status']) {
				continue;
			}
			if (!$inserted && !$item['earlier']) {
				$next[] = $row;
				$inserted = true;
			}
			$next[] = $item;
		}
		if (!$inserted) {
			$next[] = $row;
		}
		if ($id !== self::NEW_ID && (!$previous || $previous['code'] !== $row['code'])) {
			throw new \RuntimeException('conflict');
		}

		$this->load->model('extension/ocn_admin/preview');
		$before = $this->model_extension_ocn_admin_preview->compile($current, -1);
		$after = $this->model_extension_ocn_admin_preview->compile($next, $id);
		$operations = $after['operations'];
		$warning = '';
		foreach ($operations as $op) {
			if (!$op['changes']) {
				$warning = 'missing';
			}
		}

		$from = $to = $diff = [];
		$originals = $before['originals'] + $after['originals'];
		foreach ($originals as $file => $original) {
			$old = $before['files'][$file] ?? $original;
			$new = $after['files'][$file] ?? $original;
			if ($old === $new) {
				continue;
			}
			if (str_ends_with($file, '.twig')) {
				try {
					$twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
					$twig->parse($twig->tokenize(new \Twig\Source($new, $file)));
				} catch (\Twig\Error\SyntaxError $e) {
					throw new \RuntimeException('syntax');
				}
			}
			$from[$file] = $this->readCache($file);
			if ($from[$file] !== ($old === $original ? null : $old)) {
				$warning = 'conflict';
			}
			$to[$file] = $new === $original ? null : $new;
			$diff[] = $this->context($file, $old, $new);
		}
		if (!$warning && (!$operations || !$diff)) {
			$warning = 'empty';
		}
		$state = [$row, $originals, $to, $this->fingerprint($from), $this->checkpoint()];
		$ticket = $warning ? '' : hash_hmac('sha256', serialize($state), $this->session->data['ocn_editor_key']);
		$warning = $warning ? $this->language->get('error_ocmod_' . $warning) : '';
		$report = compact('operations', 'diff', 'ticket', 'warning');
		return compact('row', 'previous', 'report', 'from', 'to');
	}

	private function context(string $file, string $old, string $new): array {
		$a = explode("\n", $old);
		$b = explode("\n", $new);
		$start = $end = 0;
		$n = min(count($a), count($b));
		while ($start < $n && $a[$start] === $b[$start]) {
			$start++;
		}
		while ($end < $n - $start && $a[count($a)-1-$end] === $b[count($b)-1-$end]) {
			$end++;
		}
		$start = max(0, $start - 2);
		$end = max(0, $end - 2);
		$excerpt = static fn(array $lines): string => implode("\n", array_slice($lines, $start, count($lines) - $start - $end));
		return ['file' => $file, 'before' => $excerpt($a), 'after' => $excerpt($b)];
	}

	private function cachePath(string $file): string {
		if (!preg_match('~^(admin|catalog|system|extension)/([a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(php|twig)$~D', $file)) {
			throw new \RuntimeException('path');
		}

		$path = rtrim(DIR_EXTENSION, '/\\');
		foreach (explode('/', 'ocmod/' . $file) as $part) {
			$path .= '/' . $part;
			if (is_link($path)) {
				throw new \RuntimeException('path');
			}
		}
		return $path;
	}

	private function readCache(string $file): ?string {
		$path = $this->cachePath($file);
		if (!file_exists($path)) {
			return null;
		}
		if (!is_file($path) || filesize($path) > 4194304 || ($value = @file_get_contents($path)) === false) {
			throw new \RuntimeException('conflict');
		}
		return $value;
	}

	private function writeCache(string $file, ?string $content): void {
		$path = $this->cachePath($file);
		$dir = dirname($path);
		if ($content === null) {
			if (!@unlink($path)) {
				throw new \RuntimeException('write');
			}
		} else {
			if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
				throw new \RuntimeException('write');
			}
			$tmp = $dir . '/.ocn-' . bin2hex(random_bytes(16)) . '.php';
			if (@file_put_contents($tmp, $content) !== strlen($content) || !@rename($tmp, $path)) {
				@unlink($tmp);
				throw new \RuntimeException('write');
			}
		}
		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($path, true);
		}
	}
}
