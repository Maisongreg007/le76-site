<?php
// NEXUS — relais entre la télévision et les téléphones (aucune donnée personnelle conservée)
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$dir = __DIR__ . '/data';
if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
$id = preg_replace('/[^a-z0-9]/i', '', $_GET['id'] ?? '');
$fp = fopen($dir . '/salon.json', 'c+');
if (!$fp) { http_response_code(500); echo '{"peers":[]}'; exit; }
flock($fp, LOCK_EX);
$raw = stream_get_contents($fp);
$db = $raw ? json_decode($raw, true) : [];
if (!is_array($db)) { $db = []; }
$now = microtime(true);
foreach ($db as $k => $v) { if ($now - ($v['t'] ?? 0) > 20) { unset($db[$k]); } }
if ($id !== '') {
  if (($_GET['leave'] ?? '') === '1') { unset($db[$id]); }
  else {
    $in = json_decode(file_get_contents('php://input'), true);
    if (is_array($in) && isset($in['p']) && is_array($in['p']) && strlen(json_encode($in['p'])) < 8000) {
      $db[$id] = ['p' => $in['p'], 't' => $now];
    } elseif (isset($db[$id])) { $db[$id]['t'] = $now; }
  }
}
ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($db)); fflush($fp);
flock($fp, LOCK_UN); fclose($fp);
$out = [];
foreach ($db as $k => $v) { $out[] = ['peer' => (string)$k, 'presence' => $v['p']]; }
echo json_encode(['peers' => $out]);
