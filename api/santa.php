<?php
/**
 * Secret Santa (le76.fr/santa).
 *
 * Organisateur : compte responsable du portail (même session). Chaque responsable ne voit que ses échanges.
 * Participants : un lien personnel /santa/#jeton, sans compte.
 * Le résultat du tirage n'est jamais renvoyé à l'organisateur : seul le lien de chacun le révèle, après ouverture.
 * Les données vivent dans le dossier de données des réservations (hors de public_html), fichier santa.sqlite.
 */
declare(strict_types=1);

require __DIR__ . '/lib/base.php';

const SANTA_THEMES = ['Libre', 'Fait maison', 'Le plus drôle', 'Local', 'Tout rouge'];
const SANTA_QUIZ = ['gout' => ['Sucré', 'Salé'], 'boisson' => ['Café', 'Thé'], 'style' => ['Utile', 'Drôle']];
const SANTA_MAX_IDEES = 12;

function santa_db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $pdo = new PDO('sqlite:' . dossier_donnees() . '/santa.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 8000');
    $pdo->exec('CREATE TABLE IF NOT EXISTS echanges (id TEXT PRIMARY KEY, proprio INTEGER NOT NULL, doc TEXT NOT NULL, cree_le TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS liens (jeton TEXT PRIMARY KEY, echange TEXT NOT NULL, personne TEXT NOT NULL)');
    return $pdo;
}

function santa_utilisateur(): ?array
{
    $j = (string) ($_COOKIE['le76_equipe'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $j)) {
        return null;
    }
    $st = db()->prepare('SELECT u.* FROM sessions s JOIN utilisateurs u ON u.id = s.utilisateur_id WHERE s.jeton = ? AND s.expire > ? AND u.actif = 1');
    $st->execute([hash('sha256', $j), time()]);
    return $st->fetch() ?: null;
}

function santa_montant($v): float
{
    $n = (float) str_replace([' ', "\u{a0}", ','], ['', '', '.'], is_scalar($v) ? (string) $v : '');
    return $n > 0 ? round(min($n, 100000), 2) : 0.0;
}

function santa_ecrire(string $id, array $g): void
{
    santa_db()->prepare('UPDATE echanges SET doc = ? WHERE id = ?')->execute([json_encode($g, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $id]);
}

function santa_index(array $g, string $pid): int
{
    foreach ($g['people'] as $i => $p) {
        if ($p['id'] === $pid) {
            return $i;
        }
    }
    erreur('Personne introuvable.', 404);
}

function santa_rempli(array $p): bool
{
    return $p['wishes'] || $p['avoid'] !== '' || $p['quiz'];
}

function santa_liste(array $g): bool
{
    return $g['mode'] === 'beau' || $g['list'];
}

/** Ce que l'organisateur a le droit de voir : jamais le tirage ni les envies. */
function santa_vue_organisateur(array $g): array
{
    return ['id' => $g['id'], 'name' => $g['name'], 'mode' => $g['mode'], 'min' => $g['min'], 'max' => $g['max'], 'date' => $g['date'],
        'theme' => $g['theme'], 'list' => $g['list'], 'no' => $g['no'], 'tire' => $g['draw'] !== null, 'editions' => count($g['past']),
        'people' => array_map(fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'seen' => $p['seen'], 'rempli' => santa_rempli($p), 'jeton' => $p['jeton']], $g['people'])];
}

function santa_vue_participant(array $g, string $pid): array
{
    $p = $g['people'][santa_index($g, $pid)];
    $cible = null;
    if ($g['draw'] !== null && $p['seen']) {
        $t = $g['people'][santa_index($g, $g['draw'][$pid])];
        $cible = ['name' => $t['name'], 'quiz' => (object) $t['quiz'], 'avoid' => $t['avoid'], 'wishes' => santa_liste($g) ? $t['wishes'] : [], 'rempli' => santa_rempli($t)];
    }
    return ['ok' => true, 'tire' => $g['draw'] !== null, 'cible' => $cible, 'achete' => $cible ? array_values($g['bought'][$pid] ?? []) : [],
        'moi' => ['name' => $p['name'], 'seen' => $p['seen'], 'quiz' => (object) $p['quiz'], 'avoid' => $p['avoid'], 'wishes' => $p['wishes']],
        'echange' => ['name' => $g['name'], 'mode' => $g['mode'], 'min' => $g['min'], 'max' => $g['max'], 'date' => $g['date'], 'theme' => $g['theme'], 'liste' => santa_liste($g)]];
}

