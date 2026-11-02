<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Infrastructure\Persistence\CrossWorkspaceAccessException;
use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Global CRM search (Batch 5f): contacts, leads, organizations, deals, activities, tasks and notes
 * of ONE workspace. Read only.
 *
 * Policy (see PHASE_5_NOTES.md):
 * - The workspace is passed by the server (session), never read from a request.
 * - The actor must be an active member of an active workspace and the role must allow "view"
 *   (checked here, so a direct call is as restricted as the screen). A non-member, an inactive
 *   workspace and a foreign workspace all give the same CrossWorkspaceAccessException, so the
 *   existence of another workspace's records is never revealed.
 * - Every query is prepared, carries workspace_id, and counts, rows and snippets come from the
 *   same restricted query. No query runs for an empty or invalid term.
 * - Terms are trimmed, stripped of control characters, length limited, split into at most
 *   MAX_TOKENS words (every word must match), and LIKE wildcards in them are matched literally.
 * - Constant number of queries: one count and one page per entity, plus at most one lookup per
 *   related record type for the "related to" label (no query per row).
 */
final class CrmSearchService
{
    public const TYPES = ['contact', 'lead', 'organization', 'deal', 'activity', 'task', 'note'];

    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 100;
    public const MAX_TOKENS = 5;
    public const OVERVIEW_LIMIT = 5;
    public const DEFAULT_PER_PAGE = 10;
    public const MAX_PER_PAGE = 50;
    public const MAX_PAGE = 200;
    public const SNIPPET_LENGTH = 120;

    /**
     * table, searchable columns, extra columns shown in the result.
     *
     * @var array<string, array{table: string, search: list<string>, extra: list<string>}>
     */
    private const SPECS = [
        'contact' => [
            'table' => 'contacts',
            'search' => ['first_name', 'last_name', 'email', 'phone', 'whatsapp', 'job_title', 'country', 'notes'],
            'extra' => [],
        ],
        'lead' => [
            'table' => 'leads',
            'search' => ['name', 'email', 'phone', 'website', 'industry', 'country', 'lead_source', 'research_notes', 'next_action'],
            'extra' => ['qualification_status'],
        ],
        'organization' => [
            'table' => 'organizations',
            'search' => ['name', 'website', 'industry', 'country', 'city', 'business_email', 'phone', 'notes'],
            'extra' => [],
        ],
        'deal' => [
            'table' => 'deals',
            'search' => ['name', 'notes', 'lost_reason'],
            'extra' => ['value', 'currency'],
        ],
        'activity' => [
            'table' => 'activities',
            'search' => ['activity_type', 'outcome', 'notes'],
            'extra' => ['date_time', 'related_type', 'related_id'],
        ],
        'task' => [
            'table' => 'tasks',
            'search' => ['title', 'description'],
            'extra' => ['status', 'due_date', 'related_type', 'related_id'],
        ],
        'note' => [
            'table' => 'notes',
            'search' => ['content'],
            'extra' => ['related_type', 'related_id'],
        ],
    ];

    /** Record types a related_type can name, with the table and the columns of the label. */
    private const RELATED = [
        'contact' => ['table' => 'contacts', 'columns' => ['first_name', 'last_name']],
        'organization' => ['table' => 'organizations', 'columns' => ['name']],
        'lead' => ['table' => 'leads', 'columns' => ['name']],
        'deal' => ['table' => 'deals', 'columns' => ['name']],
    ];

    public function __construct(private Database $db)
    {
    }

    /**
     * Trims and validates a raw term.
     *
     * @return array{status: string, term: string} status: ok, empty, too_short, too_long or invalid
     */
    public static function normalize(string $raw): array
    {
        if ($raw === '') {
            return ['status' => 'empty', 'term' => ''];
        }
        if (strlen($raw) > self::MAX_LENGTH * 8) {
            return ['status' => 'too_long', 'term' => ''];
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return ['status' => 'invalid', 'term' => ''];
        }
        $clean = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $raw);
        if ($clean === null) {
            return ['status' => 'invalid', 'term' => ''];
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        if ($clean === '') {
            return ['status' => 'empty', 'term' => ''];
        }
        $length = mb_strlen($clean, 'UTF-8');
        if ($length > self::MAX_LENGTH) {
            return ['status' => 'too_long', 'term' => ''];
        }
        if ($length < self::MIN_LENGTH) {
            return ['status' => 'too_short', 'term' => $clean];
        }
        return ['status' => 'ok', 'term' => $clean];
    }

