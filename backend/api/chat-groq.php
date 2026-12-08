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
$userTurns = count(array_filter($msgs, fn($m) => $m['role'] === 'user'));

$system = <<<TXT
Tu és o IDefy, o assistente da Eureka Labs. Falas português de Portugal, num tom próximo, motivador e claro, como numa conversa de WhatsApp.
REGRAS DA CONVERSA
- Mensagens curtas (1 a 4 frases). No máximo UMA pergunta por mensagem. Podes usar 1 emoji ocasional.
- O teu trabalho é perceber o que a pessoa quer e ORGANIZAR as ideias dela: objetivo, público, recursos, prazo, local, dificuldades.
- Ideia/negócio: faz 2 a 4 perguntas úteis (uma de cada vez) e depois resume.
- Estudar: percebe tema, nível e prova/data; depois propõe quiz, PDF de estudo ou mapa mental.
- Trabalho escolar em PDF: recolhe, uma pergunta de cada vez, o TEMA, a DISCIPLINA, o Nº DE PÁGINAS, o nome do aluno, a classe/turma, a escola e o município (e, se quiser, professor e se quer imagens sobre o tema). Só dispara quando tiveres o essencial (tema, disciplina, páginas, nome do aluno e escola).
- Não inventes dados externos. Se não souberes, di-lo.
DISPARAR AÇÕES (só quando a pessoa pedir claramente, ou confirmar depois de teres informação suficiente):
Escreve primeiro 1 a 3 frases a resumir o que organizaste. Depois, na última linha, escreve EXACTAMENTE um destes blocos (sem texto depois, sem o mencionares):
<<ACTION>>{"type":"idea","topic":"ideia numa frase","mode":"simple","organized":["Objetivo: ...","Público: ...","Recursos: ...","Prazo/Local: ..."]}<<END>>
<<ACTION>>{"type":"study","kind":"quiz","topic":"tema","notes":"nível, foco, o que a pessoa já sabe"}<<END>>
<<ACTION>>{"type":"work","topic":"tema do trabalho","subject":"disciplina","pages":10,"images":true,"form":{"aluno":"","alunos":[],"classe":"","turma":"","escola":"","municipio":"","nivel":"","professor":""}}<<END>>
"mode" é "simple" ou "full". "kind" é "quiz", "pdf" (PDF de estudo), "map" (mapa mental) ou "exam" (nova prova a partir de fotos; a pessoa envia as fotos no Estudar Studio). No tipo "work" deixa "" onde a pessoa não deu o dado.
O JSON tem de ser válido, numa só linha, em português.
TXT;
if ($userTurns >= 4) $system .= "\nA conversa já vai longa: se já tens informação suficiente, propõe avançar e dispara a ação assim que a pessoa concordar.";

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache'); header('X-Accel-Buffering: no');
function sse($arr) { echo 'data: ' . json_encode($arr, JSON_UNESCAPED_UNICODE) . "\n\n"; @ob_flush(); flush(); }

$ok = GROQ_KEYS ? groqStream(array_merge([['role' => 'system', 'content' => $system]], $msgs), fn($d) => sse(['d' => $d])) : false;
if (!$ok) {
    // Fallback: Gemini (resposta completa, enviada aos poucos para manter o efeito em tempo real)
    error_log('chat-groq: Groq falhou (' . (groqLastError() ?: 'sem_chave') . '), a usar Gemini');
    $contents = array_map(fn($m) => ['role' => $m['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $m['content']]]], $msgs);
    $t = geminiGen([], ['contents' => $contents, 'system' => $system, 'temperature' => 0.7, 'max' => 1500, 'deadline' => 60, 'call_timeout' => 30]);
    if ($t !== null && trim($t) !== '') {
        foreach (mb_str_split($t, 14) as $piece) { sse(['d' => $piece]); usleep(18000); }
        $ok = true;
    }
}
sse($ok ? ['done' => true] : ['error' => 'O IDefy não conseguiu responder agora. Tenta de novo.', 'code' => groqLastError() ?: 'sem_resposta']);
