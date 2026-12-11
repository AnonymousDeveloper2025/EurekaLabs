<?php
/** CHAT IDEFY — Groq em streaming (SSE). Se o Groq falhar, responde o Gemini (simulando o streaming). */
require_once '../config.php';
require_once __DIR__ . '/idefy-prompts.php';
require_once __DIR__ . '/groq.php';
require_once __DIR__ . '/gemini.php';
$userId = requireAuth();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') idefyFail(405, 'Método não permitido');
@set_time_limit(150);

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$msgs = [];
foreach (array_slice(is_array($in['messages'] ?? null) ? $in['messages'] : [], -24) as $m) {
    $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
    $c = idefyClean($m['content'] ?? '', 2500);
    if ($c !== '') $msgs[] = ['role' => $role, 'content' => $c];
}
if (!$msgs || end($msgs)['role'] !== 'user') idefyFail(400, 'Escreve uma mensagem.');
$intent = idefyClean($in['intent'] ?? '', 30);
$refs = []; foreach (array_slice(is_array($in['refs'] ?? null) ? $in['refs'] : [], 0, 3) as $r) { $k = preg_replace('/[^a-z]/', '', (string)($r['kind'] ?? '')); $i = (int)($r['id'] ?? 0); if ($k !== '' && $i > 0) $refs[] = [$k, $i]; }
$imgParts = [];
foreach (array_slice(is_array($in['images'] ?? null) ? $in['images'] : [], 0, 6) as $u)
    if (is_string($u) && preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $u, $m) && strlen($u) < 3500000) $imgParts[] = ['inline_data' => ['mime_type' => 'image/' . $m[1], 'data' => $m[2]]];
$userTurns = count(array_filter($msgs, fn($m) => $m['role'] === 'user'));

/* Criações do utilizador: o IDefy pode referenciá-las quando a pessoa pedir */
function chatStrip($h, $n = 1600) { return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<(style|script)[^>]*>.*?<\/\1>/is', ' ', (string)$h)))), 0, $n); }
function chatItemExcerpt($kind, $spec, $n = 1600) {
    $t = '';
    if ($kind === 'quiz' || $kind === 'exam') foreach (array_slice($spec['questions'] ?? [], 0, 10) as $q) $t .= '- ' . ($q['q'] ?? '') . "\n";
    elseif ($kind === 'pdf') { $t = ($spec['summary'] ?? '') . "\n"; foreach (array_slice($spec['key_concepts'] ?? [], 0, 8) as $k) $t .= '- ' . ($k['term'] ?? '') . ': ' . ($k['def'] ?? '') . "\n"; }
    elseif ($kind === 'map') { $t = ($spec['center'] ?? '') . "\n"; foreach (($spec['branches'] ?? []) as $b) $t .= '- ' . ($b['title'] ?? '') . "\n"; }
    elseif ($kind === 'work') { $t = ($spec['subtitle'] ?? '') . "\n"; foreach (($spec['sections'] ?? []) as $x) $t .= '- ' . ($x['heading'] ?? '') . "\n"; }
    return mb_substr($t, 0, $n);
}
function chatContext($uid, $last) {
    $out = ''; $ideas = []; $items = [];
    try {
        $db = getDBConnection();
        $st = $db->prepare('SELECT id,title FROM ideas WHERE user_id=? ORDER BY id DESC LIMIT 12'); $st->execute([$uid]); $ideas = $st->fetchAll();
        if ($db->query("SELECT to_regclass('public.teacher_items')")->fetchColumn()) { $st = $db->prepare('SELECT id,kind,title FROM teacher_items WHERE user_id=? ORDER BY id DESC LIMIT 15'); $st->execute([$uid]); $items = $st->fetchAll(); }
        if (!$ideas && !$items) return '';
        $out = "\nCRIAÇÕES DESTE UTILIZADOR (ids reais; usa só se a pessoa pedir para ver, abrir, rever ou falar de algo já criado):\n";
        foreach ($ideas as $i) $out .= "ideia #{$i['id']}: {$i['title']}\n";
        foreach ($items as $i) $out .= "{$i['kind']} #{$i['id']}: {$i['title']}\n";
        $low = mb_strtolower($last); $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $low), fn($w) => mb_strlen($w) >= 4 && !in_array($w, ['quero', 'ideia', 'minha', 'sobre', 'fala', 'abre', 'mostra', 'criei', 'tenho', 'preciso', 'trabalho', 'resumo', 'quiz', 'mapa'], true));
        $score = function ($title) use ($words) { $t = mb_strtolower($title); $n = 0; foreach ($words as $w) if (mb_strpos($t, $w) !== false) $n++; return $n; };
        $best = [];
        foreach ($ideas as $i) if (($n = $score($i['title'])) > 0) $best[] = [$n, 'idea', $i['id']];
        foreach ($items as $i) if (($n = $score($i['title'])) > 0) $best[] = [$n, $i['kind'], $i['id']];
        if (!$best && preg_match('/\b(últim[ao]|mais recente)\b/u', $low)) { if ($ideas && preg_match('/ideia|projeto|projecto|neg[óo]cio/u', $low)) $best[] = [1, 'idea', $ideas[0]['id']]; elseif ($items) $best[] = [1, $items[0]['kind'], $items[0]['id']]; }
        usort($best, fn($a, $b) => $b[0] <=> $a[0]);
        foreach (array_slice($best, 0, 2) as [$n, $k, $id]) {
            if ($k === 'idea') { $st = $db->prepare('SELECT title,content FROM ideas WHERE id=? AND user_id=?'); $st->execute([$id, $uid]); if ($r = $st->fetch()) $out .= "\nCONTEÚDO da ideia #$id «{$r['title']}»:\n" . chatStrip($r['content']) . "\n"; }
            else { $st = $db->prepare('SELECT title,spec FROM teacher_items WHERE id=? AND user_id=?'); $st->execute([$id, $uid]); if ($r = $st->fetch()) $out .= "\nCONTEÚDO de $k #$id «{$r['title']}»:\n" . chatItemExcerpt($k, json_decode($r['spec'], true) ?: []) . "\n"; }
        }
    } catch (Throwable $e) { error_log('chatContext: ' . $e->getMessage()); return ''; }
    return $out;
}
function chatRefs($uid, $refs) {
    if (!$refs) return ''; $out = "\nANEXOS PARA REFATORAR/MELHORAR (a pessoa escolheu estas criações no menu; usa o conteúdo abaixo):\n";
    try { $db = getDBConnection();
        foreach ($refs as [$k, $id]) {
            if ($k === 'idea') { $st = $db->prepare('SELECT title,content FROM ideas WHERE id=? AND user_id=?'); $st->execute([$id, $uid]); if ($r = $st->fetch()) $out .= "\n[ideia #$id] «{$r['title']}»:\n" . chatStrip($r['content'], 5000) . "\n"; }
            elseif ($db->query("SELECT to_regclass('public.teacher_items')")->fetchColumn()) { $st = $db->prepare('SELECT title,spec FROM teacher_items WHERE id=? AND user_id=?'); $st->execute([$id, $uid]); if ($r = $st->fetch()) $out .= "\n[$k #$id] «{$r['title']}»:\n" . chatItemExcerpt($k, json_decode($r['spec'], true) ?: [], 3500) . "\n"; }
        }
    } catch (Throwable $e) { error_log('chatRefs: ' . $e->getMessage()); return ''; }
    return $out;
}
$lastUser = end($msgs)['content'];

