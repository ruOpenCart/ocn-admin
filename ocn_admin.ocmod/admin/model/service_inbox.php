<?php
namespace Opencart\Admin\Model\Extension\OcnAdmin;

class ServiceInbox extends \Opencart\System\Engine\Model {
	private const ROUTE = 'extension/ocn_admin/other/admin.service';
	private const LIMIT = 20;
	private const SOURCE = "CASE WHEN title LIKE 'OCN Backup%' THEN 'backup' WHEN title LIKE 'RE Cron%' THEN 'cron' WHEN title LIKE 'OCN Updater%' THEN 'updates' ELSE 'shop' END";

	private function filters(array $get): array {
		return [
			'state' => in_array($get['state'] ?? '', ['read','unread'], true) ? $get['state'] : '',
			'source' => in_array($get['source'] ?? '', ['backup','cron','shop','updates'], true) ? $get['source'] : '',
			'q' => is_string($get['q'] ?? null) ? mb_substr(trim($get['q']), 0, 100) : '',
			'page' => max(1, min(1000000, (int)($get['page'] ?? 1)))
		];
	}

	public function url(array $get): string {
		return $this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token'] . '&tab=inbox&' . http_build_query($this->filters($get)));
	}

	public function mark(array $post): void {
		if (!$this->user->hasPermission('modify','tool/notification')
			|| !in_array($post['op'] ?? '', ['read','unread'], true)
			|| !is_array($post['ids'] ?? null) || !$post['ids'] || count($post['ids']) > self::LIMIT) {
			throw new \RuntimeException('permission');
		}
		$ids = [];
		foreach ($post['ids'] as $id) {
			if (!is_string($id) || !ctype_digit($id) || (int)$id < 1) throw new \RuntimeException('permission');
			$ids[] = (int)$id;
		}
		$this->db->query("UPDATE `" . DB_PREFIX . "notification` SET status=" . (int)($post['op'] === 'read') . " WHERE notification_id IN (" . implode(',', $ids) . ")");
	}

	public function page(array $get): array {
		if (!$this->user->hasPermission('access','tool/notification')) throw new \RuntimeException('permission');
		$f = $this->filters($get);
		$table = "`" . DB_PREFIX . "notification`";
		$stats = $this->db->query("SELECT COUNT(*) AS total, COALESCE(SUM(status=0),0) AS unread FROM $table")->row;
		$where = ' WHERE 1';
		if ($f['state']) $where .= ' AND status=' . (int)($f['state'] === 'read');
		if ($f['source']) $where .= " AND (" . self::SOURCE . ")='" . $f['source'] . "'";
		if ($f['q'] !== '') {
			$q = $this->db->escape($f['q']);
			$where .= " AND (LOCATE('$q',title)>0 OR LOCATE('$q',text)>0)";
		}
		$count = (int)$this->db->query("SELECT COUNT(*) AS n FROM $table$where")->row['n'];
		$pages = max(1, (int)ceil($count / self::LIMIT));
		$page = min($pages, $f['page']);
		$offset = ($page - 1) * self::LIMIT;
		$rows = $this->db->query("SELECT notification_id, title, LEFT(text, 4096) AS body, status, date_added, " . self::SOURCE . " AS source FROM $table$where ORDER BY notification_id DESC LIMIT $offset," . self::LIMIT)->rows;
		foreach ($rows as &$row) {
			$row['body'] = strip_tags(html_entity_decode($row['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$row['date'] = date('d.m.Y H:i', strtotime($row['date_added']));
		}
		unset($row);
		$token = 'user_token=' . $this->session->data['user_token'];
		$result = ['filters'=>$f, 'messages'=>$rows, 'stats'=>$stats, 'matches'=>$count, 'current'=>$page, 'pages'=>$pages,
			'prev'=>$this->url(['page'=>$page-1] + $f), 'next'=>$this->url(['page'=>$page+1] + $f),
			'native'=>$this->url->link('tool/notification', $token), 'unread_url'=>$this->url(['state'=>'unread'])];
		$route = 'extension/ocn_updater/other/updater';
		if ($this->config->get('other_updater_status') && $this->user->hasPermission('access',$route)) {
			$result['updates'] = $this->url->link($route, $token) . '#ocn-components';
		}
		return $result;
	}
}
