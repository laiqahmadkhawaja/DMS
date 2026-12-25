<?php
/**
 * DMS - Distribution Management System
 * Global HTML Head & Header Layout
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

$pageTitle = $pageTitle ?? APP_NAME;
$activeMenu = get_active_menu();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — <?= e(CLIENT_NAME) ?></title>
    
    <!-- Local Offline Bootstrap 5 & Bootstrap Icons (No CDNs) -->
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/bootstrap/bootstrap.min.css">
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/icons/bootstrap-icons.css">
    
    <!-- Custom DMS Desktop Light/Navy Styling -->
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/css/app.css?v=<?= filemtime(BASE_PATH . '/assets/css/app.css') ?>">
    
    <script>
        window.DMS_APP_URL = "<?= APP_URL ?>";
        window.DMS_PHARMA_MODE = <?= (function_exists('is_pharma_feature_enabled') && is_pharma_feature_enabled()) ? 'true' : 'false' ?>;
        // Immediate zero-flicker sidebar collapse state (desktop only)
        if (window.innerWidth >= 768 && localStorage.getItem('dms_sidebar_collapsed') === 'true') {
            document.documentElement.classList.add('dms-sidebar-collapsed');
        }

        // Universal Multi-Token Smart Search Matcher
        // Matches tokens in ANY order, ignoring punctuation, parentheses, brackets,
        // and normalizing unit spacing (e.g. '9mm' <-> '9 mm', '2kg' <-> '2 kg').
        window.dmsMatchSearchTokens = function (targetText, query) {
            if (!query) return true;
            if (!targetText) return false;

            const rawTarget = String(targetText).toLowerCase();
            const cleanTarget = rawTarget.replace(/[\(\)\[\]\{\}\-_,\.\/\\*#]/g, ' ').replace(/\s+/g, ' ');

            const tokens = String(query).toLowerCase().trim().split(/\s+/).filter(Boolean);
            if (tokens.length === 0) return true;

            return tokens.every(token => {
                const cleanToken = token.replace(/[\(\)\[\]\{\}\-_,\.\/\\*#]/g, '').trim();

                // 1. Direct match in raw target
                if (rawTarget.includes(token)) return true;

                // 2. Cleaned match without punctuation
                if (cleanToken && cleanTarget.includes(cleanToken)) return true;

                // 3. Unit spacing normalization: e.g. "9mm" -> "9 mm"
                const unitMatch = cleanToken.match(/^(\d+)(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/);
                if (unitMatch) {
                    const spaced = unitMatch[1] + ' ' + unitMatch[2];
                    if (rawTarget.includes(spaced) || cleanTarget.includes(spaced)) return true;
                }

                // 4. Reverse unit spacing: e.g. "9 mm" -> "9mm"
                const reverseUnitMatch = token.match(/^(\d+)\s+(mm|kg|gm|g|l|ml|ctn|pcs|pack|s)$/);
                if (reverseUnitMatch) {
                    const joined = reverseUnitMatch[1] + reverseUnitMatch[2];
                    if (rawTarget.includes(joined) || cleanTarget.includes(joined)) return true;
                }

                return false;
            });
        };
    </script>
</head>
<body>
<div class="dms-wrapper">
