<?php
/**
 * 必应每日壁纸与莫奈取色（PHP 7.4+，需要 GD 扩展）
 *
 * 作用：
 *   1. 通过必应每日壁纸接口获取当天壁纸的 URL、标题与版权信息；
 *   2. 下载图片并用 GD 缩放采样，提取主色调，生成浅色 / 深色两套莫奈配色；
 *   3. 把壁纸 URL 与配色方案写入同目录的 wallpaper.json，供 api.php 读取。
 *
 * 运行方式（建议配置为每日定时任务，也可直接通过 URL 触发）：
 *   php /path/to/wallpaper.php
 *
 * 是否执行由 wallpaper.json 中的日期决定：
 *   当天已有数据时直接跳过；没有当天数据时才请求必应并重新取色。
 *
 * 说明：图片本身不做本地保存，JSON 中只记录必应的图片 URL 与取色结果。
 */

declare(strict_types=1);

// 统一使用本地时区，避免 PHP 默认 UTC 时 00:01 抓取仍按前一天计算日期
date_default_timezone_set('Asia/Shanghai');

/** 壁纸数据文件路径 */
const WALLPAPER_FILE = __DIR__ . '/wallpaper.json';
/** 历史壁纸归档文件 */
const WALLPAPER_HISTORY_FILE = __DIR__ . '/wallpaper_history.json';
/** 历史壁纸最多保留数量 */
const WALLPAPER_HISTORY_LIMIT = 90;
/** 必应每日壁纸接口 */
const BING_ENDPOINT = 'https://www.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN';
/** 必应图片域名，用于拼接相对 URL */
const BING_HOST = 'https://www.bing.com';
/** 网络请求超时（秒） */
const HTTP_TIMEOUT = 20;
/** 允许下载的图片大小上限（24 MB） */
const MAX_IMAGE_BYTES = 25165824;

/**
 * 入口
 */
function wallpaperMain(): void
{
    $isCli = PHP_SAPI === 'cli';

    if (!$isCli) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }

    try {
        // 当天已生成过数据则直接跳过，不再请求必应
        $existing = readExistingWallpaper();
        $today = date('Y-m-d');
        if ($existing !== null && isset($existing['date']) && $existing['date'] === $today) {
            appendWallpaperHistory($existing);
            $json = json_encode(
                ['ok' => true, 'skipped' => true, 'data' => $existing],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if ($isCli) {
                echo $json . PHP_EOL;
            } else {
                echo $json;
            }
            return;
        }

        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring')) {
            throw new RuntimeException('需要 PHP GD 扩展才能生成配色方案');
        }

        $wallpaper = fetchBingWallpaper();
        $binary = httpGet((string) $wallpaper['url'], MAX_IMAGE_BYTES);
        $colors = extractPalette($binary);

        $data = [
            'version' => 1,
            'date' => $wallpaper['date'],
            'url' => $wallpaper['url'],
            'title' => $wallpaper['title'],
            'copyright' => $wallpaper['copyright'],
            'colors' => $colors,
            'updatedAt' => date('c'),
        ];

        writeJsonAtomic(WALLPAPER_FILE, $data);
        appendWallpaperHistory($data);

        $json = json_encode(
            ['ok' => true, 'skipped' => false, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($isCli) {
            echo $json . PHP_EOL;
        } else {
            echo $json;
        }
    } catch (Throwable $error) {
        $json = json_encode(
            ['ok' => false, 'error' => $error->getMessage()],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($isCli) {
            fwrite(STDERR, $json . PHP_EOL);
            exit(1);
        }
        http_response_code(500);
        echo $json;
    }
}

/** 读取已有壁纸数据，文件不存在或不可解析时返回 null */
function readExistingWallpaper(): ?array
{
    if (!is_file(WALLPAPER_FILE)) {
        return null;
    }
    $raw = @file_get_contents(WALLPAPER_FILE);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['url']) || !is_string($data['url'])) {
        return null;
    }
    return $data;
}

/** 记录 ID：优先日期，否则 URL 摘要 */
function wallpaperHistoryId(array $item): string
{
    $id = (isset($item['id']) && is_string($item['id'])) ? trim($item['id']) : '';
    if ($id !== '') {
        return $id;
    }
    $date = (isset($item['date']) && is_string($item['date'])) ? trim($item['date']) : '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return $date;
    }
    $url = (isset($item['url']) && is_string($item['url'])) ? $item['url'] : '';
    return $url !== '' ? 'wp-' . substr(sha1($url), 0, 12) : '';
}

