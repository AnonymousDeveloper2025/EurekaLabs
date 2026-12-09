<?php
/** Leitura PÚBLICA (sem login) de um conteúdo partilhado, enquanto o link não expirar. */
require_once '../config.php';
require_once __DIR__ . '/share-lib.php';
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
$token = (string)($_GET['t'] ?? '');
try {
    $db = getDBConnection(); $s = shResolve($db, $token);
    if ($s === null) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'Este link não existe.']); exit; }
    if ($s === false) { http_response_code(410); echo json_encode(['success' => false, 'expired' => true, 'message' => 'Este link expirou.']); exit; }
    $exp = $s['expires_at']; $left = (int)$s['secs'];
    if ($s['kind'] === 'idea') {
        $st = $db->prepare('SELECT title, content FROM ideas WHERE id = ?'); $st->execute([$s['ref_id']]); $r = $st->fetch();
        if (!$r) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'O conteúdo já não existe.']); exit; }
        echo json_encode(['success' => true, 'kind' => 'idea', 'title' => $r['title'], 'content' => $r['content'], 'expires_at' => $exp, 'seconds_left' => $left], JSON_UNESCAPED_UNICODE); exit;
    }
    require_once __DIR__ . '/teacher/_lib.php'; tEnsure($db);
    $st = $db->prepare('SELECT kind, title, spec, content FROM teacher_items WHERE id = ?'); $st->execute([$s['ref_id']]); $r = $st->fetch();
    if (!$r) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'O conteúdo já não existe.']); exit; }
    $spec = json_decode($r['spec'], true) ?: [];
    $out = ['success' => true, 'kind' => $r['kind'], 'title' => $r['title'], 'expires_at' => $exp, 'seconds_left' => $left, 'content' => $r['content'] ?? ''];
    if ($r['kind'] === 'work') $out['outline'] = array_map(fn($x) => $x['heading'] ?? '', $spec['sections'] ?? []);
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) { error_log('share-get: ' . $e->getMessage()); http_response_code(500); echo json_encode(['success' => false, 'message' => 'Erro ao abrir o link.']); }
