<?php
/**
 * IDEFY PDF MAKER — Eureka Labs (mPDF)
 *
 * Renderização editorial do conteúdo semântico do Idefy.
 *
 * O QUE MUDOU NESTA VERSÃO
 * 1) Tema errado (ex.: ideia de saúde saía com tema "tecnologia"): a deteção usava
 *    pesquisa por substring em TODO o HTML (incluindo CSS/JS da aplicação), por isso
 *    palavras curtas como "ia" ou "app" apareciam em quase tudo. Agora usa palavras
 *    inteiras, só no conteúdo limpo, e dá mais peso à categoria, ao título e aos títulos
 *    de secção.
 * 2) O tema agora altera de facto o aspeto: fundo de página (grelha, caderno, pontos...),
 *    moldura, capa (3 composições), estilo dos títulos, marcadores e tipo de letra.
 * 3) Cores alternadas: cada secção roda entre 3 cores (cartão, título, cabeçalho das tabelas,
 *    marcadores) e as tabelas têm linhas alternadas.
 * 4) Elementos que antes se perdiam: barras de progresso, linhas "etiqueta + valor",
 *    caixas "Dica/Nota", <details>/<summary>, botões de ligação, listas com marcadores
 *    coloridos. Botões/menus/chat da interface (que não fazem sentido no PDF) são
 *    descartados.
 * 5) O PDF é gerado em memória e só é enviado se estiver completo — um erro já não
 *    produz um ficheiro ".pdf.html" corrompido. Se a versão decorada falhar, é tentada
 *    automaticamente uma versão simples.
 *
 * FONTES OPCIONAIS: coloca ficheiros .ttf em backend/fonts/ (ex.: Poppins-Regular.ttf,
 * Poppins-Bold.ttf, Merriweather-Regular.ttf, Merriweather-Bold.ttf...) e os títulos
 * passam a usá-las automaticamente consoante o tema. Sem ficheiros, usa as DejaVu do mPDF.
 */

@ini_set('display_errors', '0');
@ini_set('pcre.backtrack_limit', '5000000');
@ini_set('memory_limit', '256M');
@set_time_limit(120);
ob_start();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../vendor/autoload.php';

use Mpdf\Mpdf;
use Mpdf\Output\Destination;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Método não permitido']);
    exit;
}

$userId = requireAuth();
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = [];
}
$ideaId = (int)($input['id'] ?? 0);

if ($ideaId <= 0) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'ID da ideia em falta.']);
    exit;
}

try {
    $conn = getDBConnection();
    $stmt = $conn->prepare('SELECT id, title, content, category FROM ideas WHERE id = ? AND user_id = ?');
    $stmt->execute([$ideaId, $userId]);
    $idea = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$idea) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Ideia não encontrada.']);
        exit;
    }
} catch (Throwable $e) {
    error_log('Erro generate-pdf (buscar ideia): ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Erro ao carregar a ideia.']);
    exit;
}

/* ====================================================================
 * UTILITÁRIOS
 * ==================================================================== */

function pdfText($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Minúsculas e sem acentos, para comparar palavras. */
function pdfNorm(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    return strtr($s, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n',
    ]);
}

function pdfRgb(string $hex): array
{
    $h = ltrim($hex, '#');
    if (strlen($h) === 3) {
        $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    }
    return [(int)hexdec(substr($h, 0, 2)), (int)hexdec(substr($h, 2, 2)), (int)hexdec(substr($h, 4, 2))];
}

/** Mistura duas cores: 0 = só $a, 1 = só $b. Substitui "opacity", que o mPDF não aplica. */
function pdfMix(string $a, string $b, float $t): string
{
    $ca = pdfRgb($a);
    $cb = pdfRgb($b);
    $r = (int)round($ca[0] + ($cb[0] - $ca[0]) * $t);
    $g = (int)round($ca[1] + ($cb[1] - $ca[1]) * $t);
    $bl = (int)round($ca[2] + ($cb[2] - $ca[2]) * $t);
    return sprintf('#%02x%02x%02x', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $bl)));
}