/** 把当天壁纸追加到历史归档（同 ID 已存在时跳过） */
function appendWallpaperHistory(array $data): void
{
    $url = (isset($data['url']) && is_string($data['url'])) ? trim($data['url']) : '';
    if ($url === '') {
        return;
    }

    $id = wallpaperHistoryId($data);
    if ($id === '') {
        return;
    }

    $items = [];
    $dateOffsetFixed = false;
    if (is_file(WALLPAPER_HISTORY_FILE)) {
        $raw = @file_get_contents(WALLPAPER_HISTORY_FILE);
        $history = ($raw === false) ? null : json_decode($raw, true);
        if (is_array($history)) {
            if (isset($history['items']) && is_array($history['items'])) {
                $items = $history['items'];
            }
            // 保留一次性日期修正标记，避免修正脚本被误重复执行
            $dateOffsetFixed = !empty($history['dateOffsetFixed']);
        }
    }

    foreach ($items as $item) {
        if (is_array($item) && wallpaperHistoryId($item) === $id) {
            return;
        }
    }

    $record = [
        'id' => $id,
        'version' => 1,
        'date' => (isset($data['date']) && is_string($data['date'])) ? trim($data['date']) : '',
        'url' => $url,
        'title' => (isset($data['title']) && is_string($data['title'])) ? trim($data['title']) : '',
        'copyright' => (isset($data['copyright']) && is_string($data['copyright']))
            ? trim($data['copyright'])
            : '',
        'colors' => (isset($data['colors']) && is_array($data['colors'])) ? $data['colors'] : [],
        'addedAt' => date('c'),
        'updatedAt' => date('c'),
    ];
    $items[] = $record;

    usort($items, function ($a, $b): int {
        $keyA = (is_array($a) && isset($a['date']) && is_string($a['date'])) ? $a['date'] : '';
        $keyB = (is_array($b) && isset($b['date']) && is_string($b['date'])) ? $b['date'] : '';
        return strcmp($keyB, $keyA);
    });
    $items = array_slice($items, 0, WALLPAPER_HISTORY_LIMIT);

    writeJsonAtomic(WALLPAPER_HISTORY_FILE, [
        'version' => 1,
        'updatedAt' => date('c'),
        'dateOffsetFixed' => $dateOffsetFixed,
        'items' => $items,
    ]);
}

/**
 * 读取必应每日壁纸的元信息
 * @return array{url: string, title: string, copyright: string, date: string}
 */
function fetchBingWallpaper(): array
{
    $raw = httpGet(BING_ENDPOINT);
    $parsed = json_decode($raw, true);
    if (!is_array($parsed) || !isset($parsed['images'][0]) || !is_array($parsed['images'][0])) {
        throw new RuntimeException('必应壁纸接口返回了无法识别的数据');
    }

    $image = $parsed['images'][0];
    $url = isset($image['url']) && is_string($image['url']) ? trim($image['url']) : '';
    if ($url === '') {
        throw new RuntimeException('必应壁纸接口没有返回图片地址');
    }
    if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
        $url = BING_HOST . ($url[0] === '/' ? '' : '/') . $url;
    }

    // 必应的 startdate 反映的是图片发布日，凌晨抓取时通常还是前一天，
    // 这里统一使用本地抓取日期，确保壁纸日期与当天一致
    $date = date('Y-m-d');

    return [
        'url' => $url,
        'title' => isset($image['title']) && is_string($image['title']) ? $image['title'] : '',
        'copyright' => isset($image['copyright']) && is_string($image['copyright']) ? $image['copyright'] : '',
        'date' => $date,
    ];
}

/** 20261206 → 2026-12-06，无法解析时回退到今天 */
function buildDate(string $value): string
{
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $matched)) {
        return $matched[1] . '-' . $matched[2] . '-' . $matched[3];
    }
    return date('Y-m-d');
}

/**
 * 发起 GET 请求，优先使用 cURL
 */
