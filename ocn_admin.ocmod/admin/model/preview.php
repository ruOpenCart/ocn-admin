<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

/**
 * Read-only, bounded subset of OpenCart 4.1.0.4 marketplace/modification.refresh.
 * Never execute the generated PHP or write to the modification cache.
 */
class Preview extends \Opencart\System\Engine\Model {
	private const MAX_FILE = 524288;
	private const MAX_TOTAL = 4194304;
	private const MAX_OPERATIONS = 512;

	/**
	 * Rows are in refresh order, system XML first. Candidate -1 compiles a baseline.
	 * Line numbers are one-based, before the operation. Matches count lines before
	 * index filtering. Changes count selected lines actually edited.
	 */
	public function compile(array $rows, int $candidate): array {
		if (count($rows) > 64) {
			throw new \RuntimeException('limit');
		}

		$originals = $files = $operations = [];
		$xml_size = $source_size = $work = $steps = $paths = $candidates = 0;

		foreach ($rows as $row) {
			$current = $candidate > 0 && (int)($row['modification_id'] ?? 0) === $candidate;
			$candidates += (int)$current;
			$xml = $row['xml'] ?? '';

			if (!is_string($xml) || $xml === '') {
				throw new \RuntimeException('xml');
			}

			$xml_size += strlen($xml);

			if ($xml_size > self::MAX_TOTAL || strlen($xml) > 2097152 || substr_count($xml, '<') > 8192) {
				throw new \RuntimeException('limit');
			}

			// Resolve and validate every target, even those after an abort or a missing search.
			$plan = [];
			$document = $this->document($xml);

			foreach ($document->getElementsByTagName('file') as $node) {
				$rules = [];

				foreach ($node->getElementsByTagName('operation') as $operation) {
					$rules[] = $this->rule($operation);
				}

				if (!$rules) {
					throw new \RuntimeException('xml');
				}

				$patterns = str_replace('\\', '/', $node->getAttribute('path'));

				if (strlen($patterns) > 8192 || substr_count($patterns, '|') >= 128) {
					throw new \RuntimeException('limit');
				}

				foreach (explode('|', $patterns) as $pattern) {
					if (++$paths > 128) {
						throw new \RuntimeException('limit');
					}

					$targets = $this->targets($pattern);
					$steps += max(1, count($targets)) * count($rules);

					if ($steps > self::MAX_OPERATIONS) {
						throw new \RuntimeException('limit');
					}

					if (!$targets) {
						if (!$current) {
							throw new \RuntimeException('conflict');
						}

						foreach ($rules as $rule) {
							$operations[] = ['file' => $pattern, 'matches' => 0, 'changes' => 0, 'line' => 0, 'status' => 'missing'];
						}
					}

					foreach ($targets as $key => $file) {
						if (!isset($originals[$key])) {
							if (count($originals) >= 64 || filesize($file) > self::MAX_FILE) {
								throw new \RuntimeException('limit');
							}

							$source = file_get_contents($file, false, null, 0, self::MAX_FILE + 1);

							if ($source === false || str_contains($source, "\0")) {
								throw new \RuntimeException('path');
							}

							$source_size += strlen($source);

							if ($source_size > self::MAX_TOTAL || strlen($source) > self::MAX_FILE) {
								throw new \RuntimeException('limit');
							}

							$originals[$key] = $files[$key] = str_replace("\r\n", "\n", $source);
						}

						$plan[] = [$key, $rules];
					}
				}
			}

			$recovery = $files;

			foreach ($plan as [$key, $rules]) {
				foreach ($rules as $rule) {
					$work += strlen($files[$key]);

					if ($work > 33554432) {
						throw new \RuntimeException('limit');
					}

					$result = $this->apply($files[$key], $rule, $work);

					if ($current) {
						$operations[] = ['file' => $key] + $result;
					}

					if (array_sum(array_map('strlen', $files)) > self::MAX_TOTAL) {
						throw new \RuntimeException('limit');
					}

					if ($result['status'] !== 'missing') {
						continue;
					}

					if (!$current) {
						throw new \RuntimeException('conflict');
					}

					if ($rule['error'] === 'abort') {
						$files = $recovery;

						foreach ($operations as $i => $entry) {
							$operations[$i]['changes'] = 0;
							$operations[$i]['status'] = 'aborted';
						}

						break 2;
					}

					if ($rule['error'] !== 'skip') {
						break;
					}
				}
			}

			unset($recovery);
		}

		if ($candidate !== -1 && $candidates !== 1) {
			throw new \RuntimeException('conflict');
		}

		foreach ($files as $key => $source) {
			if (str_ends_with($key, '.php')) {
				try {
					token_get_all($source, TOKEN_PARSE);
				} catch (\CompileError $error) {
					throw new \RuntimeException('syntax');
				}
			}
		}

		return compact('files', 'originals', 'operations');
	}

