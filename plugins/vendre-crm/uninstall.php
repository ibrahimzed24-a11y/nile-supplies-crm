<?php

declare(strict_types=1);

// Uninstall keeps all VENDRE data (tables, roles, options). Removing data is a
// separate, explicit admin decision and is not done automatically.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
