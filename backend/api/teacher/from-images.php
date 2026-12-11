<?php
/** Lê fotos de provas (visão Gemini) e cria uma NOVA prova em HTML+CSS, guardada automaticamente. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(240);
if (!GEMINI_API_KEYS) tOut(['success' => false, 'message' => 'Chave Gemini não configurada no servidor.'], 500);
$in = tIn(); $parts = [];
$text = '';
foreach (array_slice((array)($in['images'] ?? []), 0, 4) as $u) {
    if (is_string($u) && preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $u, $m) && strlen($u) < 6000000) $parts[] = ['inline_data' => ['mime_type' => 'image/' . $m[1], 'data' => $m[2]]];
}
if (!$parts) tOut(['success' => false, 'message' => 'Envia pelo menos uma foto válida (JPG, PNG ou WebP).'], 400);
$notes = idefyClean($in['notes'] ?? '', 800); $topic = idefyClean($in['topic'] ?? '', 300); $count = max(4, min(15, (int)($in['count'] ?? 10)));
$mode = ($in['mode'] ?? '') === 'exercises' ? 'exercises' : 'exam';
$ctx = ($topic ? "Matéria indicada: $topic\n" : '') . ($notes ? "Indicações do aluno: $notes\n" : '');
$qp = tPromptQuiz('a matéria das imagens', $count, 'igual à das provas');
$p = "" . ($mode === 'exercises' ? "As imagens mostram matéria de estudo (caderno, fascículo ou livro). Lê o conteúdo e cria $count EXERCÍCIOS E TAREFAS originais sobre essa matéria, com graus de dificuldade crescentes." : "As imagens são páginas de provas/testes/fichas. Lê o conteúdo (matéria, nível, tipo de perguntas, dificuldade, estilo do enunciado). Depois cria uma NOVA prova de $count perguntas ORIGINAIS sobre a mesma matéria e no mesmo estilo (não copies perguntas: muda números, contextos e formulações).") . "\n$ctx\n" . substr($qp, strpos($qp, 'DESIGN'));
array_unshift($parts, ['text' => $p]);
$r = tGenHtml($p, 'tParseQuizHtml', $parts, ['deadline' => 140]);
if (!$r) tOut(['success' => false, 'message' => 'Não consegui ler as fotos. Tenta com imagens mais nítidas e bem iluminadas.'], 422);
[$spec, $html] = $r;
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, $mode === 'exercises' ? 'quiz' : 'exam', $spec['title'], $topic ?: 'A partir de fotos', $spec, $html); }
catch (Throwable $e) { error_log('teacher/from-images: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => $mode === 'exercises' ? 'quiz' : 'exam', 'title' => $spec['title'], 'content' => $html]]);
