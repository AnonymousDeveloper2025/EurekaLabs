<?php
require_once __DIR__ . '/_lib.php';
$uid = requireAuth();
try {
    $db = getDBConnection(); tEnsure($db);
    $st = $db->prepare('SELECT i.id,i.kind,i.title,i.topic,i.created_at,
        (SELECT MAX(ROUND(100*a.score/NULLIF(a.total,0))) FROM teacher_attempts a WHERE a.item_id=i.id AND a.user_id=i.user_id) AS best
        FROM teacher_items i WHERE i.user_id=? ORDER BY i.id DESC LIMIT 60');
    $st->execute([$uid]); tOut(['success' => true, 'items' => $st->fetchAll()]);
} catch (Throwable $e) { error_log('teacher/list: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao listar.'], 500); }
