<?php
/**
 * Plugin Name: VENDRE CRM
 * Description: VENDRE CRM engine for WordPress (workspaces: VENDRE Sales, Agency Sales).
 * Version: 0.1.0
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * Text Domain: vendre-crm
 */

declare(strict_types=1);

use Vendre\Crm\Application\Services\ContactService;
use Vendre\Crm\Application\Services\DealService;
use Vendre\Crm\Application\Services\LeadService;
use Vendre\Crm\Application\Services\OrganizationService;
use Vendre\Crm\Infrastructure\Persistence\Repositories\AuditLogRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ContactRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DealRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\LeadRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\PipelineStageRepository;
use Vendre\Crm\Infrastructure\Persistence\Repositories\OrganizationRepository;
use Vendre\Crm\Presentation\Admin\AccessDeniedException;
use Vendre\Crm\Presentation\Admin\AdminGuard;
use Vendre\Crm\Presentation\Admin\ContactsPage;
use Vendre\Crm\Presentation\Admin\DealsPage;
use Vendre\Crm\Presentation\Admin\DuplicatesPage;
use Vendre\Crm\Application\Services\DuplicateDetectionService;
use Vendre\Crm\Application\Services\DuplicateMergeService;
use Vendre\Crm\Infrastructure\Persistence\Repositories\DuplicateMatchRepository;
use Vendre\Crm\Presentation\Admin\LeadsPage;
use Vendre\Crm\Presentation\Admin\OrganizationsPage;
use Vendre\Crm\Application\Services\PipelineStageService;
use Vendre\Crm\Presentation\Admin\PipelinePage;
use Vendre\Crm\Presentation\Admin\ActivitiesPage;
use Vendre\Crm\Application\Services\ActivityService;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ActivityRepository;
use Vendre\Crm\Presentation\Admin\ResearchPage;
use Vendre\Crm\Application\Services\ResearchService;
use Vendre\Crm\Infrastructure\Persistence\Repositories\ResearchRecordRepository;
use Vendre\Crm\Infrastructure\WordPress\Roles;
use Vendre\Crm\Infrastructure\WordPress\WpAuthRepository;
use Vendre\Crm\Infrastructure\WordPress\WpDatabase;
use Vendre\Crm\Infrastructure\WordPress\WpMigrationRunner;
use Vendre\Crm\Infrastructure\WordPress\WpPermissionRepository;
use Vendre\Crm\Infrastructure\WordPress\WpSession;

if (!defined('ABSPATH')) {
    exit;
}

define('VENDRE_CRM_DIR', __DIR__);

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Vendre\\Crm\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

function vendre_crm_db(): WpDatabase
{
    static $db = null;
    if ($db === null) {
        global $wpdb;
        $db = new WpDatabase($wpdb);
    }
    return $db;
}

register_activation_hook(__FILE__, static function (): void {
    (new WpMigrationRunner(vendre_crm_db(), __DIR__ . '/src/Infrastructure/Persistence/Migrations'))->run();
    Roles::install();
});

// Deactivation keeps every table, role and option.
register_deactivation_hook(__FILE__, static function (): void {});

// --- Canonical Domain Normalization (vendre.nilesupplies.com) ---
add_action('init', static function (): void {
    if (isset($_SERVER['HTTP_HOST']) && str_contains($_SERVER['HTTP_HOST'], 'vendrestg7007.42web.io')) {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        wp_safe_redirect('https://vendre.nilesupplies.com' . $requestUri, 301);
        exit;
    }
}, 1);

add_filter('pre_option_siteurl', static fn(): string => 'https://vendre.nilesupplies.com');
add_filter('pre_option_home', static fn(): string => 'https://vendre.nilesupplies.com');

$vendreNormalizeUrl = static function (string $url): string {
    return str_replace('vendrestg7007.42web.io', 'vendre.nilesupplies.com', $url);
};
add_filter('site_url', $vendreNormalizeUrl, 99);
add_filter('home_url', $vendreNormalizeUrl, 99);
add_filter('admin_url', $vendreNormalizeUrl, 99);
add_filter('login_url', $vendreNormalizeUrl, 99);
add_filter('wp_redirect', $vendreNormalizeUrl, 99);

// --- CRM Routing & Access Control ---
add_action('template_redirect', static function (): void {
    $crmAdminUrl = admin_url('admin.php?page=vendre-crm');

    // 1. Unauthenticated visitors are sent to WordPress login with redirect_to pointing to VENDRE CRM
    if (!is_user_logged_in()) {
        $loginUrl = wp_login_url($crmAdminUrl);
        wp_safe_redirect($loginUrl);
        exit;
    }

    // 2. Authenticated users landing on the public front page or home are routed straight to VENDRE CRM
    $requestUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_front_page() || is_home() || $requestUri === '/' || $requestUri === '') {
        wp_safe_redirect($crmAdminUrl);
        exit;
    }
}, 1);

