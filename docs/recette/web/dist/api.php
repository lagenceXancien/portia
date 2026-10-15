<?php
// API des cahiers de recette : un fichier JSON par testeur et par étape, hors du dossier servi.
// GET  api.php?mod=chat          -> tous les retours du module
// GET  api.php?all=1             -> tous les retours (accueil)
// POST api.php  {mod,step,uid,...} -> enregistre le retour de ce testeur pour cette étape
// Pas de code d'accès (14/10, décision d'Yves) : le prénom suffit.
declare(strict_types=1);

define('DATA', getenv('CAHIERS_DIR') ? getenv('CAHIERS_DIR') . '/retours' : '/var/lib/cahiers/retours');
const MAX_BODY = 600000;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $status, array $body): never { http_response_code($status); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
function slug(string $v, int $max = 80): string { return preg_match('/^[A-Za-z0-9._-]{1,' . $max . '}$/', $v) ? $v : ''; }

function readMod(string $mod): array {
  $rows = [];
  foreach (glob(DATA . '/' . $mod . '/*.json') ?: [] as $f) {
    $d = json_decode((string) file_get_contents($f), true);
    if (is_array($d)) { $rows[] = $d; }
  }
  return $rows;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  if (isset($_GET['all'])) {
    $rows = [];
    foreach (glob(DATA . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
      foreach (readMod(basename($dir)) as $r) { unset($r['imgs']); $rows[] = $r; }
    }
    out(200, ['rows' => $rows]);
  }
  $mod = slug((string) ($_GET['mod'] ?? ''), 40);
  if ($mod === '') { out(400, ['error' => 'mod']); }
  out(200, ['rows' => readMod($mod)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { out(405, ['error' => 'method']); }
$raw = (string) stream_get_contents(fopen('php://input', 'rb'), MAX_BODY + 1);
if (strlen($raw) > MAX_BODY) { out(413, ['error' => 'size']); }
$d = json_decode($raw, true);
if (!is_array($d)) { out(400, ['error' => 'json']); }

$mod = slug((string) ($d['mod'] ?? ''), 40);
$step = slug((string) ($d['step'] ?? ''), 40);
$uid = slug((string) ($d['uid'] ?? ''), 40);
if ($mod === '' || $step === '' || $uid === '') { out(400, ['error' => 'ids']); }

$allowed = ['ok', 'remark', 'ko', 'block', 'done', ''];
$status = (string) ($d['status'] ?? '');
if (!in_array($status, $allowed, true)) { $status = ''; }
$imgs = [];
foreach ((array) ($d['imgs'] ?? []) as $i) {
  if (is_string($i) && str_starts_with($i, 'data:image/jpeg;base64,') && strlen($i) < 200000 && count($imgs) < 2) { $imgs[] = $i; }
}
$row = [
  'mod' => $mod, 'step' => $step, 'uid' => $uid,
  'name' => mb_substr(trim((string) ($d['name'] ?? '')), 0, 60),
  'status' => $status,
  'severity' => in_array($d['severity'] ?? '', ['mineur', 'gênant', 'bloquant', ''], true) ? (string) ($d['severity'] ?? '') : '',
  'comment' => mb_substr((string) ($d['comment'] ?? ''), 0, 4000),
  'score' => isset($d['score']) && is_int($d['score']) ? max(0, min(5, $d['score'])) : null,
  'imgs' => $imgs,
  'env' => mb_substr((string) ($d['env'] ?? ''), 0, 200),
  'at' => gmdate('c'),
];

$dir = DATA . '/' . $mod;
if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) { out(500, ['error' => 'store']); }
$file = $dir . '/' . $step . '__' . $uid . '.json';
if (file_put_contents($file . '.tmp', json_encode($row, JSON_UNESCAPED_UNICODE), LOCK_EX) === false || !rename($file . '.tmp', $file)) { out(500, ['error' => 'store']); }
out(200, ['ok' => true, 'at' => $row['at']]);
