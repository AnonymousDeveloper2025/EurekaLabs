<?php
/** Devolve um item. Nos quizzes/provas a chave de respostas NÃO é enviada ao browser. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); $id = (int)($_GET['id'] ?? 0);
try {
    $db = getDBConnection(); tEnsure($db); $it = tLoad($db, $uid, $id);
    if (!$it) tOut(['success' => false, 'message' => 'Não encontrado.'], 404);
    $spec = $it['spec']; $attempts = [];
    if ($it['kind'] === 'work') { unset($spec['images']); if (!empty($spec['form']['logo'])) $spec['form']['logo'] = true; }
    if (in_array($it['kind'], ['quiz', 'exam'], true)) {
        foreach ($spec['questions'] as &$q) { unset($q['answer'], $q['model_answer'], $q['explanation']); } unset($q);
        $st = $db->prepare('SELECT id,score,total,created_at FROM teacher_attempts WHERE item_id=? AND user_id=? ORDER BY id DESC LIMIT 5');
        $st->execute([$id, $uid]); $attempts = $st->fetchAll();
    }
    tOut(['success' => true, 'item' => ['id' => (int)$it['id'], 'kind' => $it['kind'], 'title' => $it['title'], 'topic' => $it['topic'], 'spec' => $spec, 'content' => $it['content'] ?? '', 'created_at' => $it['created_at']], 'attempts' => $attempts]);
} catch (Throwable $e) { error_log('teacher/get: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao carregar.'], 500); }
