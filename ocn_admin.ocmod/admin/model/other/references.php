<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin\Other;

use RuntimeException;

class References extends \Opencart\System\Engine\Model {
	private const IMAGES = ['product', 'product_image', 'category', 'manufacturer', 'banner_image', 'option_value', 'location', 'user', 'article_description', 'topic_description'];
	private const HTML = ['product_description', 'category_description', 'information_description', 'article_description', 'topic_description'];
	private const ROW_LIMIT = 300000;
	private const BYTE_LIMIT = 268435456;
	private const FIELD_LIMIT = 524288;
	private const EXTENSION = '~\.(?:jpe?g|png|gif|webp|svg|ico)~i';

	/**
	 * One reference per matching column. Fingerprints describe the original values.
	 * The caller owns the transaction and must roll it back on failure or a stale preview.
	 */
	public function inspect(array $paths, string $newPath = '', bool $apply = false, bool $batch = false): array {
		if (!$paths) {
			return [];
		}
		if (count($paths) > 2000 || ($newPath !== '' && count($paths) !== 1)) {
			throw new RuntimeException('error_scan');
		}
		try {
			$index = $results = $hashes = $updates = [];
			foreach ($paths as $path) {
				if (!is_string($path) || !preg_match('~^(.+)\.(jpe?g|png|gif|webp|svg|ico)$~iuD', $path, $parts)) {
					throw new RuntimeException('error_scan');
				}
				$stem = mb_strtolower($parts[1], 'UTF-8');
				$index[substr($stem, -1)][strlen($stem)][$stem][strtolower($parts[2])][] = $path;
				$results[$path] = ['references' => 0, 'blocked' => false];
				$hashes[$path] = hash_init('sha256');
			}
			$bytes = 0;
			foreach ($this->rows($apply) as [$table, $schema, $row, $keys]) {
				foreach ($schema['columns'] as $column => $meta) {
					$value = $row[$column] ?? '';
					if ($value === '') {
						continue;
					}
					foreach ($this->matches($value, $index) as $path => $_) {
						$results[$path]['references']++;
						// A previous file in the batch may already have changed this HTML field.
						// Check the identities of the referring fields and reparse their current values.
						hash_update($hashes[$path], serialize([$table, $keys, $column, $batch ? '' : hash('sha256', $value)]));
						if ($newPath === '') {
							continue;
						}
						$replacement = $this->replace($table, $column, $value, $path, $newPath);
						if (!$keys || !$schema['transactional'] || $meta['extra'] !== '' || isset($keys[$column])
							|| $replacement === null || $replacement === $value
							|| mb_strlen($replacement, 'UTF-8') > $meta['characters'] || strlen($replacement) > $meta['bytes']
							|| $this->matches($replacement, $index)) {
							$results[$path]['blocked'] = true;
						} else {
							$bytes += strlen($value) + strlen($replacement);
							if ($bytes > 8388608 || $results[$path]['references'] > 5000) {
								throw new RuntimeException('error_scan');
							}
							if ($apply) {
								$updates[] = [$table, $keys, $column, $value, $replacement];
							}
						}
					}
				}
			}
			foreach ($results as $path => $result) {
				$results[$path]['fingerprint'] = hash_final($hashes[$path]);
				if ($result['blocked']) {
					$updates = [];
				}
			}
			foreach ($updates as [$table, $keys, $column, $before, $after]) {
				$where = [];
				foreach ($keys as $name => $value) {
					$where[] = $this->identifier($name) . ' = ' . $this->quote($value);
				}
				$field = $this->identifier($column);
				$where[] = 'CAST(' . $field . ' AS BINARY) = CAST(' . $this->quote($before) . ' AS BINARY)';
				$this->db->query('UPDATE ' . $this->identifier(DB_PREFIX . $table) . ' SET ' . $field . ' = ' . $this->quote($after) . ' WHERE ' . implode(' AND ', $where));
				if ($this->db->countAffected() !== 1) {
					throw new RuntimeException('error_scan');
				}
			}
			return $results;
		} catch (\Throwable $e) {
			// OpenCart's SQL exceptions include the query and potentially private content.
			throw new RuntimeException('error_scan');
		}
	}

