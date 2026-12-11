<?php
/** PDF de TRABALHO ESCOLAR (mPDF): capa com insígnia e dados, sumário, corpo, figuras, tabela, aplicação prática, conclusão e referências. Sem qualquer marca da plataforma. */
use Mpdf\Mpdf; use Mpdf\Output\Destination;
function tMix($hex, $to, $t) { $a = sscanf($hex, '#%02x%02x%02x'); $b = sscanf($to, '#%02x%02x%02x'); return sprintf('#%02x%02x%02x', $a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t); }
function tLum($hex) { [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x'); return (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255; }
function tPalette($key, $hex) {
    $map = ['direito' => ['#1e3a5f', '#b8860b'], 'saude' => ['#0f766e', '#14b8a6'], 'tecnologia' => ['#1d4ed8', '#06b6d4'], 'ciencias' => ['#047857', '#65a30d'], 'historia' => ['#7c2d12', '#d97706'],
            'economia' => ['#14532d', '#ca8a04'], 'natureza' => ['#166534', '#84cc16'], 'educacao' => ['#9a3412', '#f59e0b'], 'arte' => ['#86198f', '#f472b6'], 'geral' => ['#334155', '#f97316']];
    [$p, $a] = $map[$key] ?? $map['geral'];
    if ($hex && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) && tLum($hex) < 0.42) $p = $hex;
    return ['p' => $p, 'a' => $a, 's1' => tMix($p, '#ffffff', 0.92), 's2' => tMix($p, '#ffffff', 0.8)];
}
function tParas($arr) { $h = ''; foreach ((array)$arr as $x) if ($x !== '') $h .= '<p>' . tHm($x) . '</p>'; return $h; }
function tBuildWorkPdf($s, $title) {
    $c = tPalette($s['theme_key'] ?? 'geral', $s['color'] ?? ''); $f = $s['form'] ?? [];
    $subject = $s['subject'] ?? ''; $year = $f['ano'] ?? date('Y');
    /* ---------- capa ---------- */
    $cv = '<div style="page:cover"><div align="center">';
    if (!empty($f['logo'])) $cv .= '<img src="' . $f['logo'] . '" style="height:26mm"><br><br>';
    if (!empty($f['escola'])) $cv .= '<div class="school">' . tHm(mb_strtoupper($f['escola'])) . '</div>';
    $meta = array_filter([$f['municipio'] ?? '', $f['nivel'] ?? '', $f['classe'] ?? '', isset($f['turma']) ? 'Turma ' . $f['turma'] : '']);
    if ($meta) $cv .= '<div class="meta">' . tHm(implode('  ·  ', $meta)) . '</div>';
    $cv .= '</div><div style="height:' . (empty($f['logo']) ? '24' : '16') . 'mm"></div>'
         . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td class="band"><div class="kick">TRABALHO ESCOLAR' . ($subject ? ' DE ' . tHm(mb_strtoupper($subject)) : '') . '</div>'
         . '<div class="ttl">' . tHm($title) . '</div>' . (!empty($s['subtitle']) ? '<div class="sub">' . tHm($s['subtitle']) . '</div>' : '') . '</td></tr></table><div style="height:12mm"></div>'
         . '<table width="100%" cellpadding="5" cellspacing="0" class="info">';
    if (!empty($f['alunos'])) {
        $cv .= '<tr><td width="30%" class="lab">' . (count($f['alunos']) > 1 ? 'Integrantes' : 'Aluno') . '</td><td>' . implode('<br>', array_map('tH', $f['alunos'])) . '</td></tr>';
    } elseif (!empty($f['aluno'])) $cv .= '<tr><td width="30%" class="lab">Aluno</td><td>' . tHm($f['aluno']) . '</td></tr>';
    if (!empty($f['n_alunos']) && $f['n_alunos'] > 1) $cv .= '<tr><td class="lab">Grupo</td><td>' . (int)$f['n_alunos'] . ' alunos</td></tr>';
    if ($subject) $cv .= '<tr><td width="30%" class="lab">Disciplina</td><td>' . tHm($subject) . '</td></tr>';
    if (!empty($f['professor'])) $cv .= '<tr><td class="lab">Professor(a)</td><td>' . tHm($f['professor']) . '</td></tr>';
    $cv .= '</table><div style="position:absolute;left:20mm;right:20mm;bottom:20mm"><table width="100%" cellpadding="0" cellspacing="0"><tr><td width="58%" style="border-top:1px solid #222;padding-top:2mm;font-size:9pt;color:#444">Assinatura do professor(a)</td><td width="6%"></td><td style="border-top:1px solid #222;padding-top:2mm;font-size:9pt;color:#444">Nota / Data</td></tr></table>'
         . '<div align="center" style="margin-top:8mm;font-size:12pt;color:' . $c['p'] . ';font-weight:bold">' . tHm($year) . '</div></div></div>';
    /* ---------- corpo ---------- */
    $b = '<div style="page:body">'; $n = 1; $fig = 0; $tab = 0;
    $b .= '<h1>' . $n++ . ' Introdução</h1>' . tParas($s['intro'] ?? []);
    foreach ($s['sections'] as $sec) {
        $num = $n++; $b .= '<h1>' . $num . ' ' . tHm($sec['heading']) . '</h1>' . tParas($sec['paragraphs']);
        if (!empty($sec['image'])) { $fig++; $b .= '<div align="center" style="margin:3mm 0"><img src="' . $sec['image'] . '" style="width:110mm"></div><div class="cap">Figura ' . $fig . ' – ' . tHm($sec['heading']) . '. Fonte: Unsplash.</div>'; }
        if (!empty($sec['figure'])) {
            $fig++; $it = $sec['figure']['items']; $b .= '<table width="100%" cellpadding="0" cellspacing="4" class="fig"><tr><td colspan="2" class="figc">' . tHm(mb_strtoupper($sec['figure']['center'] ?: $sec['heading'])) . '</td></tr>';
            foreach (array_chunk($it, 2) as $row) { $b .= '<tr>'; foreach ($row as $x) $b .= '<td width="50%" class="figi"><b>' . tHm(mb_strtoupper($x['label'])) . '</b><br>' . tHm($x['text']) . '</td>'; if (count($row) < 2) $b .= '<td></td>'; $b .= '</tr>'; }
            $b .= '</table><div class="cap">Figura ' . $fig . ' – ' . tHm($sec['figure']['caption']) . '. Fonte: elaboração própria.</div>';
        }
        foreach ($sec['subsections'] as $i => $ss) {
            $b .= '<h2>' . $num . '.' . ($i + 1) . ' ' . tHm($ss['heading']) . '</h2>' . tParas($ss['paragraphs']);
            if ($ss['example'] !== '') $b .= '<div class="ex"><b>Exemplo:</b> ' . tHm($ss['example']) . '</div>';
        }
        if (!empty($sec['table'])) {
            $tab++; $t = $sec['table']; $b .= '<table width="100%" cellpadding="6" cellspacing="0" class="tb"><tr>';
            foreach ($t['headers'] as $h) $b .= '<th>' . tHm($h) . '</th>'; $b .= '</tr>';
            foreach ($t['rows'] as $ri => $r) { $b .= '<tr class="' . ($ri % 2 ? 'alt' : '') . '">'; foreach ($r as $cell) $b .= '<td>' . tHm($cell) . '</td>'; $b .= '</tr>'; }
            $b .= '</table><div class="cap">Tabela ' . $tab . ' – ' . tHm($t['caption']) . '. Fonte: elaboração própria.</div>';
        }
    }
    $pr = array_filter($s['practical'] ?? [], fn($x) => $x['title'] !== '');
    if ($pr) { $b .= '<h1>' . $n++ . ' Aplicação a situações práticas</h1><ol class="pr">'; foreach ($pr as $x) $b .= '<li><b>' . tHm($x['title']) . ':</b> ' . tHm($x['text']) . '</li>'; $b .= '</ol>'; }
    $b .= '<h1>' . $n++ . ' Conclusão</h1>' . tParas($s['conclusion'] ?? []);
    if (!empty($s['references'])) { $b .= '<h1>' . $n++ . ' Referências</h1>'; foreach ($s['references'] as $r) $b .= '<p class="ref">' . tHm($r) . '</p>'; }
    if (!empty($s['final_note'])) $b .= '<div class="note"><b>Nota final</b><br>' . tHm($s['final_note']) . '</div>';
    $b .= '</div>';
    $css = '@page cover{margin-left:20mm;margin-right:20mm;margin-top:18mm;margin-bottom:18mm;odd-footer-name:_blank;even-footer-name:_blank}'
         . '@page body{margin-left:30mm;margin-right:20mm;margin-top:24mm;margin-bottom:22mm;odd-footer-name:html_pf;even-footer-name:html_pf}'
         . 'body{font-family:dejavuserif;font-size:10.5pt;color:#1f2937;line-height:1.6}p{text-align:justify;text-indent:10mm;margin:0 0 3mm}'
         . 'h1{font-family:dejavusans;font-size:15pt;color:' . $c['p'] . ';border-bottom:2px solid ' . $c['a'] . ';padding-bottom:2mm;margin:9mm 0 4mm}h2{font-family:dejavusans;font-size:11.5pt;color:' . $c['p'] . ';margin:5mm 0 2mm}'
         . '.school{font-family:dejavusans;font-size:14pt;font-weight:bold;color:' . $c['p'] . ';letter-spacing:1px}.meta{font-family:dejavusans;font-size:9.5pt;color:#555;margin-top:2mm}'
         . '.band{background-color:' . $c['p'] . ';padding:14mm 10mm;color:#ffffff}.kick{font-family:dejavusans;font-size:9.5pt;letter-spacing:3px;color:' . tMix($c['a'], '#ffffff', 0.55) . '}'
         . '.ttl{font-family:dejavusans;font-size:25pt;font-weight:bold;line-height:1.2;margin-top:4mm;color:#ffffff}.sub{font-size:11pt;margin-top:4mm;color:' . tMix($c['p'], '#ffffff', 0.82) . '}'
         . '.info td{border-bottom:1px solid ' . $c['s2'] . ';font-size:11pt}.lab{font-family:dejavusans;font-weight:bold;color:' . $c['p'] . '}'
         . '.ex{background-color:' . $c['s1'] . ';border-left:3px solid ' . $c['a'] . ';padding:3mm 4mm;margin:2mm 0 4mm;font-size:10pt}'
         . '.fig td.figc{background-color:' . $c['p'] . ';color:#ffffff;text-align:center;font-family:dejavusans;font-weight:bold;padding:4mm}.fig td.figi{background-color:' . $c['s1'] . ';border:1px solid ' . $c['s2'] . ';padding:3mm;font-size:9.5pt;text-align:center}'
         . '.cap{text-align:center;font-size:8.5pt;color:#555;margin:1mm 0 5mm}.tb th{background-color:' . $c['p'] . ';color:#fff;font-family:dejavusans;font-size:9.5pt;text-align:left}.tb td{border-bottom:1px solid ' . $c['s2'] . ';font-size:9.5pt}.tb tr.alt td{background-color:' . $c['s1'] . '}'
         . 'ol.pr li{margin-bottom:2.5mm;text-align:justify}.ref{text-indent:0;text-align:left;font-size:9.5pt;margin-bottom:3mm}'
         . '.note{margin-top:8mm;border:1px solid ' . $c['a'] . ';background-color:' . $c['s1'] . ';padding:4mm;text-align:center;font-size:10pt}'
         . '.tochead{font-family:dejavusans;font-size:16pt;font-weight:bold;color:' . $c['p'] . ';border-bottom:2px solid ' . $c['a'] . ';padding-bottom:2mm;margin-bottom:6mm}'
         . 'div.mpdf_toc_level_0{font-family:dejavusans;font-weight:bold;margin-top:2mm}div.mpdf_toc_level_1{font-family:dejavusans;margin-left:8mm;font-size:9.5pt}';
    $tmp = sys_get_temp_dir() . '/mpdf-teacher'; if (!is_dir($tmp)) @mkdir($tmp, 0777, true);
    $m = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 30, 'margin_right' => 20, 'margin_top' => 24, 'margin_bottom' => 22, 'tempDir' => $tmp]);
    $m->h2toc = ['H1' => 0, 'H2' => 1];
    $m->DefHTMLFooterByName('pf', '<table width="100%" style="border-top:1px solid ' . $c['a'] . ';font-family:dejavusans;font-size:8pt;color:#666"><tr><td>' . tHm(mb_substr($title, 0, 70)) . '</td><td align="right">{PAGENO}</td></tr></table>');
    $m->WriteHTML($css, \Mpdf\HTMLParserMode::HEADER_CSS);
    $m->WriteHTML($cv, \Mpdf\HTMLParserMode::HTML_BODY);
    $m->TOCpagebreakByArray(['TOCusePaging' => true, 'TOCuseLinking' => true, 'toc_preHTML' => '<div class="tochead">Sumário</div>', 'toc_bookmarkText' => 'Sumário']);
    $m->WriteHTML($b, \Mpdf\HTMLParserMode::HTML_BODY);
    return $m->Output('', Destination::STRING_RETURN);
}
