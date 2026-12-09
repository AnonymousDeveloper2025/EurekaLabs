<?php
/** Imagem do projecto: 1) Gemini (modelo de imagem) 2) Pollinations (grátis) — devolve um data URI JPEG/PNG pequeno ou null. */
function idefyProjectImage(string $name, string $topic): ?string {
    $subject = trim($name !== '' ? "$name — $topic" : $topic);
    $prompt = 'Ilustração moderna, limpa e profissional, sem texto nem letras, que represente visualmente o projeto: ' . mb_substr($subject, 0, 220) . '. Estilo vetorial/flat com cores vivas, composição horizontal 16:9.';
    $bin = null;
    if (defined('GEMINI_API_KEYS') && GEMINI_API_KEYS) {
        foreach (array_slice(GEMINI_API_KEYS, 0, 2) as $key) {
            foreach (['gemini-2.5-flash-image', 'gemini-2.0-flash-preview-image-generation'] as $model) {
                $ch = curl_init(GEMINI_API_BASE . '/' . $model . ':generateContent?key=' . urlencode($key));
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_POSTFIELDS => json_encode(['contents' => [['parts' => [['text' => $prompt]]]], 'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE']]])]);
                $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
                if ($code !== 200) { error_log("project-image $model HTTP $code"); continue; }
                foreach ((json_decode($res, true)['candidates'][0]['content']['parts'] ?? []) as $p) {
                    $d = $p['inlineData']['data'] ?? ($p['inline_data']['data'] ?? null);
                    if ($d) { $bin = base64_decode($d); break 3; }
                }
            }
        }
    }
    if (!$bin) {
        $ch = curl_init('https://image.pollinations.ai/prompt/' . rawurlencode($prompt) . '?width=1024&height=576&nologo=true&seed=' . random_int(1, 99999));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 35, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => true]);
        $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code === 200 && $r && strlen($r) > 4000) $bin = $r;
    }
    if (!$bin || !($info = @getimagesizefromstring($bin))) return null;
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $im = @imagecreatefromstring($bin);
        if ($im) {
            $w = imagesx($im); $h = imagesy($im); $s = min(1, 900 / max(1, $w));
            if ($s < 1) { $n = imagescale($im, (int)($w * $s), (int)($h * $s)); if ($n) { imagedestroy($im); $im = $n; } }
            ob_start(); imagejpeg($im, null, 80); $bin = ob_get_clean(); imagedestroy($im); $info = ['mime' => 'image/jpeg'];
        }
    }
    if (strlen($bin) > 900000) return null;
    return 'data:' . $info['mime'] . ';base64,' . base64_encode($bin);
}