function httpGet(string $url, int $maxBytes = 0): string
{
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => HTTP_TIMEOUT,
            CURLOPT_USERAGENT => 'Schedule-Wallpaper/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $message = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            throw new RuntimeException('网络请求失败：' . ($message !== '' ? $message : $url));
        }
        if ($status >= 400) {
            throw new RuntimeException('请求失败（HTTP ' . $status . '）：' . $url);
        }
        if ($maxBytes > 0 && strlen($body) > $maxBytes) {
            throw new RuntimeException('下载内容超过允许的大小');
        }
        return $body;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => HTTP_TIMEOUT,
            'header' => "User-Agent: Schedule-Wallpaper/1.0\r\n",
            'follow_location' => 1,
            'max_redirects' => 3,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context, 0, $maxBytes > 0 ? $maxBytes + 1 : null);
    if ($body === false) {
        throw new RuntimeException('网络请求失败：' . $url);
    }
    if ($maxBytes > 0 && strlen($body) > $maxBytes) {
        throw new RuntimeException('下载内容超过允许的大小');
    }
    return $body;
}

/**
 * 用 GD 缩放采样图片，提取主色调并生成浅色 / 深色配色
 * @return array{light: array<string, string>, dark: array<string, string>}
 */
function extractPalette(string $binary): array
{
    $image = @imagecreatefromstring($binary);
    if ($image === false) {
        throw new RuntimeException('无法解析下载的壁纸图片');
    }

    $width = imagesx($image);
    $height = imagesy($image);
    if ($width <= 0 || $height <= 0) {
        imagedestroy($image);
        throw new RuntimeException('壁纸图片尺寸无效');
    }

    // 缩放到小尺寸后逐像素统计，兼顾速度与主色代表性
    $thumbWidth = 96;
    $thumbHeight = max(1, (int) round($height * $thumbWidth / $width));
    if ($thumbHeight > 160) {
        $thumbHeight = 160;
        $thumbWidth = max(1, (int) round($width * $thumbHeight / $height));
    }

    $thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
    if ($thumb === false) {
        imagedestroy($image);
        throw new RuntimeException('无法创建取色用的缩略图');
    }
    imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $width, $height);
    imagedestroy($image);

    $buckets = [];
    for ($y = 0; $y < $thumbHeight; $y += 1) {
        for ($x = 0; $x < $thumbWidth; $x += 1) {
            $rgb = imagecolorat($thumb, $x, $y);
            $red = ($rgb >> 16) & 0xFF;
            $green = ($rgb >> 8) & 0xFF;
            $blue = $rgb & 0xFF;

            // 每通道保留 5 位，降低噪声
            $key = ($red >> 3) . '-' . ($green >> 3) . '-' . ($blue >> 3);
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['count' => 0, 'red' => 0, 'green' => 0, 'blue' => 0];
            }
            $buckets[$key]['count'] += 1;
            $buckets[$key]['red'] += $red;
            $buckets[$key]['green'] += $green;
            $buckets[$key]['blue'] += $blue;
        }
    }
    imagedestroy($thumb);

    $total = $thumbWidth * $thumbHeight;
    $minCount = max(4, (int) floor($total * 0.002));
    $bestHsl = null;
    $bestScore = -1.0;

    foreach ($buckets as $bucket) {
        if ($bucket['count'] < $minCount) {
            continue;
        }
        $count = $bucket['count'];
        $red = (int) round($bucket['red'] / $count);
        $green = (int) round($bucket['green'] / $count);
        $blue = (int) round($bucket['blue'] / $count);

        [$hue, $saturation, $lightness] = rgbToHsl($red, $green, $blue);

        // 过暗、过亮或几乎无彩色的区域不适合作为强调色
        if ($lightness < 0.12 || $lightness > 0.92) {
            continue;
        }

        $colorWeight = max(0.0, min(1.0, ($saturation - 0.06) / 0.5));
        $lightWeight = max(0.25, 1.0 - abs($lightness - 0.55) * 1.4);
        $score = $count * (0.2 + $colorWeight) * $lightWeight;

        if ($score > $bestScore) {
            $bestScore = $score;
            $bestHsl = [$hue, $saturation, $lightness];
        }
    }

    if ($bestHsl === null) {
        // 灰度或极端图片：回退到墨绿色相
        return buildPalette(163.0, 0.35);
    }

    $hue = $bestHsl[0];
    $saturation = max(0.22, min(0.55, $bestHsl[1]));
    return buildPalette($hue, $saturation);
}

/**
 * 由色相 / 饱和度生成 Material 风格的浅色与深色强调色组
 * @return array{light: array<string, string>, dark: array<string, string>}
 */