function santa_melanger(array $a): array
{
    for ($i = count($a) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
    }
    return $a;
}

/** Couplage complet au hasard ; null seulement si aucun tirage n'est possible. */
function santa_coupler(array $ids, callable $ok): ?array
{
    $choix = [];
    foreach ($ids as $i) {
        $choix[$i] = santa_melanger(array_values(array_filter($ids, fn($j) => $j !== $i && $ok($i, $j))));
    }
    $donneur = [];
    $placer = function (string $i, array &$vus) use (&$placer, &$donneur, $choix): bool {
        foreach ($choix[$i] as $j) {
            if (isset($vus[$j])) {
                continue;
            }
            $vus[$j] = true;
            if (!isset($donneur[$j]) || $placer($donneur[$j], $vus)) {
                $donneur[$j] = $i;
                return true;
            }
        }
        return false;
    };
    foreach (santa_melanger($ids) as $i) {
        $vus = [];
        if (!$placer($i, $vus)) {
            return null;
        }
    }
    return array_flip($donneur);
}

function santa_tirer(array $g): array
{
    $ids = array_column($g['people'], 'id');
    $permis = function (string $i, string $j) use ($g): bool {
        foreach ($g['no'] as [$a, $b]) {
            if (($a === $i && $b === $j) || ($a === $j && $b === $i)) {
                return false;
            }
        }
        return true;
    };
    $nouveau = function (string $i, string $j) use ($g): bool {
        foreach ($g['past'] as $e) {
            if (($e['map'][$i] ?? '') === $j) {
                return false;
            }
        }
        return true;
    };
    $m = santa_coupler($ids, fn($i, $j) => $permis($i, $j) && $nouveau($i, $j));
    return $m ? [$m, false] : [santa_coupler($ids, $permis), true];
}

function santa_enregistrer(array $d, int $uid): string
{
    $pdo = santa_db();
    $id = (string) ($d['id'] ?? '');
    $g = null;
    if ($id !== '') {
        $st = $pdo->prepare('SELECT doc FROM echanges WHERE id = ? AND proprio = ?');
        $st->execute([$id, $uid]);
        $doc = $st->fetchColumn() ?: erreur('Échange introuvable.', 404);
        $g = json_decode($doc, true);
    }
    $nom = nettoyer_texte($d['name'] ?? '', 60);
    $nom !== '' || erreur('Donne un nom à l’échange.');
    $mode = ($d['mode'] ?? '') === 'beau' ? 'beau' : 'petit';
    $max = santa_montant($d['max'] ?? '');
    $max > 0 || erreur('Indique un budget.');
    $min = $mode === 'beau' ? santa_montant($d['min'] ?? '') : 0.0;
    $min <= $max || erreur('Le minimum dépasse le maximum.');
    $date = (string) ($d['date'] ?? '');
    $date === '' || date_valide($date) || erreur('Date illisible.');

    $anciens = $g ? array_column($g['people'], null, 'id') : [];
    $gens = [];
    foreach (array_slice(is_array($d['people'] ?? null) ? $d['people'] : [], 0, 100) as $p) {
        $pid = (string) ($p['id'] ?? '');
        $n = nettoyer_texte($p['name'] ?? '', 40);
        if ($n === '' || !preg_match('/^[a-z][a-z0-9]{4,14}$/', $pid) || isset($gens[$pid])) {
            continue;
        }
        $gens[$pid] = ($anciens[$pid] ?? ['id' => $pid, 'jeton' => jeton(16), 'seen' => false, 'quiz' => [], 'avoid' => '', 'wishes' => []]);
        $gens[$pid]['name'] = $n;
    }
    count($gens) >= 3 || erreur('Ajoute au moins 3 participants.');
    $non = [];
    foreach (array_slice(is_array($d['no'] ?? null) ? $d['no'] : [], 0, 300) as $x) {
        if (is_array($x) && count($x) === 2 && isset($gens[$x[0]], $gens[$x[1]]) && $x[0] !== $x[1]) {
            $non[] = [$x[0], $x[1]];
        }
    }
    $champs = ['name' => $nom, 'mode' => $mode, 'min' => $min, 'max' => $max, 'date' => $date, 'list' => !empty($d['list']),
        'theme' => in_array($d['theme'] ?? '', SANTA_THEMES, true) ? $d['theme'] : 'Libre', 'no' => $non];
    if ($g) {
        $change = array_keys($gens) !== array_column($g['people'], 'id') || $non !== $g['no'];
        $g = array_replace($g, $champs, ['people' => array_values($gens)]);
        if ($change) {
            $g = santa_effacer_tirage($g);
        }
    } else {
        $id = jeton(8);
        $g = ['id' => $id] + $champs + ['people' => array_values($gens), 'draw' => null, 'bought' => [], 'past' => []];
        $pdo->prepare('INSERT INTO echanges (id, proprio, doc, cree_le) VALUES (?, ?, ?, ?)')->execute([$id, $uid, '{}', maintenant()]);
    }
    santa_ecrire($id, $g);
    $pdo->prepare('DELETE FROM liens WHERE echange = ?')->execute([$id]);
    $st = $pdo->prepare('INSERT INTO liens (jeton, echange, personne) VALUES (?, ?, ?)');
    foreach ($g['people'] as $p) {
        $st->execute([$p['jeton'], $id, $p['id']]);
    }
    return $id;
}

