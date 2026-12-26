<?php
declare(strict_types=1);

namespace OcnAdmin;

/**
 * Compare executable source against the files shipped by RE, never against a
 * first-run snapshot. The local manifest is a diagnostic aid, not a signature.
 * File names in the manifest are lookup keys only, never filesystem inputs.
 */
final class Integrity {
    public const FILE = 'system/ocn-integrity.json';
    private const CODE = '/\.(?:php|twig|js)$/iD';
    private const MAX_FILE = 16777216;
    private const LIMIT = 100;
    private array $report = [
        'status' => 'unavailable', 'version' => '', 'checked' => 0,
        'counts' => ['modified' => 0, 'missing' => 0, 'extra' => 0, 'unreadable' => 0],
        'items' => [], 'skipped' => [], 'truncated' => false
    ];
    private array $files = [];
    private array $packages = [];
    private array $omitted = [];
    private int $entries = 0;

    private function __construct(private bool $build, private ?array $registered = null) {}

    /** Called by the release builder on its final staging tree only. */
    public static function manifest(string $root, string $version): string {
        if (is_link($root) || !preg_match('/^\d+\.\d+\.\d+\.\d+\.RE\d+$/D', $version)) {
            throw new \RuntimeException('Invalid RE staging root or version');
        }
        $scan = new self(true);
        $scan->walk($root, '', 'admin');
        if (!isset($scan->files['index.php'], $scan->files['admin/index.php'], $scan->files['system/startup.php'])) {
            throw new \RuntimeException('Incomplete RE staging tree');
        }
        ksort($scan->packages, SORT_STRING);
        ksort($scan->files, SORT_STRING);
        return json_encode(['format' => 1, 'version' => $version, 'packages' => $scan->packages,
            'files' => $scan->files], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** @param array<string,string>|null $registered extension_install versions indexed by code */
    public static function scan(string $root, string $admin, ?array $registered = null): array {
        $scan = new self(false, $registered);
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $admin = rtrim(str_replace('\\', '/', $admin), '/');
        if ($root === '' || dirname($admin) !== $root || is_link($root) || is_link($root . '/system')
            || in_array(basename($admin), ['.', '..', 'system', 'catalog', 'extension', 'install', 'image'], true)) {
            return $scan->report;
        }
        try {
            $manifest = self::json($root . '/' . self::FILE, 4194304);
            if (($manifest['format'] ?? null) !== 1 || !is_string($manifest['version'] ?? null)
                || !preg_match('/^\d+\.\d+\.\d+\.\d+\.RE\d+$/D', $manifest['version'])
                || (defined('OCN_RE_VERSION') && OCN_RE_VERSION !== $manifest['version'])
                || !is_array($manifest['packages'] ?? null) || !is_array($manifest['files'] ?? null)
                || !isset($manifest['files']['index.php'], $manifest['files']['system/startup.php'], $manifest['files']['admin/index.php'])) {
                return $scan->report;
            }
            foreach ($manifest['files'] as $path => $digest) {
                if (!is_string($path) || !preg_match(self::CODE, $path) || str_contains($path, '..')
                    || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) return $scan->report;
            }
            foreach ($manifest['packages'] as $code => $version) {
                if (!preg_match('/^ocn_[a-z0-9_]+$/D', (string)$code) || !is_string($version)) return $scan->report;
            }
            $scan->packages = $manifest['packages'];
            $scan->files = $manifest['files'];
            $scan->report['version'] = $manifest['version'];
            // An omitted package has neither an install record nor a directory.
            foreach ($scan->packages as $code => $_) {
                if (!isset($registered[$code])) $scan->omitted[$code] = true;
            }
            $scan->walk($root, '', basename($admin));
            foreach ($scan->files as $path => $_) {
                if (str_starts_with($path, 'extension/') && isset($scan->omitted[explode('/', $path, 3)[1]])) continue;
                $scan->issue('missing', $path);
            }
            $scan->report['status'] = $scan->report['counts']['unreadable'] ? 'incomplete'
                : (array_sum($scan->report['counts']) ? 'changes' : 'ok');
        } catch (\Throwable) {
            if ($scan->report['version'] !== '') $scan->report['status'] = 'incomplete';
        }
        return $scan->report;
    }

    private static function regular(string $path, int $limit): bool {
        $stat = @lstat($path);
        return $stat && ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1 && $stat['size'] <= $limit;
    }

    private static function json(string $path, int $limit): array {
        if (!self::regular($path, $limit)) return [];
        $raw = @file_get_contents($path, false, null, 0, $limit + 1);
        if ($raw === false || strlen($raw) > $limit) return [];
        $data = json_decode($raw, true, 16);
        return is_array($data) ? $data : [];
    }

    private function issue(string $state, string $path): void {
        if ($this->build) throw new \RuntimeException("Invalid RE file: $path ($state)");
        $this->report['counts'][$state]++;
        if (count($this->report['items']) >= self::LIMIT) {
            $this->report['truncated'] = true;
            return;
        }
        $this->report['items'][] = ['path' => preg_match('//u', $path) ? $path : '[?]', 'state' => $state];
    }

    private function package(string $directory, string $code): bool {
        if ($code === 'opencart') return true;
        if ($code === 'ocmod') return false;
        if (!preg_match('/^ocn_[a-z0-9_]+$/D', $code) || (!$this->build && !isset($this->packages[$code]))) {
            if (!$this->build && preg_match('/^[a-zA-Z0-9_-]+$/D', $code)) $this->report['skipped'][] = $code;
            return false;
        }
        unset($this->omitted[$code]);
        $meta = self::json($directory . '/install.json', 262144);
        $version = $meta['version'] ?? null;
        $path = 'extension/' . $code . '/install.json';
        if (($meta['code'] ?? '') !== $code || !is_string($version) || $version === '') {
            $this->issue('unreadable', $path);
        } elseif ($this->build) {
            $this->packages[$code] = $version;
        } elseif (isset($this->registered[$code]) && $this->registered[$code] !== $version) {
            $this->issue('modified', $path);
        } elseif ($version !== $this->packages[$code]) {
            // A separately upgraded extension needs a different trusted reference.
            $this->omitted[$code] = true;
            $this->report['skipped'][] = $code;
            return false;
        }
        return true;
    }

    private function walk(string $directory, string $prefix, string $admin, int $depth = 0): void {
        if ($depth > 32 || ($names = @scandir($directory)) === false) {
            $this->issue('unreadable', $prefix ?: '/');
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            if (++$this->entries > 100000) throw new \RuntimeException('RE file limit');
            $file = $directory . '/' . $name;
            $path = $prefix . ($prefix === '' && $name === $admin ? 'admin' : $name);
            if ($prefix === '' && $name !== $admin && !in_array($name, ['system','catalog','extension'], true)
                && !preg_match(self::CODE, $name)) continue;
            if (in_array($path, ['config.php','admin/config.php','config-dist.php','admin/config-dist.php',
                'system/storage','extension/ocmod'], true)) continue;
            $stat = @lstat($file);
            $type = $stat ? ($stat['mode'] & 0170000) : 0;
            if (!$stat || $type === 0120000 || (DIRECTORY_SEPARATOR === '\\' && is_link($file))) {
                $this->issue('unreadable', $path);
                unset($this->files[$path]);
                continue;
            }
            if ($type === 0040000) {
                if ($prefix === 'extension/' && !$this->package($file, $name)) continue;
                // system/library/cache is executable code; only runtime storage is private.
                if (in_array(strtolower($name), ['storage','node_modules','.git','private'], true)) continue;
                $this->walk($file, $path . '/', $admin, $depth + 1);
                continue;
            }
            if (!preg_match(self::CODE, $name)) continue;
            if (!$this->build && !isset($this->files[$path])) {
                $this->issue('extra', $path);
                continue;
            }
            $digest = $type === 0100000 && $stat['nlink'] === 1 && $stat['size'] <= self::MAX_FILE
                ? @hash_file('sha256', $file) : false;
            if ($digest === false) {
                $this->issue('unreadable', $path);
                unset($this->files[$path]);
            } elseif ($this->build) {
                $this->files[$path] = $digest;
            } else {
                $this->report['checked']++;
                if ($this->files[$path] !== $digest) $this->issue('modified', $path);
                unset($this->files[$path]);
            }
        }
    }
}
