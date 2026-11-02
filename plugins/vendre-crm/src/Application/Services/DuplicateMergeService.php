<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\RepositoryInterfaces\AuditLogRepositoryInterface;
use Vendre\Crm\Infrastructure\Persistence\Database;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;

/**
 * Duplicate management: candidate pairs and the manual merge of two contacts or
 * two organizations of ONE workspace.
 *
 * Merge policy (see PHASE_5_NOTES.md):
 * - The workspace is passed by the server (session), never read from a request.
 * - The caller names the surviving record and the record to merge into it.
 * - Only owner and admin may merge (action "merge"); every role may list candidates.
 * - Both records are read FOR UPDATE inside one transaction, in id order. A record
 *   that is missing or belongs to another workspace gives the same "not found" error.
 * - Links (leads, deals, contacts of an organization, activities, tasks, notes,
 *   research records) move to the survivor; every UPDATE also matches workspace_id.
 * - The survivor keeps its own values. Empty survivor fields are filled from the
 *   merged record; a field where both differ keeps the survivor value and is listed
 *   as a conflict in the audit entry. Notes are appended, tags are united.
 * - Open review rows for either record are closed as "merged". The merged record is
 *   deleted last; if that does not remove exactly one row, everything rolls back.
 * - A repeated merge finds no merged record and changes nothing.
 */
final class DuplicateMergeService
{
    public const TYPES = ['contact', 'organization'];

    private const TABLES = ['contact' => 'contacts', 'organization' => 'organizations'];

    /** Fields copied from the merged record only when the survivor's value is empty. */
    private const FILL = [
        'contact' => ['organization_id', 'job_title', 'email', 'phone', 'whatsapp', 'country', 'linkedin_url', 'owner_id'],
        'organization' => ['website', 'industry', 'country', 'city', 'address', 'business_email', 'phone', 'company_size', 'lead_source'],
    ];

    /** @var array<string, list<array{0: string, 1: string}>> table and column that point at the merged record */
    private const LINKS = [
        'contact' => [['leads', 'contact_id'], ['deals', 'contact_id']],
        'organization' => [['contacts', 'organization_id'], ['leads', 'organization_id'], ['deals', 'organization_id']],
    ];

    /** Tables that point at a record with related_type and related_id. */
    private const POLYMORPHIC = ['activities', 'tasks', 'notes', 'research_records'];

    public function __construct(
        private Database $db,
        private AuditLogRepositoryInterface $audit,
        private DuplicateDetectionService $detection,
    ) {
    }

    /**
     * Candidate pairs in the workspace, from the approved duplicate rules.
     *
     * @return list<array{type: string, a_id: string, b_id: string, a_label: string, b_label: string, field: string, value: string}>
     */
    public function candidates(string $workspaceId, string $type, ?string $userId): array
    {
        $this->assertType($type);
        $this->authorize($workspaceId, $userId, 'view');
        return $this->detection->candidatePairs($workspaceId, $type);
    }

    /**
     * @return array{survivor_id: string, merged_id: string, reassigned: array<string, int>, conflicts: array<string, array{kept: string, dropped: string}>}
     * @throws DuplicateMergeException not found, same record, invalid type
     * @throws ActionNotAllowedException the role may not merge
     */
    public function merge(string $workspaceId, string $type, string $survivorId, string $mergedId, ?string $userId, ?string $ip = null): array
    {
        $this->assertType($type);
        $this->authorize($workspaceId, $userId, 'merge');
        $survivorId = trim($survivorId);
        $mergedId = trim($mergedId);
        if ($survivorId === '' || $mergedId === '' || strlen($survivorId) > 64 || strlen($mergedId) > 64) {
            throw new DuplicateMergeException(DuplicateMergeException::NOT_FOUND, 'Record not found in this workspace.');
        }
        if ($survivorId === $mergedId) {
            throw new DuplicateMergeException(DuplicateMergeException::SAME_RECORD, 'Choose two different records.');
        }
        $actor = (string) $userId;

        /** @var array{survivor_id: string, merged_id: string, reassigned: array<string, int>, conflicts: array<string, array{kept: string, dropped: string}>} $result */
        $result = $this->db->transactional(fn () => $this->mergeInTransaction($workspaceId, $type, $survivorId, $mergedId, $actor, $ip));
        return $result;
    }

