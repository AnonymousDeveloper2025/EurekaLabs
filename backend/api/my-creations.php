<?php
/** Lista leve das criações do utilizador (para o IDefy poder referenciá-las / refatorá-las). */
require_once '../config.php';
header('Content-Type: application/json; charset=utf-8');
$uid = requireAuth();
try {
    $db = getDBConnection(); $out = [];
    $st = $db->prepare('SELECT id, title, created_at FROM ideas WHERE user_id = ? ORDER BY id DESC LIMIT 40'); $st->execute([$uid]);
    foreach ($st->fetchAll() as $r) $out[] = ['kind' => 'idea', 'id' => (int)$r['id'], 'title' => $r['title'], 'created_at' => $r['created_at']];
    if ($db->query("SELECT to_regclass('public.teacher_items')")->fetchColumn()) {
        $st = $db->prepare('SELECT id, kind, title, created_at FROM teacher_items WHERE user_id = ? ORDER BY id DESC LIMIT 60'); $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) $out[] = ['kind' => $r['kind'], 'id' => (int)$r['id'], 'title' => $r['title'], 'created_at' => $r['created_at']];
    }
    echo json_encode(['success' => true, 'items' => $out], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) { error_log('my-creations: ' . $e->getMessage()); http_response_code(500); echo json_encode(['success' => false, 'message' => 'Erro ao listar.']); }
