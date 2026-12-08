<?php
/**
 * Audience du site : reçoit les vues envoyées par /stats.js (sans cookie, sans IP stockée).
 * Répond toujours 204, même en cas d'erreur : le compteur ne doit jamais gêner le site.
 */
declare(strict_types=1);

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $brut = file_get_contents('php://input', false, null, 0, 2048) ?: '';
        $q = json_decode($brut, true);
        if (is_array($q)) {
            require __DIR__ . '/lib/stats.php';
            stats_enregistrer($q);
        }
    }
} catch (Throwable $e) {
    error_log('[stats] ' . $e->getMessage());
}
http_response_code(204);
header('Cache-Control: no-store');