function buildPalette(float $hue, float $saturation): array
{
    $hue = fmod(fmod($hue, 360.0) + 360.0, 360.0);
    $saturation = max(0.18, min(0.62, $saturation));

    return [
        'light' => [
            'primary' => hslToHex($hue, $saturation, 0.34),
            'primaryHover' => hslToHex($hue, $saturation, 0.28),
            'onPrimary' => '#FFFFFF',
            'primaryContainer' => hslToHex($hue, min(0.65, $saturation + 0.08), 0.86),
            'onPrimaryContainer' => hslToHex($hue, $saturation * 0.9, 0.14),
        ],
        'dark' => [
            'primary' => hslToHex($hue, min(0.62, $saturation + 0.05), 0.78),
            'primaryHover' => hslToHex($hue, min(0.68, $saturation + 0.08), 0.85),
            'onPrimary' => hslToHex($hue, $saturation * 0.8, 0.16),
            'primaryContainer' => hslToHex($hue, $saturation * 0.75, 0.30),
            'onPrimaryContainer' => hslToHex($hue, min(0.62, $saturation + 0.05), 0.90),
        ],
    ];
}

/** RGB(0-255) → [色相 0-360, 饱和度 0-1, 亮度 0-1] */
function rgbToHsl(int $red, int $green, int $blue): array
{
    $r = $red / 255;
    $g = $green / 255;
    $b = $blue / 255;

    $max = max($r, $g, $b);
    $min = min($r, $g, $b);
    $lightness = ($max + $min) / 2;
    $delta = $max - $min;

    if ($delta < 0.00001) {
        return [0.0, 0.0, $lightness];
    }

    $saturation = $lightness > 0.5
        ? $delta / (2 - $max - $min)
        : $delta / ($max + $min);

    if ($max === $r) {
        $hue = (($g - $b) / $delta) + ($g < $b ? 6 : 0);
    } elseif ($max === $g) {
        $hue = (($b - $r) / $delta) + 2;
    } else {
        $hue = (($r - $g) / $delta) + 4;
    }

    return [$hue * 60, $saturation, $lightness];
}

/** HSL → #RRGGBB */
function hslToHex(float $hue, float $saturation, float $lightness): string
{
    $hue = fmod(fmod($hue, 360.0) + 360.0, 360.0) / 360.0;
    $saturation = max(0.0, min(1.0, $saturation));
    $lightness = max(0.0, min(1.0, $lightness));

    if ($saturation == 0.0) {
        $red = $green = $blue = $lightness;
    } else {
        $q = $lightness < 0.5
            ? $lightness * (1 + $saturation)
            : $lightness + $saturation - $lightness * $saturation;
        $p = 2 * $lightness - $q;
        $red = hueToChannel($p, $q, $hue + 1 / 3);
        $green = hueToChannel($p, $q, $hue);
        $blue = hueToChannel($p, $q, $hue - 1 / 3);
    }

    return sprintf(
        '#%02X%02X%02X',
        (int) round($red * 255),
        (int) round($green * 255),
        (int) round($blue * 255)
    );
}

/** HSL → 单个通道值 */
function hueToChannel(float $p, float $q, float $t): float
{
    if ($t < 0) {
        $t += 1;
    }
    if ($t > 1) {
        $t -= 1;
    }
    if ($t < 1 / 6) {
        return $p + ($q - $p) * 6 * $t;
    }
    if ($t < 1 / 2) {
        return $q;
    }
    if ($t < 2 / 3) {
        return $p + ($q - $p) * (2 / 3 - $t) * 6;
    }
    return $p;
}

/** 原子写入 JSON，避免定时任务与读取请求同时发生时读到半份文件 */
function writeJsonAtomic(string $path, array $data): void
{
    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    if ($json === false) {
        throw new RuntimeException('壁纸数据编码失败');
    }

    $tempFile = $path . '.tmp';
    if (@file_put_contents($tempFile, $json, LOCK_EX) === false) {
        throw new RuntimeException('无法写入壁纸数据文件，请检查目录权限');
    }
    if (!@rename($tempFile, $path)) {
        @unlink($tempFile);
        if (@file_put_contents($path, $json, LOCK_EX) === false) {
            throw new RuntimeException('无法写入壁纸数据文件，请检查目录权限');
        }
    }
    @chmod($path, 0644);
}

if (!defined('WALLPAPER_LIBRARY_ONLY')) {
    wallpaperMain();
}
