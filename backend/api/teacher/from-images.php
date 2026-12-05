<?php
/** Lê fotos de provas (visão Groq) e cria uma NOVA prova no mesmo estilo/nível. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(150);
if (!GROQ_KEYS) tOut(['success' => false, 'message' => 'GROQ_API_KEY não configurada.'], 500);
$in = tIn(); $imgs = [];
foreach (array_slice((array)($in['images'] ?? []), 0, 4) as $u) {
    if (is_string($u) && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $u) && strlen($u) < 5500000) $imgs[] = $u;
}
if (!$imgs) tOut(['success' => false, 'message' => 'Envia pelo menos uma foto válida (JPG, PNG ou WebP).'], 400);
$notes = idefyClean($in['notes'] ?? '', 800); $count = max(4, min(15, (int)($in['count'] ?? 10)));
$text = "Estas imagens são páginas de provas/testes/fichas. Lê o conteúdo (matéria, nível, tipo de perguntas, dificuldade e estilo do enunciado). "
      . "Depois cria uma NOVA prova com $count perguntas ORIGINAIS sobre a mesma matéria e no mesmo estilo (não copies perguntas, muda números, contextos e formulações). "
      . ($notes ? "Indicações do aluno: $notes. " : '') . tQuizSchema() . ' Se não conseguires ler as imagens, devolve {"error":"ilegível"}.';
$content = [['type' => 'text', 'text' => $text]];
foreach ($imgs as $u) $content[] = ['type' => 'image_url', 'image_url' => ['url' => $u]];
$d = groqJson(groqCall([['role' => 'user', 'content' => $content]], ['model' => GROQ_VISION_MODEL, 'max_tokens' => 6000, 'temperature' => 0.4, 'timeout' => 120]));
if (!$d || isset($d['error'])) tOut(['success' => false, 'message' => 'Não consegui ler as fotos. Tenta com imagens mais nítidas e bem iluminadas.'], 422);
$spec = tNormalizeQuiz($d, $count);
if (!$spec) tOut(['success' => false, 'message' => 'Não foi possível montar a prova. Tenta de novo.'], 502);
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, 'exam', $spec['title'], $spec['subject'] ?: 'Prova a partir de fotos', $spec); }
catch (Throwable $e) { error_log('teacher/from-images: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => 'exam', 'title' => $spec['title']]]);
