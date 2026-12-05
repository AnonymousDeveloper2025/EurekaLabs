<?php
/** Corrige o quiz no servidor (chave de respostas nunca vai ao browser), gera o resultado em HTML e guarda a tentativa na BD. */
require_once __DIR__ . '/_lib.php';
$uid = requireAuth(); @set_time_limit(90);
$in = tIn(); $id = (int)($in['id'] ?? 0); $ans = is_array($in['answers'] ?? null) ? $in['answers'] : [];
try {
    $db = getDBConnection(); tEnsure($db); $it = tLoad($db, $uid, $id);
    if (!$it || !in_array($it['kind'], ['quiz', 'exam'], true)) tOut(['success' => false, 'message' => 'Quiz não encontrado.'], 404);
    $qs = $it['spec']['questions']; $rows = []; $open = [];
    foreach ($qs as $q) {
        $a = $ans[$q['id']] ?? null; $frac = 0.0; $given = '';
        if ($q['type'] === 'single' || $q['type'] === 'tf') {
            $p = is_numeric($a) ? (int)$a : null;
            $frac = ($p !== null && $p === ($q['answer'][0] ?? -1)) ? 1.0 : 0.0;
            $given = $p !== null ? ($q['options'][$p] ?? '') : '';
        } elseif ($q['type'] === 'multi') {
            $picks = array_values(array_unique(array_map('intval', (array)$a)));
            $right = count(array_intersect($picks, $q['answer'])); $wrong = count($picks) - $right;
            $frac = max(0.0, ($right - $wrong) / max(1, count($q['answer'])));
            $given = implode(' · ', array_map(fn($i) => $q['options'][$i] ?? '', $picks));
        } else {
            $given = idefyClean(is_string($a) ? $a : '', 1200);
            if ($given !== '') $open[] = ['id' => $q['id'], 'question' => $q['q'], 'model_answer' => $q['model_answer'], 'student_answer' => $given];
        }
        $rows[$q['id']] = ['frac' => $frac, 'given' => $given, 'fb' => ''];
    }
    if ($open) {
        $p = "Corrige respostas curtas de um aluno. Para cada uma dá score entre 0 e 1 (0.5 = parcialmente certa) e um feedback de 1 frase, em português de Portugal, construtivo. "
           . 'Responde APENAS JSON: {"results":[{"id":"q1","score":1,"feedback":"..."}]}. Dados: ' . json_encode($open, JSON_UNESCAPED_UNICODE);
        $g = groqJson(groqCall([['role' => 'user', 'content' => $p]], ['json' => true, 'temperature' => 0.1, 'max_tokens' => 1500]));
        foreach (($g['results'] ?? []) as $r) if (isset($rows[$r['id'] ?? ''])) {
            $rows[$r['id']]['frac'] = max(0.0, min(1.0, (float)($r['score'] ?? 0))); $rows[$r['id']]['fb'] = idefyClean($r['feedback'] ?? '', 300);
        }
        if (!$g) foreach ($open as $o) $rows[$o['id']]['fb'] = 'Não foi possível avaliar esta resposta automaticamente.';
    }
    $total = count($qs); $score = 0.0; foreach ($rows as $r) $score += $r['frac'];
    $score = round($score, 2); $pct = $total ? (int)round(100 * $score / $total) : 0;

    $h = '<style>.trs{--c:var(--a1,#3b82f6);display:grid;gap:12px}.trs .tr-head{text-align:center;padding:1.2rem;border-radius:18px;background:linear-gradient(120deg,rgba(59,130,246,.22),rgba(255,122,24,.2))}'
       . '.trs .tr-big{font-size:2.6rem;font-weight:800}.trs .tr-q{padding:14px 16px;border-radius:16px;border:1px solid rgba(255,255,255,.12);border-left:6px solid #94a3b8;background:rgba(255,255,255,.04)}'
       . '.trs .ok{border-left-color:#22c55e}.trs .part{border-left-color:#f59e0b}.trs .bad{border-left-color:#ef4444}.trs .tr-tag{font-size:.75rem;font-weight:700;letter-spacing:.06em}'
       . '.trs .ok .tr-tag{color:#4ade80}.trs .part .tr-tag{color:#fbbf24}.trs .bad .tr-tag{color:#f87171}.trs p{margin:.35rem 0;line-height:1.5}.trs .tr-exp{color:#cbd5e1;font-size:.9rem}</style><div class="trs">';
    $msg = $pct >= 90 ? 'Excelente! Dominas o tema. 🏆' : ($pct >= 70 ? 'Muito bom! Quase lá. 💪' : ($pct >= 50 ? 'Bom começo. Revê os erros e tenta outra vez. 📚' : 'Vamos reforçar este tema. Lê as explicações e refaz o quiz. 🔁'));
    $h .= '<div class="tr-head"><div class="tr-big">' . $pct . '%</div><div>' . tH(rtrim(rtrim(number_format($score, 2, ',', ''), '0'), ',')) . ' / ' . $total . ' pontos</div><p>' . tH($msg) . '</p></div>';
    foreach ($qs as $n => $q) {
        $r = $rows[$q['id']]; $cls = $r['frac'] >= 0.999 ? 'ok' : ($r['frac'] > 0 ? 'part' : 'bad');
        $tag = $cls === 'ok' ? '✓ CERTA' : ($cls === 'part' ? '◐ PARCIAL' : '✗ ERRADA');
        $h .= '<div class="tr-q ' . $cls . '"><div class="tr-tag">' . ($n + 1) . '. ' . $tag . '</div><p><strong>' . tH($q['q']) . '</strong></p>';
        $h .= '<p>A tua resposta: ' . ($r['given'] !== '' ? tH($r['given']) : '<em>sem resposta</em>') . '</p>';
        if ($cls !== 'ok') {
            $corr = $q['type'] === 'open' ? $q['model_answer'] : implode(' · ', array_map(fn($i) => $q['options'][$i] ?? '', $q['answer']));
            $h .= '<p>Resposta certa: <strong>' . tH($corr) . '</strong></p>';
        }
        if ($r['fb'] !== '') $h .= '<p class="tr-exp">💬 ' . tH($r['fb']) . '</p>';
        if ($q['explanation'] !== '') $h .= '<p class="tr-exp">💡 ' . tH($q['explanation']) . '</p>';
        $h .= '</div>';
    }
    $h .= '</div>';
    $st = $db->prepare('INSERT INTO teacher_attempts (item_id,user_id,answers,score,total,result_html) VALUES (?,?,?,?,?,?)');
    $st->execute([$id, $uid, json_encode($ans, JSON_UNESCAPED_UNICODE), $score, $total, $h]);
    tOut(['success' => true, 'attempt' => ['id' => (int)$db->lastInsertId('teacher_attempts_id_seq'), 'score' => $score, 'total' => $total, 'percent' => $pct, 'result_html' => $h]]);
} catch (Throwable $e) { error_log('teacher/grade: ' . $e->getMessage()); tOut(['success' => false, 'message' => 'Erro ao corrigir.'], 500); }
