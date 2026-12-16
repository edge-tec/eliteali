<?php

/**
 * Theme resolution and loading system.
 * Priority: user-specific > role-based > global > default
 */

function getAvailableThemes(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = [];
    $dir   = __DIR__ . '/../assets/themes/';
    foreach (glob($dir . '*/theme.json') ?: [] as $jsonFile) {
        $data = json_decode(file_get_contents($jsonFile), true);
        if ($data && !empty($data['id'])) {
            $cache[$data['id']] = $data;
        }
    }
    // Ensure default first
    uksort($cache, fn($a, $b) => $a === 'default' ? -1 : ($b === 'default' ? 1 : strcmp($a, $b)));
    return $cache;
}

function isValidTheme(string $theme): bool {
    return file_exists(__DIR__ . '/../assets/themes/' . $theme . '/theme.css');
}

function resolveTheme(?array $user = null): string {
    static $cache = [];
    $uid = $user['id'] ?? 0;
    if (isset($cache[$uid])) return $cache[$uid];

    $allowUserTheme = setting('allow_user_theme', '1') === '1';

    // 1. Per-user theme override set by admin
    if ($user && !empty($user['theme_override'])) {
        $t = $user['theme_override'];
        if (isValidTheme($t)) { $cache[$uid] = $t; return $t; }
    }

    // 2. User's own theme preference (if allowed)
    if ($user && !empty($user['theme']) && $allowUserTheme) {
        $t = $user['theme'];
        if (isValidTheme($t)) { $cache[$uid] = $t; return $t; }
    }

    // 3. Role-based theme
    if ($user && !empty($user['role'])) {
        $roleTheme = setting('role_theme_' . $user['role'], '');
        if ($roleTheme && isValidTheme($roleTheme)) { $cache[$uid] = $roleTheme; return $roleTheme; }
    }

    // 4. Global theme
    $global = setting('global_theme', 'default');
    $t = (isValidTheme($global) ? $global : 'default');
    $cache[$uid] = $t;
    return $t;
}

function getThemeCssUrl(string $theme): string {
    return '/assets/themes/' . rawurlencode($theme) . '/theme.css';
}

function getThemeMeta(string $theme): array {
    $file = __DIR__ . '/../assets/themes/' . $theme . '/theme.json';
    if (!file_exists($file)) return ['id' => $theme, 'name' => ucfirst($theme), 'accent_color' => '#7c3aed'];
    return json_decode(file_get_contents($file), true) ?: ['id' => $theme, 'name' => ucfirst($theme)];
}