// Post-login redirect directly to VENDRE CRM
add_filter('login_redirect', static function (string $redirectTo, string $requested, mixed $user): string {
    if ($user instanceof \WP_User) {
        if (user_can($user, 'vendre_read') || user_can($user, 'manage_options') || current_user_can('read')) {
            return admin_url('admin.php?page=vendre-crm');
        }
    }
    return $redirectTo;
}, 10, 3);

add_action('admin_menu', static function (): void {
    add_menu_page('VENDRE CRM', 'VENDRE CRM', 'vendre_read', 'vendre-crm', 'vendre_crm_render_home', 'dashicons-groups', 26);
});

add_action('admin_enqueue_scripts', static function (string $hook): void {
    if (str_contains($hook, 'vendre-crm')) {
        wp_enqueue_style(
            'vendre-crm-admin',
            plugin_dir_url(__FILE__) . 'public/assets/css/admin.css',
            [],
            '0.1.0'
        );
    }
});

add_action('admin_post_vendre_switch_workspace', static function (): void {
    check_admin_referer('vendre_switch_workspace', '_vendre_nonce');
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $workspaceId = sanitize_text_field(wp_unslash((string) ($_POST['workspace_id'] ?? '')));
    try {
        (new WpSession(new WpPermissionRepository(vendre_crm_db())))->setWorkspaceId($workspaceId);
    } catch (\DomainException $e) {
        wp_die(esc_html__('You are not a member of this workspace.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(admin_url('admin.php?page=vendre-crm'));
    exit;
});

function vendre_crm_render_home(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $db = vendre_crm_db();
    $auth = new WpAuthRepository($db);
    $permissions = new WpPermissionRepository($db);
    $user = $auth->current();
    if ($user === null) {
        return;
    }
    $auth->syncMirror($user);
    $active = (new WpSession($permissions))->workspaceId();
    echo '<div class="wrap"><h1>VENDRE CRM</h1>';
    $workspaces = $permissions->workspacesFor($user);
    if ($workspaces === []) {
        echo '<p>' . esc_html__('You are not a member of any workspace yet.', 'vendre-crm') . '</p></div>';
        return;
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="vendre_switch_workspace">';
    wp_nonce_field('vendre_switch_workspace', '_vendre_nonce');
    echo '<select name="workspace_id">';
    foreach ($workspaces as $ws) {
        printf('<option value="%s"%s>%s</option>', esc_attr($ws->id), selected($ws->id, $active, false), esc_html($ws->name));
    }
    echo '</select> ';
    submit_button(__('Switch workspace', 'vendre-crm'), 'secondary', 'submit', false);
    echo '</form></div>';
}

/** Reads one plain string from a request array; anything else (arrays, objects) becomes ''. */
function vendre_crm_request_string(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
}

function vendre_crm_organizations_page(): OrganizationsPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $service = new OrganizationService(new OrganizationRepository($db), new AuditLogRepository($db), new WpSession($permissions));
    return new OrganizationsPage(
        $service,
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', 'Organizations', 'Organizations', 'vendre_read', OrganizationsPage::SLUG, 'vendre_crm_render_organizations');
}, 11);

function vendre_crm_render_organizations(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'paged' => absint(vendre_crm_request_string($_GET, 'paged')),
        's' => vendre_crm_request_string($_GET, 's'),
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
    ];
    try {
        // OrganizationsPage escapes every value it prints (Html::e).
        echo vendre_crm_organizations_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>Organizations</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . OrganizationsPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (['op', 'id', AdminGuard::NONCE_FIELD, 'name', 'website', 'industry', 'country', 'city', 'business_email', 'phone'] as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_organizations_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => OrganizationsPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_contacts_page(): ContactsPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new ContactsPage(
        new ContactService(new ContactRepository($db), $audit),
        new OrganizationService(new OrganizationRepository($db), $audit, new WpSession($permissions)),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Contacts', 'vendre-crm'), __('Contacts', 'vendre-crm'), 'vendre_read', ContactsPage::SLUG, 'vendre_crm_render_contacts');
}, 12);

function vendre_crm_render_contacts(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'paged' => absint(vendre_crm_request_string($_GET, 'paged')),
        's' => vendre_crm_request_string($_GET, 's'),
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
    ];
    try {
        // ContactsPage escapes every value it prints (Html::e).
        echo vendre_crm_contacts_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Contacts', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . ContactsPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (array_merge(['op', 'id', AdminGuard::NONCE_FIELD], array_keys(ContactsPage::FIELDS)) as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_contacts_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => ContactsPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_duplicates_page(): DuplicatesPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $detection = new DuplicateDetectionService(new OrganizationRepository($db), new ContactRepository($db), new DuplicateMatchRepository($db));
    return new DuplicatesPage(
        new DuplicateMergeService($db, new AuditLogRepository($db), $detection),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Duplicates', 'vendre-crm'), __('Duplicates', 'vendre-crm'), 'vendre_read', DuplicatesPage::SLUG, 'vendre_crm_render_duplicates');
}, 16);

function vendre_crm_render_duplicates(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'type' => sanitize_key(vendre_crm_request_string($_GET, 'type')),
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
    ];
    try {
        // DuplicatesPage escapes every value it prints (Html::e).
        echo vendre_crm_duplicates_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Duplicates', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . DuplicatesPage::POST_ACTION, static function (): void {
    // A merge deletes a record, so it needs the owner/admin capability on top of the nonce.
    if (!current_user_can('vendre_manage_workspaces')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (['op', 'type', 'survivor_id', 'merged_id', AdminGuard::NONCE_FIELD] as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_duplicates_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => DuplicatesPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_leads_page(): LeadsPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new LeadsPage(
        new LeadService(new LeadRepository($db), new DealRepository($db), $audit, $db),
        new OrganizationService(new OrganizationRepository($db), $audit, new WpSession($permissions)),
        new ContactService(new ContactRepository($db), $audit),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Leads', 'vendre-crm'), __('Leads', 'vendre-crm'), 'vendre_read', LeadsPage::SLUG, 'vendre_crm_render_leads');
}, 13);

function vendre_crm_render_leads(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'paged' => absint(vendre_crm_request_string($_GET, 'paged')),
        's' => vendre_crm_request_string($_GET, 's'),
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
    ];
    try {
        // LeadsPage escapes every value it prints (Html::e).
        echo vendre_crm_leads_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Leads', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . LeadsPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (array_merge(['op', 'id', AdminGuard::NONCE_FIELD], array_keys(LeadsPage::FIELDS)) as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_leads_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => LeadsPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_deals_page(): DealsPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new DealsPage(
        new DealService(new DealRepository($db), $audit),
        new PipelineStageRepository($db),
        new OrganizationService(new OrganizationRepository($db), $audit, new WpSession($permissions)),
        new ContactService(new ContactRepository($db), $audit),
        new LeadService(new LeadRepository($db), new DealRepository($db), $audit, $db),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Deals', 'vendre-crm'), __('Deals', 'vendre-crm'), 'vendre_read', DealsPage::SLUG, 'vendre_crm_render_deals');
}, 14);

function vendre_crm_render_deals(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'paged' => absint(vendre_crm_request_string($_GET, 'paged')),
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
    ];
    try {
        // DealsPage escapes every value it prints (Html::e).
        echo vendre_crm_deals_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Deals', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . DealsPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (array_merge(['op', 'id', AdminGuard::NONCE_FIELD], array_keys(DealsPage::FIELDS)) as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_deals_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => DealsPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_pipeline_page(): PipelinePage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new PipelinePage(
        new DealService(new DealRepository($db), $audit),
        new PipelineStageService(new PipelineStageRepository($db), $audit),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Pipeline', 'vendre-crm'), __('Pipeline', 'vendre-crm'), 'vendre_read', PipelinePage::SLUG, 'vendre_crm_render_pipeline');
}, 15);

function vendre_crm_render_pipeline(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = ['vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice'))];
    try {
        // PipelinePage escapes every value it prints (Html::e).
        echo vendre_crm_pipeline_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Pipeline', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . PipelinePage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (['op', 'deal_id', 'stage_id', 'name', 'color', 'direction', 'is_closed_won', 'is_closed_lost', AdminGuard::NONCE_FIELD] as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_pipeline_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => PipelinePage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_activities_page(): ActivitiesPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new ActivitiesPage(
        new ActivityService(new ActivityRepository($db), $audit),
        new OrganizationService(new OrganizationRepository($db), $audit, new WpSession($permissions)),
        new ContactService(new ContactRepository($db), $audit),
        new LeadService(new LeadRepository($db), new DealRepository($db), $audit, $db),
        new DealService(new DealRepository($db), $audit),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Activities', 'vendre-crm'), __('Activities', 'vendre-crm'), 'vendre_read', ActivitiesPage::SLUG, 'vendre_crm_render_activities');
}, 16);

function vendre_crm_render_activities(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
        'paged' => (string) absint(vendre_crm_request_string($_GET, 'paged')),
    ];
    try {
        // ActivitiesPage escapes every value it prints (Html::e).
        echo vendre_crm_activities_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Activities', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . ActivitiesPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (array_merge(['op', 'id', AdminGuard::NONCE_FIELD], array_keys(ActivitiesPage::FIELDS)) as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_activities_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => ActivitiesPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_research_page(): ResearchPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    $audit = new AuditLogRepository($db);
    return new ResearchPage(
        new ResearchService(new ResearchRecordRepository($db), $audit),
        new OrganizationService(new OrganizationRepository($db), $audit, new WpSession($permissions)),
        new ContactService(new ContactRepository($db), $audit),
        new LeadService(new LeadRepository($db), new DealRepository($db), $audit, $db),
        new DealService(new DealRepository($db), $audit),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, true, false),
        admin_url('admin-post.php'),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Research', 'vendre-crm'), __('Research', 'vendre-crm'), 'vendre_read', ResearchPage::SLUG, 'vendre_crm_render_research');
}, 17);

function vendre_crm_render_research(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'vendre_notice' => sanitize_key(vendre_crm_request_string($_GET, 'vendre_notice')),
        'paged' => (string) absint(vendre_crm_request_string($_GET, 'paged')),
    ];
    try {
        // ResearchPage escapes every value it prints (Html::e).
        echo vendre_crm_research_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Research', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}

add_action('admin_post_' . ResearchPage::POST_ACTION, static function (): void {
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $post = [];
    foreach (array_merge(['op', 'id', AdminGuard::NONCE_FIELD], array_keys(ResearchPage::FIELDS)) as $key) {
        $post[$key] = vendre_crm_request_string($_POST, $key);
    }
    $ip = vendre_crm_request_string($_SERVER, 'REMOTE_ADDR');
    try {
        $notice = vendre_crm_research_page()->handle($user, $workspaceId, $post, $ip !== '' ? $ip : null);
    } catch (AccessDeniedException $e) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg(['page' => ResearchPage::SLUG, 'vendre_notice' => $notice], admin_url('admin.php')));
    exit;
});

function vendre_crm_search_page(): \Vendre\Crm\Presentation\Admin\SearchPage
{
    $db = vendre_crm_db();
    $permissions = new WpPermissionRepository($db);
    $guard = new AdminGuard($permissions, static fn (string $nonce, string $action): bool => wp_verify_nonce($nonce, $action) !== false);
    return new \Vendre\Crm\Presentation\Admin\SearchPage(
        new \Vendre\Crm\Application\Services\CrmSearchService($db),
        $guard,
        static fn (string $action): string => wp_nonce_field($action, AdminGuard::NONCE_FIELD, false, false),
        static fn (string $action): string => wp_create_nonce($action),
    );
}

add_action('admin_menu', static function (): void {
    add_submenu_page('vendre-crm', __('Search', 'vendre-crm'), __('Search', 'vendre-crm'), 'vendre_read', \Vendre\Crm\Presentation\Admin\SearchPage::SLUG, 'vendre_crm_render_search');
}, 18);

function vendre_crm_render_search(): void
{
    if (!current_user_can('vendre_read')) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth = new WpAuthRepository(vendre_crm_db());
    $user = $auth->current();
    if ($user === null) {
        wp_die(esc_html__('Not allowed.', 'vendre-crm'), '', ['response' => 403]);
    }
    $auth->syncMirror($user);
    // The workspace comes from the session only, never from the request.
    $workspaceId = (new WpSession(new WpPermissionRepository(vendre_crm_db())))->workspaceId();
    $query = [
        'q' => vendre_crm_request_string($_GET, 'q'),
        'type' => sanitize_key(vendre_crm_request_string($_GET, 'type')),
        'paged' => (string) absint(vendre_crm_request_string($_GET, 'paged')),
        AdminGuard::NONCE_FIELD => vendre_crm_request_string($_GET, AdminGuard::NONCE_FIELD),
    ];
    try {
        // SearchPage escapes every value it prints (Html::e). Search is read only: no admin-post handler.
        echo vendre_crm_search_page()->render($user, $workspaceId, $query); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } catch (AccessDeniedException $e) {
        echo '<div class="wrap"><h1>' . esc_html__('Search', 'vendre-crm') . '</h1><p>'
            . esc_html__('Choose a workspace you belong to on the VENDRE CRM page first.', 'vendre-crm')
            . '</p></div>';
    }
}
