<?php
/** RESOLVER EXERCÍCIOS A PARTIR DE FOTOS: o Gemini lê, transcreve e resolve passo a passo (HTML+CSS). Guardado automaticamente (kind = solve). */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(280);
if (!GEMINI_API_KEYS) tOut(['success' => false, 'message' => 'Chave Gemini não configurada no servidor.'], 500);
$in = tIn(); $imgs = [];
foreach (array_slice((array)($in['images'] ?? []), 0, 8) as $u)
    if (is_string($u) && preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $u, $m) && strlen($u) < 4500000) $imgs[] = ['inline_data' => ['mime_type' => 'image/' . $m[1], 'data' => $m[2]]];
if (!$imgs) tOut(['success' => false, 'message' => 'Envia pelo menos uma foto dos exercícios.'], 400);
$topic = idefyClean($in['topic'] ?? '', 300); $notes = idefyClean($in['notes'] ?? '', 800); $level = idefyClean($in['level'] ?? 'secundário', 40);
$p = tPromptSolve(($topic ? "Matéria indicada: $topic\n" : '') . "Nível: $level\n" . ($notes ? "Indicações do aluno: $notes\n" : ''));
$r = tGenHtml($p, 'tParseSolveHtml', array_merge([['text' => $p]], $imgs), ['deadline' => 200]);
if (!$r) tOut(['success' => false, 'message' => 'Não consegui ler os exercícios. Usa fotos nítidas e bem iluminadas.'], 422);
[$spec, $html] = $r;
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, 'solve', $spec['title'], $topic ?: 'Resolução a partir de fotos', $spec, $html); }
catch (Throwable $e) { error_log('teacher/solve-photos: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => 'solve', 'title' => $spec['title'], 'content' => $html]]);