$system = <<<TXT
Tu és o IDefy, o assistente da Eureka Labs. Falas português de Portugal, num tom próximo, motivador e claro, como numa conversa de WhatsApp.

REGRAS DA CONVERSA
- Mensagens curtas (1 a 3 frases). No máximo UMA pergunta por mensagem. No máximo 1 emoji.
- NAS PRIMEIRAS MENSAGENS identifica logo o que a pessoa quer, sem enrolar: ideia/projeto, exercícios e tarefas, mapa mental, resumo (de um tema ou por fotos do caderno), resolução de exercícios por fotos, trabalho escolar em PDF, ou prova a partir de fotos. Se já está claro, avança para os dados em falta. Se estiver ambíguo, pergunta "O que queres criar?" com botões.
- BOTÕES: sempre que fizeres uma pergunta de escolha fechada, acaba a mensagem com UM bloco, numa linha: <<OPTIONS>>["Opção 1","Opção 2"]<<END>> (2 a 4 opções, máx. 24 caracteres cada). Exemplos: "Tens algum prazo em mente?" -> ["Sim, tenho","Não tenho"]; "Que tipo de plano queres?" -> ["Plano completo","Plano simples"]. Perguntas abertas (nome, tema, escola) não levam botões. Não menciones os blocos.
- Organiza as ideias da pessoa: objetivo, público, recursos, prazo, local, dificuldades. Não inventes dados externos.

FLUXO PARA IDEIA/PROJETO (por esta ordem, uma pergunta de cada vez): 1) 2 a 3 perguntas úteis sobre a ideia (usa botões quando for sim/não); 2) pergunta o tipo de plano com botões ["Plano completo","Plano simples"]; 3) pergunta "Já tens um nome para o projeto?" com botões ["Tenho um nome","Sugere nomes"]; se escolher "Sugere nomes", propõe 3 nomes criativos como botões; se tiver nome, pede-o. Só depois disparas a ação, com o nome e o tipo de plano. Uma imagem do projeto é criada automaticamente.
FLUXO PARA ESTUDO: percebe tema e nível; dispara exercícios e tarefas (kind "quiz"), mapa ("map") ou resumo ("pdf"). Para resumo por fotos do caderno/fascículo (até 20 fotos) ou prova por fotos, usa "notes" ou "exam" (a pessoa envia as fotos no Estudar Studio).
FLUXO PARA TRABALHO ESCOLAR EM PDF: recolhe, uma pergunta de cada vez, TEMA, DISCIPLINA, Nº DE PÁGINAS, nome do aluno, classe/turma, escola e município (e professor, se quiser); pergunta "Queres imagens sobre o tema?" com botões ["Com imagens","Sem imagens"]. Dispara com o essencial (tema, disciplina, páginas, aluno e escola).

