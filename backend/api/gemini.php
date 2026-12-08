<?php
/** GEMINI — geração (texto + imagens). Usa as mesmas chaves/modelos do config.php, com fallback entre chaves e modelos. */
function geminiGen(array $parts, array $o = []): ?string {
    if (!defined('GEMINI_API_KEYS') || !GEMINI_API_KEYS) { error_log('geminiGen: sem chaves Gemini'); return null; }
    $deadline = microtime(true) + ($o['deadline'] ?? 110);
    $hasImg = false; foreach ($parts as $p) if (isset($p['inline_data'])) $hasImg = true;
    $body = [
        'contents' => $o['contents'] ?? [['role' => 'user', 'parts' => $parts]],
        'generationConfig' => ['temperature' => $o['temperature'] ?? 0.6, 'maxOutputTokens' => $o['max'] ?? 12000],
    ];
    if (!empty($o['system'])) $body['systemInstruction'] = ['parts' => [['text' => $o['system']]]];
    $models = array_values(array_filter(GEMINI_MODELS, fn($m) => !($hasImg && stripos($m, 'gemma') !== false)));
    foreach (GEMINI_API_KEYS as $ki => $key) {
        foreach ($models as $model) {
            $left = $deadline - microtime(true); if ($left < 8) break 2;
            $ch = curl_init(GEMINI_API_BASE . '/' . rawurlencode($model) . ':generateContent?key=' . urlencode($key));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_TIMEOUT => (int)min($o['call_timeout'] ?? 75, $left), CURLOPT_CONNECTTIMEOUT => 8]);
            $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
            if ($err || $code !== 200) { error_log("Gemini $model (chave " . ($ki + 1) . ") falhou: HTTP $code $err"); continue; }
            $c = json_decode($res, true)['candidates'][0] ?? null; if (!$c) continue;
            $t = ''; foreach (($c['content']['parts'] ?? []) as $p) if (isset($p['text']) && empty($p['thought'])) $t .= $p['text'];
            if (trim($t) !== '') return $t;
        }
    }
    return null;
}
/** Extrai um objeto JSON de um texto (tolera ``` e texto à volta). */
function aiJson(?string $t): ?array {
    if ($t === null) return null;
    $t = trim(preg_replace('/^```(?:json)?\s*|```\s*$/i', '', trim($t)));
    $d = json_decode($t, true); if (is_array($d)) return $d;
    $a = strpos($t, '{'); $b = strrpos($t, '}'); if ($a === false || $b === false || $b <= $a) return null;
    $d = json_decode(substr($t, $a, $b - $a + 1), true); return is_array($d) ? $d : null;
}