	/** Demo cleanup errs on the side of keeping even a filename-only reference. */
	public function demoReferences(array $paths, array $removed, bool $lock): array {
		$found = $skip = [];
		$index = ['demo' => true];
		foreach ($paths as $path) {
			$stem = strtolower(pathinfo($path, PATHINFO_FILENAME));
			$index[substr($stem, -1)][strlen($stem)][$stem][strtolower(pathinfo($path, PATHINFO_EXTENSION))][] = $path;
		}
		foreach ($this->rows($lock, true) as [$table, $schema, $row]) {
			if (isset($removed[$table])) {
				// Compare the same primary keys and text columns the bounded scan fetched.
				// Count occurrences so one removal cannot hide a duplicate live reference.
				if (!isset($skip[$table])) {
					$skip[$table] = [];
					foreach ($removed[$table] as $record) {
						$projection = array_replace(array_fill_keys(array_keys($row), null), array_intersect_key($record, $row));
						if (!array_diff_key($row, $record)) {
							$skip[$table][] = hash('sha256', serialize($projection));
						}
					}
					$skip[$table] = array_count_values($skip[$table]);
				}
				$key = hash('sha256', serialize($row));
				if (!empty($skip[$table][$key])) {
					$skip[$table][$key]--;
					continue;
				}
			}
			foreach ($schema['columns'] as $column => $_) {
				$found += $this->matches((string)($row[$column] ?? ''), $index);
			}
		}
		return $found;
	}

	private function identifier(string $name): string {
		return chr(96) . str_replace(chr(96), chr(96) . chr(96), $name) . chr(96);
	}

	private function quote(string $value): string {
		return "'" . $this->db->escape($value) . "'";
	}