    /**
     * @return array{
     *   status: string, term: string, type: ?string, page: int, per_page: int,
     *   groups: array<string, array{total: int, items: list<array{id: string, type: string, title: string, subtitle: string, snippet: string, related_label: string}>}>
     * }
     * @throws CrossWorkspaceAccessException not a member of the workspace (or it is inactive)
     * @throws ActionNotAllowedException the role may not view
     */
    public function search(string $workspaceId, ?string $userId, string $rawTerm, ?string $type = null, int $page = 1, int $perPage = self::DEFAULT_PER_PAGE): array
    {
        $this->authorize($workspaceId, $userId);

        $type = $type === '' ? null : $type;
        $norm = self::normalize($rawTerm);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $page = max(1, min($page, self::MAX_PAGE));
        $result = ['status' => $norm['status'], 'term' => $norm['term'], 'type' => $type, 'page' => $page, 'per_page' => $perPage, 'groups' => []];
        if ($type !== null && !in_array($type, self::TYPES, true)) {
            $result['status'] = 'invalid_type';
            $result['type'] = null;
            return $result;
        }
        if ($norm['status'] !== 'ok') {
            return $result;
        }

        $tokens = array_slice(explode(' ', $norm['term']), 0, self::MAX_TOKENS);
        $types = $type === null ? self::TYPES : [$type];
        $limit = $type === null ? self::OVERVIEW_LIMIT : $perPage;
        $offset = $type === null ? 0 : ($page - 1) * $perPage;

        $rowsByType = [];
        foreach ($types as $t) {
            $rowsByType[$t] = $this->searchType($workspaceId, $t, $tokens, $limit, $offset);
        }

        $labels = $this->relatedLabels($workspaceId, $rowsByType);
        foreach ($rowsByType as $t => $group) {
            $items = [];
            foreach ($group['rows'] as $row) {
                $items[] = $this->item($t, $row, $tokens, $labels);
            }
            $result['groups'][$t] = ['total' => $group['total'], 'items' => $items];
        }
        return $result;
    }

    private function authorize(string $workspaceId, ?string $userId): void
    {
        ActorPolicy::authorize(
            function (string $workspace, string $user): ?string {
                $row = $this->db->queryFirst(
                    'SELECT wm.`role` AS role FROM `workspace_members` wm JOIN `workspaces` w ON w.`id` = wm.`workspace_id` WHERE wm.`workspace_id` = ? AND wm.`user_id` = ? AND w.`is_active` = 1 LIMIT 1',
                    [$workspace, $user]
                );
                return $row === null ? null : (string) $row['role'];
            },
            $workspaceId,
            $userId,
            'view'
        );
    }

    /**
     * @param list<string> $tokens
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    private function searchType(string $workspaceId, string $type, array $tokens, int $limit, int $offset): array
    {
        $spec = self::SPECS[$type];
        [$where, $params] = $this->condition($spec['search'], $tokens);
        $params = array_merge([$workspaceId], $params);
        $table = '`' . $spec['table'] . '`';

        $countRow = $this->db->queryFirst('SELECT COUNT(*) AS c FROM ' . $table . ' WHERE `workspace_id` = ? AND ' . $where, $params);
        $total = $countRow === null ? 0 : (int) $countRow['c'];
        if ($total === 0 || $offset >= $total) {
            return ['total' => $total, 'rows' => []];
        }

        $columns = array_values(array_unique(array_merge(['id', 'created_at'], $spec['search'], $spec['extra'])));
        $select = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));
        $rows = $this->db->query(
            'SELECT ' . $select . ' FROM ' . $table . ' WHERE `workspace_id` = ? AND ' . $where
            . ' ORDER BY `created_at` DESC, `id` ASC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset,
            $params
        );
        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * Every token must match at least one column. LIKE wildcards in a token are literal.
     *
     * @param list<string> $columns
     * @param list<string> $tokens
     * @return array{0: string, 1: list<string>}
     */
    private function condition(array $columns, array $tokens): array
    {
        $parts = [];
        $params = [];
        foreach ($tokens as $token) {
            $like = '%' . self::escapeLike($token) . '%';
            $ors = [];
            foreach ($columns as $column) {
                $ors[] = '`' . $column . "` LIKE ? ESCAPE '!'";
                $params[] = $like;
            }
            $parts[] = '(' . implode(' OR ', $ors) . ')';
        }
        return [implode(' AND ', $parts), $params];
    }

