<?php

declare(strict_types=1);

namespace Vendre\Crm\Application\Services;

use Vendre\Crm\Domain\Entities\DuplicateMatch;
use Vendre\Crm\Domain\RepositoryInterfaces\ContactRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\DuplicateMatchRepositoryInterface;
use Vendre\Crm\Domain\RepositoryInterfaces\OrganizationRepositoryInterface;

/**
 * Duplicate detection using email, phone, organization name, website domain,
 * and contact name. Data is normalized before comparison.
 *
 * Matches are flagged for manual review only - never auto-merged.
 */
class DuplicateDetectionService
{
    public function __construct(
        private OrganizationRepositoryInterface $orgRepo,
        private ContactRepositoryInterface $contactRepo,
        private DuplicateMatchRepositoryInterface $duplicateRepo,
    ) {}

    /**
     * Check an organization candidate for duplicates within the workspace.
     * Returns a list of DuplicateMatch entities (unsaved) for manual review.
     *
     * @param array<string, string|null> $candidate e.g. ['name'=>.., 'website'=>.., 'business_email'=>.., 'phone'=>..]
     * @return list<DuplicateMatch>
     */
    public function findOrganizationDuplicates(string $workspaceId, string $excludeId, array $candidate, ?array $pool = null): array
    {
        $matches = [];
        $orgs = $pool ?? $this->orgRepo->findByWorkspace($workspaceId, [], 1, 1000);

        $websiteDomain = $this->extractDomain($candidate['website'] ?? null);
        $normEmail = $this->normalizeEmail($candidate['business_email'] ?? null);
        $normPhone = $this->normalizePhone($candidate['phone'] ?? null);
        $normName = $this->normalizeName($candidate['name'] ?? null);

        foreach ($orgs as $org) {
            if ($org->id === $excludeId) {
                continue;
            }
            $matched = false;
            $field = '';
            $value = '';

            if ($normEmail !== null && $org->businessEmail !== null && $this->normalizeEmail($org->businessEmail) === $normEmail) {
                $matched = true;
                $field = 'business_email';
                $value = $normEmail;
            } elseif ($normPhone !== null && $org->phone !== null && $this->normalizePhone($org->phone) === $normPhone) {
                $matched = true;
                $field = 'phone';
                $value = $normPhone;
            } elseif ($websiteDomain !== null && $org->website !== null && $this->extractDomain($org->website) === $websiteDomain) {
                $matched = true;
                $field = 'website_domain';
                $value = $websiteDomain;
            } elseif ($normName !== null && $this->normalizeName($org->name) === $normName) {
                $matched = true;
                $field = 'organization_name';
                $value = $normName;
            }

            if ($matched) {
                $matches[] = new DuplicateMatch(
                    null,
                    $workspaceId,
                    'organization',
                    $candidate['id'] ?? '',
                    'organization',
                    $org->id,
                    $field,
                    $value,
                    'pending',
                    null,
                    null,
                    new \DateTimeImmutable(),
                );
            }
        }

        return $matches;
    }

    /**
     * Check a contact candidate for duplicates within the workspace.
     *
     * @param array<string, string|null> $candidate
     * @return list<DuplicateMatch>
     */
    public function findContactDuplicates(string $workspaceId, string $excludeId, array $candidate, ?array $pool = null): array
    {
        $matches = [];
        $contacts = $pool ?? $this->contactRepo->findByWorkspace($workspaceId, [], 1, 1000);

        $normEmail = $this->normalizeEmail($candidate['email'] ?? null);
        $normPhone = $this->normalizePhone($candidate['phone'] ?? null);
        $normWhatsApp = $this->normalizePhone($candidate['whatsapp'] ?? null);
        $normName = $this->normalizeName(($candidate['first_name'] ?? '') . ' ' . ($candidate['last_name'] ?? ''));

        foreach ($contacts as $contact) {
            if ($contact->id === $excludeId) {
                continue;
            }
            $matched = false;
            $field = '';
            $value = '';

            if ($normEmail !== null && $contact->email !== null && $this->normalizeEmail($contact->email) === $normEmail) {
                $matched = true;
                $field = 'email';
                $value = $normEmail;
            } elseif ($normPhone !== null && $contact->phone !== null && $this->normalizePhone($contact->phone) === $normPhone) {
                $matched = true;
                $field = 'phone';
                $value = $normPhone;
            } elseif ($normWhatsApp !== null && $contact->whatsapp !== null && $this->normalizePhone($contact->whatsapp) === $normWhatsApp) {
                $matched = true;
                $field = 'whatsapp';
                $value = $normWhatsApp;
            } elseif ($normName !== null && $this->normalizeName($contact->fullName()) === $normName) {
                $matched = true;
                $field = 'contact_name';
                $value = $normName;
            }

            if ($matched) {
                $matches[] = new DuplicateMatch(
                    null,
                    $workspaceId,
                    'contact',
                    $candidate['id'] ?? '',
                    'contact',
                    $contact->id,
                    $field,
                    $value,
                    'pending',
                    null,
                    null,
                    new \DateTimeImmutable(),
                );
            }
        }

        return $matches;
    }