	private function document(string $xml): \DOMDocument {
		if (str_contains($xml, "\0") || !preg_match('//u', $xml) || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) ||
			preg_match('~^(?:\xEF\xBB\xBF)?<\?xml\s[^?]*encoding\s*=\s*["\'](?!utf-8["\'])~i', $xml)) {
			throw new \RuntimeException('xml');
		}

		$doc = new \DOMDocument('1.0', 'UTF-8');
		$doc->preserveWhiteSpace = false;

		if (!$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ||
			$doc->doctype || $doc->documentElement->tagName !== 'modification' ||
			!$doc->getElementsByTagName('name')->length || !$doc->getElementsByTagName('file')->length) {
			throw new \RuntimeException('xml');
		}

		foreach ($doc->getElementsByTagName('*') as $element) {
			$parent = $element->parentNode->nodeName;

			if ($element->namespaceURI !== null || !match ($element->tagName) {
				'modification' => $parent === '#document',
				'name', 'code', 'version', 'author', 'link', 'description', 'file' => $parent === 'modification',
				'operation' => $parent === 'file',
				'search', 'add', 'ignoreif' => $parent === 'operation',
				default => false
			}) {
				throw new \RuntimeException('unsupported');
			}
		}

		return $doc;
	}

	private function rule(\DOMElement $operation): array {
		foreach (['search', 'add', 'ignoreif'] as $tag) {
			$count = $operation->getElementsByTagName($tag)->length;

			if ($count > 1 || (!$count && $tag !== 'ignoreif')) {
				throw new \RuntimeException('xml');
			}
		}

		$search = $operation->getElementsByTagName('search')->item(0);
		$add = $operation->getElementsByTagName('add')->item(0);
		$ignore = $operation->getElementsByTagName('ignoreif')->item(0);
		$offset = $add->getAttribute('offset');
		$position = $add->getAttribute('position');
		$error = $operation->getAttribute('error');
		$index = $search->getAttribute('index');

		if ($search->getAttribute('regex') === 'true' || $ignore?->getAttribute('regex') === 'true' ||
			!in_array($position, ['', 'replace', 'before', 'after'], true) ||
			!in_array($error, ['', 'skip', 'abort', 'log'], true) ||
			($offset !== '' && !preg_match('/^-?[0-9]{1,5}$/D', $offset)) ||
			($index !== '' && !preg_match('/^[0-9]{1,5}(?:, *[0-9]{1,5}){0,63}$/D', $index))) {
			throw new \RuntimeException('unsupported');
		}

		$trim = $search->getAttribute('trim');
		$text = !$trim || $trim === 'true' ? trim($search->textContent) : $search->textContent;

		if ($text === '') {
			throw new \RuntimeException('xml');
		}

		if (strlen($text) > 8192 || strlen($ignore?->textContent ?? '') > 8192 ||
			strlen($add->textContent) > 131072 || substr_count($add->textContent, "\n") > 4096) {
			throw new \RuntimeException('limit');
		}

		return [
			'search' => $text,
			'ignore' => $ignore?->textContent,
			'indexes' => $index === '' ? [] : explode(',', $index),
			'add' => $add->getAttribute('trim') === 'true' ? trim($add->textContent) : $add->textContent,
			'position' => $position,
			'offset' => (int)$offset,
			'error' => $error
		];
	}

	/**
	 * Only permit stock source directories. Wildcards are confined to the basename.
	 * Check both the pattern and every expanded result, including symlink parents.
	 *
	 * @return array<string,string>
	 */
	private function targets(string $pattern): array {
		if (strlen($pattern) > 240 || !preg_match('~^(?:(?:extension/opencart/)?(?:admin|catalog)/(?:controller|model|language|view/template)|system/(?:engine|helper|library))/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_*?{},-]+\.(?:php|twig)$~D', $pattern) ||
			preg_match('~/(?:config|vendor|storage|ocmod|ocn_admin)(?:/|\.)~i', $pattern) ||
			(str_contains($pattern, '/view/template/') !== str_ends_with($pattern, '.twig'))) {
			throw new \RuntimeException('path');
		}

		$name = basename($pattern);

		if (strpbrk($name, '{},') !== false && !preg_match('/^[\w*?-]*\{[\w*?-]+(?:,[\w*?-]+){1,15}\}[\w*?-]*\.(php|twig)$/D', $name)) {
			throw new \RuntimeException('unsupported');
		}

		if (substr_count($name, '*') + substr_count($name, '?') > 4) {
			throw new \RuntimeException('limit');
		}

		$parts = explode('/', dirname($pattern));
		$root = match (array_shift($parts)) {
			'admin' => DIR_APPLICATION,
			'catalog' => DIR_CATALOG,
			'extension' => DIR_EXTENSION,
			'system' => DIR_SYSTEM
		};

		$directory = realpath($root);

		if (!$directory || strpbrk($directory, '*?{}[]') !== false) {
			throw new \RuntimeException('path');
		}

		foreach ($parts as $part) {
			$directory .= DIRECTORY_SEPARATOR . $part;

			if (is_link($directory)) {
				throw new \RuntimeException('path');
			}

			if (!is_dir($directory)) {
				return [];
			}

			if (realpath($directory) !== $directory) {
				throw new \RuntimeException('path');
			}
		}

		$targets = [];

		foreach (oc_glob($directory . DIRECTORY_SEPARATOR . $name) as $file) {
			$file = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file);
			$base = basename($file);

			if (!preg_match('/^[a-zA-Z0-9_-]+\.(php|twig)$/D', $base) ||
				preg_match('/^(config|vendor|storage|ocmod|ocn_admin)\./i', $base) ||
				is_link($file) || !is_file($file) || realpath($file) !== $file) {
				throw new \RuntimeException('path');
			}

			$targets[dirname($pattern) . '/' . $base] = $file;

			if (count($targets) > 64) {
				throw new \RuntimeException('limit');
			}
		}

		return $targets;
	}

	private function apply(string &$source, array $rule, int &$work): array {
		$result = ['matches' => 0, 'changes' => 0, 'line' => 0, 'status' => 'missing'];

		if ($rule['ignore'] !== null && str_contains($source, $rule['ignore'])) {
			$result['status'] = 'skipped';

			return $result;
		}

		$search = $rule['search'];
		$add = $rule['add'];
		$offset = $rule['offset'];
		$size = strlen($source);

		if (substr_count($source, "\n") > 16000) {
			throw new \RuntimeException('limit');
		}

		$lines = explode("\n", $source);
		$insert = explode("\n", $add);
		$edits = 0;

		for ($i = 0; $i < count($lines); $i++) {
			$line = $lines[$i];

			// OpenCart searches case-insensitively but replaces case-sensitively.
			if (stripos($line, $search) === false) {
				continue;
			}

			$index = $result['matches']++;

			if ($rule['indexes'] && !in_array($index, $rule['indexes'])) {
				continue;
			}

			// array_splice rebuilds the line array for every selected match.
			$work += count($lines) * 8;

			if (++$edits > 256 || $work > 33554432) {
				throw new \RuntimeException('limit');
			}

			$result['line'] = $result['line'] ?: $i + 1;

			if ($rule['position'] === 'before' || $rule['position'] === 'after') {
				$size += strlen($add) + 1;

				if ($size > self::MAX_FILE || count($lines) + count($insert) > 16000) {
					throw new \RuntimeException('limit');
				}

				$start = $rule['position'] === 'before' ? $i - $offset : $i + 1 + $offset;
				array_splice($lines, $start, 0, $insert);
				$i += count($insert);
				$result['changes']++;
			} else {
				// Bound the expanded length before allocating a replacement string.
				$growth = substr_count($line, $search) * (strlen($add) - strlen($search));

				if ($size + $growth > self::MAX_FILE) {
					throw new \RuntimeException('limit');
				}

				$replacement = str_replace($search, $add, $line);
				$removed = array_splice($lines, $i + min(0, $offset), abs($offset) + 1, [$replacement]);
				$size += strlen($replacement) - strlen(implode("\n", $removed));
				$i -= min(0, $offset);

				if ($removed !== [$replacement]) {
					$result['changes']++;
				}
			}
		}

		if ($edits) {
			$source = implode("\n", $lines);
			$result['status'] = $result['changes'] ? 'changed' : 'unchanged';
		}

		return $result;
	}
}
