<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class ServiceLogs extends \Opencart\System\Engine\Model {
	private const LEVELS = ['error', 'warning', 'notice', 'info'];
	private const FILES = 16;
	private const BYTES = 131072;
	private const LIMIT = 100;

	/** Only read files found in DIR_LOGS. Query parameters never become paths. */
	public function read(array $query): array {
		if (!$this->user->hasPermission('access', 'tool/log')) {
			throw new \RuntimeException('permission');
		}

		$directory = rtrim(DIR_LOGS, '/\\');
		$root = $directory !== '' && !is_link($directory) ? realpath($directory) : false;
		$files = [];
		$dir = $root !== false ? @opendir($root) : false;
		$failed = !$dir;
		if ($dir) {
			while (($name = readdir($dir)) !== false) {
				if (!preg_match('/^[\p{L}\p{N}_-][\p{L}\p{N} ._-]*\.log$/iuD', $name)) {
					continue;
				}
				$path = $root . DIRECTORY_SEPARATOR . $name;
				$stat = @lstat($path);
				if (!$stat || is_link($path) || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || realpath($path) !== $path) {
					continue;
				}
				$files[$name] = [
					'size' => number_format($stat['size'], 0, '.', ' '),
					'modified' => date('Y-m-d H:i:s', $stat['mtime']),
					'dev' => $stat['dev'], 'ino' => $stat['ino']
				];
			}
			closedir($dir);
		}
		uasort($files, static fn(array $a, array $b): int => strcmp($b['modified'], $a['modified']));

		$file = $query['log_file'] ?? '';
		$level = in_array($query['log_level'] ?? '', self::LEVELS, true) ? $query['log_level'] : '';
		$search = is_string($query['log_search'] ?? null) ? mb_substr(trim(htmlspecialchars_decode($query['log_search'], ENT_COMPAT)), 0, 100) : '';
		if (!is_string($file) || ($file !== '' && !isset($files[$file]))) {
			$failed = true;
			$file = '';
		}

		$rows = [];
		$limited = !$file && count($files) > self::FILES;
		$selected = $file ? [$file => $files[$file]] : array_slice($files, 0, self::FILES, true);
		foreach ($failed ? [] : $selected as $name => $meta) {
			$chunk = $this->tail($root . DIRECTORY_SEPARATOR . $name, $meta, $limited);
			if ($chunk === null) {
				$failed = true;
				continue;
			}

			// OpenCart writes one dated header per record. Do not expose trace arguments
			// or arbitrary continuation lines from structured dumps.
			$dated = preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d - /m', $chunk);
			$end = strlen($chunk);
			$found = 0;
			while ($end > 0) {
				$separator = strrpos($chunk, "\n", $end - strlen($chunk) - 1);
				$start = $separator === false ? 0 : $separator + 1;
				$line = trim(substr($chunk, $start, min($end - $start, 4096)));
				$end = $start - 1;
				if ($line === '') {
					continue;
				}
				$date = '';
				if ($dated) {
					if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d) - (.*)$/D', $line, $match)) {
						continue;
					}
					[, $date, $line] = $match;
				}
				$type = $this->level($line);
				if ($level && $level !== $type) {
					continue;
				}
				$message = $this->summary($line);
				if ($search !== '' && mb_stripos($message, $search) === false) {
					continue;
				}
				$rows[] = ['file' => $name, 'date' => $date, 'sort' => $date ?: $meta['modified'], 'type' => $type, 'message' => $message];
				if (++$found >= self::LIMIT) {
					$limited = $limited || $end > 0;
					break;
				}
			}
		}

		usort($rows, static fn(array $a, array $b): int => strcmp($b['sort'], $a['sort']));
		return [
			'logs_files' => $files, 'logs_file' => $file, 'logs_levels' => self::LEVELS,
			'logs_level' => $level, 'logs_search' => $search, 'logs_failed' => $failed,
			'logs_limited' => $limited || count($rows) > self::LIMIT,
			'logs_rows' => array_slice($rows, 0, self::LIMIT)
		];
	}

	private function tail(string $path, array $meta, bool &$limited): ?string {
		$stream = @fopen($path, 'rb');
		if (!$stream) {
			return null;
		}
		try {
			$stat = fstat($stream);
			if (!$stat || $stat['dev'] !== $meta['dev'] || $stat['ino'] !== $meta['ino'] || $stat['nlink'] !== 1 || is_link($path)) {
				return null;
			}
			$offset = max(0, $stat['size'] - self::BYTES);
			if (fseek($stream, $offset) !== 0) {
				return null;
			}
			$chunk = fread($stream, self::BYTES);
			if ($chunk === false) {
				return null;
			}
			if ($offset) {
				$limited = true;
				$newline = strpos($chunk, "\n");
				return $newline === false ? '' : substr($chunk, $newline + 1);
			}
			return $chunk;
		} finally {
			fclose($stream);
		}
	}

	private function level(string $line): string {
		if (preg_match('/^(?:PHP )?(Warning|Deprecated|Notice):/i', $line, $match)) {
			return strtolower($match[1]) === 'notice' ? 'notice' : 'warning';
		}
		if (preg_match('/\b(error|fatal|exception|critical|failed|failure|panic)\b|exception:|ошибк/iu', $line)) {
			return 'error';
		}
		if (preg_match('/\b(warn(ing)?|deprecated)\b|предупрежд/iu', $line)) {
			return 'warning';
		}
		return preg_match('/\bnotice\b|уведомлен/iu', $line) ? 'notice' : 'info';
	}

	private function summary(string $line): string {
		$line = mb_scrub($line, 'UTF-8');
		// Omit everything after a credential marker, including quoted and structured values.
		$line = preg_replace('~(?:password|passwd|pwd|парол|token|secret|api[-_ ]?key|private[-_ ]?key|access[-_ ]?key|auth(?:orization)?\b|bearer|cookie|session|signature|dsn\b|https?://|[?&]\w+=|[\w.+%-]+@[\w.-]+|[A-Za-z0-9_+/=-]{32}).*~iu', '•••', $line) ?? '•••';
		return mb_strlen($line) > 800 ? mb_substr($line, 0, 800) . '…' : $line;
	}
}
