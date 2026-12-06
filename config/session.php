<?php
declare(strict_types=1);

class DbSession implements SessionHandlerInterface
{
    public function __construct(private PDO $pdo) {}

    public function open(string $path, string $name): bool { return true; }

    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        $s = $this->pdo->prepare('SELECT data FROM sessions WHERE id = ?');
        $s->execute([$id]);
        return (string) $s->fetchColumn();
    }

    public function write(string $id, string $data): bool
    {
        return $this->pdo->prepare('REPLACE INTO sessions (id, data, updated_at) VALUES (?, ?, ?)')
            ->execute([$id, $data, time()]);
    }

    public function destroy(string $id): bool
    {
        return $this->pdo->prepare('DELETE FROM sessions WHERE id = ?')->execute([$id]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $s = $this->pdo->prepare('DELETE FROM sessions WHERE updated_at < ?');
        $s->execute([time() - $max_lifetime]);
        return $s->rowCount();
    }
}

session_set_save_handler(new DbSession($pdo), true);
