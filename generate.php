<?php
/** Gera quiz / resumo de estudo / mapa mental com o GEMINI em HTML+CSS e guarda na BD automaticamente. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(240);
$in = tIn();
$kind = in_array($in['kind'] ?? '', ['quiz', 'pdf', 'map'], true) ? $in['kind'] : 'quiz';
$topic = idefyClean($in['topic'] ?? '', 500); $notes = idefyClean($in['notes'] ?? '', 1500);
$level = idefyClean($in['level'] ?? 'secundário', 40); $diff = in_array($in['difficulty'] ?? '', ['facil', 'medio', 'dificil'], true) ? ['facil' => 'fácil', 'medio' => 'média', 'dificil' => 'difícil'][$in['difficulty']] : 'média';
$count = max(3, min(15, (int)($in['count'] ?? 8)));
if ($topic === '') tOut(['success' => false, 'message' => 'Indica o tema que queres estudar.'], 400);
if (!GEMINI_API_KEYS) tOut(['success' => false, 'message' => 'Chave Gemini não configurada no servidor.'], 500);
$ctx = "Tema: $topic\nNível: $level\n" . ($notes ? "Notas do aluno: $notes\n" : '');
if ($kind === 'quiz') $r = tGenHtml(tPromptQuiz($ctx, $count, $diff), 'tParseQuizHtml');
elseif ($kind === 'pdf') $r = tGenHtml(tPromptStudy($ctx), 'tParseStudyHtml');
else $r = tGenHtml(tPromptMap($ctx), 'tParseMapHtml');
if (!$r) tOut(['success' => false, 'message' => 'O IDefy Teacher não conseguiu gerar agora. Tenta novamente.'], 502);
[$spec, $html] = $r; $title = $spec['title'] ?: $topic;
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, $kind, $title, $topic, $spec, $html); }
catch (Throwable $e) { error_log('teacher/generate: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => $kind, 'title' => $title, 'content' => $html]]);
