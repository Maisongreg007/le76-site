<?php
/**
 * Notes de frais du 76 (appli /notes-de-frais/) : notes remplaçant une facture égarée.
 *
 * Mêmes comptes et même session que le portail et l'appli des réservations.
 * Toute l'équipe peut créer et modifier une note ; seuls les responsables peuvent en supprimer.
 * Les données vivent dans le dossier de données des réservations (hors de public_html).
 */
declare(strict_types=1);

require __DIR__ . '/lib/base.php';
define('COOKIE', defined('DEMO') ? 'le76_equipe_demo' : 'le76_equipe');
require __DIR__ . '/lib/carte.php'; // ca_utilisateur() : session de l'équipe

function nf_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $d = dossier_donnees() . '/notes-de-frais';
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    $pdo = new PDO('sqlite:' . $d . '/notes.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 8000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS notes (
        id TEXT PRIMARY KEY, annee INTEGER NOT NULL, num INTEGER NOT NULL, data TEXT NOT NULL,
        auteur TEXT NOT NULL DEFAULT '', cree TEXT NOT NULL, maj TEXT NOT NULL)");
    return $pdo;
}

function nf_liste(): array
{
    $o = [];
    foreach (nf_db()->query('SELECT id, data, auteur, maj FROM notes ORDER BY maj DESC') as $l) {
        $n = json_decode($l['data'], true);
        if (is_array($n)) {
            $o[] = ['id' => $l['id'], 'auteur' => $l['auteur'], 'maj' => $l['maj']] + $n;
        }
    }
    return $o;
}

/** Ne garde que les champs attendus, avec des longueurs raisonnables. */
function nf_nettoyer(array $n): array
{
    $lignes = [];
    foreach (array_slice(is_array($n['lines'] ?? null) ? $n['lines'] : [], 0, 30) as $l) {
        if (!is_array($l)) {
            continue;
        }
        $lignes[] = [
            'd' => nettoyer_texte($l['d'] ?? '', 200),
            'q' => nettoyer_texte($l['q'] ?? '', 12),
            'p' => nettoyer_texte($l['p'] ?? '', 14),
            't' => in_array((string) ($l['t'] ?? '10'), ['5.5', '10', '20'], true) ? (string) $l['t'] : '10',
        ];
    }
    return [
        'client' => nettoyer_texte($n['client'] ?? '', 120),
        'societe' => nettoyer_texte($n['societe'] ?? '', 120),
        'type' => ($n['type'] ?? '') === 'facture' ? 'facture' : 'ndf',
        'adresse' => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) ($n['adresse'] ?? '')) ?? ''), 0, 300),
        'reglement' => nettoyer_texte($n['reglement'] ?? '', 60),
        'motif' => nettoyer_texte($n['motif'] ?? '', 200),
        'dnote' => date_valide($n['dnote'] ?? '') ? $n['dnote'] : date('Y-m-d'),
        'drepas' => date_valide($n['drepas'] ?? '') ? $n['drepas'] : date('Y-m-d'),
        'couverts' => nettoyer_texte($n['couverts'] ?? '', 6),
        'mode' => ($n['mode'] ?? '') === 'ht' ? 'ht' : 'ttc',
        'lines' => $lignes,
        'total' => round((float) ($n['total'] ?? 0), 2),
    ];
}

try {
    $moi = ca_utilisateur() ?? erreur('Connecte-toi pour continuer.', 401);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        erreur('Méthode non autorisée.', 405);
    }
    $q = lire_requete();
    $action = (string) ($q['action'] ?? '');
    $admin = (bool) $moi['admin'];

    switch ($action) {
        case 'charger':
            repondre(['ok' => true, 'moi' => ['nom' => $moi['nom'], 'admin' => $admin], 'notes' => nf_liste()]);
        case 'enregistrer':
            $n = nf_nettoyer(is_array($q['note'] ?? null) ? $q['note'] : []);
            $id = (string) ($q['id'] ?? '');
            $pdo = nf_db();
            $now = date('Y-m-d H:i:s');
            $pdo->exec('BEGIN IMMEDIATE');
            if ($id !== '' && preg_match('/^(NF|FA)-\d{4}-\d{3,}$/', $id)) {
                $st = $pdo->prepare('UPDATE notes SET data = ?, maj = ? WHERE id = ?');
                $st->execute([json_encode($n, JSON_UNESCAPED_UNICODE), $now, $id]);
                if (!$st->rowCount()) {
                    $pdo->exec('ROLLBACK');
                    erreur('Note introuvable.', 404);
                }
            } else {
                $annee = (int) date('Y');
                $pref = $n['type'] === 'facture' ? 'FA' : 'NF';
                $st = $pdo->prepare('SELECT IFNULL(MAX(num), 0) + 1 FROM notes WHERE annee = ? AND id LIKE ?');
                $st->execute([$annee, $pref . '-%']);
                $num = (int) $st->fetchColumn();
                $id = sprintf('%s-%d-%03d', $pref, $annee, $num);
                $pdo->prepare('INSERT INTO notes (id, annee, num, data, auteur, cree, maj) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$id, $annee, $num, json_encode($n, JSON_UNESCAPED_UNICODE), (string) $moi['nom'], $now, $now]);
            }
            $pdo->exec('COMMIT');
            repondre(['ok' => true, 'id' => $id, 'notes' => nf_liste()]);
        case 'supprimer':
            $admin || erreur('Seul un responsable peut supprimer une note.', 403);
            nf_db()->prepare('DELETE FROM notes WHERE id = ?')->execute([(string) ($q['id'] ?? '')]);
            repondre(['ok' => true, 'notes' => nf_liste()]);
    }
    erreur('Action inconnue.');
} catch (Throwable $e) {
    error_log('[notes-de-frais] ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    erreur('Problème technique : ' . $e->getMessage(), 500);
}
