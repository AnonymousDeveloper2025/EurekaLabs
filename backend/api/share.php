<?php
/** Cria (ou revoga) um link temporário de partilha. kind: idea | item. hours: 1, 24 ou 168. */
require_once '../config.php';
require_once __DIR__ . '/share-lib.php';
header('Content-Type: application/json; charset=utf-8');
$uid = requireAuth(); $in = json_decode(file_get_contents('php://input'), true) ?: [];
try {
    $db = getDBConnection(); shEnsure($db);
    $db->exec("DELETE FROM shares WHERE expires_at < NOW() - INTERVAL '1 day'");
    if (($in['action'] ?? '') === 'revoke') {
        $st = $db->prepare('DELETE FROM shares WHERE token = ? AND user_id = ?'); $st->execute([(string)($in['token'] ?? ''), $uid]);
        echo json_encode(['success' => true]); exit;
    }
    $kind = ($in['kind'] ?? '') === 'idea' ? 'idea' : 'item'; $id = (int)($in['id'] ?? 0);
    $hours = in_array((int)($in['hours'] ?? 24), [1, 24, 168], true) ? (int)$in['hours'] : 24;
    $tbl = $kind === 'idea' ? 'ideas' : 'teacher_items';
    if ($kind === 'item') { require_once __DIR__ . '/teacher/_lib.php'; tEnsure($db); }
    $st = $db->prepare("SELECT 1 FROM $tbl WHERE id = ? AND user_id = ?"); $st->execute([$id, $uid]);
    if (!$st->fetchColumn()) { http_response_code(404); echo json_encode(['success' => false, 'message' => 'Item não encontrado.']); exit; }
    $token = bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO shares (token,user_id,kind,ref_id,expires_at) VALUES (?,?,?,?,NOW() + (? || ' hours')::interval)")->execute([$token, $uid, $kind, $id, (string)$hours]);
    echo json_encode(['success' => true, 'token' => $token, 'hours' => $hours]);
} catch (Throwable $e) { error_log('share: ' . $e->getMessage()); http_response_code(500); echo json_encode(['success' => false, 'message' => 'Não foi possível criar o link.']); }