/** Texto simples de um bloco de HTML, com espaço entre elementos. */
function pdfPlain(string $html): string
{
    $html = preg_replace('/<\/(p|div|li|h[1-6]|tr|td|th|table|blockquote|section|figcaption)>/i', '$0 ', $html);
    $html = preg_replace('/<br\s*\/?>/i', ' ', (string)$html);
    $text = html_entity_decode(strip_tags((string)$html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim((string)$text);
}

function pdfCut(string $s, int $max): string
{
    if (mb_strlen($s, 'UTF-8') <= $max) {
        return $s;
    }
    $cut = mb_substr($s, 0, $max, 'UTF-8');
    $pos = mb_strrpos($cut, ' ', 0, 'UTF-8');
    if ($pos !== false && $pos > $max * 0.6) {
        $cut = mb_substr($cut, 0, $pos, 'UTF-8');
    }
    return rtrim($cut, " ,;:.-") . '…';
}

/* ====================================================================
 * TEMAS
 * ==================================================================== */

function pdfThemes(): array
{
    $base = [
        'game' => [
            'keywords' => ['jogo', 'jogos', 'game', 'gaming', 'gamer', 'videojogo', 'videogame', 'arcade', 'rpg', 'missão', 'personagem', 'nível', 'boss', 'pixel', 'fantasia', 'terror', 'sobrevivência', 'multiplayer', 'consola', 'console', 'steam', 'unity', 'godot', 'gameplay', 'jogador', 'monstro', 'monstros', 'protagonista', 'itch'],
            'label' => 'Jogo & mundos imersivos', 'tagline' => 'Um mundo para construir, nível a nível.',
            'font' => 'dejavusanscondensed', 'headfont' => 'dejavusanscondensed', 'pref' => ['spacegrotesk', 'poppins'],
            'bg' => '#10172b', 'paper' => '#18223c', 'ink' => '#eaf1ff', 'muted' => '#a8b6d8', 'accent' => '#7c5cff', 'accent2' => '#22d3ee', 'gold' => '#fbbf24', 'line' => '#3a4a7c',
            'border' => 'neon', 'pattern' => 'grid', 'h2' => 'pill', 'layout' => 'split', 'icon' => '◆', 'bul' => '◆', 'watermark' => 'PLAY',
        ],
        'tech' => [
            'keywords' => ['tecnologia', 'software', 'aplicação', 'app', 'apps', 'programação', 'código', 'ia', 'inteligência', 'artificial', 'startup', 'website', 'site', 'plataforma', 'automação', 'robô', 'saas', 'digital', 'cibersegurança', 'dados', 'api', 'backend', 'frontend', 'tiktok', 'microsaas', 'extensão'],
            'label' => 'Tecnologia & produto digital', 'tagline' => 'Do protótipo ao produto, passo a passo.',
            'font' => 'dejavusans', 'headfont' => 'dejavusanscondensed', 'pref' => ['spacegrotesk', 'montserrat'],
            'bg' => '#edf5ff', 'paper' => '#ffffff', 'ink' => '#17243d', 'muted' => '#63718a', 'accent' => '#1769e0', 'accent2' => '#00a8a8', 'gold' => '#d98e0b', 'line' => '#a9c7ed',
            'border' => 'circuit', 'pattern' => 'circuit', 'h2' => 'bar', 'layout' => 'left', 'icon' => '■', 'bul' => '■', 'watermark' => 'BUILD',
        ],
        'business' => [
            'keywords' => ['negócio', 'empresa', 'empreendedor', 'empreender', 'vendas', 'venda', 'marketing', 'finanças', 'investimento', 'investir', 'loja', 'cliente', 'clientes', 'lucro', 'monetização', 'e-commerce', 'freelance', 'carreira', 'emprego', 'poupança', 'dinheiro', 'rendimento', 'mercado', 'marca', 'negociar', 'kz', 'kwanza', 'receita'],
            'label' => 'Negócio & crescimento', 'tagline' => 'Da ideia ao negócio, com método e números.',
            'font' => 'dejavusans', 'headfont' => 'dejavuserif', 'pref' => ['merriweather', 'playfair'],
            'bg' => '#f1f7f3', 'paper' => '#ffffff', 'ink' => '#1e3029', 'muted' => '#687a71', 'accent' => '#17795d', 'accent2' => '#b88925', 'gold' => '#c8861a', 'line' => '#afd3c2',
            'border' => 'double', 'pattern' => 'waves', 'h2' => 'under', 'layout' => 'left', 'icon' => '▲', 'bul' => '▶', 'watermark' => 'GROW',
        ],
        'study' => [
            'keywords' => ['estudo', 'estudar', 'aprendizagem', 'aprender', 'escola', 'universidade', 'exame', 'curso', 'idioma', 'língua', 'aula', 'educação', 'livro', 'leitura', 'tese', 'formação', 'faculdade', 'professor', 'matéria', 'conhecimento', 'biblioteca', 'inglês', 'ensino'],
            'label' => 'Estudo & conhecimento', 'tagline' => 'Aprender com foco, método e constância.',
            'font' => 'dejavuserif', 'headfont' => 'dejavuserif', 'pref' => ['merriweather', 'lora'],
            'bg' => '#fffaf0', 'paper' => '#fffdf7', 'ink' => '#342d26', 'muted' => '#82766b', 'accent' => '#9a4e2d', 'accent2' => '#355c7d', 'gold' => '#c68c27', 'line' => '#e3cba9',
            'border' => 'notebook', 'pattern' => 'paper', 'h2' => 'bar', 'layout' => 'split', 'icon' => '●', 'bul' => '●', 'watermark' => 'FOCUS',
        ],
        'wellness' => [
            'keywords' => ['saúde', 'saudável', 'saudáveis', 'fitness', 'treino', 'ginásio', 'dieta', 'nutrição', 'bem-estar', 'bem estar', 'mental', 'meditação', 'sono', 'corrida', 'yoga', 'desporto', 'esporte', 'emagrecer', 'terapia', 'calma', 'hábito', 'hábitos', 'autocuidado', 'rotina', 'equilíbrio', 'ansiedade', 'stress', 'exercício'],
            'label' => 'Bem-estar & equilíbrio', 'tagline' => 'Pequenos hábitos, grandes mudanças.',
            'font' => 'dejavuserif', 'headfont' => 'dejavusans', 'pref' => ['playfair', 'lora'],
            'bg' => '#f5f3ff', 'paper' => '#ffffff', 'ink' => '#2d2942', 'muted' => '#77728d', 'accent' => '#7257b8', 'accent2' => '#d17c8b', 'gold' => '#b88925', 'line' => '#d4c9ee',
            'border' => 'soft', 'pattern' => 'organic', 'h2' => 'box', 'layout' => 'center', 'icon' => '●', 'bul' => '●', 'watermark' => 'BALANCE',
        ],
        'creative' => [
            'keywords' => ['arte', 'design', 'música', 'escrever', 'criatividade', 'criativo', 'fotografia', 'vídeo', 'pintura', 'desenho', 'podcast', 'moda', 'cinema', 'ilustração', 'teatro', 'dança', 'poesia', 'conteúdo', 'criação', 'estúdio', 'criador', 'criadores', 'youtube', 'canal'],
            'label' => 'Criatividade & expressão', 'tagline' => 'Dar forma e voz a uma ideia.',
            'font' => 'dejavuserif', 'headfont' => 'dejavusans', 'pref' => ['playfair', 'poppins'],
            'bg' => '#fff1f7', 'paper' => '#fffafe', 'ink' => '#3b2535', 'muted' => '#896c7d', 'accent' => '#d33878', 'accent2' => '#7554c7', 'gold' => '#e39a28', 'line' => '#edb6d0',
            'border' => 'brush', 'pattern' => 'dots', 'h2' => 'pill', 'layout' => 'center', 'icon' => '◆', 'bul' => '◆', 'watermark' => 'CREATE',
        ],
        'food' => [
            'keywords' => ['cozinha', 'culinária', 'comida', 'restaurante', 'jantar', 'bolo', 'pastelaria', 'gastronomia', 'bebida', 'café', 'receita', 'padaria', 'chef', 'ingrediente', 'ingredientes', 'alimento', 'doce', 'salada', 'vegano', 'horta', 'comer', 'refeição'],
            'label' => 'Gastronomia & sabor', 'tagline' => 'Uma receita de ideia, pronta a servir.',
            'font' => 'dejavuserif', 'headfont' => 'dejavuserif', 'pref' => ['playfair', 'merriweather'],
            'bg' => '#fff6e7', 'paper' => '#fffdf8', 'ink' => '#4a2d1e', 'muted' => '#91715e', 'accent' => '#c56822', 'accent2' => '#57815b', 'gold' => '#d99928', 'line' => '#edc497',
            'border' => 'tile', 'pattern' => 'checks', 'h2' => 'under', 'layout' => 'left', 'icon' => '●', 'bul' => '●', 'watermark' => 'TASTE',
        ],
        'travel' => [
            'keywords' => ['viagem', 'viajar', 'turismo', 'férias', 'roteiro', 'passeio', 'mochila', 'destino', 'trilho', 'praia', 'montanha', 'hotel', 'voo', 'avião', 'turista', 'explorar', 'mapa', 'expedição', 'campismo', 'aventura'],
            'label' => 'Viagem & descoberta', 'tagline' => 'O mapa da tua próxima descoberta.',
            'font' => 'dejavusans', 'headfont' => 'dejavusans', 'pref' => ['montserrat', 'raleway'],
            'bg' => '#eaf8fb', 'paper' => '#fbffff', 'ink' => '#183b45', 'muted' => '#66838b', 'accent' => '#087f95', 'accent2' => '#de8f32', 'gold' => '#c38a27', 'line' => '#abd8df',
            'border' => 'map', 'pattern' => 'contour', 'h2' => 'bar', 'layout' => 'split', 'icon' => '▲', 'bul' => '▶', 'watermark' => 'EXPLORE',
        ],
        'nature' => [
            'keywords' => ['natureza', 'ambiente', 'sustentável', 'ecologia', 'ecológico', 'clima', 'reciclagem', 'reciclar', 'energia', 'solar', 'água', 'floresta', 'mar', 'animais', 'animal', 'jardim', 'plantas', 'planta', 'rural', 'agro', 'permacultura', 'verde', 'conservação'],
            'label' => 'Natureza & futuro', 'tagline' => 'Ideias que crescem com o planeta.',
            'font' => 'dejavusans', 'headfont' => 'dejavuserif', 'pref' => ['lora', 'merriweather'],
            'bg' => '#edf8ef', 'paper' => '#fbfffb', 'ink' => '#1d3b2a', 'muted' => '#698471', 'accent' => '#34794e', 'accent2' => '#8a9b3f', 'gold' => '#c0932b', 'line' => '#b4d8b9',
            'border' => 'leaf', 'pattern' => 'leaf', 'h2' => 'box', 'layout' => 'center', 'icon' => '●', 'bul' => '●', 'watermark' => 'GREEN',
        ],
        'social' => [
            'keywords' => ['comunidade', 'evento', 'festa', 'amigos', 'família', 'casamento', 'voluntariado', 'associação', 'relacionamento', 'casal', 'social', 'networking', 'aniversário', 'pessoas', 'bairro', 'ajuda', 'grupo', 'crianças', 'juventude', 'cidadania'],
            'label' => 'Pessoas & comunidade', 'tagline' => 'Pessoas primeiro, resultados juntos.',
            'font' => 'dejavusans', 'headfont' => 'dejavusans', 'pref' => ['poppins', 'montserrat'],
            'bg' => '#fff3ef', 'paper' => '#fffdfc', 'ink' => '#452b2b', 'muted' => '#8d7370', 'accent' => '#c45158', 'accent2' => '#4267a8', 'gold' => '#c5912b', 'line' => '#e8baba',
            'border' => 'ribbon', 'pattern' => 'confetti', 'h2' => 'pill', 'layout' => 'left', 'icon' => '♥', 'bul' => '♥', 'watermark' => 'TOGETHER',
        ],
    ];
    return $base + ['default' => [
        'keywords' => [], 'label' => 'Ideia em destaque', 'tagline' => 'Uma ideia transformada num mapa claro de execução.',
        'font' => 'dejavusans', 'headfont' => 'dejavusans', 'pref' => ['poppins'],
        'bg' => '#f2f3fb', 'paper' => '#ffffff', 'ink' => '#22243a', 'muted' => '#73758b', 'accent' => '#5146a8', 'accent2' => '#239b9b', 'gold' => '#ba8522', 'line' => '#c7c8e5',
        'border' => 'classic', 'pattern' => 'aurora', 'h2' => 'bar', 'layout' => 'left', 'icon' => '◆', 'bul' => '◆', 'watermark' => 'IDEA',
    ]];
}

/** Conta ocorrências (máx. 3) de uma palavra inteira, já sem acentos. */
function pdfKeywordHits(string $text, string $kw): int
{
    if ($text === '' || $kw === '') {
        return 0;
    }
    $suffix = (strlen($kw) >= 5) ? '[a-z]{0,4}' : '';
    $n = preg_match_all('/(?<![a-z0-9])' . preg_quote($kw, '/') . $suffix . '(?![a-z0-9])/', $text);
    if ($n === false) {
        return 0;
    }
    return min(3, (int)$n);
}

function pdfTheme(string $category, string $title, string $body, array $headings): array
{
    $themes = pdfThemes();
    $nCat = pdfNorm($category);
    $nTitle = pdfNorm($title);
    $nHead = pdfNorm(implode(' . ', $headings));
    $nBody = pdfNorm(mb_substr($body, 0, 24000, 'UTF-8'));
    $best = 'default';
    $bestScore = 0;
    foreach ($themes as $name => $theme) {
        $score = 0;
        foreach ($theme['keywords'] as $raw) {
            $kw = pdfNorm($raw);
            $score += 8 * pdfKeywordHits($nCat, $kw);
            $score += 6 * pdfKeywordHits($nTitle, $kw);
            $score += 3 * pdfKeywordHits($nHead, $kw);
            $score += pdfKeywordHits($nBody, $kw);
        }
        if ($score > $bestScore) {
            $best = $name;
            $bestScore = $score;
        }
    }
    if ($bestScore < 3) {
        $best = 'default';
    }
    $selected = $themes[$best];
    $selected['key'] = $best;
    $selected['score'] = $bestScore;
    return $selected;
}

/** Cores derivadas (misturas em vez de opacidade) e tipo de letra opcional. */
function pdfPrepareTheme(array $t, array $fontFamilies): array
{
    $dark = '#0b1020';
    $t['cover1'] = pdfMix($t['accent'], $dark, 0.62);
    $t['cover2'] = pdfMix($t['accent2'], $dark, 0.48);
    if ($t['key'] === 'game') {
        $t['cover1'] = pdfMix($t['bg'], '#000000', 0.30);
        $t['cover2'] = pdfMix($t['accent'], $dark, 0.55);
    }
    $t['cvtint'] = pdfMix($t['cover1'], '#ffffff', 0.10);
    $t['cvtint2'] = pdfMix($t['cover2'], '#ffffff', 0.20);
    $t['ckick'] = pdfMix($t['cover2'], '#ffffff', 0.72);
    $t['csub'] = pdfMix($t['cover1'], '#ffffff', 0.80);
    $t['sec'] = [$t['accent'], $t['accent2'], $t['gold']];
    $t['tint'] = [pdfMix($t['paper'], $t['accent'], 0.06), pdfMix($t['paper'], $t['accent2'], 0.11), pdfMix($t['paper'], $t['gold'], 0.14)];
    $t['zebra'] = [pdfMix($t['paper'], $t['accent'], 0.10), pdfMix($t['paper'], $t['accent2'], 0.15), pdfMix($t['paper'], $t['gold'], 0.18)];
    $t['soft'] = pdfMix($t['bg'], $t['accent'], 0.10);
    foreach ($t['pref'] as $family) {
        if (in_array($family, $fontFamilies, true)) {
            $t['headfont'] = $family;
            break;
        }
    }
    return $t;
}

/** Procura fontes .ttf opcionais em backend/fonts. */
function pdfFontSetup(): array
{
    $dir = realpath(__DIR__ . '/../fonts');
    $data = [];
    $families = [];
    if ($dir && is_dir($dir)) {
        $cands = ['spacegrotesk' => 'SpaceGrotesk', 'poppins' => 'Poppins', 'montserrat' => 'Montserrat', 'playfair' => 'PlayfairDisplay', 'merriweather' => 'Merriweather', 'lora' => 'Lora', 'raleway' => 'Raleway'];
        foreach ($cands as $key => $file) {
            if (is_file($dir . '/' . $file . '-Regular.ttf') && is_file($dir . '/' . $file . '-Bold.ttf')) {
                $entry = ['R' => $file . '-Regular.ttf', 'B' => $file . '-Bold.ttf'];
                if (is_file($dir . '/' . $file . '-Italic.ttf')) {
                    $entry['I'] = $file . '-Italic.ttf';
                }
                if (is_file($dir . '/' . $file . '-BoldItalic.ttf')) {
                    $entry['BI'] = $file . '-BoldItalic.ttf';
                }
                $data[$key] = $entry;
                $families[] = $key;
            }
        }
    }
    return ['dir' => $dir ?: null, 'data' => $data, 'families' => $families];
}

/* ====================================================================
 * IMAGENS E LIMPEZA DO HTML
 * ==================================================================== */

function pdfPublicHost(string $url): bool
{
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) {
        return false;
    }
    $ips = @gethostbynamel($host);
    if (!$ips) {
        return false;
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

function pdfImageData(string $url, array &$cx): ?array
{
    if ($cx['imgCount'] >= 6 || !preg_match('#^https?://#i', $url)) {
        return null;
    }
    if (array_key_exists($url, $cx['cache'])) {
        return $cx['cache'][$url] ?: null;
    }
    $cx['cache'][$url] = false;
    if (!pdfPublicHost($url)) {
        return null;
    }
    $context = stream_context_create(['http' => ['timeout' => 8, 'follow_location' => 1, 'max_redirects' => 3, 'user_agent' => 'Idefy-PDF/2.1']]);
    $data = @file_get_contents($url, false, $context, 0, 5 * 1024 * 1024 + 1);
    if ($data === false || strlen($data) > 5 * 1024 * 1024) {
        return null;
    }
    $info = @getimagesizefromstring($data);
    if (!$info) {
        return null;
    }
    $mime = (string)($info['mime'] ?? '');
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        return null;
    }
    $cx['imgCount']++;
    $entry = ['uri' => 'data:' . $mime . ';base64,' . base64_encode($data), 'w' => (int)$info[0], 'h' => (int)$info[1]];
    $cx['cache'][$url] = $entry;
    return $entry;
}

function pdfSourceContent(string $html): string
{
    // Só o artigo: o menu, o chat, o progresso e os botões da aplicação ficam de fora.
    if (preg_match('/<main\b[^>]*class=["\'][^"\']*idf-main[^"\']*["\'][^>]*>(.*?)<\/main>/is', $html, $match)) {
        return $match[1];
    }
    return preg_replace('/<(script|style|noscript|template|nav|aside)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
}

function pdfInlineTags(): array
{
    return ['span', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'mark', 'a', 'code', 'sup', 'sub'];
}

/** Elementos de interface que não fazem sentido num PDF. */
function pdfIsChrome(DOMElement $el): bool
{
    $tag = strtolower($el->nodeName);
    $drop = ['button', 'input', 'textarea', 'select', 'option', 'label', 'canvas', 'svg', 'audio', 'video', 'iframe', 'script', 'style', 'noscript', 'template', 'form', 'dialog', 'nav', 'aside', 'footer', 'object', 'embed'];
    if (in_array($tag, $drop, true)) {
        return true;
    }
    if ($el->hasAttribute('hidden') || strtolower($el->getAttribute('aria-hidden')) === 'true') {
        return true;
    }
    $style = strtolower($el->getAttribute('style'));
    if ($style !== '' && preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/', $style)) {
        return true;
    }
    $role = strtolower($el->getAttribute('role'));
    if (in_array($role, ['dialog', 'alertdialog', 'navigation', 'toolbar', 'menu', 'menubar', 'tooltip', 'status', 'search'], true)) {
        return true;
    }
    $cls = strtolower($el->getAttribute('class') . ' ' . $el->getAttribute('id'));
    if (trim($cls) !== '' && preg_match('/(^|[\s_-])(hamburger|drawer|modal|toast|fab|overlay|backdrop|voicebar|chatbox|topbar|sidebar|tabbar|cookie)([\s_-]|$)/', $cls)) {
        return true;
    }
    return false;
}

/** Botões com texto longo costumam ser conteúdo (ex.: título de um passo); os curtos são interface. */
function pdfKeepButton(string $label): bool
{
    $label = trim($label);
    if (mb_strlen($label, 'UTF-8') < 25 || mb_strlen($label, 'UTF-8') > 160) {
        return false;
    }
    return !preg_match('/^(fechar|limpar|enviar|iniciar|continuar|marcar|concluir|abrir|expandir|recolher|guardar|copiar|partilhar|ouvir|falar|fala com|voltar|seguinte|anterior|cancelar|editar|apagar|remover|desfazer|atualizar|actualizar|perguntar)/iu', $label);
}

/** Percentagem de uma barra de progresso feita com divs (width: NN%). */
function pdfBarPct(DOMElement $el): ?float
{
    if (trim($el->textContent) !== '') {
        return null;
    }
    $barish = (bool)preg_match('/(bar|fill|progress|prog|meter|track|gauge)/i', $el->getAttribute('class') . ' ' . $el->getAttribute('role'));
    $cands = [$el];
    foreach ($el->childNodes as $c) {
        if ($c instanceof DOMElement) {
            $cands[] = $c;
        }
    }
    foreach ($cands as $c) {
        if (preg_match('/(?<![a-z-])width\s*:\s*(\d{1,3}(?:\.\d+)?)\s*%/i', $c->getAttribute('style'), $m)) {
            if ($barish || preg_match('/(bar|fill|progress|prog|meter|gauge)/i', $c->getAttribute('class'))) {
                return min(100.0, (float)$m[1]);
            }
        }
    }
    if ($el->hasAttribute('aria-valuenow') && preg_match('/progress/i', $el->getAttribute('role'))) {
        $max = (float)($el->getAttribute('aria-valuemax') ?: 100);
        return $max > 0 ? min(100.0, ((float)$el->getAttribute('aria-valuenow') / $max) * 100) : null;
    }
    return null;
}

function pdfBar(float $pct): string
{
    $p = (int)round(max(0.0, min(100.0, $pct)));
    if ($p <= 0) {
        return '<table class="bar"><tr><td class="bar-rest" style="width:100%"></td></tr></table>';
    }
    if ($p >= 100) {
        return '<table class="bar"><tr><td class="bar-fill" style="width:100%"></td></tr></table>';
    }
    return '<table class="bar"><tr><td class="bar-fill" style="width:' . $p . '%"></td><td class="bar-rest" style="width:' . (100 - $p) . '%"></td></tr></table>';
}

/** <strong>Dica.</strong> texto... => caixa de destaque. */
function pdfIsCallout(DOMElement $el): bool
{
    $first = null;
    foreach ($el->childNodes as $c) {
        if ($c->nodeType === XML_TEXT_NODE && trim((string)$c->nodeValue) === '') {
            continue;
        }
        $first = $c;
        break;
    }
    if (!($first instanceof DOMElement)) {
        return false;
    }
    $t = strtolower($first->nodeName);
    if ($t !== 'strong' && $t !== 'b') {
        return false;
    }
    if (mb_strlen(trim($el->textContent), 'UTF-8') > 700) {
        return false;
    }
    $label = pdfNorm(trim($first->textContent));
    return (bool)preg_match('/^(dica|nota|atencao|importante|aviso|exemplo|truque|lembrete|cuidado|insight|curiosidade|sabias|resumo|conclusao)/', $label);
}

/** <div><span>etiqueta</span><strong>valor</strong></div> => linha em duas colunas. */
function pdfIsRow(DOMElement $el): bool
{
    $inline = pdfInlineTags();
    $n = 0;
    foreach ($el->childNodes as $c) {
        if ($c->nodeType === XML_TEXT_NODE) {
            if (trim((string)$c->nodeValue) !== '') {
                return false;
            }
            continue;
        }
        if (!($c instanceof DOMElement)) {
            continue;
        }
        $t = strtolower($c->nodeName);
        if (!in_array($t, $inline, true) || $t === 'a') {
            return false;
        }
        $n++;
    }
    return $n >= 2 && $n <= 4;
}

function pdfRowHtml(DOMElement $el, array &$cx): string
{
    $cells = [];
    foreach ($el->childNodes as $c) {
        if (!($c instanceof DOMElement)) {
            continue;
        }
        $inner = pdfWalk($c, $cx);
        $t = strtolower($c->nodeName);
        if ($t === 'strong' || $t === 'b') {
            $inner = '<strong>' . $inner . '</strong>';
        } elseif ($t === 'em' || $t === 'i') {
            $inner = '<em>' . $inner . '</em>';
        }
        $cells[] = $inner;
    }
    $n = count($cells);
    $html = '<table class="row"><tr>';
    foreach ($cells as $i => $cell) {
        $cls = ($i === 0) ? 'r1' : (($i === $n - 1) ? 'r2' : 'rm');
        $html .= '<td class="' . $cls . '">' . $cell . '</td>';
    }
    return $html . '</tr></table>';
}

/** Converte o DOM da ideia em HTML simples e compatível com o mPDF. */
function pdfWalk(DOMNode $node, array &$cx): string
{
    $inline = pdfInlineTags();
    $out = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE) {
            $text = preg_replace('/\s+/u', ' ', (string)$child->nodeValue);
            $out .= pdfText($text === null ? '' : $text);
            continue;
        }
        if (!($child instanceof DOMElement)) {
            continue;
        }
        $tag = strtolower($child->nodeName);

        if ($tag === 'progress') {
            $max = (float)($child->getAttribute('max') ?: 100);
            $val = (float)$child->getAttribute('value');
            $out .= pdfBar($max > 0 ? ($val / $max) * 100 : 0.0);
            continue;
        }
        if (pdfIsChrome($child)) {
            if ($tag === 'button') {
                $label = trim((string)preg_replace('/\s+/u', ' ', $child->textContent));
                if (pdfKeepButton($label)) {
                    $out .= '<strong>' . pdfText($label) . '</strong> ';
                }
            }
            continue;
        }
        $pct = pdfBarPct($child);
        if ($pct !== null) {
            $out .= pdfBar($pct);
            continue;
        }

        switch ($tag) {
            case 'h1':
                if ($cx['skipH1']) {
                    $cx['skipH1'] = false;
                    break;
                }
                $out .= '<h1>' . pdfWalk($child, $cx) . '</h1>';
                break;

            case 'h2':
            case 'h3':
            case 'h4':
                $label = trim((string)preg_replace('/\s+/u', ' ', $child->textContent));
                if ($label === '') {
                    break;
                }
                $cx['hn']++;
                $anchor = 'sec-' . $cx['hn'];
                $prefix = '';
                if ($tag === 'h2') {
                    $cx['h2n']++;
                    $prefix = '<span class="hn">' . str_pad((string)$cx['h2n'], 2, '0', STR_PAD_LEFT) . '</span> ';
                    $cx['toc'][] = ['label' => $label, 'level' => 2, 'anchor' => $anchor, 'num' => $cx['h2n']];
                } elseif ($tag === 'h3') {
                    $cx['toc'][] = ['label' => $label, 'level' => 3, 'anchor' => $anchor, 'num' => 0];
                }
                $out .= '<' . $tag . ' id="' . $anchor . '"><a name="' . $anchor . '"></a>' . $prefix . pdfWalk($child, $cx) . '</' . $tag . '>';
                break;

            case 'p':
                $inner = pdfWalk($child, $cx);
                $plain = pdfPlain($inner);
                if ($plain === '') {
                    break;
                }
                if ($cx['lead'] === '' && mb_strlen($plain, 'UTF-8') >= 70) {
                    $cx['lead'] = $plain;
                }
                $out .= pdfIsCallout($child) ? '<div class="callout">' . $inner . '</div>' : '<p>' . $inner . '</p>';
                break;

            case 'div':
            case 'section':
            case 'article':
            case 'main':
            case 'header':
                if (pdfIsRow($child)) {
                    $out .= pdfRowHtml($child, $cx);
                    break;
                }
                $inner = pdfWalk($child, $cx);
                if (pdfPlain($inner) === '' && strpos($inner, '<img') === false && strpos($inner, '<table') === false) {
                    break;
                }
                $out .= pdfIsCallout($child) ? '<div class="callout">' . $inner . '</div>' : '<div>' . $inner . '</div>';
                break;

            case 'figure':
                $out .= '<div class="figure">' . pdfWalk($child, $cx) . '</div>';
                break;

            case 'figcaption':
                $out .= '<div class="figcap">' . pdfWalk($child, $cx) . '</div>';
                break;

            case 'ul':
            case 'ol':
                $inner = pdfWalk($child, $cx);
                if (trim($inner) !== '') {
                    $out .= '<div class="lst">' . $inner . '</div>';
                }
                break;

            case 'li':
                $inner = pdfWalk($child, $cx);
                $plain = pdfPlain($inner);
                if ($plain === '' && strpos($inner, '<img') === false) {
                    break;
                }
                $parentTag = $child->parentNode ? strtolower($child->parentNode->nodeName) : 'ul';
                $idx = 0;
                for ($p = $child->previousSibling; $p; $p = $p->previousSibling) {
                    if ($p instanceof DOMElement && strtolower($p->nodeName) === 'li') {
                        $idx++;
                    }
                }
                $glyph = ($parentTag === 'ol') ? ($idx + 1) . '.' : '{{BUL}}';
                $plainLen = mb_strlen($plain, 'UTF-8');
                if (count($cx['bullets']) < 6 && $plainLen >= 12 && $plainLen <= 110) {
                    $cx['bullets'][] = $plain;
                }
                $out .= '<table class="li"><tr><td class="lb b' . ($idx % 3) . '">' . $glyph . '</td><td class="lt">' . $inner . '</td></tr></table>';
                break;

            case 'blockquote':
                $out .= '<blockquote>' . pdfWalk($child, $cx) . '</blockquote>';
                break;

            case 'table':
                $rows = $child->getElementsByTagName('tr')->length;
                $out .= '<table class="data' . ($rows <= 8 ? ' keep' : '') . '">' . pdfWalk($child, $cx) . '</table>';
                break;

            case 'caption':
            case 'thead':
            case 'tbody':
            case 'tfoot':
            case 'tr':
                $out .= '<' . $tag . '>' . pdfWalk($child, $cx) . '</' . $tag . '>';
                break;

            case 'th':
            case 'td':
                $attrs = '';
                foreach (['colspan', 'rowspan'] as $a) {
                    $v = $child->getAttribute($a);
                    if ($v !== '' && ctype_digit($v) && (int)$v > 1 && (int)$v < 20) {
                        $attrs .= ' ' . $a . '="' . (int)$v . '"';
                    }
                }
                $z = '';
                if ($tag === 'td') {
                    $ri = 0;
                    $tr = $child->parentNode;
                    if ($tr) {
                        for ($p = $tr->previousSibling; $p; $p = $p->previousSibling) {
                            if ($p instanceof DOMElement && strtolower($p->nodeName) === 'tr') {
                                $ri++;
                            }
                        }
                    }
                    $z = ' class="z' . ($ri % 2) . '"';
                }
                $out .= '<' . $tag . $attrs . $z . '>' . pdfWalk($child, $cx) . '</' . $tag . '>';
                break;

            case 'img':
                $img = pdfImageData(trim($child->getAttribute('src')), $cx);
                if ($img) {
                    $mm = min(150, max(30, $img['w'] * 25.4 / 96));
                    $out .= '<div class="img"><img src="' . pdfText($img['uri']) . '" style="width:' . round($mm, 1) . 'mm" alt=""></div>';
                }
                break;

            case 'a':
                $href = trim($child->getAttribute('href'));
                $inner = pdfWalk($child, $cx);
                if (preg_match('#^(https?://|mailto:)#i', $href)) {
                    $label = pdfPlain($inner);
                    if ($label === '') {
                        break;
                    }
                    $cx['links'][$href] = $label;
                    $anchor = '<a href="' . pdfText($href) . '">' . $inner . '</a>';
                    $isBtn = preg_match('/(btn|button|cta|botao|link-card|tool)/i', $child->getAttribute('class'));
                    $out .= $isBtn ? '<div class="lbtn">' . $anchor . '</div>' : $anchor;
                } else {
                    $out .= $inner;
                }
                break;

            case 'br':
                $out .= '<br>';
                break;

            case 'hr':
                $out .= '<hr>';
                break;

            case 'pre':
                $out .= '<pre>' . pdfText($child->textContent) . '</pre>';
                break;

            case 'strong':
            case 'b':
            case 'em':
            case 'i':
            case 'u':
            case 's':
            case 'small':
            case 'mark':
            case 'code':
            case 'sup':
            case 'sub':
            case 'span':
                $inner = pdfWalk($child, $cx);
                if ($inner === '') {
                    break;
                }
                $out .= ($tag === 'span') ? $inner : '<' . $tag . '>' . $inner . '</' . $tag . '>';
                break;

            case 'dl':
                $out .= '<div class="dl">' . pdfWalk($child, $cx) . '</div>';
                break;
            case 'dt':
                $out .= '<div class="dt">' . pdfWalk($child, $cx) . '</div>';
                break;
            case 'dd':
                $out .= '<div class="dd">' . pdfWalk($child, $cx) . '</div>';
                break;
            case 'details':
                $out .= '<div class="step">' . pdfWalk($child, $cx) . '</div>';
                break;
            case 'summary':
                $out .= '<div class="step-t">' . pdfWalk($child, $cx) . '</div>';
                break;

            default:
                $out .= pdfWalk($child, $cx);
                break;
        }

        // Elementos inline colados (sem espaço no HTML original) ficavam "EtiquetaValor".
        if (in_array($tag, $inline, true)) {
            $next = $child->nextSibling;
            if ($next instanceof DOMElement && in_array(strtolower($next->nodeName), $inline, true) && substr($out, -1) !== ' ') {
                $out .= ' ';
            }
        }
    }
    return $out;
}

function pdfCleanHtml(string $html, array &$cx): string
{
    $html = pdfSourceContent($html);
    $html = preg_replace('/<(script|style|noscript|template|iframe|object|embed)\b[^>]*>.*?<\/\1>/is', '', $html) ?? '';
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="pdf-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $dom->getElementById('pdf-root');
    if (!$root) {
        return '<p>Sem conteúdo disponível.</p>';
    }
    $out = pdfWalk($root, $cx);
    return trim($out) !== '' ? $out : '<p>Sem conteúdo disponível.</p>';
}

/* ====================================================================
 * DECORAÇÃO: FUNDO DE PÁGINA (GD) E ARTE DA CAPA (SVG)
 * ==================================================================== */

/** PNG de página inteira: fundo + padrão do tema + moldura. Devolve data-URI ou null. */
function pdfPageBackground(array $t, int $seed): ?string
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        return null;
    }
    $W = 794;
    $H = 1123;
    $im = @imagecreatetruecolor($W, $H);
    if (!$im) {
        return null;
    }
    $col = function ($hex) use ($im) {
        $c = pdfRgb($hex);
        return imagecolorallocate($im, $c[0], $c[1], $c[2]);
    };
    $bg = $t['bg'];
    imagefilledrectangle($im, 0, 0, $W, $H, $col($bg));
    $p1 = $col(pdfMix($bg, $t['accent'], 0.07));
    $p2 = $col(pdfMix($bg, $t['accent'], 0.14));
    $rnd = function () use (&$seed) {
        $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
        return $seed / 2147483647;
    };

    switch ($t['pattern']) {
        case 'grid':
        case 'circuit':
            for ($x = 0; $x <= $W; $x += 26) {
                imageline($im, $x, 0, $x, $H, ($x % 130 === 0) ? $p2 : $p1);
            }
            for ($y = 0; $y <= $H; $y += 26) {
                imageline($im, 0, $y, $W, $y, ($y % 130 === 0) ? $p2 : $p1);
            }
            break;
        case 'paper':
            $rule = $col(pdfMix($bg, $t['accent2'], 0.20));
            for ($y = 100; $y < $H - 60; $y += 30) {
                imageline($im, 0, $y, $W, $y, $rule);
            }
            imageline($im, 84, 0, 84, $H, $col(pdfMix($bg, '#e05a6d', 0.30)));
            $hole = $col(pdfMix($bg, '#000000', 0.10));
            for ($y = 120; $y < $H - 80; $y += 190) {
                imagefilledellipse($im, 40, $y, 16, 16, $hole);
            }
            break;
        case 'dots':
            for ($y = 40; $y < $H; $y += 26) {
                for ($x = 40; $x < $W; $x += 26) {
                    imagefilledellipse($im, $x, $y, 3, 3, $p2);
                }
            }
            break;
        case 'waves':
            for ($k = 0; $k < 4; $k++) {
                $y0 = $H - 150 + $k * 24;
                for ($x = 0; $x < $W; $x += 6) {
                    imageline($im, $x, (int)($y0 + sin($x / 60 + $k) * 12), $x + 6, (int)($y0 + sin(($x + 6) / 60 + $k) * 12), $p1);
                }
            }
            break;
        case 'organic':
            $blob = $col(pdfMix($bg, $t['accent'], 0.09));
            imagefilledellipse($im, 40, 60, 460, 460, $blob);
            imagefilledellipse($im, $W - 20, $H - 80, 560, 560, $col(pdfMix($bg, $t['accent2'], 0.09)));
            break;
        case 'checks':
            for ($i = 0; $i < 44; $i++) {
                $c = ($i % 2 === 0) ? $p2 : $p1;
                imagefilledrectangle($im, 44 + $i * 16, 44, 44 + $i * 16 + 15, 58, $c);
                imagefilledrectangle($im, 44 + $i * 16, $H - 58, 44 + $i * 16 + 15, $H - 44, $c);
            }
            break;
        case 'contour':
            for ($r = 60; $r <= 420; $r += 40) {
                imageellipse($im, $W - 80, $H - 100, $r * 2, (int)($r * 1.4), $p1);
            }
            for ($r = 60; $r <= 260; $r += 40) {
                imageellipse($im, 60, 120, $r * 2, (int)($r * 1.3), $p1);
            }
            break;
        case 'leaf':
            for ($r = 120; $r <= 420; $r += 60) {
                imagearc($im, 0, $H, $r * 2, $r * 2, 270, 360, $p2);
                imagearc($im, $W, 0, $r * 2, $r * 2, 90, 180, $p1);
            }
            break;
        case 'confetti':
            $cc = [$p1, $p2, $col(pdfMix($bg, $t['accent2'], 0.16)), $col(pdfMix($bg, $t['gold'], 0.22))];
            for ($i = 0; $i < 70; $i++) {
                $x = (int)($rnd() * ($W - 20)) + 10;
                $y = (int)($rnd() * ($H - 20)) + 10;
                imagefilledrectangle($im, $x, $y, $x + 5, $y + 5, $cc[$i % 4]);
            }
            break;
        default:
            imagefilledellipse($im, 120, 180, 520, 520, $col(pdfMix($bg, $t['accent'], 0.06)));
            imagefilledellipse($im, $W - 60, $H - 200, 640, 640, $col(pdfMix($bg, $t['accent2'], 0.06)));
            break;
    }

    // Moldura (a 7 mm da margem da folha)
    $m = 26;
    $fa = $col($t['accent']);
    $fl = $col($t['line']);
    $rr = function ($x1, $y1, $x2, $y2, $r, $c, $th) use ($im) {
        imagesetthickness($im, $th);
        imageline($im, $x1 + $r, $y1, $x2 - $r, $y1, $c);
        imageline($im, $x1 + $r, $y2, $x2 - $r, $y2, $c);
        imageline($im, $x1, $y1 + $r, $x1, $y2 - $r, $c);
        imageline($im, $x2, $y1 + $r, $x2, $y2 - $r, $c);
        imagearc($im, $x1 + $r, $y1 + $r, 2 * $r, 2 * $r, 180, 270, $c);
        imagearc($im, $x2 - $r, $y1 + $r, 2 * $r, 2 * $r, 270, 360, $c);
        imagearc($im, $x2 - $r, $y2 - $r, 2 * $r, 2 * $r, 0, 90, $c);
        imagearc($im, $x1 + $r, $y2 - $r, 2 * $r, 2 * $r, 90, 180, $c);
    };
    switch ($t['border']) {
        case 'double':
            $rr($m, $m, $W - $m, $H - $m, 2, $fa, 3);
            $rr($m + 8, $m + 8, $W - $m - 8, $H - $m - 8, 2, $fa, 1);
            break;
        case 'neon':
            $rr($m - 4, $m - 4, $W - $m + 4, $H - $m + 4, 18, $fl, 1);
            $rr($m, $m, $W - $m, $H - $m, 14, $fa, 2);
            break;
        case 'circuit':
            $rr($m, $m, $W - $m, $H - $m, 2, $fa, 2);
            imagefilledrectangle($im, $m - 5, $m - 5, $m + 9, $m + 9, $fa);
            imagefilledrectangle($im, $W - $m - 9, $m - 5, $W - $m + 5, $m + 9, $fa);
            imagefilledrectangle($im, $m - 5, $H - $m - 9, $m + 9, $H - $m + 5, $fa);
            imagefilledrectangle($im, $W - $m - 9, $H - $m - 9, $W - $m + 5, $H - $m + 5, $fa);
            break;
        case 'notebook':
            $rr($m, $m, $W - $m, $H - $m, 2, $fl, 1);
            break;
        case 'soft':
            $rr($m, $m, $W - $m, $H - $m, 44, $fl, 2);
            break;
        case 'brush':
            $rr($m, $m, $W - $m, $H - $m, 12, $fa, 5);
            $rr($m + 10, $m + 10, $W - $m - 10, $H - $m - 10, 6, $col($t['accent2']), 1);
            break;
        case 'tile':
            for ($x = $m; $x < $W - $m; $x += 14) {
                imagefilledrectangle($im, $x, $m, $x + 6, $m + 6, $fa);
                imagefilledrectangle($im, $x, $H - $m - 6, $x + 6, $H - $m, $fa);
            }
            for ($y = $m; $y < $H - $m; $y += 14) {
                imagefilledrectangle($im, $m, $y, $m + 6, $y + 6, $fa);
                imagefilledrectangle($im, $W - $m - 6, $y, $W - $m, $y + 6, $fa);
            }
            break;
        case 'map':
            imagesetthickness($im, 2);
            for ($x = $m; $x < $W - $m; $x += 20) {
                imageline($im, $x, $m, min($x + 12, $W - $m), $m, $fa);
                imageline($im, $x, $H - $m, min($x + 12, $W - $m), $H - $m, $fa);
            }
            for ($y = $m; $y < $H - $m; $y += 20) {
                imageline($im, $m, $y, $m, min($y + 12, $H - $m), $fa);
                imageline($im, $W - $m, $y, $W - $m, min($y + 12, $H - $m), $fa);
            }
            break;
        case 'leaf':
            $rr($m, $m, $W - $m, $H - $m, 30, $fa, 2);
            imagearc($im, $m, $m, 150, 150, 0, 90, $col($t['accent2']));
            imagearc($im, $W - $m, $H - $m, 150, 150, 180, 270, $col($t['accent2']));
            break;
        case 'ribbon':
            $rr($m, $m, $W - $m, $H - $m, 4, $fa, 2);
            imagesetthickness($im, 6);
            imageline($im, $m, $m + 60, $m + 60, $m, $col($t['accent2']));
            imageline($im, $W - $m, $H - $m - 60, $W - $m - 60, $H - $m, $col($t['accent2']));
            break;
        default:
            $rr($m, $m, $W - $m, $H - $m, 16, $fa, 2);
            break;
    }

    ob_start();
    imagepng($im, null, 9);
    $png = ob_get_clean();
    imagedestroy($im);
    if (!$png) {
        return null;
    }
    return 'data:image/png;base64,' . base64_encode($png);
}

