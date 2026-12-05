<?php
/** Gera quiz / PDF de estudo / mapa mental com Groq e guarda na BD (como o generate-idea). */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(120);
if (!GROQ_KEYS) tOut(['success' => false, 'message' => 'GROQ_API_KEY não configurada.'], 500);
$in = tIn();
$kind = in_array($in['kind'] ?? '', ['quiz', 'pdf', 'map'], true) ? $in['kind'] : 'quiz';
$topic = idefyClean($in['topic'] ?? '', 500); $notes = idefyClean($in['notes'] ?? '', 1500);
$level = idefyClean($in['level'] ?? 'secundário', 40); $diff = in_array($in['difficulty'] ?? '', ['facil', 'medio', 'dificil'], true) ? $in['difficulty'] : 'medio';
$count = max(3, min(15, (int)($in['count'] ?? 8)));
if ($topic === '') tOut(['success' => false, 'message' => 'Indica o tema que queres estudar.'], 400);
$ctx = "Tema: $topic\nNível: $level\n" . ($notes ? "Notas do aluno: $notes\n" : '');

if ($kind === 'quiz') {
    $p = "És um professor experiente. Cria um quiz de $count perguntas, dificuldade $diff.\n$ctx" . tQuizSchema();
} elseif ($kind === 'pdf') {
    $p = "És um professor que prepara um guia de estudo estilo caderno (método Cornell). $ctx"
       . 'Responde APENAS com JSON: {"title":"...","subtitle":"...","summary":"resumo de 4 a 6 frases","key_concepts":[{"term":"...","def":"..."}] (6 a 10),"sections":[{"heading":"...","cue":"pergunta-chave curta","bullets":["..."] (3 a 6),"example":"exemplo prático"}] (3 a 6),"mnemonics":["truque de memória"],"flashcards":[{"q":"...","a":"..."}] (8 a 12),"quick_check":[{"q":"...","a":"..."}] (4 a 6),"plan":[{"day":"Dia 1","task":"..."}] (5 a 7)}. Português de Portugal, rigoroso, sem inventar factos.';
} else {
    $p = "Cria um mapa mental completo e bem organizado. $ctx"
       . 'Responde APENAS com JSON: {"title":"...","center":"ideia central curta","branches":[{"title":"ramo","color":"azul|laranja|verde|rosa|amarelo","children":[{"title":"sub-ramo","children":["detalhe curto","detalhe curto"]}]}]} com 4 a 7 ramos, 2 a 4 sub-ramos cada. Textos curtos (máx. 8 palavras). Português de Portugal.';
}
$d = groqJson(groqCall([['role' => 'user', 'content' => $p]], ['json' => true, 'max_tokens' => 6000, 'temperature' => $kind === 'quiz' ? 0.5 : 0.4]));
if (!$d) tOut(['success' => false, 'message' => 'O IDefy Teacher não conseguiu gerar agora. Tenta novamente.'], 502);

if ($kind === 'quiz') { $spec = tNormalizeQuiz($d, $count); $title = $spec['title'] ?? ''; }
else {
    $spec = $d; $title = idefyClean($d['title'] ?? $topic, 200);
    if ($kind === 'pdf' && empty($d['sections'])) $spec = null;
    if ($kind === 'map' && empty($d['branches'])) $spec = null;
}
if (!$spec) tOut(['success' => false, 'message' => 'O resultado veio incompleto. Tenta novamente.'], 502);
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, $kind, $title ?: $topic, $topic, $spec); }
catch (Throwable $e) { error_log('teacher/generate: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => $kind, 'title' => $title ?: $topic]]);
