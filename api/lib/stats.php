<?php
/**
 * Audience du site le76.fr : petit compteur maison, sans cookie.
 *
 * - Les pages publiques chargent /stats.js, qui envoie une « vue » à api/stats.php.
 * - Aucune adresse IP n'est enregistrée : un visiteur est reconnu le temps d'une
 *   journée par une empreinte (IP + navigateur + sel du jour). Le sel est effacé
 *   le lendemain : impossible ensuite de retrouver qui que ce soit.
 * - Les robots et les visites de l'équipe (connectée au portail) ne sont pas comptés.
 * - Base séparée : stats.sqlite, dans le dossier des données (hors public_html).
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';

function stats_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . dossier_donnees() . '/stats.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS vues (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        jour TEXT NOT NULL,
        heure INTEGER NOT NULL,
        page TEXT NOT NULL,
        source TEXT NOT NULL,
        appareil TEXT NOT NULL,
        langue TEXT NOT NULL,
        visiteur TEXT NOT NULL
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS vues_jour ON vues (jour)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sel (jour TEXT PRIMARY KEY, valeur TEXT NOT NULL)');
    return $pdo;
}

/** Sel du jour (les sels des jours passés sont effacés). */
function stats_sel(string $jour): string
{
    $pdo = stats_db();
    $st = $pdo->prepare('SELECT valeur FROM sel WHERE jour = ?');
    $st->execute([$jour]);
    $v = $st->fetchColumn();
    if ($v) {
        return (string) $v;
    }
    $v = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT OR IGNORE INTO sel (jour, valeur) VALUES (?, ?)')->execute([$jour, $v]);
    $pdo->prepare('DELETE FROM sel WHERE jour < ?')->execute([$jour]);
    $st->execute([$jour]);
    return (string) $st->fetchColumn();
}

function stats_est_robot(string $ua): bool
{
    if ($ua === '' || strlen($ua) < 20) {
        return true;
    }
    return (bool) preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|meta-externalagent|headless|lighthouse|pagespeed|gtmetrix|pingdom|uptime|monitor|curl|wget|python|java\/|go-http|axios|node-fetch|scrapy|httpclient|phantom|bytespider|petalbot|ahrefs|semrush|mj12|dotbot|gptbot|claude|perplexity|ccbot|amazonbot|applebot/i', $ua);
}

/** D'où vient le visiteur : google, facebook, instagram, autre site… ou « direct ». */
function stats_source(string $ref, string $utm, string $ua): string
{
    $utm = strtolower(trim($utm));
    if ($utm !== '') {
        foreach (['google', 'facebook', 'instagram', 'metricool', 'mail', 'qr'] as $c) {
            if (str_contains($utm, $c)) {
                return $c === 'mail' ? 'e-mail' : $c;
            }
        }
        return substr(preg_replace('/[^a-z0-9._-]/', '', $utm), 0, 40) ?: 'direct';
    }
    $hote = strtolower((string) parse_url($ref, PHP_URL_HOST));
    $hote = preg_replace('/^(www|m|l|lm|web)\./', '', $hote);
    if ($hote === '' || str_ends_with($hote, 'le76.fr')) {
        // Navigateurs intégrés de Facebook / Instagram : pas de référent, mais reconnaissables
        if (str_contains($ua, 'Instagram')) {
            return 'instagram';
        }
        if (preg_match('/FBAN|FBAV|FB_IAB/', $ua)) {
            return 'facebook';
        }
        return 'direct';
    }
    $familles = [
        'google' => '/(^|\.)google\.|googleusercontent|android-app:\/\/com\.google/',
        'facebook' => '/facebook\.com|fb\.me|fb\.com/',
        'instagram' => '/instagram\.com/',
        'bing' => '/bing\.com/',
        'tripadvisor' => '/tripadvisor\./',
        'e-mail' => '/mail\.|outlook\.|gmx\.|orange\.fr|free\.fr|laposte\.net/',
    ];
    foreach ($familles as $nom => $motif) {
        if (preg_match($motif, $hote) || preg_match($motif, $ref)) {
            return $nom;
        }
    }
    return substr($hote, 0, 60);
}

function stats_page(string $p): string
{
    $p = (string) parse_url($p, PHP_URL_PATH);
    $p = preg_replace('#/index\.html$#', '/', $p);
    $p = preg_replace('#[^a-zA-Z0-9/._-]#', '', $p);
    return substr($p !== '' ? $p : '/', 0, 80);
}

