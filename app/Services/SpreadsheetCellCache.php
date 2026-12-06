<?php

namespace App\Services;

use DateInterval;
use PDO;
use Psr\SimpleCache\CacheInterface;

/** Request-local cell storage; never contains application database records. */
class SpreadsheetCellCache implements CacheInterface
{
    private ?PDO $db;
    private string $path;

    public function __construct()
    {
        $this->path = tempnam(sys_get_temp_dir(), 'rh-excel-');
        chmod($this->path, 0600);
        $this->db = new PDO('sqlite:'.$this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode=OFF; PRAGMA synchronous=OFF; PRAGMA cache_size=-4096; CREATE TABLE cells (key TEXT PRIMARY KEY, value BLOB NOT NULL)');
        $this->db->beginTransaction();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $statement = $this->db->prepare('SELECT value FROM cells WHERE key = ?');
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        return $value === false ? $default : unserialize($value);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $statement = $this->db->prepare('INSERT OR REPLACE INTO cells (key, value) VALUES (?, ?)');
        return $statement->execute([$key, serialize($value)]);
    }

    public function delete(string $key): bool
    {
        return $this->db->prepare('DELETE FROM cells WHERE key = ?')->execute([$key]);
    }

    public function clear(): bool
    {
        return $this->db->exec('DELETE FROM cells') !== false;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) yield $key => $this->get($key, $default);
    }

    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) if (!$this->set($key, $value, $ttl)) return false;
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) if (!$this->delete($key)) return false;
        return true;
    }

    public function has(string $key): bool
    {
        $statement = $this->db->prepare('SELECT 1 FROM cells WHERE key = ?');
        $statement->execute([$key]);
        return $statement->fetchColumn() !== false;
    }

    public function __destruct()
    {
        $this->db = null;
        if (is_file($this->path)) unlink($this->path);
    }
}
