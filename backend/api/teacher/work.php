<?php
/** TRABALHOS ESCOLARES EM PDF — o Gemini escreve o trabalho (JSON), guarda-se automaticamente e o PDF sai do mPDF (pdf.php). */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(290);
if (!GEMINI_API_KEYS) tOut(['success' => false, 'message' => 'Chave Gemini não configurada no servidor.'], 500);
$in = tIn(); $f = is_array($in['form'] ?? null) ? $in['form'] : []; $inc = is_array($in['include'] ?? null) ? $in['include'] : [];
$topic = idefyClean($in['topic'] ?? '', 300);
if ($topic === '') tOut(['success' => false, 'message' => 'Indica o tema do trabalho.'], 400);
$pages = max(3, min(20, (int)($in['pages'] ?? 8))); $wantImgs = !empty($in['images']); $notes = idefyClean($in['notes'] ?? '', 1200);

/* dados da capa (só os que o utilizador deixou ativos) */
$form = [];
foreach (['escola', 'municipio', 'nivel', 'classe', 'turma', 'aluno', 'professor', 'disciplina', 'ano'] as $k) {
    $v = idefyClean($f[$k] ?? '', 160); if ($v !== '' && ($inc[$k] ?? true)) $form[$k] = $v;
}
$names = array_values(array_filter(array_map(fn($n) => idefyClean($n, 100), (array)($f['alunos'] ?? []))));
if ($names && ($inc['alunos'] ?? true)) $form['alunos'] = array_slice($names, 0, 12);
$n = max(0, min(40, (int)($f['n_alunos'] ?? 0))); if ($n > 0 && ($inc['n_alunos'] ?? true)) $form['n_alunos'] = $n;
$logo = (string)($in['logo'] ?? '');
if (($inc['logo'] ?? true) && preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $logo) && strlen($logo) < 900000) $form['logo'] = $logo;
$subject = $form['disciplina'] ?? idefyClean($in['subject'] ?? '', 120);

$bodyPages = max(1, $pages - 3); $words = $bodyPages * 330; $nSec = max(3, min(9, (int)ceil($bodyPages / 1.3)));
$p = "És um orientador académico experiente. Escreve um TRABALHO ESCOLAR completo em português, com linguagem adequada ao nível indicado.\n"
   . "Tema: $topic\nDisciplina: " . ($subject ?: 'a mais adequada ao tema') . "\nNível/classe: " . ($form['nivel'] ?? 'não indicado') . ' ' . ($form['classe'] ?? '') . "\n"
   . "Extensão: o PDF terá $pages páginas no total (capa, sumário e referências incluídos); o corpo (introdução a conclusão) deve ter cerca de $words palavras no total (±10%), em $nSec secções.\n"
   . ($notes ? "Indicações do aluno: $notes\n" : '')
   . 'Responde APENAS com JSON válido: {"title":"título curto e forte","subtitle":"uma frase que descreve o estudo","subject":"disciplina","theme_key":"direito|saude|tecnologia|ciencias|historia|economia|natureza|educacao|arte|geral",'
   . '"color":"#hex escuro adequado ao tema","intro":["parágrafo","parágrafo"],'
   . '"sections":[{"heading":"sem numeração","paragraphs":["..",".."],"subsections":[{"heading":"..","paragraphs":[".."],"example":"exemplo prático"}],'
   . '"figure":{"caption":"Elementos fundamentais de ...","center":"NOME DO CONCEITO","items":[{"label":"ELEMENTO","text":"frase curta"}]},'
   . '"table":{"caption":"Comparação entre ...","headers":["..",".."],"rows":[["..",".."]]}' . ($wantImgs ? ',"image_query":"2 a 4 palavras em inglês para procurar uma foto"' : '') . '}],'
   . '"practical":[{"title":"situação","text":"como se aplica"}],"conclusion":["parágrafo","parágrafo"],"references":["referência completa"],"final_note":"uma frase"}. '
   . 'REGRAS: "figure" (3 a 4 items) e "table" aparecem no máximo UMA vez cada em todo o trabalho, apenas onde ajudam. "practical" tem 4 a 6 situações apenas se fizer sentido para o tema (senão []). '
   . ($wantImgs ? '"image_query" em no máximo 3 secções. ' : 'Não incluas image_query. ')
   . 'Não inventes factos, datas, estatísticas nem citações. As referências devem ser só obras, leis, normas ou instituições REAIS que conheças com certeza (formato ABNT, sem "Acesso em" inventado); se tiveres dúvida, põe menos referências (mínimo 2). '
   . tMathNote() . 'Não menciones inteligência artificial, Eureka Labs, "gerado" nem plataformas. Escreve parágrafos completos e bem desenvolvidos.';
