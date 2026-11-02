<?php

declare(strict_types=1);

namespace Vendre\Crm\Tests\Integration;

use Vendre\Crm\Application\Services\CrmSearchService;
use Vendre\Crm\Domain\Entities\User;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\SearchPage;
use Vendre\Crm\Tests\Unit\Admin\FakePermissionRepository;

final class SearchAdminPageTest extends IntegrationTestCase
{
    private function page(string $role = 'admin'): SearchPage
    {
        $perms = new FakePermissionRepository([
            FakePermissionRepository::workspace($this->workspaceId, 'VENDRE Sales'),
            FakePermissionRepository::workspace($this->workspaceIdB, 'Agency Sales'),
        ], [$this->workspaceId => $role]);
        $guard = new AdminGuard($perms, static fn (string $nonce, string $action): bool => $nonce === 'ok-' . $action);
        return new SearchPage(
            new CrmSearchService($this->db),
            $guard,
            static fn (string $action): string => '<input type="hidden" name="_vendre_nonce" value="ok-' . $action . '">',
            static fn (string $action): string => 'ok-' . $action,
        );
    }

    private function user(?string $id = null): User
    {
        return new User($id ?? $this->userId, 'admin@test.test', '', 'Admin', 'admin', true, new \DateTimeImmutable());
    }

    /** @param array<string, mixed> $row */
    private function row(string $table, array $row): void
    {
        $cols = array_keys($row);
        $this->db->execute(
            'INSERT INTO `' . $table . '` (' . implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')',
            array_values($row)
        );
    }

    /** @return array<string, string> */
    private function q(string $term, array $extra = []): array
    {
        return $extra + ['q' => $term, AdminGuard::NONCE_FIELD => 'ok-' . SearchPage::ACTION_SEARCH];
    }

    private function seed(): void
    {
        $this->row('contacts', ['id' => 'c1', 'workspace_id' => $this->workspaceId, 'first_name' => 'Ann', 'last_name' => '<b>Zephyr</b>']);
        $this->row('organizations', ['id' => 'o1', 'workspace_id' => $this->workspaceId, 'name' => 'Zephyr Foods']);
        $this->row('notes', ['id' => 'n1', 'workspace_id' => $this->workspaceId, 'related_type' => 'contact', 'related_id' => 'c1', 'content' => 'About Zephyr']);
        $this->row('organizations', ['id' => 'o2', 'workspace_id' => $this->workspaceIdB, 'name' => 'Zephyr Agency Secret']);
    }

    public function testEmptyScreenIsAReadOnlyGetFormWithAnActionNonce(): void
    {
        $html = $this->page()->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('method="get"', $html);
        $this->assertStringContainsString('name="_vendre_nonce" value="ok-vendre_search"', $html);
        $this->assertStringNotContainsString('method="post"', $html);
        $this->assertStringNotContainsString('admin-post', $html);
        $this->assertStringContainsString('maxlength="100"', $html);
    }

    public function testResultsAreGroupedByEntityAndEscaped(): void
    {
        $this->seed();

        $html = $this->page()->render($this->user(), $this->workspaceId, $this->q('Zephyr'));

        $this->assertStringContainsString('Contacts', $html);
        $this->assertStringContainsString('Organizations', $html);
        $this->assertStringContainsString('Notes', $html);
        $this->assertStringContainsString('Zephyr Foods', $html);
        $this->assertStringContainsString('&lt;b&gt;Zephyr&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Zephyr</b>', $html);
        $this->assertStringNotContainsString('method="post"', $html);
    }

    public function testOtherWorkspaceIsNeverShown(): void
    {
        $this->seed();

        $html = $this->page()->render($this->user(), $this->workspaceId, $this->q('Zephyr'));
        $this->assertStringNotContainsString('Agency Secret', $html);

        $none = $this->page()->render($this->user(), $this->workspaceId, $this->q('Agency Secret'));
        $this->assertStringContainsString('No results', $none);
        $this->assertStringNotContainsString('<li>', $none);
    }