/** Enregistre une vue (appelé par api/stats.php). */
function stats_enregistrer(array $q): void
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (stats_est_robot($ua) || !empty($_COOKIE['le76_equipe'])) {
        return;
    }
    $jour = date('Y-m-d');
    $ip = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $ip = trim(explode(',', $ip)[0]);
    $visiteur = substr(hash('sha256', stats_sel($jour) . '|' . $ip . '|' . $ua), 0, 16);

    $page = stats_page((string) ($q['p'] ?? '/'));
    $source = stats_source((string) ($q['r'] ?? ''), (string) ($q['u'] ?? ''), $ua);
    $l = (int) ($q['w'] ?? 0);
    $appareil = preg_match('/iPad|Tablet/i', $ua) || ($l >= 600 && $l < 1024 && preg_match('/Mobi|Android/i', $ua)) ? 'tablette'
        : (preg_match('/Mobi|iPhone|Android/i', $ua) ? 'téléphone' : 'ordinateur');
    $langue = str_starts_with($page, '/de') || ($q['l'] ?? '') === 'de' ? 'de' : 'fr';

    $pdo = stats_db();
    // Pas deux fois la même page pour le même visiteur dans la même heure (rechargements, retours arrière)
    $h = (int) date('G');
    $st = $pdo->prepare('SELECT 1 FROM vues WHERE jour = ? AND visiteur = ? AND page = ? AND heure = ? LIMIT 1');
    $st->execute([$jour, $visiteur, $page, $h]);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->prepare('INSERT INTO vues (jour, heure, page, source, appareil, langue, visiteur) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$jour, $h, $page, $source, $appareil, $langue, $visiteur]);
}

/** Petit résumé pour la carte du portail : aujourd'hui et 7 derniers jours. */
function stats_portail(): ?array
{
    try {
        if (!is_file(dossier_donnees() . '/stats.sqlite')) {
            return ['aujourdhui' => 0, 'semaine' => 0, 'vues_semaine' => 0, 'depuis' => null];
        }
        $pdo = stats_db();
        $auj = date('Y-m-d');
        $d7 = date('Y-m-d', strtotime('-6 days'));
        $st = $pdo->prepare('SELECT COUNT(DISTINCT visiteur) FROM vues WHERE jour = ?');
        $st->execute([$auj]);
        $a = (int) $st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(DISTINCT jour || visiteur) AS v, COUNT(*) AS p FROM vues WHERE jour >= ?');
        $st->execute([$d7]);
        $s = $st->fetch();
        return ['aujourdhui' => $a, 'semaine' => (int) $s['v'], 'vues_semaine' => (int) $s['p'],
            'depuis' => $pdo->query('SELECT MIN(jour) FROM vues')->fetchColumn() ?: null];
    } catch (Throwable $e) {
        error_log('[stats] portail : ' . $e->getMessage());
        return null;
    }
}

/** Détail sur une période (en jours, 0 = depuis le début). */
function stats_detail(int $jours): array
{
    $pdo = stats_db();
    $depuis = $pdo->query('SELECT MIN(jour) FROM vues')->fetchColumn() ?: date('Y-m-d');
    $debut = $jours > 0 ? max($depuis, date('Y-m-d', strtotime('-' . ($jours - 1) . ' days'))) : $depuis;
    $q = function (string $sql) use ($pdo, $debut) {
        $st = $pdo->prepare($sql);
        $st->execute([$debut]);
        return $st->fetchAll();
    };
    $tot = $q('SELECT COUNT(DISTINCT jour || visiteur) AS visiteurs, COUNT(*) AS vues FROM vues WHERE jour >= ?')[0];
    $par = [];
    foreach ($q('SELECT jour, COUNT(DISTINCT visiteur) AS v, COUNT(*) AS p FROM vues WHERE jour >= ? GROUP BY jour') as $l) {
        $par[$l['jour']] = ['v' => (int) $l['v'], 'p' => (int) $l['p']];
    }
    $serie = [];
    for ($t = strtotime($debut); $t <= strtotime(date('Y-m-d')); $t += 86400) {
        $j = date('Y-m-d', $t);
        $serie[] = ['jour' => $j, 'visiteurs' => $par[$j]['v'] ?? 0, 'vues' => $par[$j]['p'] ?? 0];
    }
    $liste = fn (string $col, int $n) => array_map(fn ($l) => ['nom' => $l['k'], 'n' => (int) $l['n']],
        $q("SELECT $col AS k, COUNT(DISTINCT jour || visiteur) AS n FROM vues WHERE jour >= ? GROUP BY k ORDER BY n DESC LIMIT $n"));
    return [
        'debut' => $debut,
        'depuis' => $depuis,
        'visiteurs' => (int) $tot['visiteurs'],
        'vues' => (int) $tot['vues'],
        'serie' => $serie,
        'sources' => $liste('source', 8),
        'pages' => array_map(fn ($l) => ['nom' => $l['k'], 'n' => (int) $l['n']],
            $q('SELECT page AS k, COUNT(*) AS n FROM vues WHERE jour >= ? GROUP BY k ORDER BY n DESC LIMIT 10')),
        'appareils' => $liste('appareil', 3),
        'langues' => $liste('langue', 2),
    ];
}
