<?php
/** CHAT IDEFY (Groq, streaming SSE). O front lê os pedaços em tempo real e interpreta o bloco <<ACTION>>{json}<<END>>. */
require_once '../config.php';
require_once __DIR__ . '/idefy-prompts.php';
require_once __DIR__ . '/groq.php';
$userId = requireAuth();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') idefyFail(405, 'Método não permitido');
if (!GROQ_KEYS) idefyFail(500, 'GROQ_API_KEY não configurada no servidor.');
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
- Se o pedido for sobre criar/desenvolver/aprimorar uma ideia ou negócio: faz 2 a 4 perguntas úteis (uma de cada vez) e depois resume.
- Se for sobre estudar: percebe o tema, o nível e a prova/data; depois propõe quiz, PDF de estudo ou mapa mental.
- Não inventes dados externos. Se não souberes, di-lo.
DISPARAR AÇÕES (só quando a pessoa pedir claramente, ou confirmar depois de teres informação suficiente; nunca na 1.ª mensagem se faltar contexto):
Escreve primeiro 1 a 3 frases a resumir o que organizaste e o que vais criar. Depois, na última linha, escreve EXACTAMENTE um destes blocos (sem texto depois, sem o mencionares):
<<ACTION>>{"type":"idea","topic":"ideia numa frase","mode":"simple","organized":["Objetivo: ...","Público: ...","Recursos: ...","Prazo/Local: ..."]}<<END>>
<<ACTION>>{"type":"study","kind":"quiz","topic":"tema","notes":"nível, foco, o que a pessoa já sabe"}<<END>>
"mode" é "simple" ou "full" (plano completo). "kind" é "quiz", "pdf" (PDF de estudo), "map" (mapa mental) ou "exam" (nova prova a partir de fotos de provas antigas; a pessoa envia as fotos no Estudar Studio).
O JSON tem de ser válido, numa só linha, em português. "organized" tem 3 a 8 itens curtos com as ideias dela já arrumadas.
TXT;
if ($userTurns >= 4) $system .= "\nA conversa já vai longa: se já tens informação suficiente, propõe avançar e dispara a ação assim que a pessoa concordar.";

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache'); header('X-Accel-Buffering: no');
function sse($arr) { echo 'data: ' . json_encode($arr, JSON_UNESCAPED_UNICODE) . "\n\n"; @ob_flush(); flush(); }

$ok = groqStream(array_merge([['role' => 'system', 'content' => $system]], $msgs), fn($d) => sse(['d' => $d]));
sse($ok ? ['done' => true] : ['error' => 'O IDefy não conseguiu responder agora. Tenta de novo.']);
