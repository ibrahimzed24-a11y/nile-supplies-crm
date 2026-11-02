<?php

declare(strict_types=1);

use Vendre\Crm\Domain\Entities\User;

/** @var User|null $user */
/** @var string|null $workspace_id */
/** @var string $app_name */
/** @var string $flash */
/** @var string $csrf_token */
/** @var string $csrf_token_name */

$base = (isset($_SERVER['SCRIPT_NAME']) ? dirname($_SERVER['SCRIPT_NAME']) : '');
if ($base === '/' || $base === '\\') {
    $base = '';
}
$assets = $base . '/assets';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($app_name, ENT_QUOTES) ?></title>
    <link rel="stylesheet" href="<?= $assets ?>/css/app.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
</head>
<body class="vendre-app">
    <!-- CSRF token (meta) for AJAX -->
    <meta name="csrf-token" content="<?= htmlspecialchars($csrf_token, ENT_QUOTES) ?>">
    <meta name="csrf-token-name" content="<?= htmlspecialchars($csrf_token_name, ENT_QUOTES) ?>">
    <meta name="workspace-id" content="<?= htmlspecialchars((string) $workspace_id, ENT_QUOTES) ?>">
    <meta name="base-url" content="<?= htmlspecialchars($base, ENT_QUOTES) ?>">

    <aside class="vendre-sidebar">
        <div class="vendre-brand">
            <span class="vendre-brand-mark">V</span>
            <span class="vendre-brand-name"><?= htmlspecialchars($app_name, ENT_QUOTES) ?></span>
        </div>

        <?php if ($workspace_id !== null): ?>
        <div class="vendre-workspace-switch">
            <span class="vendre-label">Workspace</span>
            <select id="vendre-workspace-select" class="vendre-select">
                <option value=""><?= htmlspecialchars($workspace_id, ENT_QUOTES) ?> (switch)</option>
            </select>
        </div>
        <?php endif; ?>

        <nav class="vendre-nav">
            <a href="<?= $base ?>/" class="vendre-nav-item<?= basename($_SERVER['REQUEST_URI'] ?? '/') === '/' ? ' vendre-active' : '' ?>">Dashboard</a>
            <a href="<?= $base ?>/organizations" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/organizations') ? ' vendre-active' : '' ?>">Organizations</a>
            <a href="<?= $base ?>/contacts" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/contacts') ? ' vendre-active' : '' ?>">Contacts</a>
            <a href="<?= $base ?>/leads" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/leads') ? ' vendre-active' : '' ?>">Leads</a>
            <a href="<?= $base ?>/deals" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/deals') ? ' vendre-active' : '' ?>">Deals</a>
            <a href="<?= $base ?>/pipeline/kanban" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/pipeline') ? ' vendre-active' : '' ?>">Pipeline</a>
            <a href="<?= $base ?>/activities" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/activities') ? ' vendre-active' : '' ?>">Activities</a>
            <a href="<?= $base ?>/tasks" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/tasks') ? ' vendre-active' : '' ?>">Tasks</a>
            <a href="<?= $base ?>/research" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/research') ? ' vendre-active' : '' ?>">Research</a>
            <a href="<?= $base ?>/duplicates" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/duplicates') ? ' vendre-active' : '' ?>">Duplicates</a>
            <a href="<?= $base ?>/search" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/search') ? ' vendre-active' : '' ?>">Search</a>
            <a href="<?= $base ?>/csv/import" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/csv') ? ' vendre-active' : '' ?>">CSV Import</a>
            <a href="<?= $base ?>/reports" class="vendre-nav-item<?= str_contains($_SERVER['REQUEST_URI'] ?? '', '/reports') ? ' vendre-active' : '' ?>">Reports</a>
        </nav>

        <div class="vendre-spacer"></div>

        <a href="<?= $base ?>/workspaces" class="vendre-nav-item">Workspaces</a>
        <a href="<?= $base ?>/logout" class="vendre-nav-item vendre-danger">Sign out</a>
    </aside>

    <div class="vendre-main">
        <header class="vendre-header">
            <button class="vendre-menu-toggle" aria-label="Toggle menu">☰</button>
            <h1 class="vendre-page-title"><?= isset($page_title) ? htmlspecialchars($page_title, ENT_QUOTES) : $app_name ?></h1>
            <div class="vendre-header-actions">
                <span class="vendre-user">
                    <?= $user !== null ? htmlspecialchars($user->name, ENT_QUOTES) : 'Guest' ?>
                </span>
            </div>
        </header>

        <?php if ($flash !== ''): ?>
        <div class="vendre-flash vendre-flash-info"><?= htmlspecialchars($flash, ENT_QUOTES) ?></div>
        <?php endif; ?>

        <main class="vendre-content">
            <?php require __DIR__ . '/' . $__content_view . '.php'; ?>
        </main>
    </div>

    <script src="<?= $assets ?>/js/app.js"></script>
</body>
</html>