/** Arte vetorial da capa (SVG inline, só formas simples e cores já misturadas). */
function pdfMotifSvg(array $t, int $seed): string
{
    $f = function ($n) {
        return number_format((float)$n, 2, '.', '');
    };
    $c1 = $t['cvtint'];
    $c2 = $t['cvtint2'];
    $hi = pdfMix($t['accent2'], $t['cover1'], 0.40);
    $gd = pdfMix($t['gold'], $t['cover1'], 0.45);
    $rnd = function () use (&$seed) {
        $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
        return $seed / 2147483647;
    };
    $s = '<svg xmlns="http://www.w3.org/2000/svg" width="793.7" height="1122.5" viewBox="0 0 210 297">';

    switch ($t['pattern']) {
        case 'circuit':
            for ($i = 0; $i < 10; $i++) {
                $y = 14 + $i * 11;
                $x1 = 110 + $rnd() * 40;
                $x2 = $x1 + 20 + $rnd() * 50;
                $s .= '<line x1="' . $f($x1) . '" y1="' . $f($y) . '" x2="' . $f($x2) . '" y2="' . $f($y) . '" stroke="' . $c2 . '" stroke-width="0.5"/>';
                $s .= '<circle cx="' . $f($x2) . '" cy="' . $f($y) . '" r="1.6" fill="' . $hi . '"/>';
                if ($i % 3 === 0) {
                    $s .= '<line x1="' . $f($x2) . '" y1="' . $f($y) . '" x2="' . $f($x2) . '" y2="' . $f($y + 11) . '" stroke="' . $c2 . '" stroke-width="0.5"/>';
                }
            }
            $s .= '<rect x="150" y="150" width="46" height="46" fill="none" stroke="' . $c2 . '" stroke-width="0.6"/>';
            $s .= '<rect x="158" y="158" width="30" height="30" fill="none" stroke="' . $hi . '" stroke-width="0.5"/>';
            break;
        case 'grid':
            for ($i = 0; $i < 6; $i++) {
                $cx = 120 + $i * 14;
                $cy = 40 + $i * 12;
                $s .= '<polygon points="' . $f($cx) . ',' . $f($cy - 10) . ' ' . $f($cx + 10) . ',' . $f($cy) . ' ' . $f($cx) . ',' . $f($cy + 10) . ' ' . $f($cx - 10) . ',' . $f($cy) . '" fill="none" stroke="' . ($i % 2 ? $hi : $c2) . '" stroke-width="0.6"/>';
            }
            for ($i = 0; $i < 8; $i++) {
                $s .= '<line x1="0" y1="' . $f(200 + $i * 12) . '" x2="210" y2="' . $f(200 + $i * 12) . '" stroke="' . $c1 . '" stroke-width="0.4"/>';
            }
            break;
        case 'waves':
            $s .= '<path d="M0,226 C50,206 90,246 140,226 S190,212 210,222 L210,297 L0,297 Z" fill="' . $c1 . '"/>';
            $s .= '<path d="M0,246 C50,226 90,266 140,246 S190,232 210,242 L210,297 L0,297 Z" fill="' . $c2 . '"/>';
            $s .= '<circle cx="168" cy="52" r="30" fill="' . $c1 . '"/><circle cx="168" cy="52" r="18" fill="none" stroke="' . $gd . '" stroke-width="0.8"/>';
            break;
        case 'paper':
            for ($i = 0; $i < 9; $i++) {
                $s .= '<line x1="120" y1="' . $f(20 + $i * 10) . '" x2="200" y2="' . $f(20 + $i * 10) . '" stroke="' . $c2 . '" stroke-width="0.4"/>';
            }
            $s .= '<line x1="118" y1="14" x2="118" y2="112" stroke="' . $hi . '" stroke-width="0.6"/>';
            $s .= '<rect x="186" y="0" width="10" height="34" fill="' . $gd . '"/>';
            break;
        case 'organic':
            $s .= '<circle cx="170" cy="50" r="48" fill="' . $c1 . '"/><circle cx="140" cy="92" r="34" fill="' . $c2 . '"/>';
            $s .= '<circle cx="188" cy="112" r="22" fill="none" stroke="' . $hi . '" stroke-width="0.7"/>';
            break;
        case 'dots':
            for ($j = 0; $j < 7; $j++) {
                for ($i = 0; $i < 8; $i++) {
                    $s .= '<circle cx="' . $f(110 + $i * 12) . '" cy="' . $f(16 + $j * 12) . '" r="1.3" fill="' . $c2 . '"/>';
                }
            }
            $s .= '<circle cx="176" cy="70" r="26" fill="none" stroke="' . $hi . '" stroke-width="0.8"/>';
            break;
        case 'checks':
            for ($j = 0; $j < 4; $j++) {
                for ($i = 0; $i < 6; $i++) {
                    $s .= '<rect x="' . $f(126 + $i * 14) . '" y="' . $f(14 + $j * 14) . '" width="14" height="14" fill="' . ((($i + $j) % 2) ? $c2 : $c1) . '"/>';
                }
            }
            break;
        case 'contour':
            for ($r = 20; $r <= 90; $r += 14) {
                $s .= '<ellipse cx="165" cy="70" rx="' . $r . '" ry="' . $f($r * 0.65) . '" fill="none" stroke="' . $c2 . '" stroke-width="0.5"/>';
            }
            $s .= '<path d="M20,250 C60,210 100,260 150,215" fill="none" stroke="' . $hi . '" stroke-width="0.8" stroke-dasharray="2 2"/>';
            break;
        case 'leaf':
            for ($i = 0; $i < 6; $i++) {
                $x = 110 + $i * 15;
                $y = 30 + ($i % 3) * 22;
                $s .= '<path d="M' . $x . ',' . $y . ' Q' . ($x + 12) . ',' . ($y - 18) . ' ' . ($x + 24) . ',' . $y . ' Q' . ($x + 12) . ',' . ($y + 18) . ' ' . $x . ',' . $y . ' Z" fill="' . ($i % 2 ? $c2 : $c1) . '"/>';
            }
            $s .= '<line x1="110" y1="120" x2="200" y2="40" stroke="' . $hi . '" stroke-width="0.6"/>';
            break;
        case 'confetti':
            $cols = [$c1, $c2, $hi, $gd];
            for ($i = 0; $i < 28; $i++) {
                $x = 10 + $rnd() * 190;
                $y = 10 + $rnd() * 150;
                if ($i % 2 === 0) {
                    $s .= '<circle cx="' . $f($x) . '" cy="' . $f($y) . '" r="' . $f(1.2 + $rnd() * 2.4) . '" fill="' . $cols[$i % 4] . '"/>';
                } else {
                    $s .= '<rect x="' . $f($x) . '" y="' . $f($y) . '" width="3.4" height="3.4" fill="' . $cols[$i % 4] . '"/>';
                }
            }
            break;
        default:
            $s .= '<circle cx="165" cy="56" r="58" fill="' . $c1 . '"/><circle cx="132" cy="104" r="34" fill="' . $c2 . '"/>';
            $s .= '<circle cx="190" cy="120" r="20" fill="none" stroke="' . $hi . '" stroke-width="0.7"/>';
            break;
    }
    $s .= '<line x1="20" y1="278" x2="190" y2="278" stroke="' . $c2 . '" stroke-width="0.4"/>';
    return $s . '</svg>';
}

