<?php

declare(strict_types=1);

namespace MacroLLM\Agent\Memory;

use MacroLLM\Contract\ConversationMemoryInterface;
use MacroLLM\Message\InternalMessage;
use MacroLLM\Message\Role;
use MacroLLM\Tool\ToolCall;

/**
 * SQLite-backed conversation memory. Persists across process restarts.
 * Uses PHP's built-in PDO sqlite driver — no extra dependencies.
 */
final class SqliteMemory implements ConversationMemoryInterface
{
    private \PDO $pdo;

    public function __construct(
        private readonly string $dbPath,
        private readonly string $conversationId,
    ) {
        $this->pdo = new \PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->migrate();
    }

    public function append(InternalMessage $message): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO messages (conversation_id, role, content, tool_calls_json, tool_call_id, name, provider_state_json)
             VALUES (:cid, :role, :content, :tool_calls, :tool_call_id, :name, :provider_state)'
        );

        $stmt->execute([
            ':cid'          => $this->conversationId,
            ':role'         => $message->role->value,
            ':content'      => $message->content,
            ':tool_calls'   => count($message->toolCalls) > 0
                                    ? json_encode(array_map(fn($tc) => [
                                        'id'        => $tc->id,
                                        'name'      => $tc->name,
                                        'arguments' => $tc->arguments,
                                    ], $message->toolCalls))
                                    : null,
            ':tool_call_id' => $message->toolCallId,
            ':name'         => $message->name,
            ':provider_state' => $message->providerState !== null ? json_encode($message->providerState) : null,
        ]);
    }

    /** @return InternalMessage[] */
    public function getHistory(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT role, content, tool_calls_json, tool_call_id, name, provider_state_json
             FROM messages WHERE conversation_id = :cid ORDER BY id ASC'
        );
        $stmt->execute([':cid' => $this->conversationId]);

        return array_map(function (array $row): InternalMessage {
            $toolCalls = [];
            if ($row['tool_calls_json'] !== null) {
                foreach (json_decode($row['tool_calls_json'], true) as $tc) {
                    $toolCalls[] = new ToolCall($tc['id'], $tc['name'], $tc['arguments']);
                }
            }

            return new InternalMessage(
                role:       Role::from($row['role']),
                content:    $row['content'],
                toolCalls:  $toolCalls,
                toolCallId: $row['tool_call_id'],
                name:       $row['name'],
                providerState: isset($row['provider_state_json']) && $row['provider_state_json'] !== null
                    ? json_decode($row['provider_state_json'], true)
                    : null,
            );
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function clear(): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM messages WHERE conversation_id = :cid');
        $stmt->execute([':cid' => $this->conversationId]);
    }

    private function migrate(): void
    {
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS messages (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                conversation_id TEXT    NOT NULL,
                role            TEXT    NOT NULL,
                content         TEXT,
                tool_calls_json TEXT,
                tool_call_id    TEXT,
                name            TEXT,
                provider_state_json TEXT,
                created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_cid ON messages (conversation_id)');

        // A database created before provider state existed lacks this column; CREATE TABLE IF NOT EXISTS above does
        // not add it to an existing table. The column is checked first so the ALTER only runs when needed, and any
        // failure it raises (read-only file, disk full, lock) surfaces here with its real cause instead of being
        // mistaken for "column already exists" and breaking getHistory() later.
        $columns = array_column($this->pdo->query('PRAGMA table_info(messages)')->fetchAll(\PDO::FETCH_ASSOC), 'name');
        if (!in_array('provider_state_json', $columns, true)) {
            $this->pdo->exec('ALTER TABLE messages ADD COLUMN provider_state_json TEXT');
        }
    }
}
