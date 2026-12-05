<?php
/** IDEFY TEACHER — biblioteca comum (tabelas, normalização de quizzes, prompts). */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../idefy-prompts.php';
require_once __DIR__ . '/../groq.php';
header('Content-Type: application/json; charset=utf-8');

function tOut($arr, $code = 200) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
function tIn() { return json_decode(file_get_contents('php://input'), true) ?: []; }
function tH($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function tEnsure(PDO $db) {
    if ($db->query("SELECT to_regclass('public.teacher_items')")->fetchColumn()) return;
    $db->exec("CREATE TABLE IF NOT EXISTS teacher_items (
        id SERIAL PRIMARY KEY, user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
        kind VARCHAR(12) NOT NULL, title VARCHAR(255) NOT NULL, topic TEXT, spec TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $db->exec("CREATE TABLE IF NOT EXISTS teacher_attempts (
        id SERIAL PRIMARY KEY, item_id INTEGER REFERENCES teacher_items(id) ON DELETE CASCADE,
        user_id INTEGER REFERENCES users(id) ON DELETE CASCADE, answers TEXT,
        score REAL, total INTEGER, result_html TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
}
function tSave(PDO $db, $uid, $kind, $title, $topic, $spec) {
    $st = $db->prepare('INSERT INTO teacher_items (user_id,kind,title,topic,spec) VALUES (?,?,?,?,?)');
    $st->execute([$uid, $kind, mb_substr($title, 0, 250), mb_substr($topic, 0, 600), json_encode($spec, JSON_UNESCAPED_UNICODE)]);
    return (int)$db->lastInsertId('teacher_items_id_seq');
}
function tLoad(PDO $db, $uid, $id) {
    $st = $db->prepare('SELECT * FROM teacher_items WHERE id=? AND user_id=?'); $st->execute([$id, $uid]);
    $r = $st->fetch(); if (!$r) return null;
    $r['spec'] = json_decode($r['spec'], true) ?: []; return $r;
}

/** Normaliza o JSON do modelo para o formato do quiz (com chave de respostas). */
function tNormalizeQuiz($d, $max = 20) {
    $qs = [];
    foreach (array_slice($d['questions'] ?? [], 0, $max) as $i => $q) {
        $text = idefyClean($q['q'] ?? ($q['question'] ?? ''), 700); if ($text === '') continue;
        $type = in_array($q['type'] ?? '', ['single', 'multi', 'tf', 'open'], true) ? $q['type'] : 'single';
        $opts = array_values(array_filter(array_map(fn($o) => idefyClean($o, 300), (array)($q['options'] ?? [])), fn($o) => $o !== ''));
        $ans = array_values(array_unique(array_map('intval', (array)($q['answer'] ?? []))));
        if ($type === 'tf') { $opts = ['Verdadeiro', 'Falso']; $ans = [($ans[0] ?? 0) === 1 ? 1 : 0]; }
        if (in_array($type, ['single', 'multi'], true)) {
            $opts = array_slice($opts, 0, 6);
            $ans = array_values(array_filter($ans, fn($a) => $a >= 0 && $a < count($opts)));
            if (count($opts) < 2 || !$ans) continue;
            if ($type === 'single') $ans = [$ans[0]];
        }
        $qs[] = ['id' => 'q' . ($i + 1), 'type' => $type, 'q' => $text, 'options' => $type === 'open' ? [] : $opts, 'answer' => $type === 'open' ? [] : $ans,
                 'model_answer' => idefyClean($q['model_answer'] ?? '', 900), 'explanation' => idefyClean($q['explanation'] ?? '', 700)];
    }
    return $qs ? ['title' => idefyClean($d['title'] ?? 'Quiz', 160) ?: 'Quiz', 'subject' => idefyClean($d['subject'] ?? '', 120), 'instructions' => idefyClean($d['instructions'] ?? '', 400), 'questions' => $qs] : null;
}
function tQuizSchema() {
    return 'Responde APENAS com JSON válido: {"title":"...","subject":"...","instructions":"...","questions":[{"type":"single|multi|tf|open","q":"enunciado","options":["...","..."],"answer":[índices certos a começar em 0],"model_answer":"(só open)","explanation":"porque é que está certo"}]}. '
         . '"single" = 1 certa entre 4 opções; "multi" = 2 ou mais certas entre 4 a 5 opções (o aluno tem de marcar todas); "tf" = verdadeiro/falso (answer [0] se verdadeiro, [1] se falso; sem options); "open" = resposta curta, sem options, com model_answer. Mistura os tipos, varia a posição da resposta certa, escreve em português de Portugal, sem repetir perguntas.';
}