/* ====================================================================
 * CSS, CAPA, ÍNDICE E REFERÊNCIAS
 * ==================================================================== */

function pdfH2Css(string $sel, string $style, string $col, string $on, string $paper): string
{
    switch ($style) {
        case 'pill':
            return "{$sel} h2 { background-color: {$col}; color: {$on}; padding: 2.4mm 4mm; border-radius: 3mm; }\n";
        case 'under':
            return "{$sel} h2 { color: {$col}; border-bottom: 0.7mm solid {$col}; padding-bottom: 2mm; }\n";
        case 'box':
            return "{$sel} h2 { color: {$col}; background-color: {$paper}; border: 0.5mm solid {$col}; padding: 2.2mm 4mm; border-radius: 4mm; }\n";
        default:
            return "{$sel} h2 { color: {$col}; border-left: 2.4mm solid {$col}; padding-left: 4mm; }\n";
    }
}

function pdfCss(array $t, bool $fancy): string
{
    $font = $t['font'];
    $head = $t['headfont'];
    $bg = $t['bg'];
    $paper = $t['paper'];
    $ink = $t['ink'];
    $muted = $t['muted'];
    $ac = $t['accent'];
    $ac2 = $t['accent2'];
    $gold = $t['gold'];
    $line = $t['line'];
    $c1 = $t['cover1'];
    $c2 = $t['cover2'];
    $ct = $t['cvtint'];
    $ck = $t['ckick'];
    $cs = $t['csub'];
    $soft = $t['soft'];
    $grad = $fancy ? "background-image: linear-gradient(to bottom, {$c1}, {$c2});" : '';

    // Regras que mudam por secção (3 cores em rotação) e por tema (estilo do título)
    $per = pdfH2Css('', $t['h2'], $ac, '#ffffff', $paper);
    foreach ([0, 1, 2] as $i) {
        $col = $t['sec'][$i];
        $on = ($i === 2) ? '#1b1b1b' : '#ffffff';
        $sel = '.c' . $i;
        $secBox = ($t['h2'] === 'bar') ? "border-top: 1.6mm solid {$col};" : "border-left: 2mm solid {$col};";
        $per .= "{$sel} { background-color: {$t['tint'][$i]}; {$secBox} }\n";
        $per .= pdfH2Css($sel, $t['h2'], $col, $on, $t['tint'][$i]);
        $per .= "{$sel} h3 { color: {$col}; }\n";
        $per .= "{$sel} th { background-color: {$col}; color: {$on}; }\n";
        $per .= "{$sel} td.z1 { background-color: {$t['zebra'][$i]}; }\n";
        $per .= "{$sel} .callout { border-left-color: {$col}; }\n";
        $per .= "{$sel} .lbtn { background-color: {$col}; }\n";
        $per .= "{$sel} .lbtn a { color: {$on}; }\n";
        $per .= "{$sel} .step { border-left-color: {$col}; }\n";
        $per .= "{$sel} .step-t { color: {$col}; }\n";
        $per .= "{$sel} td.bar-fill { background-color: {$col}; }\n";
        $per .= "{$sel} td.r2 { color: {$col}; }\n";
        $per .= "{$sel} blockquote { border-left-color: {$col}; }\n";
        $per .= "td.toc-n{$i} { background-color: {$col}; color: {$on}; }\n";
        $per .= "td.b{$i} { color: {$col}; }\n";
    }

    return <<<CSS
body { font-family: {$font}; font-size: 10pt; line-height: 1.5; color: {$ink}; background-color: {$bg}; }
h1, h2, h3, h4, h5 { font-family: {$head}; page-break-after: avoid; line-height: 1.2; color: {$ink}; }
h1 { font-size: 21pt; color: {$ac}; margin: 0 0 4mm 0; }
h2 { font-size: 15pt; margin: 0 0 4mm 0; }
h3 { font-size: 12pt; color: {$ac2}; margin: 5mm 0 2mm 0; }
h4 { font-size: 10.5pt; color: {$gold}; margin: 4mm 0 1.5mm 0; }
p { margin: 0 0 3mm 0; text-align: left; }
a { color: {$ac}; text-decoration: underline; }
.hn { font-size: 8.5pt; letter-spacing: 0.5mm; }
.intro { padding: 0 1mm 4mm 1mm; }
.sec { padding: 6mm 6mm 3mm 6mm; margin: 0 0 5mm 0; }
.lst { margin: 1mm 0 3mm 0; }
table.li { width: 100%; border-collapse: collapse; margin: 0 0 1.4mm 0; }
td.lb { width: 6mm; vertical-align: top; padding: 0; font-weight: bold; font-size: 9pt; }
td.lt { vertical-align: top; padding: 0; }
blockquote { border-left: 1.8mm solid {$ac2}; background-color: {$paper}; padding: 4mm 5mm; margin: 4mm 0; color: {$muted}; font-style: italic; }
.callout { background-color: {$soft}; border-left: 1.8mm solid {$ac2}; padding: 3.2mm 4.5mm; margin: 3mm 0; page-break-inside: avoid; }
.step { background-color: {$paper}; border: 0.3mm solid {$line}; border-left: 1.8mm solid {$ac2}; padding: 3mm 4mm; margin: 3mm 0; page-break-inside: avoid; }
.step-t { font-weight: bold; color: {$ac}; margin-bottom: 1mm; }
table.row { width: 100%; border-collapse: collapse; margin: 0; border-bottom: 0.2mm solid {$line}; }
td.r1 { padding: 1.6mm 2mm 1.6mm 0; }
td.rm { padding: 1.6mm 2mm; text-align: center; }
td.r2 { padding: 1.6mm 0 1.6mm 2mm; text-align: right; font-weight: bold; color: {$ac}; }
table.bar { width: 100%; border-collapse: collapse; margin: 2mm 0 3mm 0; }
td.bar-fill { background-color: {$ac}; height: 3.2mm; padding: 0; }
td.bar-rest { background-color: {$line}; height: 3.2mm; padding: 0; }
table.data { width: 100%; border-collapse: collapse; margin: 4mm 0; background-color: {$paper}; border: 0.4mm solid {$line}; }
table.keep { page-break-inside: avoid; }
caption { color: {$ac}; text-align: left; font-size: 9pt; font-weight: bold; padding: 2mm 1mm; }
th { background-color: {$ac}; color: #ffffff; font-weight: bold; font-size: 9pt; padding: 2.6mm 2.5mm; text-align: left; }
td { color: {$ink}; font-size: 9.5pt; padding: 2.4mm 2.5mm; border-bottom: 0.25mm solid {$line}; vertical-align: top; }
td.z1 { background-color: {$soft}; }
.lbtn { display: block; margin: 2mm 0; padding: 2.4mm 5mm; background-color: {$ac}; border-radius: 6mm; text-align: center; }
.lbtn a { color: #ffffff; text-decoration: none; font-weight: bold; }
.figure, .img { text-align: center; margin: 3mm 0; page-break-inside: avoid; }
.figcap { color: {$muted}; text-align: center; font-size: 8.5pt; }
img { border: 0.3mm solid {$line}; }
hr { border: 0; border-top: 0.35mm solid {$line}; margin: 5mm 0; }
code, pre { color: {$ac}; background-color: {$paper}; font-size: 9pt; }
mark { background-color: {$gold}; color: #1b1b1b; }
.dt { font-weight: bold; color: {$ac}; margin-top: 2mm; }
.dd { margin: 0 0 2mm 5mm; }
{$per}
.cv-bg { position: absolute; left: 0; top: 0; width: 210mm; height: 297mm; background-color: {$c1}; {$grad} }
.cv-stripe { position: absolute; left: 0; top: 0; width: 14mm; height: 297mm; background-color: {$ac2}; }
.cv-art { position: absolute; left: 0; top: 0; width: 210mm; height: 297mm; }
.cv-wm { position: absolute; left: 16mm; top: 44mm; width: 190mm; height: 40mm; color: {$ct}; font-family: {$head}; font-size: 66pt; font-weight: bold; letter-spacing: 3mm; }
.cv-wrap { padding: 20mm 20mm 0 20mm; color: #ffffff; height: 270mm; }
.cv-split { padding-left: 30mm; }
.cv-center { text-align: center; }
table.cv-top { width: 100%; border-collapse: collapse; }
td.cv-k { color: {$ck}; font-size: 8.5pt; font-weight: bold; letter-spacing: 1.2mm; padding: 0; border: 0; background-color: transparent; }
td.cv-kr { text-align: right; }
.cv-icon { color: {$ck}; font-size: 24pt; margin: 0 0 3mm 0; }
.cv-title { color: #ffffff; font-family: {$head}; line-height: 1.12; margin: 0 0 4mm 0; }
.cv-sub { color: {$cs}; font-size: 12.5pt; line-height: 1.4; margin: 0 0 9mm 0; }
table.chips { border-collapse: collapse; margin: 0 0 9mm 0; }
td.chip { background-color: {$c2}; color: #ffffff; font-size: 8.5pt; font-weight: bold; padding: 1.8mm 4mm; border: 0.3mm solid {$ck}; }
td.chip-gap { width: 2.5mm; padding: 0; border: 0; background-color: transparent; }
.cv-card { background-color: {$paper}; color: {$ink}; padding: 6mm 7mm; border-left: 2mm solid {$ac2}; border-radius: 5mm; text-align: left; }
.cv-ct { color: {$ac}; font-size: 8pt; font-weight: bold; letter-spacing: 1mm; margin-bottom: 2mm; }
.cv-tx { font-size: 10.5pt; line-height: 1.5; color: {$ink}; }
table.cv-li { width: 100%; border-collapse: collapse; margin-top: 3mm; }
td.cv-lb { width: 6mm; color: {$ac2}; font-size: 9pt; vertical-align: top; padding: 0.6mm 0; border: 0; background-color: transparent; }
table.cv-li td { font-size: 9.5pt; color: {$ink}; border: 0; background-color: transparent; padding: 0.6mm 0; }
.cv-foot { color: {$cs}; font-size: 8.5pt; margin-top: 8mm; }
.toc { page-break-after: always; }
.toc-kicker, .section-label { color: {$ac}; font-size: 8pt; font-weight: bold; letter-spacing: 1.2mm; }
.toc-title { font-family: {$head}; color: {$ink}; font-size: 30pt; font-weight: bold; margin: 2mm 0 1mm 0; }
.toc-rule { border-top: 1mm solid {$ac}; margin: 3mm 0 7mm 0; width: 40mm; }
table.toc-row { width: 100%; border-collapse: collapse; margin: 0 0 2.2mm 0; background-color: {$paper}; border: 0.3mm solid {$line}; }
td.toc-n { width: 13mm; text-align: center; font-weight: bold; font-size: 11pt; padding: 3.2mm 0; border: 0; }
td.toc-t { padding: 3.2mm 4mm; font-size: 11pt; font-weight: bold; color: {$ink}; border: 0; }
td.toc-t a { color: {$ink}; text-decoration: none; }
table.toc-sub { width: 100%; border-collapse: collapse; margin: 0 0 0.5mm 0; }
td.toc-d { width: 21mm; text-align: right; color: {$ac2}; padding: 1.2mm 2mm 1.2mm 0; font-size: 8pt; border: 0; }
td.toc-st { padding: 1.2mm 0; font-size: 9.5pt; color: {$muted}; border: 0; }
td.toc-st a { color: {$muted}; text-decoration: none; }
.toc-note { margin-top: 8mm; padding: 4mm 5mm; background-color: {$soft}; border-left: 1.6mm solid {$ac2}; font-size: 9pt; color: {$muted}; }
.refs { page-break-before: always; }
.refs li { margin-bottom: 3mm; }
.url { color: {$muted}; font-size: 7.5pt; }
.muted { color: {$muted}; }
.meta { color: {$muted}; text-align: center; font-size: 8pt; margin-top: 8mm; }
CSS;
}

function pdfCoverHtml(array $t, array $m, bool $fancy): string
{
    $layout = $t['layout'];
    $len = mb_strlen($m['title'], 'UTF-8');
    $fs = $len <= 20 ? 40 : ($len <= 34 ? 34 : ($len <= 60 ? 28 : 23));
    $spacer = ($layout === 'split') ? 50 : (($layout === 'center') ? 64 : 58);

    $html = '<div class="cv-bg"></div>';
    if ($layout === 'split') {
        $html .= '<div class="cv-stripe"></div>';
    }
    if ($fancy) {
        $html .= '<div class="cv-art">' . pdfMotifSvg($t, $m['seed']) . '</div>';
    }
    $html .= '<div class="cv-wm">' . pdfText($t['watermark']) . '</div>';

    $cls = 'cv-wrap' . ($layout === 'center' ? ' cv-center' : '') . ($layout === 'split' ? ' cv-split' : '');
    $html .= '<div class="' . $cls . '">';
    $html .= '<table class="cv-top"><tr><td class="cv-k">IDEFY · EUREKA LABS</td><td class="cv-k cv-kr">' . pdfText(mb_strtoupper($t['label'], 'UTF-8')) . '</td></tr></table>';
    $html .= '<div style="height:' . $spacer . 'mm"></div>';
    $html .= '<div class="cv-icon">' . pdfText($t['icon']) . '</div>';
    $html .= '<h1 class="cv-title" style="font-size:' . $fs . 'pt">' . pdfText($m['title']) . '</h1>';
    $html .= '<div class="cv-sub">' . pdfText($t['tagline']) . '</div>';

    $chips = [$t['label'], $m['secCount'] > 0 ? $m['secCount'] . ' secções' : 'Ideia curta', $m['date']];
    $html .= '<table class="chips"' . ($layout === 'center' ? ' align="center"' : '') . '><tr>';
    foreach ($chips as $i => $c) {
        if ($i > 0) {
            $html .= '<td class="chip-gap"></td>';
        }
        $html .= '<td class="chip">' . pdfText($c) . '</td>';
    }
    $html .= '</tr></table>';

    $lead = $m['lead'] !== '' ? $m['lead'] : 'Uma publicação preparada pelo Idefy para transformar intenção em ação.';
    $bul = '';
    if (!empty($m['bullets'])) {
        $bul = '<table class="cv-li">';
        foreach (array_slice($m['bullets'], 0, 3) as $b) {
            $bul .= '<tr><td class="cv-lb">{{BUL}}</td><td>' . pdfText(pdfCut($b, 100)) . '</td></tr>';
        }
        $bul .= '</table>';
    }
    $html .= '<div class="cv-card"><div class="cv-ct">' . pdfText($t['icon']) . '  VISÃO GERAL</div><div class="cv-tx">' . pdfText(pdfCut($lead, 300)) . '</div>' . $bul . '</div>';
    $html .= '<div class="cv-foot">Idefy PDF maker · Eureka Labs · ' . pdfText($m['date']) . '</div>';
    $html .= '</div>';
    return $html;
}

function pdfTocHtml(array $t, array $cx): string
{
    $html = '<div class="toc"><div class="toc-kicker">MAPA DA IDEIA</div><div class="toc-title">Índice</div><div class="toc-rule"></div>';
    if (empty($cx['toc'])) {
        return $html . '<table class="toc-row"><tr><td class="toc-n toc-n0">' . pdfText($t['icon']) . '</td><td class="toc-t">Conteúdo principal</td></tr></table></div>';
    }
    foreach (array_slice($cx['toc'], 0, 40) as $item) {
        if ($item['level'] === 2) {
            $k = max(0, ($item['num'] - 1)) % 3;
            $html .= '<table class="toc-row"><tr><td class="toc-n toc-n' . $k . '">' . str_pad((string)$item['num'], 2, '0', STR_PAD_LEFT) . '</td><td class="toc-t"><a href="#' . pdfText($item['anchor']) . '">' . pdfText($item['label']) . '</a></td></tr></table>';
        } else {
            $html .= '<table class="toc-sub"><tr><td class="toc-d">{{BUL}}</td><td class="toc-st"><a href="#' . pdfText($item['anchor']) . '">' . pdfText($item['label']) . '</a></td></tr></table>';
        }
    }
    $html .= '<div class="toc-note">Toca num título para saltar para a secção. Os links externos continuam clicáveis neste PDF.</div></div>';
    return $html;
}

function pdfRefsHtml(array $links): string
{
    if (empty($links)) {
        return '';
    }
    $html = '<div class="refs"><div class="section-label">REFERÊNCIAS &amp; LINKS</div><h2>Fontes para continuar</h2><p class="muted">Os links abaixo permanecem clicáveis no PDF.</p><ol>';
    foreach (array_slice($links, 0, 30, true) as $href => $label) {
        $html .= '<li><a href="' . pdfText($href) . '">' . pdfText($label) . '</a><br><span class="url">' . pdfText($href) . '</span></li>';
    }
    return $html . '</ol></div>';
}

/* ====================================================================
 * CONSTRUÇÃO DO PDF
 * ==================================================================== */

/** $fancy = false gera a versão simples (sem fundo GD, sem SVG, sem gradiente, sem fontes extra). */
function pdfBuild(array $t, array $m, array $fonts, bool $fancy): string
{
    $tempDir = sys_get_temp_dir() . '/idefy-mpdf';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0775, true);
    }
    $cfg = [
        'mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $tempDir,
        'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0,
        'margin_header' => 0, 'margin_footer' => 0,
        'default_font' => $t['font'], 'autoScriptToLang' => true, 'autoLangToFont' => true, 'showImageErrors' => false,
    ];
    if ($fancy && !empty($fonts['families']) && !empty($fonts['dir'])) {
        $defaultDirs = (new \Mpdf\Config\ConfigVariables())->getDefaults();
        $defaultFonts = (new \Mpdf\Config\FontVariables())->getDefaults();
        $cfg['fontDir'] = array_merge($defaultDirs['fontDir'], [$fonts['dir']]);
        $cfg['fontdata'] = $defaultFonts['fontdata'] + $fonts['data'];
    }

    $mpdf = new Mpdf($cfg);
    $mpdf->SetTitle((string)$m['title']);
    $mpdf->SetAuthor('Idefy PDF maker - Eureka Labs');
    $mpdf->SetSubject('Publicação profissional da ideia');
    $mpdf->SetKeywords($t['label'] . ', Idefy, Eureka Labs, PDF');
    $mpdf->WriteHTML(pdfCss($t, $fancy), \Mpdf\HTMLParserMode::HEADER_CSS);

    if ($fancy) {
        $bgUri = pdfPageBackground($t, $m['seed']);
        if ($bgUri) {
            $mpdf->SetDefaultBodyCSS('background', $t['bg'] . ' url(' . $bgUri . ') no-repeat 0 0');
            $mpdf->SetDefaultBodyCSS('background-image-resize', 6);
        }
    }

    $glyph = pdfText($t['bul']);

    // Página 1: capa em página inteira (margens a zero, sem cabeçalho nem rodapé).
    $mpdf->WriteHTML(str_replace('{{BUL}}', $glyph, pdfCoverHtml($t, $m, $fancy)), \Mpdf\HTMLParserMode::HTML_BODY);

    // Daqui para a frente: margens normais, cabeçalho e rodapé.
    $acc = $t['accent'];
    $mut = $t['muted'];
    $mpdf->SetHTMLHeader('<table width="100%" style="border-bottom:0.4mm solid ' . $acc . ';"><tr><td style="color:' . $acc . ';font-size:8.5pt;font-weight:bold;letter-spacing:1mm;padding-bottom:1.5mm;">IDEFY · EUREKA LABS</td><td style="text-align:right;color:' . $mut . ';font-size:8pt;padding-bottom:1.5mm;">' . pdfText($t['label']) . '</td></tr></table>');
    $mpdf->SetHTMLFooter('<table width="100%" style="border-top:0.3mm solid ' . $t['line'] . ';"><tr><td style="color:' . $mut . ';font-size:7.5pt;padding-top:1.5mm;">Gerado por Idefy PDF maker - Eureka Labs em ' . pdfText($m['generatedAt']) . '</td><td style="text-align:right;color:' . $acc . ';font-size:8pt;font-weight:bold;padding-top:1.5mm;">Página {PAGENO} de {nbpg}</td></tr></table>');

    $rest = '<pagebreak margin-left="19mm" margin-right="19mm" margin-top="30mm" margin-bottom="26mm" margin-header="12mm" margin-footer="11mm" />'
        . $m['toc'] . $m['body'] . $m['refs'] . '<div class="meta">Gerado por Idefy PDF maker - Eureka Labs em ' . pdfText($m['generatedAt']) . '</div>';
    $mpdf->WriteHTML(str_replace('{{BUL}}', $glyph, $rest), \Mpdf\HTMLParserMode::HTML_BODY);

    return $mpdf->Output('', Destination::STRING_RETURN);
}

/* ====================================================================
 * FLUXO PRINCIPAL
 * ==================================================================== */

try {
    $cx = [
        'toc' => [], 'links' => [], 'cache' => [], 'imgCount' => 0,
        'h2n' => 0, 'hn' => 0, 'skipH1' => true, 'lead' => '', 'bullets' => [],
    ];
    $bodyHtml = pdfCleanHtml((string)$idea['content'], $cx);
    $plainBody = pdfPlain($bodyHtml);

    $headings = [];
    foreach ($cx['toc'] as $item) {
        $headings[] = $item['label'];
    }

    $fonts = pdfFontSetup();
    $theme = pdfPrepareTheme(
        pdfTheme((string)($idea['category'] ?? ''), (string)$idea['title'], $plainBody, $headings),
        $fonts['families']
    );

    // Cada secção (h2) vira um cartão; as cores rodam entre 3 tons.
    $chunks = preg_split('/(?=<h2 id="sec-\d+">)/', $bodyHtml, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chunks)) {
        $chunks = [$bodyHtml];
    }
    $sections = '';
    $n = 0;
    foreach ($chunks as $chunk) {
        if (strpos($chunk, '<h2 id="sec-') === 0) {
            $sections .= '<div class="sec c' . ($n % 3) . '">' . $chunk . '</div>';
            $n++;
        } else {
            $sections .= '<div class="intro">' . $chunk . '</div>';
        }
    }

    $lead = $cx['lead'] !== '' ? $cx['lead'] : pdfCut($plainBody, 260);
    $generatedAt = date('d/m/Y H:i');
    $model = [
        'title' => (string)$idea['title'],
        'lead' => $lead,
        'bullets' => $cx['bullets'],
        'secCount' => $cx['h2n'],
        'date' => date('d/m/Y'),
        'generatedAt' => $generatedAt,
        'seed' => (int)(crc32((string)$idea['title']) & 0x7fffffff),
        'toc' => pdfTocHtml($theme, $cx),
        'body' => $sections,
        'refs' => pdfRefsHtml($cx['links']),
    ];

    $pdfBytes = '';
    try {
        $pdfBytes = pdfBuild($theme, $model, $fonts, true);
    } catch (Throwable $e) {
        error_log('generate-pdf: versão decorada falhou (' . $e->getMessage() . '), a tentar versão simples');
    }
    if ($pdfBytes === '' || strncmp($pdfBytes, '%PDF', 4) !== 0) {
        $pdfBytes = pdfBuild($theme, $model, $fonts, false);
    }
    if ($pdfBytes === '' || strncmp($pdfBytes, '%PDF', 4) !== 0) {
        throw new RuntimeException('O mPDF não devolveu um PDF válido.');
    }

    try {
        $stmt = $conn->prepare('UPDATE ideas SET pdf_generated = TRUE, pdf_generated_at = NOW() WHERE id = ? AND user_id = ?');
        $stmt->execute([$ideaId, $userId]);
    } catch (Throwable $e) {
        error_log('Erro generate-pdf (marcar pdf_generated): ' . $e->getMessage());
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $filename = 'ideia-' . $ideaId . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdfBytes;
    exit;
} catch (Throwable $e) {
    error_log('Erro generate-pdf (mPDF): ' . $e->getMessage());
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Não foi possível gerar o PDF. Verifique a instalação do mPDF.']);
}
