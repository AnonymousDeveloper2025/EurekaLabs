<?php
/** IDEFY TEACHER — biblioteca comum (tabelas, normalização de quizzes, prompts). */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../idefy-prompts.php';
require_once __DIR__ . '/../groq.php';
require_once __DIR__ . '/../gemini.php';
header('Content-Type: application/json; charset=utf-8');

function tOut($arr, $code = 200) { http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }
function tIn() { return json_decode(file_get_contents('php://input'), true) ?: []; }
function tH($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function tEnsure(PDO $db) {
    if (!$db->query("SELECT to_regclass('public.teacher_items')")->fetchColumn()) {
        $db->exec("CREATE TABLE IF NOT EXISTS teacher_items (
            id SERIAL PRIMARY KEY, user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
            kind VARCHAR(12) NOT NULL, title VARCHAR(255) NOT NULL, topic TEXT, spec TEXT NOT NULL, content TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        $db->exec("CREATE TABLE IF NOT EXISTS teacher_attempts (
            id SERIAL PRIMARY KEY, item_id INTEGER REFERENCES teacher_items(id) ON DELETE CASCADE,
            user_id INTEGER REFERENCES users(id) ON DELETE CASCADE, answers TEXT,
            score REAL, total INTEGER, result_html TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    }
    if (!$db->query("SELECT 1 FROM information_schema.columns WHERE table_name='teacher_items' AND column_name='content'")->fetchColumn())
        $db->exec('ALTER TABLE teacher_items ADD COLUMN content TEXT');
}
function tSave(PDO $db, $uid, $kind, $title, $topic, $spec, $content = null) {
    $st = $db->prepare('INSERT INTO teacher_items (user_id,kind,title,topic,spec,content) VALUES (?,?,?,?,?,?)');
    $st->execute([$uid, $kind, mb_substr($title, 0, 250), mb_substr($topic, 0, 600), json_encode($spec, JSON_UNESCAPED_UNICODE), $content]);
    return (int)$db->lastInsertId('teacher_items_id_seq');
}
function tLoad(PDO $db, $uid, $id) {
    $st = $db->prepare('SELECT * FROM teacher_items WHERE id=? AND user_id=?'); $st->execute([$id, $uid]);
    $r = $st->fetch(); if (!$r) return null;
    $r['spec'] = json_decode($r['spec'], true) ?: []; return $r;
}

/** Normaliza o JSON do modelo para o formato do quiz (com chave de respostas). */
function tNormalizeQuiz($d, $max = 20) {
    $qs = [];
    foreach (array_slice($d['questions'] ?? [], 0, $max) as $i => $q) {
        $text = idefyClean($q['q'] ?? ($q['question'] ?? ''), 700); if ($text === '') continue;
        $type = in_array($q['type'] ?? '', ['single', 'multi', 'tf', 'open'], true) ? $q['type'] : 'single';
        $opts = array_values(array_filter(array_map(fn($o) => idefyClean($o, 300), (array)($q['options'] ?? [])), fn($o) => $o !== ''));
        $ans = array_values(array_unique(array_map('intval', (array)($q['answer'] ?? []))));
        if ($type === 'tf') { $opts = ['Verdadeiro', 'Falso']; $ans = [($ans[0] ?? 0) === 1 ? 1 : 0]; }
        if (in_array($type, ['single', 'multi'], true)) {
            $opts = array_slice($opts, 0, 6);
            $ans = array_values(array_filter($ans, fn($a) => $a >= 0 && $a < count($opts)));
            if (count($opts) < 2 || !$ans) continue;
            if ($type === 'single') $ans = [$ans[0]];
        }
        $qs[] = ['id' => 'q' . ($i + 1), 'type' => $type, 'q' => $text, 'options' => $type === 'open' ? [] : $opts, 'answer' => $type === 'open' ? [] : $ans,
                 'model_answer' => idefyClean($q['model_answer'] ?? '', 900), 'explanation' => idefyClean($q['explanation'] ?? '', 700)];
    }
    return $qs ? ['title' => idefyClean($d['title'] ?? 'Quiz', 160) ?: 'Quiz', 'subject' => idefyClean($d['subject'] ?? '', 120), 'instructions' => idefyClean($d['instructions'] ?? '', 400), 'questions' => $qs] : null;
}
function tQuizSchema() {
    return 'Responde APENAS com JSON válido: {"title":"...","subject":"...","instructions":"...","questions":[{"type":"single|multi|tf|open","q":"enunciado","options":["...","..."],"answer":[índices certos a começar em 0],"model_answer":"(só open)","explanation":"porque é que está certo"}]}. '
         . '"single" = 1 certa entre 4 opções; "multi" = 2 ou mais certas entre 4 a 5 opções (o aluno tem de marcar todas); "tf" = verdadeiro/falso (answer [0] se verdadeiro, [1] se falso; sem options); "open" = resposta curta, sem options, com model_answer. Mistura os tipos, varia a posição da resposta certa, escreve em português de Portugal, sem repetir perguntas.';
}


/* ===================== HTML + CSS gerado pelo Gemini ===================== */
function tDom($html) {
    $html = trim(preg_replace('/^```(?:html)?\s*|```\s*$/i', '', trim($html)));
    $a = strpos($html, '<'); $b = strrpos($html, '>');
    if ($a === false || $b === false) return null;
    $html = substr($html, $a, $b - $a + 1);
    $d = new DOMDocument(); libxml_use_internal_errors(true);
    $d->loadHTML('<?xml encoding="utf-8"?><div id="__r">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors(); return $d;
}
function tCls($xp, $cls, $ctx = null) {
    $q = ($ctx ? './/' : '//') . "*[contains(concat(' ',normalize-space(@class),' '),' $cls ')]";
    $out = []; foreach ($xp->query($q, $ctx) as $n) $out[] = $n; return $out;
}
function tTxt($n) { return $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : ''; }
function tOwn($li) { $t = ''; foreach ($li->childNodes as $c) if ($c->nodeType === XML_TEXT_NODE || ($c->nodeType === XML_ELEMENT_NODE && !in_array(strtolower($c->nodeName), ['ul', 'ol']))) $t .= $c->textContent; return trim(preg_replace('/\s+/u', ' ', $t)); }
function tFirst($xp, $cls, $ctx) { $r = tCls($xp, $cls, $ctx); return $r ? $r[0] : null; }
/** Remove tudo o que é perigoso e devolve o HTML interno. $strip = atributos a remover (chave de respostas). */
function tOutHtml($d, $strip = []) {
    $xp = new DOMXPath($d);
    foreach (['script', 'iframe', 'object', 'embed', 'link', 'meta', 'base', 'form', 'frame', 'frameset'] as $tag)
        foreach (iterator_to_array($xp->query("//{$tag}")) as $n) $n->parentNode->removeChild($n);
    foreach ($xp->query('//*') as $n) {
        foreach (iterator_to_array($n->attributes) as $at) {
            $name = strtolower($at->name); $v = strtolower($at->value);
            if (strncmp($name, 'on', 2) === 0 || in_array($name, $strip, true)) { $n->removeAttribute($at->name); continue; }
            if (in_array($name, ['href', 'src', 'xlink:href', 'action'], true) && preg_match('/^\s*(javascript|data:text|vbscript)/', $v)) $n->removeAttribute($at->name);
            if ($name === 'style' && preg_match('/expression|url\s*\(|@import|position\s*:\s*fixed/', $v)) $n->removeAttribute('style');
        }
    }
    foreach ($xp->query('//style') as $st) {
        $c = preg_replace(['/@import[^;]*;?/i', '/expression\s*\(/i', '/url\s*\([^)]*\)/i', '/-moz-binding[^;}]*/i', '/behavior\s*:[^;}]*/i', '/position\s*:\s*fixed/i'], ['', '', 'none', '', '', 'position:relative'], $st->textContent);
        $st->nodeValue = ''; $st->appendChild($d->createTextNode($c));
    }
    $root = $xp->query("//div[@id='__r']")->item(0); $out = '';
    foreach ($root->childNodes as $c) $out .= $d->saveHTML($c);
    return trim($out);
}

function tParseQuizHtml($html, $max = 20) {
    $d = tDom($html); if (!$d) return null; $xp = new DOMXPath($d);
    $qs = [];
    foreach (tCls($xp, 'tq') as $sec) {
        $qn = tFirst($xp, 'tq-q', $sec); $opts = []; $labels = tCls($xp, 'tq-opt', $sec);
        foreach ($labels as $l) $opts[] = tTxt($l);
        $ta = $sec->getElementsByTagName('textarea')->length > 0; $cb = false;
        foreach ($sec->getElementsByTagName('input') as $in) if (strtolower($in->getAttribute('type')) === 'checkbox') $cb = true;
        $type = $sec->getAttribute('data-type');
        if (!in_array($type, ['single', 'multi', 'tf', 'open'], true)) $type = $ta ? 'open' : ($cb ? 'multi' : (count($opts) === 2 && preg_match('/verdadeiro|falso/i', implode(' ', $opts)) ? 'tf' : 'single'));
        $cand = ['q' => $qn ? tTxt($qn) : '', 'type' => $type, 'options' => $opts, 'answer' => array_map('intval', array_filter(explode(',', $sec->getAttribute('data-answer')), 'strlen')),
                 'model_answer' => $sec->getAttribute('data-model'), 'explanation' => $sec->getAttribute('data-explain')];
        $n = tNormalizeQuiz(['questions' => [$cand]], 1);
        if (!$n) { $sec->parentNode->removeChild($sec); continue; }
        $q = $n['questions'][0]; $q['id'] = 'q' . (count($qs) + 1);
        $sec->setAttribute('data-id', $q['id']); $sec->setAttribute('data-type', $q['type']);
        foreach ($labels as $k => $l) foreach ($l->getElementsByTagName('input') as $in) { $in->setAttribute('name', $q['id']); $in->setAttribute('value', (string)$k); }
        foreach ($sec->getElementsByTagName('textarea') as $t) $t->setAttribute('name', $q['id']);
        $qs[] = $q; if (count($qs) >= $max) break;
    }
    if (count($qs) < 3) return null;
    $title = tTxt(tFirst($xp, 'tq-title', null)) ?: 'Quiz'; $sub = tTxt(tFirst($xp, 'tq-sub', null));
    return [['title' => mb_substr($title, 0, 160), 'subject' => '', 'instructions' => mb_substr($sub, 0, 400), 'questions' => $qs], tOutHtml($d, ['data-answer', 'data-explain', 'data-model'])];
}
function tParseMapHtml($html) {
    $d = tDom($html); if (!$d) return null; $xp = new DOMXPath($d);
    $center = tTxt(tFirst($xp, 'mm-center', null)); $br = [];
    foreach (tCls($xp, 'mm-branch') as $b) {
        $kids = [];
        foreach (tCls($xp, 'mm-child', $b) as $c) {
            $leaf = []; foreach (tCls($xp, 'mm-leaf', $c) as $l) $leaf[] = tOwn($l);
            $kids[] = ['title' => tOwn($c), 'children' => array_slice(array_filter($leaf), 0, 6)];
        }
        $t = tTxt(tFirst($xp, 'mm-title', $b)); if ($t === '') continue;
        $br[] = ['title' => $t, 'color' => $b->getAttribute('data-color'), 'children' => array_slice(array_filter($kids, fn($k) => $k['title'] !== ''), 0, 8)];
    }
    if ($center === '' || count($br) < 2) return null;
    return [['title' => $center, 'center' => $center, 'branches' => $br], tOutHtml($d)];
}
function tParseStudyHtml($html) {
    $d = tDom($html); if (!$d) return null; $xp = new DOMXPath($d);
    $s = ['title' => tTxt(tFirst($xp, 'st-title', null)), 'subtitle' => tTxt(tFirst($xp, 'st-sub', null)), 'summary' => tTxt(tFirst($xp, 'st-summary', null)),
          'key_concepts' => [], 'sections' => [], 'mnemonics' => [], 'flashcards' => [], 'quick_check' => [], 'plan' => []];
    foreach (tCls($xp, 'st-concept') as $c) $s['key_concepts'][] = ['term' => tTxt(tFirst($xp, 'st-term', $c)), 'def' => tTxt(tFirst($xp, 'st-def', $c))];
    foreach (tCls($xp, 'st-sec') as $sec) {
        $bl = []; foreach ($sec->getElementsByTagName('li') as $li) $bl[] = tTxt($li);
        $s['sections'][] = ['heading' => tTxt(tFirst($xp, 'st-h', $sec)), 'cue' => tTxt(tFirst($xp, 'st-cue', $sec)), 'bullets' => $bl, 'example' => tTxt(tFirst($xp, 'st-ex', $sec))];
    }
    foreach (tCls($xp, 'st-mn') as $m) $s['mnemonics'][] = tTxt($m);
    foreach (tCls($xp, 'st-flash') as $f) $s['flashcards'][] = ['q' => tTxt(tFirst($xp, 'st-fq', $f)), 'a' => tTxt(tFirst($xp, 'st-fa', $f))];
    foreach (tCls($xp, 'st-check') as $f) $s['quick_check'][] = ['q' => tTxt(tFirst($xp, 'st-cq', $f)), 'a' => tTxt(tFirst($xp, 'st-ca', $f))];
    foreach (tCls($xp, 'st-day') as $f) $s['plan'][] = ['day' => tTxt(tFirst($xp, 'st-d', $f)), 'task' => tTxt(tFirst($xp, 'st-t', $f))];
    if ($s['title'] === '' || count($s['sections']) < 2) return null;
    return [$s, tOutHtml($d)];
}
function tDesign($topic) {
    return "DESIGN: escolhe uma paleta de cores coerente com o tema \"$topic\" (ex.: saúde = verdes/azul-turquesa; direito = azul-marinho e dourado; história = castanhos; tecnologia = azul/ciano). "
         . "O fundo da página é ESCURO (#0b1120): usa fundos de cartões translúcidos/escuros, texto claro (#f1f5f9) e cores vivas para destaques. Cantos arredondados, espaçamento generoso, boa leitura em telemóvel (largura 360px), sem larguras fixas em px acima de 100%. "
         . "Inclui um bloco <style> com TODO o CSS (classes exatamente como indicado + podes acrescentar outras). Sem JavaScript, sem imagens externas, sem @import, sem position:fixed, sem <html>/<body>/markdown. Devolve APENAS o fragmento HTML.";
}
function tPromptQuiz($ctx, $count, $diff) {
    return "És um professor experiente e designer web. Cria um quiz de $count perguntas, dificuldade $diff, em português de Portugal.\n$ctx\n" . tDesign($ctx)
      . "\nESTRUTURA OBRIGATÓRIA: <div class=\"tq-wrap\"><header class=\"tq-head\"><h2 class=\"tq-title\">título</h2><p class=\"tq-sub\">instruções curtas</p></header> seguido de $count blocos "
      . "<section class=\"tq\" data-id=\"q1\" data-type=\"single|multi|tf|open\" data-answer=\"1\" data-explain=\"porque está certo\" data-model=\"resposta modelo (só open)\"><h3 class=\"tq-q\">enunciado</h3> ... </section>. "
      . "single: 4 opções <label class=\"tq-opt\"><input type=\"radio\" name=\"q1\" value=\"0\"><span>texto</span></label> (value = índice a partir de 0; data-answer = índice certo). "
      . "multi: 4 a 5 opções com <input type=\"checkbox\" ...>, 2 ou mais certas (data-answer=\"0,2\"). tf: exatamente 2 opções Verdadeiro (value 0) e Falso (value 1), data-answer \"0\" ou \"1\". "
      . "open: <textarea class=\"tq-open\" name=\"q1\" placeholder=\"Escreve a tua resposta…\"></textarea> e data-model. Mistura os tipos, varia a posição da resposta certa, sem perguntas repetidas. Escapa os \" dentro de atributos como &quot;. Estiliza também .tq-opt:has(input:checked) e .tq-opt.sel.";
}
function tPromptStudy($ctx) {
    return "És um professor que prepara um resumo de estudo estilo caderno, em português de Portugal, rigoroso e sem inventar factos.\n$ctx\n" . tDesign($ctx)
      . "\nESTRUTURA OBRIGATÓRIA dentro de <div class=\"st\">: <div class=\"st-hero\"><h1 class=\"st-title\">..</h1><p class=\"st-sub\">..</p></div>; <p class=\"st-summary\">resumo de 4 a 6 frases</p>; "
      . "6 a 10 x <div class=\"st-concept\"><b class=\"st-term\">termo</b><span class=\"st-def\">definição</span></div>; "
      . "3 a 6 x <section class=\"st-sec\"><h2 class=\"st-h\">título</h2><p class=\"st-cue\">pergunta-chave</p><ul><li>ponto</li>(3 a 6)</ul><div class=\"st-ex\">exemplo prático</div></section>; "
      . "2 a 4 x <div class=\"st-mn\">truque de memória</div>; 8 a 12 x <div class=\"st-flash\"><div class=\"st-fq\">pergunta</div><div class=\"st-fa\">resposta</div></div>; "
      . "4 a 6 x <div class=\"st-check\"><div class=\"st-cq\">pergunta</div><div class=\"st-ca\">resposta</div></div>; 5 a 7 x <div class=\"st-day\"><b class=\"st-d\">Dia 1</b><span class=\"st-t\">tarefa</span></div>.";
}
function tPromptMap($ctx) {
    return "Cria um mapa mental completo e bem organizado, em português de Portugal.\n$ctx\n" . tDesign($ctx)
      . "\nESTRUTURA OBRIGATÓRIA: <div class=\"mm\"><div class=\"mm-center\">ideia central curta</div> e 4 a 7 x <div class=\"mm-branch\" data-color=\"azul|laranja|verde|rosa|amarelo\"><div class=\"mm-title\">ramo</div><ul class=\"mm-list\"><li class=\"mm-child\">sub-ramo<ul><li class=\"mm-leaf\">detalhe curto</li></ul></li> (2 a 4 sub-ramos)</ul></div>. "
      . "Textos curtos (máx. 8 palavras). Desenha ligações visuais com CSS (linhas/bordas coloridas por ramo) e dispõe os ramos em grelha responsiva (1 coluna no telemóvel, 2 a 3 em ecrãs largos), com o nó central em destaque no topo.";
}
/** Gera HTML com o Gemini, valida com o parser e tenta 2 vezes. Devolve [spec, htmlSeguro] ou null. */
function tGenHtml($prompt, $parser, $parts = null, $opt = []) {
    for ($try = 0; $try < 2; $try++) {
        $p = $parts ?: [['text' => $prompt]];
        if ($try === 1) { if ($parts) $p[0]['text'] .= "\nATENÇÃO: a resposta anterior não seguiu a estrutura obrigatória. Segue EXACTAMENTE as classes pedidas."; else $p = [['text' => $prompt . "\nATENÇÃO: a resposta anterior não seguiu a estrutura obrigatória. Segue EXACTAMENTE as classes pedidas."]]; }
        $raw = geminiGen($p, ['max' => 14000, 'temperature' => 0.55, 'deadline' => $opt['deadline'] ?? 100, 'call_timeout' => 120]);
        if ($raw === null) continue;
        $r = $parser($raw); if ($r) return $r;
        error_log('teacher: HTML do Gemini fora do formato (tentativa ' . ($try + 1) . ')');
    }
    return null;
}