function santa_effacer_tirage(array $g): array
{
    $g['draw'] = null;
    $g['bought'] = [];
    foreach ($g['people'] as &$p) {
        $p['seen'] = false;
    }
    return $g;
}

function santa_participant(array $q, string $action): never
{
    $pdo = santa_db();
    $st = $pdo->prepare('SELECT l.personne, e.id, e.doc FROM liens l JOIN echanges e ON e.id = l.echange WHERE l.jeton = ?');
    $st->execute([(string) $q['jeton']]);
    $l = $st->fetch() ?: erreur('Ce lien n’est plus valable. Demande le bon à l’organisateur.', 404);
    $g = json_decode($l['doc'], true);
    $pid = $l['personne'];
    $i = santa_index($g, $pid);
    $moi = &$g['people'][$i];
    $idee = (string) ($q['idee'] ?? '');
    switch ($action) {
        case 'voir':
            break;
        case 'ouvrir':
            $g['draw'] !== null || erreur('Le tirage n’est pas encore fait.');
            $moi['seen'] = true;
            break;
        case 'quiz':
            $k = (string) ($q['cle'] ?? '');
            $v = (string) ($q['valeur'] ?? '');
            isset(SANTA_QUIZ[$k]) || erreur('Question inconnue.');
            if (in_array($v, SANTA_QUIZ[$k], true)) {
                $moi['quiz'][$k] = $v;
            } else {
                unset($moi['quiz'][$k]);
            }
            break;
        case 'eviter':
            $moi['avoid'] = nettoyer_texte($q['texte'] ?? '', 140);
            break;
        case 'idee_ajouter':
            santa_liste($g) || erreur('Pas de liste pour cet échange.');
            count($moi['wishes']) < SANTA_MAX_IDEES || erreur('Ta liste est pleine : ' . SANTA_MAX_IDEES . ' idées maximum.');
            $n = nettoyer_texte($q['name'] ?? '', 80);
            $n !== '' || erreur('Écris d’abord ton idée.');
            $url = nettoyer_texte($q['url'] ?? '', 600);
            if ($url !== '' && !preg_match('~^https?://~i', $url)) {
                $url = 'https://' . $url;
            }
            $url === '' || filter_var($url, FILTER_VALIDATE_URL) || erreur('Ce lien de boutique n’est pas valable.');
            $img = (string) ($q['img'] ?? '');
            $img === '' || (strlen($img) < 120000 && preg_match('~^data:image/jpeg;base64,[A-Za-z0-9+/]+=*$~', $img)) || erreur('Cette photo ne peut pas être enregistrée.');
            $moi['wishes'][] = ['id' => 'w' . jeton(5), 'name' => $n, 'price' => santa_montant($q['price'] ?? ''), 'url' => $url, 'img' => $img, 'fav' => false];
            break;
        case 'idee_retirer':
            $moi['wishes'] = array_values(array_filter($moi['wishes'], fn($w) => $w['id'] !== $idee));
            break;
        case 'idee_preferee':
            foreach ($moi['wishes'] as &$w) {
                $w['fav'] = $w['id'] === $idee && !$w['fav'];
            }
            unset($w);
            break;
        case 'achete':
            ($g['draw'] !== null && $moi['seen']) || erreur('Ouvre d’abord ton paquet.');
            $a = $g['bought'][$pid] ?? [];
            $t = $g['people'][santa_index($g, $g['draw'][$pid])];
            in_array($idee, array_column($t['wishes'], 'id'), true) || erreur('Cette idée a été retirée de la liste.', 404);
            $g['bought'][$pid] = in_array($idee, $a, true) ? array_values(array_diff($a, [$idee])) : [...$a, $idee];
            break;
        default:
            erreur('Action inconnue.', 404);
    }
    unset($moi);
    if ($action !== 'voir') {
        santa_ecrire($l['id'], $g);
    }
    $vue = santa_vue_participant($g, $pid);
    $pdo->exec('COMMIT');
    repondre($vue);
}

