<?php
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); $id = (int)(tIn()['id'] ?? 0);
try { $db = getDBConnection(); tEnsure($db);
    $st = $db->prepare('DELETE FROM teacher_items WHERE id=? AND user_id=?'); $st->execute([$id, $uid]);
    tOut(['success' => $st->rowCount() > 0]);
} catch (Throwable $e) { tOut(['success' => false, 'message' => 'Erro ao apagar.'], 500); }
