<?php

require_once(__DIR__ . '/VaultError.php');
require_once(__DIR__ . '/VaultStore.php');
require_once(__DIR__ . '/VaultAudit.php');

/**
 * Server folders: admins group servers (env and UI alike) under named
 * folders, one level deep, and everyone sees the same folders in the left
 * tree and on the Servers page. A folder only groups: it never limits who
 * can see or use a server. Deleting a folder moves its servers to the top
 * level (servers.folder_id ON DELETE SET NULL).
 */
class VaultFolders {

	private $db;
	private $audit;

	public function __construct(PDO $db, VaultAudit $audit) {
		$this->db = $db;
		$this->audit = $audit;
	}

	/**
	 * Every folder by name, with how many servers (any status) it holds.
	 * @return array of array(id => int, name => string, server_count => int)
	 */
	public function all(): array {
		$rows = $this->db->query('SELECT f.id, f.name, (SELECT COUNT(*) FROM servers s WHERE s.folder_id = f.id) AS server_count
			FROM server_folders f ORDER BY f.name COLLATE NOCASE, f.id')->fetchAll(PDO::FETCH_ASSOC);
		return array_map(function ($row) {
			return array('id' => (int)$row['id'], 'name' => (string)$row['name'], 'server_count' => (int)$row['server_count']);
		}, $rows);
	}

	/** @return array id => name, by name */
	public function names(): array {
		$out = array();
		foreach ($this->all() as $row) {
			$out[$row['id']] = $row['name'];
		}
		return $out;
	}

	/** @throws VaultError the name is empty, too long, or another folder has it */
	public function add(string $name, string $actor): int {
		$name = self::cleanName($name);
		return VaultStore::transaction($this->db, function () use ($name, $actor) {
			$this->checkFree($name, null);
			$now = VaultStore::now();
			$this->db->prepare('INSERT INTO server_folders (name, created_at, updated_at) VALUES (:name, :now, :now)')
				->execute(array(':name' => $name, ':now' => $now));
			$id = (int)$this->db->lastInsertId();
			$this->audit->log($actor, VaultAudit::FOLDER_ADDED, array('detail' => array('name' => $name)));
			return $id;
		});
	}

	/** @throws VaultError the folder is gone, or the name is wrong or taken */
	public function rename(int $id, string $name, string $actor): void {
		$name = self::cleanName($name);
		VaultStore::transaction($this->db, function () use ($id, $name, $actor) {
			$old = $this->name($id);
			if ($old === $name) {
				return;
			}
			$this->checkFree($name, $id);
			$this->db->prepare('UPDATE server_folders SET name = :name, updated_at = :now WHERE id = :id')
				->execute(array(':name' => $name, ':now' => VaultStore::now(), ':id' => $id));
			$this->audit->log($actor, VaultAudit::FOLDER_CHANGED, array('detail' => array('from' => $old, 'to' => $name)));
		});
	}

	/**
	 * Deletes a folder; its servers go back to the top level.
	 * @return string the folder's name
	 * @throws VaultError the folder is gone
	 */
	public function delete(int $id, string $actor): string {
		return VaultStore::transaction($this->db, function () use ($id, $actor) {
			$name = $this->name($id);
			$this->db->prepare('DELETE FROM server_folders WHERE id = :id')->execute(array(':id' => $id));
			$this->audit->log($actor, VaultAudit::FOLDER_DELETED, array('detail' => array('name' => $name)));
			return $name;
		});
	}

	/**
	 * Puts a server in a folder, or ($folderId null) at the top level.
	 * The server's key, logins and shares don't change.
	 * @throws VaultError the server or the folder is gone
	 */
	public function assign(string $serverKey, ?int $folderId, string $actor): void {
		VaultStore::transaction($this->db, function () use ($serverKey, $folderId, $actor) {
			$stmt = $this->db->prepare('SELECT folder_id FROM servers WHERE "key" = :k');
			$stmt->execute(array(':k' => $serverKey));
			$current = $stmt->fetch(PDO::FETCH_NUM);
			if ($current === false) {
				throw new VaultError('strvaultservernotfound');
			}
			$current = $current[0] === null ? null : (int)$current[0];
			$to = $folderId === null ? null : $this->name($folderId);
			if ($current === $folderId) {
				return;
			}
			$from = $current === null ? null : $this->name($current);
			$this->db->prepare('UPDATE servers SET folder_id = :f WHERE "key" = :k')
				->execute(array(':f' => $folderId, ':k' => $serverKey));
			$this->audit->log($actor, VaultAudit::SERVER_CHANGED, array('server_id' => $serverKey, 'detail' => array(
				'changed' => array('folder' => array('from' => $from, 'to' => $to)))));
		});
	}

	/** Trimmed; 1 to 100 characters, no control characters. @throws VaultError */
	private static function cleanName(string $name): string {
		$name = trim($name);
		if (!preg_match('/^[^\p{Cc}]{1,100}$/Dsu', $name)) {
			throw new VaultError('strvaultfolderbadname');
		}
		return $name;
	}

	/** @throws VaultError the folder is gone */
	private function name(int $id): string {
		$stmt = $this->db->prepare('SELECT name FROM server_folders WHERE id = :id');
		$stmt->execute(array(':id' => $id));
		$name = $stmt->fetchColumn();
		if ($name === false) {
			throw new VaultError('strvaultfoldernotfound');
		}
		return (string)$name;
	}

	/** @throws VaultError another folder has this name (case ignored) */
	private function checkFree(string $name, ?int $except): void {
		$stmt = $this->db->prepare('SELECT COUNT(*) FROM server_folders WHERE name = :name COLLATE NOCASE AND id <> :id');
		$stmt->execute(array(':name' => $name, ':id' => $except === null ? 0 : $except));
		if ((int)$stmt->fetchColumn() > 0) {
			throw new VaultError('strvaultfoldertaken');
		}
	}
}
