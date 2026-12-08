<?php
/** GROQ — helpers partilhados (chat em streaming + Teacher). Chaves: GROQ_API_KEY (e opcional Groq2_key). */
define('GROQ_KEYS', array_values(array_unique(array_filter([getenv('GROQ_API_KEY') ?: '', getenv('Groq2_key') ?: '']))));
define('GROQ_MODEL', getenv('GROQ_MODEL') ?: 'llama-3.3-70b-versatile');
define('GROQ_VISION_MODEL', getenv('GROQ_VISION_MODEL') ?: 'meta-llama/llama-4-scout-17b-16e-instruct');
const GROQ_URL = 'https://api.groq.com/openai/v1/chat/completions';

/** Resposta completa (sem streaming). Devolve o texto ou null. */
function groqCall(array $messages, array $o = []): ?string {
    foreach (GROQ_KEYS as $key) {
        $body = ['model' => $o['model'] ?? GROQ_MODEL, 'messages' => $messages,
                 'temperature' => $o['temperature'] ?? 0.6, 'max_tokens' => $o['max_tokens'] ?? 4096];
        if (!empty($o['json'])) $body['response_format'] = ['type' => 'json_object'];
        $ch = curl_init(GROQ_URL);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => $o['timeout'] ?? 90,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
        $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code !== 200) { error_log("Groq HTTP $code"); continue; }
        $t = json_decode($res, true)['choices'][0]['message']['content'] ?? '';
        if (trim($t) !== '') return $t;
    }
    return null;
}

/** Streaming: chama $onDelta(string) por cada pedaço. Devolve true se recebeu texto. */
function groqLastError(?string $set = null): string { static $e = ''; if ($set !== null) $e = $set; return $e; }
function groqStream(array $messages, callable $onDelta, array $o = []): bool {
    if (!GROQ_KEYS) { groqLastError('sem_chave'); return false; }
    foreach (GROQ_KEYS as $key) {
        $got = false; $buf = ''; $httpErr = false;
        $ch = curl_init(GROQ_URL);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_POSTFIELDS => json_encode(['model' => $o['model'] ?? GROQ_MODEL, 'messages' => $messages, 'stream' => true,
                'temperature' => $o['temperature'] ?? 0.7, 'max_tokens' => $o['max_tokens'] ?? 1200], JSON_UNESCAPED_UNICODE),
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, &$got, &$httpErr, $onDelta) {
                $hc = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($hc !== 200) { $httpErr = true; groqLastError('http_' . $hc); error_log('Groq stream HTTP ' . $hc . ': ' . substr($chunk, 0, 300)); return strlen($chunk); }
                $buf .= $chunk;
                while (($p = strpos($buf, "\n")) !== false) {
                    $line = trim(substr($buf, 0, $p)); $buf = substr($buf, $p + 1);
                    if (strncmp($line, 'data:', 5) !== 0) continue;
                    $j = trim(substr($line, 5)); if ($j === '' || $j === '[DONE]') continue;
                    $d = json_decode($j, true)['choices'][0]['delta']['content'] ?? '';
                    if ($d !== '') { $got = true; $onDelta($d); }
                }
                return strlen($chunk);
            }]);
        curl_exec($ch); $cerr = curl_error($ch); curl_close($ch);
        if ($cerr) { groqLastError('curl'); error_log('Groq curl: ' . $cerr); }
        if ($got) return true;
        if (!$httpErr) break;
    }
    return false;
}

/** Extrai o primeiro objeto JSON de um texto (mesmo com ``` à volta). */
function groqJson(?string $t): ?array {
    if ($t === null) return null;
    $t = trim(preg_replace('/^```(?:json)?\s*|```\s*$/i', '', trim($t)));
    $d = json_decode($t, true);
    if (is_array($d)) return $d;
    $a = strpos($t, '{'); $b = strrpos($t, '}');
    if ($a === false || $b === false || $b <= $a) return null;
    $d = json_decode(substr($t, $a, $b - $a + 1), true);
    return is_array($d) ? $d : null;
}