	private function schema(bool $demo): array {
		$sql = "SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_KEY, c.DATA_TYPE, c.EXTRA, c.CHARACTER_MAXIMUM_LENGTH, c.CHARACTER_OCTET_LENGTH, t.ENGINE, t.TABLE_ROWS
			FROM information_schema.COLUMNS c INNER JOIN information_schema.TABLES t
			ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME
			WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
			ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION";
		$tables = [];
		$estimated = 0;
		foreach ($this->db->query($sql)->rows as $field) {
			$name = $field['TABLE_NAME'];
			if (!str_starts_with($name, DB_PREFIX)) {
				continue;
			}
			$name = substr($name, strlen(DB_PREFIX));
			if ($name === 'ocn_demo_backup' || preg_match('~(?:^|_)(?:sessions?|logs?)$~iD', $name)
				|| (!$demo && preg_match('~(?:^|_)(?:history|histories)$~iD', $name))) {
				continue;
			}
			$column = $field['COLUMN_NAME'];
			if ($field['COLUMN_KEY'] === 'PRI') {
				$tables[$name]['keys'][] = $column;
			}
			if (!in_array($field['DATA_TYPE'], ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'enum', 'set'], true)) {
				continue;
			}
			if (!isset($tables[$name]['columns'])) {
				$estimated += (int)$field['TABLE_ROWS'];
				$tables[$name]['transactional'] = $field['ENGINE'] === 'InnoDB';
				$tables[$name]['keys'] ??= [];
			}
			$tables[$name]['columns'][$column] = [
				'characters' => (int)$field['CHARACTER_MAXIMUM_LENGTH'],
				'bytes' => (int)$field['CHARACTER_OCTET_LENGTH'],
				'extra' => $field['EXTRA']
			];
		}
		if (!$tables || $estimated > self::ROW_LIMIT || count($tables) > 1000) {
			throw new RuntimeException('error_scan');
		}
		return $tables;
	}

	private function rows(bool $lock, bool $demo = false): \Generator {
		$started = microtime(true);
		$count = $bytes = 0;
		foreach ($this->schema($demo) as $name => $table) {
			if (empty($table['columns'])) {
				continue;
			}
			$fields = [];
			$width = 0;
			// Descriptions are MEDIUMTEXT, but most contain only a few kilobytes.
			// Bound each buffered result and fetch unusually large values by primary key.
			$cap = $table['keys'] ? 32768 : self::FIELD_LIMIT;
			foreach ($table['columns'] as $column => $meta) {
				$field = $this->identifier($column);
				$width += min($meta['bytes'] ?: $cap, $cap);
				$fields[$column] = ($meta['bytes'] && $meta['bytes'] <= $cap) ? $field
					: 'LEFT(CAST(' . $field . ' AS BINARY), ' . ($cap + 1) . ') AS ' . $field;
			}
			$size = min(512, max(1, intdiv(8388608, max(1, $width))));
			$primary = array_map([$this, 'identifier'], $table['keys']);
			foreach ($table['keys'] as $column) {
				$fields[$column] = $this->identifier($column);
			}
			$from = ' FROM ' . $this->identifier(DB_PREFIX . $name);
			$locking = $lock && $table['transactional'] ? ' FOR UPDATE' : '';
			$base = 'SELECT ' . implode(', ', $fields) . $from;
			$sort = implode(', ', $primary);
			$where = '';
			$offset = 0;
			do {
				if (microtime(true) - $started > 10) {
					throw new RuntimeException('error_scan');
				}
				$sql = $base . $where . ($sort ? ' ORDER BY ' . $sort : '') . ' LIMIT ' . $size;
				if (!$sort && $offset) {
					$sql .= ' OFFSET ' . $offset;
				}
				$rows = $this->db->query($sql . $locking)->rows;
				foreach ($rows as $row) {
					if (++$count > self::ROW_LIMIT) {
						throw new RuntimeException('error_scan');
					}
					$keys = [];
					foreach ($table['keys'] as $column) {
						$keys[$column] = $row[$column];
					}
					foreach ($row as $column => $value) {
						$length = strlen((string)$value);
						if ($length > $cap && $keys && !isset($keys[$column])) {
							$filter = [];
							foreach ($keys as $key => $id) {
								$filter[] = $this->identifier($key) . ' = ' . $this->quote($id);
							}
							$field = $this->identifier($column);
							$full = 'SELECT LEFT(CAST(' . $field . ' AS BINARY), ' . (self::FIELD_LIMIT + 1) . ') AS ' . $field;
							$result = $this->db->query($full . $from . ' WHERE ' . implode(' AND ', $filter) . $locking)->rows;
							if (!isset($result[0][$column]) || !str_starts_with($result[0][$column], $value)) {
								throw new RuntimeException('error_scan');
							}
							$row[$column] = $result[0][$column];
							$length = strlen($row[$column]);
						}
						$bytes += $length;
						if ($length > self::FIELD_LIMIT || $bytes > self::BYTE_LIMIT) {
							throw new RuntimeException('error_scan');
						}
					}
					yield [$name, $table, $row, $keys];
				}
				$offset += count($rows);
				if ($sort && count($rows) === $size) {
					// Use index ranges for composite keys, including product_id + language_id.
					$prefix = '';
					$ranges = [];
					foreach ($keys as $column => $value) {
						$field = $this->identifier($column);
						$quoted = $this->quote($value);
						$ranges[] = '(' . $prefix . $field . ' > ' . $quoted . ')';
						$prefix .= $field . ' = ' . $quoted . ' AND ';
					}
					$where = ' WHERE ' . implode(' OR ', $ranges);
				}
			} while (count($rows) === $size);
		}
	}

	// Decode for detection only. Keep raw values intact for exact, allowlisted replacements.
	private function matches(string $value, array $index): array {
		if (strpbrk($value, '.%&\\') === false) {
			return [];
		}
		$found = [];
		for ($pass = 0; $pass < 6; $pass++) {
			$this->findPaths($value, $index, $found);
			if (str_contains($value, '+')) {
				$this->findPaths(str_replace('+', ' ', $value), $index, $found);
			}
			$decoded = rawurldecode(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			if (str_contains($decoded, '\\')) {
				$decoded = preg_replace_callback('~(?:\\\\u[0-9a-fA-F]{4})+~', static function(array $m): string {
					return json_decode('"' . $m[0] . '"') ?? $m[0];
				}, $decoded);
				$decoded = str_replace(['\\/', '\\\\'], ['/', '\\'], $decoded);
			}
			if ($value === $decoded) {
				return $found;
			}
			$value = $decoded;
		}
		throw new RuntimeException('error_scan');
	}

	private function findPaths(string $value, array $index, array &$found): void {
		if (!preg_match(self::EXTENSION, $value)) {
			return;
		}
		$value = mb_strtolower(str_replace('\\', '/', $value), 'UTF-8');
		$value = preg_replace('~/(?:\.?/)+~', '/', $value);
		if (str_contains($value, '/../')) {
			$value = preg_replace('~/[^/"\x27<>?]+/\.\./~', '/', $value);
			if (str_contains($value, '/../')) {
				throw new RuntimeException('error_scan');
			}
		}
		$offset = 0;
		while (preg_match(self::EXTENSION, $value, $match, PREG_OFFSET_CAPTURE, $offset)) {
			[$suffix, $end] = $match[0];
			$offset = $end + strlen($suffix);
			$ends = [$end => false];
			if (preg_match('~-[0-9]+x[0-9]+$~D', substr($value, max(0, $end - 32), min(32, $end)), $resize)) {
				$ends[$end - strlen($resize[0])] = true;
			}
			foreach ($ends as $stop => $cache) {
				if (!$stop) {
					continue;
				}
				foreach ($index[$value[$stop - 1]] ?? [] as $length => $names) {
					$start = $stop - $length;
					if ($start < 0 || ($start && preg_match('~[a-z0-9_-]~', $value[$start - 1]))) {
						continue;
					}
					$stem = substr($value, $start, $length);
					if (!isset($names[$stem])) {
						continue;
					}
					// A root image and an image of the same name in a subdirectory are distinct.
					if (empty($index['demo']) && $start && $value[$start - 1] === '/') {
						$prefix = substr($value, max(0, $start - 4096), min($start, 4096));
						if (!str_ends_with($prefix, 'catalog/') && preg_match('~(?:^|/)catalog/[^\r\n\t<>"\x27?]+/$~D', $prefix)) {
							continue;
						}
					}
					foreach ($names[$stem] as $extension => $paths) {
						if ('.' . $extension === $suffix || ($cache && $suffix === '.webp')) {
							foreach ($paths as $path) {
								$found[$path] = true;
							}
						}
					}
				}
			}
		}
	}

	private function replace(string $table, string $column, string $value, string $old, string $new): ?string {
		if ($column === 'image' && in_array($table, self::IMAGES, true) && $value === 'catalog/' . $old) {
			return 'catalog/' . $new;
		}
		if ($column !== 'description' || !in_array($table, self::HTML, true)
			|| preg_match('~^\s*(?:[\[{"\x27]|[a-zA-Z]:[0-9]+:)|(?:<|&lt;)\s*(?:script|style)\b~i', $value)) {
			return null;
		}

		// Match only whole URL attributes. Keep entity quoting and the original storefront prefix.
		$pattern = '~((?:<|&lt;)(?:img|a|source|video)\b(?:(?!&gt;)[^<>])*?\s(?:src|href|poster|data-src)\s*=\s*)("|\x27|&quot;|&#039;|&#39;)(.*?)\2~is';
		return preg_replace_callback($pattern, function(array $m) use ($old, $new): string {
			$url = $m[3];
			$pos = strrpos($url, 'image/catalog/');
			if ($pos === false || rawurldecode(substr($url, $pos + 14)) !== $old) {
				return $m[0];
			}
			$base = substr($url, 0, $pos);
			$store = defined('HTTP_CATALOG') ? HTTP_CATALOG : (string)$this->config->get('config_url');
			$storePath = parse_url($store, PHP_URL_PATH) ?: '/';
			if ($base !== '' && $base !== $storePath && ($store === '' || preg_replace('~^https?:~i', '', $base) !== preg_replace('~^https?:~i', '', $store))) {
				return $m[0];
			}
			$target = implode('/', array_map('rawurlencode', explode('/', $new)));
			return $m[1] . $m[2] . $base . 'image/catalog/' . $target . $m[2];
		}, $value);
	}
}