try {
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || erreur('Méthode non autorisée.', 405);
    $q = lire_requete();
    $action = (string) ($q['action'] ?? '');
    if (isset($q['jeton'])) {
        is_string($q['jeton']) && preg_match('/^[a-f0-9]{32}$/', $q['jeton']) || erreur('Ce lien est incomplet. Copie-le en entier.', 404);
        // Verrou d'écriture dès la lecture : deux téléphones en même temps ne s'écrasent pas
        santa_db()->exec('BEGIN IMMEDIATE');
        santa_participant($q, $action);
    }

    $moi = santa_utilisateur() ?? erreur('Connecte-toi pour continuer.', 401);
    $moi['admin'] || erreur('Réservé aux responsables.', 403);
    $uid = (int) $moi['id'];
    $pdo = santa_db();
    $pdo->exec('BEGIN IMMEDIATE');
    $extra = [];
    if ($action === 'enregistrer') {
        $extra['id'] = santa_enregistrer(is_array($q['echange'] ?? null) ? $q['echange'] : [], $uid);
    } elseif ($action !== 'charger') {
        $id = (string) ($q['id'] ?? '');
        $st = $pdo->prepare('SELECT doc FROM echanges WHERE id = ? AND proprio = ?');
        $st->execute([$id, $uid]);
        $doc = $st->fetchColumn() ?: erreur('Échange introuvable.', 404);
        $g = json_decode($doc, true);
        switch ($action) {
            case 'tirer':
                [$m, $rep] = santa_tirer($g);
                $m || erreur('Il y a trop d’interdits pour que tout le monde ait quelqu’un. Retires-en un, puis relance.');
                $g = santa_effacer_tirage($g);
                $g['draw'] = $m;
                $extra['repetition'] = $rep && $g['past'];
                santa_ecrire($id, $g);
                break;
            case 'suivante':
                $g['draw'] !== null || erreur('Le tirage n’est pas encore fait.');
                $g['past'][] = ['date' => $g['date'], 'map' => $g['draw']];
                $g = santa_effacer_tirage($g);
                foreach ($g['people'] as &$p) {
                    $p['quiz'] = [];
                    $p['wishes'] = [];
                }
                unset($p);
                if ($g['date'] !== '') {
                    [$a, $mo, $j] = explode('-', $g['date']);
                    $g['date'] = ((int) $a + 1) . "-$mo-" . ("$mo$j" === '0229' ? '28' : $j);
                }
                santa_ecrire($id, $g);
                break;
            case 'supprimer':
                $pdo->prepare('DELETE FROM liens WHERE echange = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM echanges WHERE id = ?')->execute([$id]);
                break;
            default:
                erreur('Action inconnue.', 404);
        }
    }
    $st = $pdo->prepare('SELECT doc FROM echanges WHERE proprio = ? ORDER BY cree_le DESC, rowid DESC');
    $st->execute([$uid]);
    $tous = array_map(fn($d) => santa_vue_organisateur(json_decode($d, true)), $st->fetchAll(PDO::FETCH_COLUMN));
    $pdo->exec('COMMIT');
    repondre(['ok' => true, 'groupes' => $tous] + $extra);
} catch (Throwable $e) {
    error_log('santa : ' . $e->getMessage());
    erreur('Le serveur a un souci. Réessaie dans un instant.', 500);
}