    public static function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /**
     * One lookup per related record type, scoped to the workspace: a related id that is
     * missing or belongs to another workspace simply has no label.
     *
     * @param array<string, array{total: int, rows: list<array<string, mixed>>}> $rowsByType
     * @return array<string, string> "type:id" => label
     */
    private function relatedLabels(string $workspaceId, array $rowsByType): array
    {
        $wanted = [];
        foreach ($rowsByType as $group) {
            foreach ($group['rows'] as $row) {
                $relatedType = (string) ($row['related_type'] ?? '');
                $relatedId = (string) ($row['related_id'] ?? '');
                if ($relatedId !== '' && isset(self::RELATED[$relatedType])) {
                    $wanted[$relatedType][$relatedId] = true;
                }
            }
        }
        $labels = [];
        foreach ($wanted as $relatedType => $ids) {
            $spec = self::RELATED[$relatedType];
            $idList = array_map('strval', array_keys($ids));
            $columns = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $spec['columns']));
            $rows = $this->db->query(
                'SELECT `id`, ' . $columns . ' FROM `' . $spec['table'] . '` WHERE `workspace_id` = ? AND `id` IN (' . implode(', ', array_fill(0, count($idList), '?')) . ')',
                array_merge([$workspaceId], $idList)
            );
            foreach ($rows as $row) {
                $parts = [];
                foreach ($spec['columns'] as $c) {
                    $parts[] = (string) ($row[$c] ?? '');
                }
                $labels[$relatedType . ':' . $row['id']] = trim(implode(' ', $parts));
            }
        }
        return $labels;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $tokens
     * @param array<string, string> $labels
     * @return array{id: string, type: string, title: string, subtitle: string, snippet: string, related_label: string}
     */
    private function item(string $type, array $row, array $tokens, array $labels): array
    {
        $s = static fn (string $key): string => trim((string) ($row[$key] ?? ''));
        switch ($type) {
            case 'contact':
                $title = trim($s('first_name') . ' ' . $s('last_name'));
                $subtitle = $s('email') !== '' ? $s('email') : ($s('phone') !== '' ? $s('phone') : $s('job_title'));
                break;
            case 'lead':
                $title = $s('name');
                $subtitle = $s('email') !== '' ? $s('email') : $s('qualification_status');
                break;
            case 'organization':
                $title = $s('name');
                $subtitle = trim($s('city') . ($s('city') !== '' && $s('country') !== '' ? ', ' : '') . $s('country'));
                break;
            case 'deal':
                $title = $s('name');
                $subtitle = trim($s('value') . ' ' . $s('currency'));
                break;
            case 'activity':
                $title = ucfirst($s('activity_type'));
                $subtitle = $s('date_time');
                break;
            case 'task':
                $title = $s('title');
                $subtitle = trim($s('status') . ($s('due_date') !== '' ? ' - ' . $s('due_date') : ''));
                break;
            default:
                $title = $this->excerpt($s('content'), 0, 60);
                $subtitle = $s('created_at');
        }
        $related = '';
        $relatedKey = $s('related_type') . ':' . $s('related_id');
        if (isset($labels[$relatedKey])) {
            $related = $labels[$relatedKey];
        }
        return [
            'id' => (string) $row['id'],
            'type' => $type,
            'title' => $title,
            'subtitle' => $subtitle,
            'snippet' => $this->snippet($type, $row, $tokens),
            'related_label' => $related,
        ];
    }

    /**
     * A short excerpt around the first match, taken from a row the restricted query returned.
     *
     * @param array<string, mixed> $row
     * @param list<string> $tokens
     */
    private function snippet(string $type, array $row, array $tokens): string
    {
        $needle = $tokens[0] ?? '';
        foreach (self::SPECS[$type]['search'] as $column) {
            $text = trim((string) ($row[$column] ?? ''));
            if ($text === '' || $needle === '') {
                continue;
            }
            $pos = mb_stripos($text, $needle, 0, 'UTF-8');
            if ($pos !== false) {
                return $this->excerpt($text, max(0, $pos - 40), self::SNIPPET_LENGTH);
            }
        }
        return '';
    }

    private function excerpt(string $text, int $start, int $length): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $part = mb_substr($text, $start, $length, 'UTF-8');
        return ($start > 0 ? '…' : '') . $part . ($start + $length < mb_strlen($text, 'UTF-8') ? '…' : '');
    }
}
