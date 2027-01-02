<?php
declare(strict_types=1);

namespace OcnAdmin;

final class ServerInfo {
	public const ROUTE = 'extension/ocn_server_info/dashboard/ocn_server_info';

	public static function active(object $config): bool {
		return (bool)$config->get('dashboard_ocn_server_info_status') && is_file(self::library());
	}

	public static function snapshot(object $db): ?array {
		try {
			require_once self::library();
			return \Opencart\System\Library\Extension\OcnServerInfo\Monitor::shared($db);
		} catch (\Throwable) {
			return null;
		}
	}

	private static function library(): string {
		return DIR_EXTENSION . 'ocn_server_info/system/library/monitor.php';
	}
}