    /** @return array{survivor_id: string, merged_id: string, reassigned: array<string, int>, conflicts: array<string, array{kept: string, dropped: string}>} */
    private function mergeInTransaction(string $workspaceId, string $type, string $survivorId, string $mergedId, string $actor, ?string $ip): array
    {
        $table = self::TABLES[$type];

        // Lock in id order so two opposite merges cannot deadlock.
        $ids = [$survivorId, $mergedId];
        sort($ids, SORT_STRING);
        $rows = [];
        foreach ($ids as $id) {
            $rows[$id] = $this->db->queryFirst(
                'SELECT * FROM `' . $table . '` WHERE `id` = ? AND `workspace_id` = ? LIMIT 1' . $this->lockSuffix(),
                [$id, $workspaceId]
            );
        }
        $survivor = $rows[$survivorId];
        $merged = $rows[$mergedId];
        if ($survivor === null || $merged === null) {
            throw new DuplicateMergeException(DuplicateMergeException::NOT_FOUND, 'Record not found in this workspace.');
        }

        // 1. Move the links.
        $reassigned = [];
        foreach (self::LINKS[$type] as [$linkTable, $column]) {
            $reassigned[$linkTable] = $this->db->execute(
                'UPDATE `' . $linkTable . '` SET `' . $column . '` = ? WHERE `' . $column . '` = ? AND `workspace_id` = ?',
                [$survivorId, $mergedId, $workspaceId]
            );
        }
        foreach (self::POLYMORPHIC as $linkTable) {
            $reassigned[$linkTable] = $this->db->execute(
                'UPDATE `' . $linkTable . '` SET `related_id` = ? WHERE `related_type` = ? AND `related_id` = ? AND `workspace_id` = ?',
                [$survivorId, $type, $mergedId, $workspaceId]
            );
        }

        // 2. Fill the survivor's empty fields; list the fields where both differ.
        $set = [];
        $conflicts = [];
        foreach (self::FILL[$type] as $column) {
            $kept = $this->clean($survivor[$column] ?? null);
            $dropped = $this->clean($merged[$column] ?? null);
            if ($dropped === null) {
                continue;
            }
            if ($kept === null) {
                $set[$column] = $dropped;
            } elseif (mb_strtolower($kept) !== mb_strtolower($dropped)) {
                $conflicts[$column] = ['kept' => $kept, 'dropped' => $dropped];
            }
        }
        $keptNotes = $this->clean($survivor['notes'] ?? null);
        $droppedNotes = $this->clean($merged['notes'] ?? null);
        if ($droppedNotes !== null && $droppedNotes !== $keptNotes) {
            $set['notes'] = $keptNotes === null ? $droppedNotes : $keptNotes . "\n\n" . $droppedNotes;
        }
        $keptTags = $this->tags($survivor['tags'] ?? null);
        $allTags = array_values(array_unique(array_merge($keptTags, $this->tags($merged['tags'] ?? null))));
        if ($allTags !== $keptTags) {
            $set['tags'] = json_encode($allTags);
        }
        $filled = $set;
        $set['updated_by'] = $actor;
        $set['updated_at'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $sets = [];
        $params = [];
        foreach ($set as $column => $value) {
            $sets[] = '`' . $column . '` = ?';
            $params[] = $value;
        }
        $params[] = $survivorId;
        $params[] = $workspaceId;
        $this->db->execute('UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE `id` = ? AND `workspace_id` = ?', $params);

        // 3. Close the review rows that name either record.
        $closed = $this->db->execute(
            "UPDATE `duplicate_matches` SET `status` = 'merged', `reviewed_by` = ?, `reviewed_at` = ? "
            . "WHERE `workspace_id` = ? AND `status` <> 'merged' AND (`entity_id` IN (?, ?) OR `matched_id` IN (?, ?))",
            [$actor, $set['updated_at'], $workspaceId, $survivorId, $mergedId, $survivorId, $mergedId]
        );

        // 4. Remove the merged record last; anything but exactly one row rolls everything back.
        $deleted = $this->db->execute('DELETE FROM `' . $table . '` WHERE `id` = ? AND `workspace_id` = ?', [$mergedId, $workspaceId]);
        if ($deleted !== 1) {
            throw new DuplicateMergeException(DuplicateMergeException::NOT_FOUND, 'Record not found in this workspace.');
        }

        // 5. Audit trail, in the same transaction.
        $this->audit->log(
            $workspaceId,
            $actor,
            'merge',
            $type,
            $survivorId,
            ['survivor' => $survivor, 'merged' => $merged],
            ['survivor_id' => $survivorId, 'merged_id' => $mergedId, 'filled' => $filled, 'conflicts' => $conflicts, 'reassigned' => $reassigned, 'matches_closed' => $closed],
            $ip
        );

        return ['survivor_id' => $survivorId, 'merged_id' => $mergedId, 'reassigned' => $reassigned, 'conflicts' => $conflicts];
    }

    private function assertType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new DuplicateMergeException(DuplicateMergeException::INVALID_TYPE, 'Unknown record type.');
        }
    }

    private function authorize(string $workspaceId, ?string $userId, string $action): void
    {
        ActorPolicy::authorize(
            function (string $workspace, string $user): ?string {
                $row = $this->db->queryFirst(
                    'SELECT `role` FROM `workspace_members` WHERE `workspace_id` = ? AND `user_id` = ? LIMIT 1',
                    [$workspace, $user]
                );
                return $row === null ? null : (string) $row['role'];
            },
            $workspaceId,
            $userId,
            $action
        );
    }

    /** Row locks on MySQL; SQLite (unit tests) has no FOR UPDATE. */
    private function lockSuffix(): string
    {
        if ($this->db instanceof WpDatabase) {
            return ' FOR UPDATE';
        }
        try {
            return $this->db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        } catch (\Throwable) {
            return '';
        }
    }

    private function clean(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /** @return list<string> */
    private function tags(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        return array_values(array_filter($decoded, 'is_string'));
    }
}