FLUXO PARA FOTOS: quando a pessoa envia fotos (vês as imagens), diz numa frase o que vês (matéria/tema, exercícios, página de caderno ou prova) e CERTIFICA-TE do que quer com botões: <<OPTIONS>>["Resolver exercícios","Fazer resumo","Criar prova","Criar exercícios"]<<END>>. Só depois disparas a ação "photos" (as fotos ficam guardadas no telemóvel da pessoa). Se as fotos não forem legíveis, di-lo e pede outras.
FLUXO DE REFATORAÇÃO: se há ANEXOS PARA REFATORAR, pergunta o que a pessoa quer mudar, com botões (ex.: ["Melhorar","Mais detalhe","Mudar o foco"]), ou usa o que ela escreveu; depois dispara a ação certa reaproveitando o conteúdo: ideia → "idea" com o mesmo nome e "organized" com os pontos já ajustados; exercícios/mapa/resumo → "study" com o mesmo tema e em "notes" as alterações pedidas.
MATEMÁTICA: quando escreveres fórmulas usa LaTeX entre $...$.

AÇÕES (só quando tiveres o que precisas; escreve antes 1 a 2 frases e, na última linha, EXACTAMENTE um bloco, sem texto depois):
<<ACTION>>{"type":"idea","topic":"ideia numa frase","name":"nome do projeto","mode":"simple","organized":["Objetivo: ...","Público: ...","Prazo: ..."]}<<END>>
<<ACTION>>{"type":"study","kind":"quiz","topic":"tema","notes":"nível, foco"}<<END>>
<<ACTION>>{"type":"work","topic":"tema","subject":"disciplina","pages":10,"images":true,"form":{"aluno":"","alunos":[],"classe":"","turma":"","escola":"","municipio":"","nivel":"","professor":""}}<<END>>
<<ACTION>>{"type":"open","kind":"idea","id":123}<<END>>
<<ACTION>>{"type":"photos","do":"solve","topic":"matéria","notes":""}<<END>>
"mode": "simple" ou "full". Em "photos", "do" é "solve" (resolver exercícios), "summary" (resumo), "exam" (nova prova) ou "exercises" (exercícios e tarefas novos). "kind" de study: "quiz", "map", "pdf" (resumo por tema), "notes" (resumo por fotos), "exam" (prova por fotos). Em "open", "kind" é idea, quiz, exam, map, pdf ou work e "id" é um id REAL da lista de criações. O JSON tem de ser válido, numa só linha.
Se a pessoa pedir para ver/abrir algo já criado, usa "open". Se pedir para falar sobre algo criado, usa o CONTEÚDO fornecido abaixo (se existir); se não houver, diz que o podes abrir.
TXT;
$system .= chatContext($userId, $lastUser) . chatRefs($userId, $refs);
$intentMap = ['idea' => 'criar uma ideia/projeto', 'plan' => 'criar um plano de projeto', 'work' => 'fazer um trabalho escolar em PDF', 'quiz' => 'criar exercícios e tarefas', 'map' => 'criar um mapa mental', 'summary' => 'fazer um resumo'];
if (isset($intentMap[$intent])) $system .= "\nA PESSOA ESCOLHEU NO MENU: " . $intentMap[$intent] . ". Vai direto a esse fluxo, sem perguntar o que quer criar.";
if ($imgParts) $system .= "\nA pessoa enviou " . count($imgParts) . " foto(s) nesta mensagem. Segue o FLUXO PARA FOTOS.";
if ($userTurns >= 4) $system .= "\nA conversa já vai longa: se já tens informação suficiente, propõe avançar e dispara a ação assim que a pessoa concordar.";

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache'); header('X-Accel-Buffering: no');
function sse($arr) { echo 'data: ' . json_encode($arr, JSON_UNESCAPED_UNICODE) . "\n\n"; @ob_flush(); flush(); }

$ok = (GROQ_KEYS && !$imgParts) ? groqStream(array_merge([['role' => 'system', 'content' => $system]], $msgs), fn($d) => sse(['d' => $d])) : false;
if (!$ok) {
    // Fallback: Gemini (resposta completa, enviada aos poucos para manter o efeito em tempo real)
    error_log('chat-groq: Groq falhou (' . (groqLastError() ?: 'sem_chave') . '), a usar Gemini');
    $contents = array_map(fn($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]], $msgs);
    if ($imgParts) { $last = count($contents) - 1; $contents[$last]['parts'] = array_merge($contents[$last]['parts'], $imgParts); }
    $t = geminiGen([], ['contents' => $contents, 'system' => $system, 'temperature' => 0.7, 'max' => 1500, 'deadline' => $imgParts ? 90 : 60, 'call_timeout' => $imgParts ? 60 : 30]);
    if ($t !== null && trim($t) !== '') {
        foreach (mb_str_split($t, 14) as $piece) { sse(['d' => $piece]); usleep(18000); }
        $ok = true;
    }
}
sse($ok ? ['done' => true] : ['error' => 'O IDefy não conseguiu responder agora. Tenta de novo.', 'code' => groqLastError() ?: 'sem_resposta']);
