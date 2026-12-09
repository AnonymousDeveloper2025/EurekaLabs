<?php
/** RESUMO A PARTIR DE FOTOS do caderno/fascículo (até 20), em HTML+CSS gerado pelo Gemini. Guardado automaticamente. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(290);
if (!GEMINI_API_KEYS) tOut(['success' => false, 'message' => 'Chave Gemini não configurada no servidor.'], 500);
$in = tIn(); $imgs = [];
foreach (array_slice((array)($in['images'] ?? []), 0, 20) as $u)
    if (is_string($u) && preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $u, $m) && strlen($u) < 3500000) $imgs[] = ['inline_data' => ['mime_type' => 'image/' . $m[1], 'data' => $m[2]]];
if (!$imgs) tOut(['success' => false, 'message' => 'Envia pelo menos uma foto do caderno ou do fascículo.'], 400);
$topic = idefyClean($in['topic'] ?? '', 300); $notes = idefyClean($in['notes'] ?? '', 800); $level = idefyClean($in['level'] ?? 'secundário', 40);
$ctx = ($topic ? "Matéria indicada: $topic\n" : '') . "Nível: $level\n" . ($notes ? "Indicações do aluno: $notes\n" : '');
$sp = tPromptStudy('a matéria das fotos'); $design = substr($sp, strpos($sp, 'DESIGN'));
$p = 'As ' . count($imgs) . " imagens são fotos de um caderno, apontamentos ou fascículo de estudo (por ordem). Lê TODO o conteúdo visível, junta as ideias das várias páginas e cria um RESUMO DE ESTUDO fiel à matéria das fotos (não acrescentes matéria que não está lá; ignora o que estiver ilegível). Corrige erros óbvios de escrita. Português de Portugal.\n$ctx" . $design;
$parts = array_merge([['text' => $p]], $imgs);
$r = tGenHtml($p, 'tParseStudyHtml', $parts, ['deadline' => 230]);
if (!$r) tOut(['success' => false, 'message' => 'Não consegui ler as fotos. Usa imagens nítidas, bem iluminadas e na ordem certa.'], 422);
[$spec, $html] = $r; $title = $spec['title'] ?: ($topic ?: 'Resumo do caderno');
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, 'pdf', $title, $topic ?: 'Resumo a partir de fotos', $spec, $html); }
catch (Throwable $e) { error_log('teacher/from-notes: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => 'pdf', 'title' => $title, 'content' => $html]]);
