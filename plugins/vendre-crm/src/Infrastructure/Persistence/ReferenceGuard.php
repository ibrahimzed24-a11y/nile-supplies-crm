<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence;

/**
 * Option C (RESTRICT): a workspace or user that still has records is never deleted.
 * The database enforces it with ON DELETE RESTRICT (migration 20261102000016); this
 * class checks first so the caller gets a clear message instead of a constraint error.
 */
final class ReferenceGuard
{
    /** Tables whose rows belong to a workspace. */
    public const WORKSPACE_TABLES = [
        'workspace_members', 'organizations', 'contacts', 'pipeline_stages', 'leads', 'deals',
        'activities', 'tasks', 'notes', 'research_records', 'duplicate_matches', 'audit_logs',
    ];

    /** Columns that point at a user, per table. */
    public const USER_COLUMNS = [
        'workspace_members' => ['user_id'],
        'organizations'     => ['created_by', 'updated_by'],
        'contacts'          => ['owner_id', 'created_by', 'updated_by'],
        'leads'             => ['owner_id', 'created_by', 'updated_by'],
        'deals'             => ['owner_id', 'created_by', 'updated_by'],
        'activities'        => ['owner_id', 'created_by'],
        'tasks'             => ['owner_id', 'created_by'],
        'notes'             => ['owner_id', 'created_by'],
        'research_records'  => ['reviewer_id', 'created_by'],
        'duplicate_matches' => ['reviewed_by'],
        'audit_logs'        => ['user_id'],
    ];

    public function __construct(private Database $db)
    {
    }

    /** @return array<string, int> table => rows, only tables that have rows */
    public function workspaceReferences(string $workspaceId): array
    {
        $out = [];
        foreach (self::WORKSPACE_TABLES as $table) {
            $n = $this->count($table, ['workspace_id'], $workspaceId);
            if ($n > 0) {
                $out[$table] = $n;
            }
        }
        return $out;
    }

    /** @return array<string, int> table => rows, only tables that have rows */
    public function userReferences(string $userId): array
    {
        $out = [];
        foreach (self::USER_COLUMNS as $table => $columns) {
            $n = $this->count($table, $columns, $userId);
            if ($n > 0) {
                $out[$table] = $n;
            }
        }
        return $out;
    }

    public function assertWorkspaceDeletable(string $workspaceId): void
    {
        $refs = $this->workspaceReferences($workspaceId);
        if ($refs !== []) {
            throw new DeletionBlockedException(sprintf(
                'Workspace "%s" cannot be deleted: it still has records (%s). Move or archive them first.',
                $workspaceId,
                self::describe($refs)
            ), $refs);
        }
    }

    public function assertUserDeletable(string $userId): void
    {
        $refs = $this->userReferences($userId);
        if ($refs !== []) {
            throw new DeletionBlockedException(sprintf(
                'User "%s" cannot be deleted: records still point at this user (%s). Deactivate the user or reassign the records first.',
                $userId,
                self::describe($refs)
            ), $refs);
        }
    }

    /** @param array<string, int> $refs */
    private static function describe(array $refs): string
    {
        $parts = [];
        foreach ($refs as $table => $n) {
            $parts[] = $table . ': ' . $n;
        }
        return implode(', ', $parts);
    }

    /** @param list<string> $columns */
    private function count(string $table, array $columns, string $id): int
    {
        $where = implode(' OR ', array_map(static fn (string $c): string => '`' . $c . '` = ?', $columns));
        $row = $this->db->queryFirst(
            'SELECT COUNT(*) AS n FROM `' . $table . '` WHERE ' . $where,
            array_fill(0, count($columns), $id)
        );
        if ($row === null || !array_key_exists('n', $row)) {
            throw new \RuntimeException('Could not count records in ' . $table . '.');
        }
        return (int) $row['n'];
    }
}
