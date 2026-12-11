<?php
/**
 * PDF do IDefy Teacher (mPDF). Visual PRÓPRIO, bem diferente do PDF das ideias:
 *  - guia de estudo ("pdf"): caderno Cornell — capa teal, margem de dicas, marcador amarelo, flashcards e plano de revisão;
 *  - quiz/prova ("quiz","exam"): folha de prova com cabeçalho Nome/Data/Nota, ☐ nas opções, linhas de resposta e gabarito no fim.
 */
@ini_set('display_errors', '0'); @ini_set('memory_limit', '256M'); @set_time_limit(120); ob_start();
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/work-pdf-lib.php';
use Mpdf\Mpdf; use Mpdf\Output\Destination;

$in = tIn(); $id = (int)($in['id'] ?? 0);
if (!empty($in['token'])) {
    require_once __DIR__ . '/../share-lib.php';
    $sdb = getDBConnection(); $sh = shResolve($sdb, (string)$in['token']);
    if (!$sh || $sh['kind'] !== 'item') { while (ob_get_level()) ob_end_clean(); tOut(['success' => false, 'message' => 'Link inválido ou expirado.'], 403); }
    $uid = (int)$sh['user_id']; $id = (int)$sh['ref_id'];
} else { $uid = requireAuth(); } $withKey = !isset($in['key']) || !empty($in['key']);
function tPdfStudy($s, $title) {
    $h = '<table width="100%" cellpadding="0" cellspacing="0"><tr><td style="background:#0f766e;color:#fff;padding:34px 30px">'
       . '<div style="font-size:10pt;letter-spacing:3px;color:#fde68a">CADERNO DE ESTUDO · IDEFY TEACHER</div>'
       . '<div style="font-size:26pt;font-weight:bold;margin-top:8px;line-height:1.15">' . tHm($title) . '</div>'
       . '<div style="font-size:12pt;color:#ccfbf1;margin-top:8px">' . tHm($s['subtitle'] ?? '') . '</div></td></tr></table>';
    $h .= '<div class="sum"><b>RESUMO RÁPIDO</b><br>' . tHm($s['summary'] ?? '') . '</div>';
    if (!empty($s['key_concepts'])) {
        $h .= '<h2>Conceitos-chave</h2><table class="g" width="100%" cellpadding="6">';
        foreach ($s['key_concepts'] as $k) $h .= '<tr><td width="30%" class="term"><span class="hl">' . tHm($k['term'] ?? '') . '</span></td><td>' . tHm($k['def'] ?? '') . '</td></tr>';
        $h .= '</table>';
    }
    foreach (($s['sections'] ?? []) as $i => $sec) {
        $h .= '<h2>' . ($i + 1) . '. ' . tHm($sec['heading'] ?? '') . '</h2><table class="cn" width="100%" cellpadding="9" cellspacing="0"><tr>'
           . '<td width="28%" class="cue"><b>DICA</b><br>' . tHm($sec['cue'] ?? 'O que preciso de saber?') . '</td><td class="notes"><ul>';
        foreach (($sec['bullets'] ?? []) as $b) $h .= '<li>' . tHm($b) . '</li>';
        $h .= '</ul>' . (!empty($sec['example']) ? '<div class="ex"><b>Exemplo:</b> ' . tHm($sec['example']) . '</div>' : '') . '</td></tr></table>';
    }
    if (!empty($s['mnemonics'])) { $h .= '<h2>Truques de memória</h2>'; foreach ($s['mnemonics'] as $m) $h .= '<div class="mn">★ ' . tHm($m) . '</div>'; }
    if (!empty($s['flashcards'])) {
        $h .= '<pagebreak /><h2>Flashcards (recorta ou testa-te)</h2><table width="100%" cellpadding="0" cellspacing="8">'; $c = 0;
        foreach ($s['flashcards'] as $f) {
            if ($c % 2 === 0) $h .= '<tr>';
            $h .= '<td width="50%" class="fc"><div class="fq">' . tHm($f['q'] ?? '') . '</div><div class="fa">' . tHm($f['a'] ?? '') . '</div></td>';
            if ($c % 2 === 1) $h .= '</tr>'; $c++;
        }
        if ($c % 2 === 1) $h .= '<td></td></tr>'; $h .= '</table>';
    }
    if (!empty($s['quick_check'])) {
        $h .= '<h2>Teste-relâmpago</h2>'; foreach ($s['quick_check'] as $i => $q) $h .= '<p><b>' . ($i + 1) . '. ' . tHm($q['q'] ?? '') . '</b><br><span class="ans">→ ' . tHm($q['a'] ?? '') . '</span></p>';
    }
    if (!empty($s['plan'])) {
        $h .= '<h2>Plano de revisão</h2><table class="g" width="100%" cellpadding="6">';
        foreach ($s['plan'] as $p) $h .= '<tr><td width="18%" class="term"><b>' . tHm($p['day'] ?? '') . '</b></td><td>☐ ' . tHm($p['task'] ?? '') . '</td></tr>';
        $h .= '</table>';
    }
    $css = 'body{font-family:dejavusans;font-size:10pt;color:#12343b;line-height:1.5}h2{font-size:14pt;color:#0f766e;border-bottom:2px solid #f59e0b;padding-bottom:3px;margin:18px 0 8px}'
         . '.sum{background:#fef9c3;border-left:6px solid #f59e0b;padding:10px 14px;margin:16px 0}.hl{background-color:#fde68a;font-weight:bold}.g td{border-bottom:1px dotted #99b6b2}'
         . '.cn{border:1px solid #0f766e}.cue{background:#ecfdf5;border-right:2px solid #f59e0b;color:#115e59;font-size:9pt}.notes ul{margin:0;padding-left:14px}.ex{margin-top:6px;background:#f0fdfa;padding:6px 8px;border-left:3px solid #14b8a6}'
         . '.mn{background:#fff7ed;border:1px dashed #fb923c;padding:6px 10px;margin:4px 0}.fc{border:1.5px dashed #0f766e;background:#ffffff;padding:10px;vertical-align:top}.fq{font-weight:bold;color:#0f766e;margin-bottom:6px}.fa{font-size:9pt}.ans{color:#0f766e}';
    return [$css, $h, 'Caderno de estudo · ' . $title];
}
function tPdfQuiz($s, $title, $withKey) {
    $h = '<table width="100%" cellpadding="6" style="border:2px solid #111"><tr><td width="60%"><b style="font-size:17pt">' . tHm($title) . '</b><br>' . tHm($s['subject'] ?? '') . '</td>'
       . '<td>Nome: ______________________<br>Data: ____ / ____ / ______<br>Nota: ________</td></tr></table>';
    if (!empty($s['instructions'])) $h .= '<p class="ins"><b>Instruções:</b> ' . tHm($s['instructions']) . '</p>';
    $lt = ['A', 'B', 'C', 'D', 'E', 'F'];
    foreach ($s['questions'] as $n => $q) {
        $h .= '<div class="q"><b>' . ($n + 1) . '.</b> ' . tHm($q['q']) . '<br>';
        if ($q['type'] === 'multi') $h .= '<i class="ht">(Assinala todas as opções corretas)</i><br>';
        foreach ($q['options'] as $i => $o) $h .= '<span class="op">☐ ' . ($q['type'] === 'tf' ? '' : $lt[$i] . ') ') . tHm($o) . '</span><br>';
        if ($q['type'] === 'open') $h .= '<div class="ln"></div><div class="ln"></div><div class="ln"></div>';
        $h .= '</div>';
    }
    if ($withKey) {
        $h .= '<pagebreak /><h2>Gabarito e resolução</h2>';
        foreach ($s['questions'] as $n => $q) {
            $corr = $q['type'] === 'open' ? $q['model_answer'] : implode(' · ', array_map(fn($i) => ($q['type'] === 'tf' ? '' : $lt[$i] . ') ') . ($q['options'][$i] ?? ''), $q['answer']));
            $h .= '<p><b>' . ($n + 1) . '.</b> ' . tHm($corr) . ($q['explanation'] ? '<br><span class="ex">' . tHm($q['explanation']) . '</span>' : '') . '</p>';
        }
    }
    $css = 'body{font-family:dejavusans;font-size:10.5pt;color:#111;line-height:1.45}.ins{background:#eee;padding:6px 10px;margin:10px 0}.q{margin:12px 0;page-break-inside:avoid}.op{margin-left:14px}'
         . '.ht{font-size:8.5pt;color:#555}.ln{border-bottom:1px solid #777;height:22px}h2{font-size:15pt;border-bottom:2px solid #111}.ex{font-size:9pt;color:#444}';
    return [$css, $h, 'Folha de exercícios · ' . $title];
}
function tPdfSolve($s, $title) {
    $h = '<table width="100%" cellpadding="0" cellspacing="0"><tr><td style="background:#1d4ed8;color:#fff;padding:22px 24px"><div style="font-size:9pt;letter-spacing:3px;color:#bfdbfe">RESOLUÇÃO PASSO A PASSO</div><div style="font-size:20pt;font-weight:bold;margin-top:4px">' . tHm($title) . '</div></td></tr></table>';
    foreach ($s['items'] as $n => $it) {
        $h .= '<div class="sv"><div class="svq"><b>Exercício ' . ($n + 1) . '</b><br>' . tHm($it['q']) . '</div><ol class="svs">';
        foreach ($it['steps'] as $st) $h .= '<li>' . tHm($st) . '</li>';
        $h .= '</ol>' . ($it['answer'] !== '' ? '<div class="sva">' . tHm($it['answer']) . '</div>' : '') . '</div>';
    }
    $css = 'body{font-family:dejavusans;font-size:10.5pt;color:#111;line-height:1.5}.sv{margin:14px 0;page-break-inside:avoid}.svq{background:#eff6ff;border-left:5px solid #1d4ed8;padding:8px 12px}.svs{margin:6px 0 4px;padding-left:20px}.svs li{margin-bottom:4px}.sva{background:#ecfdf5;border:1px solid #22c55e;padding:6px 12px;font-weight:bold}';
    return [$css, $h, 'Resolução · ' . $title];
}
function tPdfMap($s, $title) {
    $h = '<h1 style="font-size:22pt;color:#0f766e">' . tHm($s['center'] ?? $title) . '</h1>';
    foreach (($s['branches'] ?? []) as $b) {
        $h .= '<h2>' . tHm($b['title'] ?? '') . '</h2><ul>';
        foreach (($b['children'] ?? []) as $c) { $h .= '<li><b>' . tHm(is_array($c) ? ($c['title'] ?? '') : $c) . '</b>';
            if (is_array($c) && !empty($c['children'])) $h .= '<ul>' . implode('', array_map(fn($x) => '<li>' . tHm($x) . '</li>', $c['children'])) . '</ul>'; $h .= '</li>'; }
        $h .= '</ul>';
    }
    return ['body{font-family:dejavusans;font-size:10.5pt}h2{color:#0f766e;font-size:13pt;border-bottom:1px solid #f59e0b}', $h, 'Mapa mental · ' . $title];
}
try {
    $db = getDBConnection(); tEnsure($db); $it = tLoad($db, $uid, $id);
    if (!$it) { while (ob_get_level()) ob_end_clean(); tOut(['success' => false, 'message' => 'Item não encontrado.'], 404); }
    if ($it['kind'] === 'work') {
        $bytes = tBuildWorkPdf($it['spec'], $it['title']);
        if (strncmp($bytes, '%PDF', 4) !== 0) throw new RuntimeException('PDF inválido');
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="trabalho-' . $id . '.pdf"'); header('Content-Length: ' . strlen($bytes)); echo $bytes; exit;
    }
    [$css, $html, $foot] = $it['kind'] === 'pdf' ? tPdfStudy($it['spec'], $it['title']) : ($it['kind'] === 'solve' ? tPdfSolve($it['spec'], $it['title']) : (in_array($it['kind'], ['quiz', 'exam'], true) ? tPdfQuiz($it['spec'], $it['title'], $withKey) : tPdfMap($it['spec'], $it['title'])));
    $tmp = sys_get_temp_dir() . '/mpdf-teacher'; if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
    $m = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 15, 'margin_right' => 15, 'margin_top' => 14, 'margin_bottom' => 18, 'tempDir' => $tmp]);
    if ($it['kind'] === 'pdf') $m->SetDefaultBodyCSS('background', '#fffdf5');
    $m->SetHTMLFooter('<div style="text-align:center;font-size:8pt;color:#777">' . tHm($foot) . ' · página {PAGENO}/{nbpg}</div>');
    $m->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS); $m->WriteHTML($html, \Mpdf\HTMLParserMode::HTML_BODY);
    $bytes = $m->Output('', Destination::STRING_RETURN);
    if (strncmp($bytes, '%PDF', 4) !== 0) throw new RuntimeException('PDF inválido');
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="teacher-' . $id . '.pdf"'); header('Content-Length: ' . strlen($bytes)); echo $bytes; exit;
} catch (Throwable $e) { error_log('teacher/pdf: ' . $e->getMessage()); while (ob_get_level()) ob_end_clean(); tOut(['success' => false, 'message' => 'Não foi possível gerar o PDF.'], 500); }