    public function testSearchedTextIsEscapedInTheFormAndTheMessage(): void
    {
        $html = $this->page()->render($this->user(), $this->workspaceId, $this->q('"><script>alert(1)</script>'));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testMissingOrWrongNonceRunsNoSearch(): void
    {
        $this->seed();

        foreach ([['q' => 'Zephyr'], ['q' => 'Zephyr', AdminGuard::NONCE_FIELD => 'ok-vendre_duplicate_merge'], ['q' => 'Zephyr', AdminGuard::NONCE_FIELD => ['x']]] as $query) {
            $html = $this->page()->render($this->user(), $this->workspaceId, $query);
            $this->assertStringContainsString('expired', $html);
            $this->assertStringNotContainsString('Zephyr Foods', $html);
        }
    }

    public function testViewOnlySalesAndManagerCanSearchWithoutAnyMutationControl(): void
    {
        $this->seed();

        foreach (['view_only', 'sales', 'manager', 'owner', 'admin'] as $role) {
            $html = $this->page($role)->render($this->user(), $this->workspaceId, $this->q('Zephyr'));
            $this->assertStringContainsString('Zephyr Foods', $html, $role);
            $this->assertStringNotContainsString('method="post"', $html, $role);
            $this->assertStringNotContainsString('<button type="submit" class="button">', $html, $role);
        }
    }

    public function testWorkspaceTheUserDoesNotBelongToIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user(), $this->workspaceIdB, $this->q('Zephyr'));
    }

    public function testNoActiveWorkspaceIsDenied(): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user(), null, $this->q('Zephyr'));
    }

    public function testServiceLevelMembershipIsEnforcedEvenWhenTheGuardPasses(): void
    {
        $this->seed();

        $this->expectException(AccessDeniedException::class);
        $this->page('admin')->render($this->user('ghost-user'), $this->workspaceId, $this->q('Zephyr'));
    }

    public function testInvalidInputShowsANoticeAndNoResults(): void
    {
        $this->seed();

        $short = $this->page()->render($this->user(), $this->workspaceId, $this->q('Z'));
        $this->assertStringContainsString('at least 2 characters', $short);
        $long = $this->page()->render($this->user(), $this->workspaceId, $this->q(str_repeat('a', 150)));
        $this->assertStringContainsString('too long', $long);
        $bad = $this->page()->render($this->user(), $this->workspaceId, $this->q('Zephyr', ['type' => 'users']));
        $this->assertStringContainsString('Unknown record type', $bad);
        $this->assertStringNotContainsString('Zephyr Foods', $bad);
        $array = $this->page()->render($this->user(), $this->workspaceId, ['q' => ['Zephyr'], 'type' => ['x'], 'paged' => ['1']]);
        $this->assertStringContainsString('Search contacts', $array);
    }

    public function testPaginationLinksCarryTheNonceAndStayInsideThePage(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->row('contacts', ['id' => sprintf('c-%02d', $i), 'workspace_id' => $this->workspaceId, 'first_name' => 'Pager', 'last_name' => (string) $i]);
        }

        $overview = $this->page()->render($this->user(), $this->workspaceId, $this->q('Pager'));
        $this->assertStringContainsString('Show all', $overview);
        $this->assertStringContainsString('type=contact', $overview);

        $first = $this->page()->render($this->user(), $this->workspaceId, $this->q('Pager', ['type' => 'contact']));
        $this->assertStringContainsString('paged=2', $first);
        $this->assertStringContainsString('_vendre_nonce=ok-vendre_search', $first);
        $this->assertStringNotContainsString('Previous', $first);

        $last = $this->page()->render($this->user(), $this->workspaceId, $this->q('Pager', ['type' => 'contact', 'paged' => '3']));
        $this->assertStringContainsString('Previous', $last);
        $this->assertStringNotContainsString('Next', $last);
        $this->assertStringContainsString('(25)', $last);
    }

    public function testScreenIsResponsive(): void
    {
        $html = $this->page()->render($this->user(), $this->workspaceId, []);

        $this->assertStringContainsString('auto-fit', $html);
        $this->assertStringContainsString('flex-wrap:wrap', $html);
    }
}