$d = null;
for ($try = 0; $try < 2 && !$d; $try++) {
    $d = aiJson(geminiGen([['text' => $p]], ['max' => 22000, 'temperature' => 0.55, 'deadline' => 250, 'call_timeout' => 170]));
    if ($d && (empty($d['sections']) || !is_array($d['sections']) || count($d['sections']) < 2)) $d = null;
}
if (!$d) tOut(['success' => false, 'message' => 'Não consegui escrever o trabalho agora. Tenta novamente.'], 502);

$clean = fn($x) => idefyClean(is_scalar($x) ? $x : '', 3000);
$cl = fn($arr) => array_values(array_filter(array_map($clean, (array)$arr), fn($s) => $s !== ''));
$sections = [];
foreach (array_slice($d['sections'], 0, 10) as $s) {
    $sec = ['heading' => $clean($s['heading'] ?? ''), 'paragraphs' => $cl($s['paragraphs'] ?? []), 'subsections' => []];
    foreach (array_slice((array)($s['subsections'] ?? []), 0, 5) as $ss) $sec['subsections'][] = ['heading' => $clean($ss['heading'] ?? ''), 'paragraphs' => $cl($ss['paragraphs'] ?? []), 'example' => $clean($ss['example'] ?? '')];
    if (!empty($s['figure']['items'])) $sec['figure'] = ['caption' => $clean($s['figure']['caption'] ?? ''), 'center' => $clean($s['figure']['center'] ?? ''), 'items' => array_map(fn($i) => ['label' => $clean($i['label'] ?? ''), 'text' => $clean($i['text'] ?? '')], array_slice((array)$s['figure']['items'], 0, 4))];
    if (!empty($s['table']['rows']) && !empty($s['table']['headers'])) $sec['table'] = ['caption' => $clean($s['table']['caption'] ?? ''), 'headers' => $cl($s['table']['headers']), 'rows' => array_map($cl, array_slice((array)$s['table']['rows'], 0, 8))];
    if ($wantImgs && !empty($s['image_query'])) $sec['image_query'] = idefyClean($s['image_query'], 60);
    if ($sec['heading'] !== '') $sections[] = $sec;
}
/* imagens sobre o tema (opcional): Unsplash, descarregadas e guardadas no trabalho */
$images = 0;
if ($wantImgs && UNSPLASH_API_KEY) foreach ($sections as &$sec) {
    if ($images >= 3 || empty($sec['image_query'])) continue;
    $url = getUnsplashImage($sec['image_query']); if (!$url) continue;
    $ch = curl_init(str_replace('w=1080', 'w=800', $url)); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => true]);
    $bin = curl_exec($ch); curl_close($ch);
    $info = $bin ? @getimagesizeFromString($bin) : false;
    if ($info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) && strlen($bin) < 700000) { $sec['image'] = 'data:' . $info['mime'] . ';base64,' . base64_encode($bin); $images++; }
}
unset($sec);
$spec = ['theme_key' => preg_match('/^[a-z]+$/', $d['theme_key'] ?? '') ? $d['theme_key'] : 'geral', 'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $d['color'] ?? '') ? $d['color'] : '',
    'title' => $clean($d['title'] ?? $topic), 'subtitle' => $clean($d['subtitle'] ?? ''), 'subject' => $subject ?: $clean($d['subject'] ?? ''),
    'intro' => $cl($d['intro'] ?? []), 'sections' => $sections, 'practical' => array_map(fn($x) => ['title' => $clean($x['title'] ?? ''), 'text' => $clean($x['text'] ?? '')], array_slice((array)($d['practical'] ?? []), 0, 8)),
    'conclusion' => $cl($d['conclusion'] ?? []), 'references' => $cl($d['references'] ?? []), 'final_note' => $clean($d['final_note'] ?? ''), 'form' => $form, 'pages' => $pages];
try { $db = getDBConnection(); tEnsure($db); $id = tSave($db, $uid, 'work', $spec['title'], $topic, $spec); }
catch (Throwable $e) { error_log('teacher/work: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao guardar.'], 500); }
tOut(['success' => true, 'item' => ['id' => $id, 'kind' => 'work', 'title' => $spec['title'], 'images' => $images, 'imagesAsked' => $wantImgs, 'imagesAvailable' => (bool)UNSPLASH_API_KEY]]);