    /**
     * Save pending duplicate matches for review.
     * @param list<DuplicateMatch> $matches
     */
    public function saveDuplicates(string $workspaceId, array $matches): void
    {
        foreach ($matches as $match) {
            if ($match->workspaceId !== $workspaceId) {
                throw new \DomainException('Duplicate match belongs to another workspace.');
            }
            // Only save pending ones not already present for the same pair/field.
            $existing = $this->duplicateRepo->findByEntity($workspaceId, $match->entityType, $match->entityId);
            $already = false;
            foreach ($existing as $e) {
                if ($e->matchedId === $match->matchedId && $e->matchField === $match->matchField && $e->status === 'pending') {
                    $already = true;
                    break;
                }
            }
            if (!$already) {
                $this->duplicateRepo->save($match);
            }
        }
    }

    public function listPending(string $workspaceId): array
    {
        return $this->duplicateRepo->findPending($workspaceId);
    }

    public function resolveDuplicate(string $workspaceId, string $duplicateId, string $status, ?string $reviewedBy = null, ?string $ip = null): bool
    {
        if (!in_array($status, ['pending', 'reviewed', 'dismissed'], true)) {
            throw new \InvalidArgumentException('A review status is pending, reviewed or dismissed; "merged" is set only by a merge.');
        }
        $dup = $this->duplicateRepo->findInWorkspace($workspaceId, $duplicateId);
        if ($dup === null || $dup->workspaceId !== $workspaceId) {
            return false;
        }
        // No automatic merge - only update review status.
        $entity = new DuplicateMatch(
            $dup->id,
            $dup->workspaceId,
            $dup->entityType,
            $dup->entityId,
            $dup->matchedType,
            $dup->matchedId,
            $dup->matchField,
            $dup->matchValue,
            $status,
            $reviewedBy,
            $status !== 'pending' ? new \DateTimeImmutable() : null,
            $dup->createdAt,
        );
        $this->duplicateRepo->save($entity);
        return true;
    }

    public const CANDIDATE_LIMIT = 500;

    /**
     * Candidate pairs of the workspace, from the same rules as the finders above.
     * Reads at most CANDIDATE_LIMIT records of the type and only of this workspace.
     *
     * @return list<array{type: string, a_id: string, b_id: string, a_label: string, b_label: string, field: string, value: string}>
     */
    public function candidatePairs(string $workspaceId, string $type): array
    {
        $isOrg = $type === 'organization';
        if (!$isOrg && $type !== 'contact') {
            return [];
        }
        $pool = [];
        for ($page = 1; $page <= intdiv(self::CANDIDATE_LIMIT, 100); $page++) {
            $rows = $isOrg
                ? $this->orgRepo->findByWorkspace($workspaceId, [], $page, 100)
                : $this->contactRepo->findByWorkspace($workspaceId, [], $page, 100);
            foreach ($rows as $row) {
                if ($row->workspaceId === $workspaceId && $row->id !== null) {
                    $pool[] = $row;
                }
            }
            if (count($rows) < 100) {
                break;
            }
        }
        $labels = [];
        foreach ($pool as $r) {
            $labels[$r->id] = $isOrg ? $r->name : $r->fullName();
        }
        $pairs = [];
        foreach ($pool as $r) {
            if ($isOrg) {
                $candidate = ['id' => $r->id, 'name' => $r->name, 'website' => $r->website, 'business_email' => $r->businessEmail, 'phone' => $r->phone];
                $found = $this->findOrganizationDuplicates($workspaceId, $r->id, $candidate, $pool);
            } else {
                $candidate = ['id' => $r->id, 'first_name' => $r->firstName, 'last_name' => $r->lastName, 'email' => $r->email, 'phone' => $r->phone, 'whatsapp' => $r->whatsapp];
                $found = $this->findContactDuplicates($workspaceId, $r->id, $candidate, $pool);
            }
            foreach ($found as $match) {
                $ids = [$r->id, $match->matchedId];
                sort($ids, SORT_STRING);
                $key = $ids[0] . '|' . $ids[1];
                if (isset($pairs[$key])) {
                    continue;
                }
                $pairs[$key] = [
                    'type' => $type,
                    'a_id' => $ids[0],
                    'b_id' => $ids[1],
                    'a_label' => (string) ($labels[$ids[0]] ?? ''),
                    'b_label' => (string) ($labels[$ids[1]] ?? ''),
                    'field' => $match->matchField,
                    'value' => $match->matchValue,
                ];
            }
        }
        return array_values($pairs);
    }

    private function normalizeEmail(?string $email): ?string
    {
        if ($email === null || trim($email) === '') {
            return null;
        }
        return strtolower(trim($email));
    }

    private function normalizePhone(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        return preg_replace('/[^0-9+]/', '', trim($phone));
    }

    private function normalizeName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        return strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    }

    private function extractDomain(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $url = trim($url);
        if (!preg_match('/^(https?:\/\/)?([^\/]+)/i', $url, $m)) {
            return null;
        }
        $host = strtolower($m[2]);
        $host = preg_replace('/^www\./', '', $host);
        return $host;
    }
}
