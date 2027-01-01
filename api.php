<?php
/**
 * ==========================================================================
 *  DocMind Store — Tek PHP arka uç (index.html ile birlikte 2 dosya)
 * ==========================================================================
 *  Tüm sunucu işlemleri burada: veritabanı, oturum, 2FA, yükleme, indirme.
 *  Tüm kalıcı veri MySQL'dedir; diske dosya yazılmaz.
 *
 *  Dağıtım:
 *    site/            ← web kökü (index.html + api.php)
 *    docmind-data/    ← web kökü dışında veri + anahtar (otomatik oluşur)
 * ==========================================================================
 */

declare(strict_types=1);

/* ==========================================================================
   ÖN UÇUŞ KONTROLÜ (PRE-FLIGHT)
   Sunucu yetersizse (PHP sürümü, eksik eklenti) anlaşılır bir mesaj gösterir;
   asla "beyaz sayfa" ya da sessiz hata olmaz.
   ========================================================================== */
if (!defined('SM_PREFLIGHT_OK')) {
    define('SM_PREFLIGHT_OK', true);
    $smNeed = '8.0.0';
    if (version_compare(PHP_VERSION, $smNeed, '<')) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false, 'code' => 'php_old',
            'error' => 'Sunucu PHP sürümü çok eski (' . PHP_VERSION . '). En az PHP ' . $smNeed . ' gerekir. '
                     . 'Hosting panelinden PHP sürümünü 8.0 veya üstüne yükseltin.',
            'php' => PHP_VERSION, 'required' => $smNeed,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!extension_loaded('pdo')) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'no_pdo',
            'error' => 'PHP PDO eklentisi yüklü değil. Hosting panelinden etkinleştirin.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (extension_loaded('pdo_mysql')) {
        // tamam
    } elseif (extension_loaded('pdo_sqlite')) {
        // yedek sürücü var, devam
    } else {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'code' => 'no_driver',
            'error' => 'Ne pdo_mysql ne pdo_sqlite yüklü. Hosting panelinden pdo_mysql etkinleştirin.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    /* Yakalanmayan her hata JSON olarak dönsün (beyaz sayfa yok) */
    set_exception_handler(function ($e) {
        error_log('[DOCMIND][fatal] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        $dbg = (getenv('SM_DEBUG') === '1');
        echo json_encode([
            'ok' => false, 'code' => 'fatal',
            'error' => 'Sunucu hatası. Ayrıntı: ' . $e->getMessage()
                     . ($dbg ? ' @ ' . basename($e->getFile()) . ':' . $e->getLine() : ''),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    });
    register_shutdown_function(function () {
        $err = error_get_last();
        if ($err === null || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        if (headers_sent()) {
            return;
        }
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false, 'code' => 'fatal_shutdown',
            'error' => 'Beklenmeyen sunucu hatası: ' . $err['message']
                     . ' (' . basename($err['file']) . ':' . $err['line'] . ')',
        ], JSON_UNESCAPED_UNICODE);
    });
}

/* ---------------------------------------------------- PHP 7.4 uyumluluğu */
/* InfinityFree çoğu hesapta PHP 8.x verir; 7.4'e düşen hesaplarda da çalışsın. */

if (!function_exists('str_starts_with')) {
    function str_starts_with(string $h, string $n): bool { return $n === '' || strncmp($h, $n, strlen($n)) === 0; }
}
if (!function_exists('str_contains')) {
    function str_contains(string $h, string $n): bool { return $n === '' || strpos($h, $n) !== false; }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $h, string $n): bool { return $n === '' || substr($h, -strlen($n)) === $n; }
}
/* PHP 7.4 uyumluluğu: get_debug_type() yalnızca 8.0+ */
if (!function_exists('get_debug_type')) {
    function get_debug_type($v): string { return is_object($v) ? get_class($v) : gettype($v); }
}

/* ------------------------------------------------------------------ Statik dosyalar */
/**
 * PHP'nin yerleşik sunucusu için: mevcut statik dosyaları sunucuya bırak.
 * (Apache/Nginx altında bu blok hiç çalışmaz — orada zaten statik sunum vardır.)
 */
/* GÜVENLİK: çalışma dizininde dizin listelemesi/dosya sızıntısı olmamalı. */
if (!defined('SM_INTERNAL')) {
    header_remove('X-Powered-By');
}

if (PHP_SAPI === 'cli-server') {
    $smPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $smFile = __DIR__ . $smPath;
    if ($smPath === '/' || $smPath === '/index.html') {
        return false;                       // sunucu index.html'i sunar
    }
    if ($smPath !== '/api.php' && is_file($smFile)) {
        return false;                       // css/js ikonu vb.
    }
}

/* ------------------------------------------------------------------ Sabitler */

const SM_APP_NAME   = 'DocMind Store';
const SM_MAX_UPLOAD = 0;           // 0 = sınırsız (yalnızca disk alanı sınırlar)
const SM_MAX_ICON   = 3145728;     // 3 MB — logo için üst sınır (0 = sınırsız)
/**
 * FOTOĞRAFLAR (yeni özellik)
 * Uygulama paylaşırken en fazla SM_MAX_PHOTOS adet fotoğraf eklenebilir.
 * Her fotoğraf sunucuda 1600×1600 sınırına indirgenir ve JPEG olarak saklanır.
 * SM_MAX_PHOTO_RAW → istemciden kabul edilen ham dosya üst sınırı.
 * SM_MAX_PHOTO_BYTES → işlendikten sonra saklanan görselin üst sınırı.
 * (0 = sınırsız)
 */
const SM_MAX_PHOTOS      = 8;
const SM_MAX_PHOTO_RAW   = 10485760;    // 10 MB
const SM_MAX_PHOTO_BYTES = 3145728;     // 3 MB
const SM_PHOTO_SIDE      = 1600;        // en uzun kenar
/* HATA DÜZELTMESİ: parça boyutu, MySQL max_allowed_packet ve MEDIUMBLOB
   sınırlarının altında güvenli bir değere çekildi (4 MB). Arayüz 512 KB
   gönderiyor; bu değer yalnızca üst sınırdır. */
const SM_CHUNK_MAX  = 4194304;     // 4 MB / parça
const SM_HARD_MAX_UPLOAD = 2147483648;  // 2 GB — "sınırsız" modda bile üst sınır
const SM_MAX_PARTS  = 40000;            // tek dosya için en fazla parça
/* ---------------------------------------------------- Veritabanı (MySQL) */
/**
 * InfinityFree / standart MySQL bağlantı bilgileri.
 * Ortam değişkenleri (SM_DB_*) tanımlıysa onlar geçerlidir.
 * SQLite yalnızca MySQL'e bağlanılamazsa yerel geliştirme için devreye girer.
 */
/* Özel sunucu ayarları. Bu dosyayı herkese açık depoya yüklemeyin. */
const SM_DB_HOST = 'sql203.infinityfree.com';
const SM_DB_PORT = 3306;
const SM_DB_NAME = 'if0_43645083_store';
const SM_DB_USER = 'if0_43645083';
const SM_DB_PASS = 'rmWTdJSjdr1waWD';
/* Üretim sunucusunda yalnızca yapılandırılmış MySQL veritabanı kullanılacak. */
const SM_DB_FALLBACK_SQLITE = false; // MySQL only; do not create a SQLite file

/* 2FA sırlarını ve yedek kod özetlerini şifreleyen ana anahtar (32 bayt).
   SM_APP_SECRET: 64 hex karakter. Tanımlıysa veritabanındaki değer yok sayılır;
   böylece veritabanı ele geçse bile 2FA sırları çözülemez. */
define('SM_APP_SECRET', (string)(getenv('SM_APP_SECRET') ?: ''));
define('SM_PUBLIC_ORIGIN', (string)(getenv('SM_PUBLIC_ORIGIN') ?: ''));  // ör. https://ornek.com
define('SM_TRUST_PROXY', getenv('SM_TRUST_PROXY') === '1');

/* GÜVENLİK/HATA: PASSWORD_ARGON2ID sabiti PHP'de libsodium/argon2 olmadan
   tanımsızdır; tanımsız sabit kullanmak kurulum sırasında 500 hatası verir. */
define('SM_PW_ALGO', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
define('SM_PW_OPTS', defined('PASSWORD_ARGON2ID')
    ? ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 2]
    : ['cost' => 12]);

const SM_MAX_FAIL   = 8;           // 15 dk içinde izin verilen hata
const SM_FAIL_WIN   = 900;
const SM_IDLE       = 1800;        // hareketsizlik (sn)
const SM_ABS        = 28800;       // mutlak oturum (sn)

/* ------------------------------------------------------------------ Depo yolu */

/**
 * Veri dizini: web kökünün dışında olmalı.
 * Öncelik: SM_STORAGE_DIR sabiti (elle tanımlanmışsa) > ortam değişkeni >
 *          ../../docmind-data > ./storage (son çare, uyarı verir)
 */
/**
 * Geçici dosyayı ARAR, dizin oluşturmaz. Yoksa null.
 * Üretimde hiçbir klasör/kalıntı oluşmasın diye okuma yolu ayrı tutulur.
 */
function sm_temp_lookup(string $name): ?string
{
    $places = [];
    $env = getenv('DOCMIND_TMP');
    if (is_string($env) && $env !== '') {
        $places[] = rtrim($env, '/');
    }
    $places[] = sys_get_temp_dir() . '/docmind-store';
    $places[] = __DIR__ . '/.docmind-tmp';
    foreach ($places as $p) {
        $f = $p . '/' . $name;
        if (is_file($f)) {
            return $f;
        }
    }
    return null;
}

/**
 * Geçici dizin — yalnızca SQLite test modunda ve yükleme tamponlarında kullanılır.
 * Üretimde (MySQL) hiçbir kalıcı veri yazılmaz; bu klasör oluşturulmaz.
 */
function sm_temp_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $candidates = [];
    $env = getenv('DOCMIND_TMP');
    if (is_string($env) && $env !== '') {
        $candidates[] = $env;
    }
    /* Önce site klasörü: destek mesajları gibi kalıcı olması gereken veriler
       sistemin geçici klasöründe silinebiliyor. .htaccess nokta ile başlayan
       dosyaları dışarıya kapatır (dizin güvenli). */
    $candidates[] = __DIR__ . '/.docmind-tmp';
    $candidates[] = sys_get_temp_dir() . '/docmind-store';
    foreach ($candidates as $c) {
        $c = rtrim($c, '/');
        if (!is_dir($c)) {
            @mkdir($c, 0700, true);
        }
        if (is_dir($c) && is_writable($c)) {
            /* .htaccess yalnızca elimizdeyse (Apache) yazılır; desteklenmezse
               zararsızdır. Dosya adları zaten tahmin edilemez durumda. */
            $ht = $c . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\n");
            }
            $dir = $c;
            return $dir;
        }
    }
    $dir = sys_get_temp_dir();
    return $dir;
}

/* ------------------------------------------------------------------ Şifreleme anahtarı */

/**
 * Uygulama anahtarı (2FA sırlarını AES-256-GCM ile şifreler).
 * Yalnızca meta tablosunda (DB) saklanır. Diske hiçbir şey yazılmaz.
 * DB'de saklanır çünkü paylaşımlı hostinglerde dosya yazma izni
 * kısıtlı olabiliyor; her istekte yeni anahtar üretilmesi 2FA'yı bozuyordu.
 */
function sm_meta_get(string $k): ?string
{
    try {
        $r = sm_one('SELECT v FROM meta WHERE k=?', [$k]);
        return $r === null ? null : (string)$r['v'];
    } catch (Throwable $e) {
        return null;
    }
}

function sm_meta_set(string $k, string $v): void
{
    try {
        /* GÜVENLİK/DOĞRULUK: iki eşzamanlı istek aynı anahtarı üretirse
           yarış oluşuyordu. INSERT ... ON DUPLICATE KEY UPDATE atomiktir. */
        sm_run('INSERT INTO meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [$k, $v]);
    } catch (Throwable $e) {
        try {
            sm_run('INSERT INTO meta (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]);
        } catch (Throwable $x) { /* yoksay */ }
    }
}

function sm_app_key(): string
{
    static $key = null;
    if (is_string($key)) {
        return $key;
    }

    // 0) Ortam değişkeni (en güvenli): SM_APP_SECRET = 64 hex karakter
    if (SM_APP_SECRET !== '' && preg_match('/^[a-f0-9]{64}$/i', SM_APP_SECRET)) {
        $key = hex2bin(SM_APP_SECRET);
        return $key;
    }

    // 1) Veritabanındaki anahtar
    $stored = sm_meta_get('app_key');
    if ($stored !== null && $stored !== '') {
        $raw = base64_decode($stored, true);
        if ($raw !== false && strlen($raw) === 32) {
            $key = $raw;
            return $key;
        }
    }

    // Hiçbir dosya yazılmaz: anahtar yalnızca meta tablosunda durur.
    $raw = random_bytes(32);
    sm_meta_set('app_key', base64_encode($raw));
    $key = $raw;
    return $key;
}

function sm_encrypt(string $plain): string
{
    $nonce = random_bytes(12);
    $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', sm_app_key(), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($c === false) {
        throw new RuntimeException('enc');
    }
    return base64_encode($nonce . $tag . $c);
}

function sm_decrypt(string $payload): string
{
    $raw = base64_decode($payload, true);
    if ($raw === false || strlen($raw) < 29) {
        throw new RuntimeException('dec');
    }
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', sm_app_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($p === false) {
        throw new RuntimeException('dec');
    }
    return $p;
}

/* ------------------------------------------------------------------ TOTP (RFC 6238) */

function sm_b32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32) ?? '');
    $bits = '';
    for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
        $pos = strpos($alpha, $b32[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function sm_b32_encode(string $raw): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
        $bits .= str_pad(decbin(ord($raw[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alpha[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function sm_totp_secret(int $bytes = 20): string
{
    return sm_b32_encode(random_bytes($bytes));
}

function sm_totp_code(string $secret, ?int $ts = null, int $period = 30, int $digits = 6): string
{
    $ts ??= time();
    $hash = hash_hmac('sha1', pack('J', intdiv($ts, $period)), sm_b32_decode($secret), true);
    $off = ord($hash[19]) & 0x0F;
    $val = unpack('N', substr($hash, $off, 4))[1] & 0x7FFFFFFF;
    return str_pad((string)($val % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function sm_totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) {
        return false;
    }
    $now = time();
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(sm_totp_code($secret, $now + $i * 30), $code)) {
            return true;
        }
    }
    return false;
}

/* ------------------------------------------------------------------ QR üretici (SVG) */

final class SmQr
{
    private const BLOCKS_L = [
        1 => [7, 1, 19, 0, 0], 2 => [10, 1, 34, 0, 0], 3 => [15, 1, 55, 0, 0],
        4 => [20, 1, 80, 0, 0], 5 => [26, 1, 108, 0, 0], 6 => [18, 2, 68, 0, 0],
        7 => [20, 2, 78, 0, 0], 8 => [24, 2, 97, 0, 0], 9 => [30, 2, 116, 0, 0],
        10 => [18, 2, 68, 2, 69], 11 => [20, 4, 81, 0, 0], 12 => [24, 2, 92, 2, 93],
        13 => [26, 4, 107, 0, 0], 14 => [30, 3, 115, 1, 116], 15 => [22, 5, 87, 1, 88],
    ];
    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
        11 => [6, 30, 54], 12 => [6, 32, 58], 13 => [6, 34, 62], 14 => [6, 26, 46, 66],
        15 => [6, 26, 48, 70],
    ];

    private static array $exp = [];
    private static array $log = [];
    private static bool $gf = false;
    private int $ver;
    private int $size;
    private array $mod = [];
    private array $fn = [];

    private function __construct(int $v)
    {
        $this->ver = $v;
        $this->size = 17 + 4 * $v;
    }

    private static function gfInit(): void
    {
        if (self::$gf) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            self::$exp[$i] = self::$exp[$i - 255];
        }
        self::$gf = true;
    }

    private static function mul(int $a, int $b): int
    {
        return ($a === 0 || $b === 0) ? 0 : self::$exp[self::$log[$a] + self::$log[$b]];
    }

    private static function divisor(int $deg): array
    {
        $r = array_fill(0, $deg, 0);
        $r[$deg - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $deg; $i++) {
            for ($j = 0; $j < $deg; $j++) {
                $r[$j] = self::mul($r[$j], $root);
                if ($j + 1 < $deg) {
                    $r[$j] ^= $r[$j + 1];
                }
            }
            $root = self::mul($root, 2);
        }
        return $r;
    }

    private static function remainder(array $data, array $div): array
    {
        $res = array_fill(0, count($div), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($res);
            $res[] = 0;
            foreach ($div as $i => $coef) {
                $res[$i] ^= self::mul($coef, $factor);
            }
        }
        return $res;
    }

    public static function svg(string $text, int $ms = 5, int $quiet = 4): string
    {
        $qr = self::build($text);
        $n = $qr->size;
        $px = ($n + $quiet * 2) * $ms;
        $out = [sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" shape-rendering="crispEdges">', $px, $px, $px, $px)];
        $out[] = sprintf('<rect width="%d" height="%d" fill="#ffffff"/>', $px, $px);
        for ($y = 0; $y < $n; $y++) {
            $run = 0;
            $start = 0;
            for ($x = 0; $x <= $n; $x++) {
                $on = $x < $n && $qr->mod[$y][$x];
                if ($on) {
                    if ($run === 0) {
                        $start = $x;
                    }
                    $run++;
                } elseif ($run > 0) {
                    $out[] = sprintf('<rect x="%d" y="%d" width="%d" height="%d" fill="#000000"/>',
                        ($start + $quiet) * $ms, ($y + $quiet) * $ms, $run * $ms, $ms);
                    $run = 0;
                }
            }
        }
        $out[] = '</svg>';
        return implode('', $out);
    }

    private static function build(string $text): self
    {
        self::gfInit();
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $ver = 0;
        foreach (self::BLOCKS_L as $v => $b) {
            $dataCw = $b[1] * $b[2] + $b[3] * $b[4];
            $cb = $v <= 9 ? 8 : 16;
            if ($len * 8 <= $dataCw * 8 - 4 - $cb) {
                $ver = $v;
                break;
            }
        }
        if ($ver === 0) {
            throw new RuntimeException('qr too long');
        }
        [$ec, $g1b, $g1d, $g2b, $g2d] = self::BLOCKS_L[$ver];
        $dataCw = $g1b * $g1d + $g2b * $g2d;
        $bits = [];
        $push = static function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $push(0b0100, 4);
        $push($len, $ver <= 9 ? 8 : 16);
        foreach ($bytes as $b) {
            $push($b, 8);
        }
        $cap = $dataCw * 8;
        $push(0, min(4, $cap - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $pad = [0xEC, 0x11];
        $p = 0;
        while (count($bits) < $cap) {
            $push($pad[$p++ % 2], 8);
        }
        $words = [];
        for ($i = 0; $i < $cap; $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) {
                $byte = ($byte << 1) | $bits[$i + $j];
            }
            $words[] = $byte;
        }
        $groups = array_merge(array_fill(0, $g1b, $g1d), array_fill(0, $g2b, $g2d));
        $gen = self::divisor($ec);
        $blocks = [];
        $off = 0;
        foreach ($groups as $dLen) {
            $chunk = array_slice($words, $off, $dLen);
            $off += $dLen;
            $blocks[] = ['d' => $chunk, 'e' => self::remainder($chunk, $gen)];
        }
        $final = [];
        $maxD = max($groups);
        for ($i = 0; $i < $maxD; $i++) {
            foreach ($blocks as $b) {
                if ($i < count($b['d'])) {
                    $final[] = $b['d'][$i];
                }
            }
        }
        for ($i = 0; $i < $ec; $i++) {
            foreach ($blocks as $b) {
                $final[] = $b['e'][$i];
            }
        }

        $qr = new self($ver);
        $qr->mod = array_fill(0, $qr->size, array_fill(0, $qr->size, false));
        $qr->fn = array_fill(0, $qr->size, array_fill(0, $qr->size, false));
        $qr->patterns();

        $total = count($final) * 8;
        $bitAt = static fn(int $i): bool => $i < $total && (($final[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
        $bi = 0;
        for ($right = $qr->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            $up = (($right + 1) & 2) === 0;
            for ($v = 0; $v < $qr->size; $v++) {
                $y = $up ? $qr->size - 1 - $v : $v;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (!$qr->fn[$y][$x]) {
                        $qr->mod[$y][$x] = $bitAt($bi++);
                    }
                }
            }
        }
        $best = 0;
        $bestScore = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $qr->mask($m);
            $qr->format($m);
            $s = $qr->penalty();
            $qr->mask($m);
            if ($s < $bestScore) {
                $bestScore = $s;
                $best = $m;
            }
        }
        $qr->mask($best);
        $qr->format($best);
        return $qr;
    }

    private function setFn(int $x, int $y, bool $dark): void
    {
        $this->mod[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function patterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFn(6, $i, $i % 2 === 0);
            $this->setFn($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x < 0 || $y < 0 || $x >= $this->size || $y >= $this->size) {
                        continue;
                    }
                    $d = max(abs($dx), abs($dy));
                    $this->setFn($x, $y, $d !== 2 && $d !== 4);
                }
            }
        }
        $pos = self::ALIGN[$this->ver];
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFn($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->format(0);
        if ($this->ver >= 7) {
            $rem = $this->ver;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1F25);
            }
            $bits = ($this->ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $this->setFn($this->size - 11 + $i % 3, intdiv($i, 3), $bit);
                $this->setFn(intdiv($i, 3), $this->size - 11 + $i % 3, $bit);
            }
        }
    }

    private function format(int $mask): void
    {
        $data = (0b01 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $g = static fn(int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->setFn(8, $i, $g($i));
        }
        $this->setFn(8, 7, $g(6));
        $this->setFn(8, 8, $g(7));
        $this->setFn(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFn(14 - $i, 8, $g($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFn($this->size - 1 - $i, 8, $g($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFn(8, $this->size - 15 + $i, $g($i));
        }
        $this->setFn(8, $this->size - 8, true);
    }

    private function mask(int $m): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->fn[$y][$x]) {
                    continue;
                }
                $inv = match ($m) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => (($x * $y) % 2) + (($x * $y) % 3) === 0,
                    6 => ((($x * $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                    default => ((($x + $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                };
                if ($inv) {
                    $this->mod[$y][$x] = !$this->mod[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $n = $this->size;
        $s = 0;
        for ($y = 0; $y < $n; $y++) {
            $c = $this->mod[$y][0];
            $r = 1;
            for ($x = 1; $x < $n; $x++) {
                if ($this->mod[$y][$x] === $c) {
                    $r++;
                } else {
                    if ($r >= 5) {
                        $s += 3 + ($r - 5);
                    }
                    $c = $this->mod[$y][$x];
                    $r = 1;
                }
            }
            if ($r >= 5) {
                $s += 3 + ($r - 5);
            }
        }
        for ($x = 0; $x < $n; $x++) {
            $c = $this->mod[0][$x];
            $r = 1;
            for ($y = 1; $y < $n; $y++) {
                if ($this->mod[$y][$x] === $c) {
                    $r++;
                } else {
                    if ($r >= 5) {
                        $s += 3 + ($r - 5);
                    }
                    $c = $this->mod[$y][$x];
                    $r = 1;
                }
            }
            if ($r >= 5) {
                $s += 3 + ($r - 5);
            }
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $this->mod[$y][$x];
                if ($c === $this->mod[$y][$x + 1] && $c === $this->mod[$y + 1][$x] && $c === $this->mod[$y + 1][$x + 1]) {
                    $s += 3;
                }
            }
        }
        $pat = [true, false, true, true, true, false, true];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x + 6 < $n; $x++) {
                $ok = true;
                for ($k = 0; $k < 7; $k++) {
                    if ($this->mod[$y][$x + $k] !== $pat[$k]) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $s += 40;
                }
            }
        }
        for ($x = 0; $x < $n; $x++) {
            for ($y = 0; $y + 6 < $n; $y++) {
                $ok = true;
                for ($k = 0; $k < 7; $k++) {
                    if ($this->mod[$y + $k][$x] !== $pat[$k]) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $s += 40;
                }
            }
        }
        return $s;
    }
}

/* ------------------------------------------------------------------ Veritabanı */

/**
 * Bağlantı ayarları: önce depodaki db.json (tarayıcıdan yazılabilir), sonra sabitler.
 * Değerler kırpılır ve görünmez karakterler temizlenir — kopyala/yapıştır
 * kaynaklı hataların en yaygın nedeni budur.
 */
function sm_db_clean(?string $v): string
{
    $v = (string)$v;
    $v = preg_replace('/[\x{00A0}\x{200B}\x{FEFF}]/u', '', $v) ?? $v;  // kırılmaz/zero-width boşluklar
    return trim($v);
}

function sm_db_settings(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }
    $defaults = [
        'host' => SM_DB_HOST,
        'port' => (string)SM_DB_PORT,
        'name' => SM_DB_NAME,
        'user' => SM_DB_USER,
        'pass' => SM_DB_PASS,
    ];
    $cfg = $defaults;
    /* KURAL: api.php içindeki sabitler HER ZAMAN önceliklidir. Sabitler bu
       dosyada tanımlı olduğu için db.json yalnızca sabit BOŞSA dikkate alınır;
       böylece eski bir kayıt yeni bilgileri gölgeleyemez. */
    $file = (SM_DB_HOST !== '' && SM_DB_NAME !== '' && SM_DB_USER !== '') ? null : sm_temp_lookup('db.json');
    if ($file !== null) {
        $saved = json_decode((string)@file_get_contents($file), true);
        if (is_array($saved)) {
            foreach ($defaults as $k => $v) {
                if (isset($saved[$k]) && $saved[$k] !== '') {
                    $cfg[$k] = (string)$saved[$k];
                }
            }
        }
    }
    // Ortam değişkenleri yalnızca db.json yoksa geçerlidir (yerel test).
    // Böylece arayüzden kaydedilen ayar her zaman kazanır.
    $hasFile = $file !== null;
    $fixedInFile = (SM_DB_HOST !== '' && SM_DB_NAME !== '' && SM_DB_USER !== '');
    foreach (['host' => 'HOST', 'port' => 'PORT', 'name' => 'NAME', 'user' => 'USER', 'pass' => 'PASS'] as $k => $envName) {
        $env = getenv('SM_DB_' . $envName);
        if (is_string($env) && $env !== '' && !$hasFile && !$fixedInFile) {
            $cfg[$k] = (string)$env;
        }
    }
    foreach ($cfg as $k => $v) {
        $cfg[$k] = sm_db_clean($v);
    }
    return $cfg;
}

/**
 * Bağlantı ayarlarını kaydeder.
 * Üretimde (SM_DB_HOST tanımlı) dosya YAZILMAZ: sabitler api.php içinde durur,
 * geçici bir dosya yazmak sadece kalıntı bırakıyordu. Kaydet = doğrula + onayla.
 */
function sm_db_save_settings(array $c): bool
{
    $base = getenv('SM_DB_HOST');
    $fixed = is_string($base) && $base !== '';
    if ($fixed) {
        return true;   // sabitler kullanılıyor; doğrulama sm_mysql_try ile yapıldı
    }
    // Yerel test: bağlantı ayarı geçici dizinde tutulur (sistem /tmp temizler)
    $data = [
        'host' => sm_db_clean($c['host'] ?? ''),
        'port' => sm_db_clean($c['port'] ?? '3306'),
        'name' => sm_db_clean($c['name'] ?? ''),
        'user' => sm_db_clean($c['user'] ?? ''),
        'pass' => (string)($c['pass'] ?? ''),
    ];
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $file = sm_temp_dir() . '/db.json';
    $ok = @file_put_contents($file, $json, LOCK_EX) !== false;
    if ($ok) {
        @chmod($file, 0600);
    }
    return $ok;
}

/** Verilen ayarlarla MySQL'e bağlanmayı dener; hata mesajını sadeleştirir. */
function sm_mysql_try(array $c): array
{
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . ($c['port'] !== '' ? $c['port'] : '3306') . ';dbname=' . $c['name'] . ';charset=utf8mb4';
    try {
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 8,
        ]);
        // Oturum değişkenleri: bazı hostinglerde MYSQL_ATTR_INIT_COMMAND sabiti yok
        try { $pdo->exec("SET NAMES utf8mb4"); } catch (Throwable $e) { }
        try { $pdo->exec("SET time_zone = '+00:00'"); } catch (Throwable $e) { }
        $pdo->query('SELECT 1');
        return ['ok' => true, 'pdo' => $pdo, 'error' => null, 'code' => null];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $code = 'unknown';
        $human = 'Veritabanına bağlanılamadı.';
        if (strpos($msg, '1045') !== false) {
            $code = 'access_denied';
            $human = 'Kullanıcı adı veya şifre reddedildi (1045). En sık neden: şifrenin başında/sonunda boşluk.';
        } elseif (strpos($msg, '1049') !== false) {
            $code = 'unknown_database';
            $human = 'Veritabanı adı bulunamadı (1049). Adı sağlayıcı panelindeki adla birebir aynı olmalı.';
        } elseif (strpos($msg, '2002') !== false || strpos($msg, '2005') !== false || strpos($msg, 'getaddrinfo') !== false) {
            $code = 'host_unreachable';
            $human = 'Sunucuya ulaşılamadı. Ana bilgisayar adını sağlayıcı panelinden doğrulayın.';
        } elseif (strpos($msg, '1044') !== false) {
            $code = 'db_privilege';
            $human = 'Kullanıcının bu veritabanına yetkisi yok (1044).';
        } elseif (strpos($msg, '1040') !== false || strpos($msg, '2003') !== false) {
            $code = 'server_down';
            $human = 'Sunucu geçici olarak yanıt vermiyor. Birkaç dakika sonra tekrar deneyin.';
        }
        return ['ok' => false, 'pdo' => null, 'error' => $msg, 'code' => $code, 'human' => $human];
    }
}

/**
 * GÜVENLİK (SSRF): veritabanı ana bilgisayar adının iç ağa çözülmesini engeller.
 * Yerel/özel/ayrılmış aralıklar reddedilir; hata mesajı döner (null = temiz).
 */
function sm_ssrf_guard(string $host): ?string
{
    $h = strtolower(trim($host));
    if ($h === '' || strlen($h) > 255 || !preg_match('/^[a-z0-9.\-:\[\]]+$/', $h)) {
        return 'Geçersiz ana bilgisayar adı.';
    }
    $bare = trim($h, '[]');
    $ips = [];
    if (filter_var($bare, FILTER_VALIDATE_IP)) {
        $ips[] = $bare;
    } else {
        if ($h === 'localhost' || str_ends_with($h, '.localhost') || str_ends_with($h, '.local')
            || str_ends_with($h, '.internal') || str_ends_with($h, '.home.arpa')) {
            return 'Ana bilgisayar adı iç ağa işaret ediyor; izin verilmez.';
        }
        $found = @gethostbynamel($bare);            // yalnızca IPv4
        if (is_array($found)) {
            $ips = $found;
        } else {
            $v6 = @dns_get_record($bare, DNS_AAAA);
            if (is_array($v6)) {
                foreach ($v6 as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string)$rec['ipv6'];
                    }
                }
            }
        }
    }
    if ($ips === []) {
        return 'Ana bilgisayar adı çözümlenemedi.';
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'Ana bilgisayar adı özel/ayrılmış bir IP adresine çözümleniyor (' . $ip . '); izin verilmez.';
        }
    }
    return null;
}

function sm_db_warnings(array $c): array
{
    $out = [];
    if (preg_match('/\s/', (string)($c['user'] ?? '')) === 1) {
        $out[] = 'Kullanıcı adında boşluk/sekme var.';
    }
    if (preg_match('/\s/', (string)($c['pass'] ?? '')) === 1) {
        $out[] = 'Şifrede boşluk var — kopyalarken sonradan boşluk gelmiş olabilir.';
    }
    /* Yerel geliştirme (127.0.0.1 / localhost / ::1) meşrudur; yalnızca
       barındırma dışı görünen adlar için uyar. */
    $h = (string)($c['host'] ?? '');
    $local = in_array($h, ['127.0.0.1', 'localhost', '::1'], true) || str_starts_with($h, '127.');
    if (!$local && $h !== '' && !preg_match('/^sql\d*\./i', $h) && !preg_match('/\.[a-z]{2,}$/i', $h)) {
        $out[] = 'Ana bilgisayar adı barındırma sağlayıcınızın verdiği MySQL sunucusu olmalı.';
    }
    if ((string)($c['user'] ?? '') === '') {
        $out[] = 'Veritabanı kullanıcı adı boş.';
    }
    return $out;
}

/**
 * Dosya deposunun adı: api.php içindeki kimlik bilgisinden türetilen
 * tahmin edilemez bir ad. Böylece klasör adresi bilinse bile dosya indirilemez.
 */
function sm_file_store_name(string $base): string
{
    return 'dm-' . substr(hash('sha256', 'docmind|' . SM_DB_USER . '|' . SM_DB_PASS . '|' . $base), 0, 24) . '.sqlite';
}

/**
 * KURTARMA ANAHTARI — ana şifre unutulduğunda paneli geri açmak için.
 *
 * Neden güvenli: anahtar, api.php içine gömülü MySQL parolasından türetilir.
 * Bu değeri yalnızca dosyaya erişimi olan kişi (site sahibi) bilir. Anahtar
 * hiçbir uçta saklanmaz ve yalnızca "hiç oturum yokken" kabul edilir.
 * Kullanıldığında yeni ana şifre belirlenir; uygulamalar, dosyalar, destek
 * mesajları ve site ayarları SİLİNMEZ.
 */
function sm_recovery_key(): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $h = hash('sha256', 'docmind-recovery|' . SM_DB_USER . '|' . SM_DB_PASS . '|' . SM_DB_NAME);
    $out = '';
    for ($i = 0; $i < 20; $i++) {
        $out .= $alphabet[hexdec($h[$i * 2] . $h[$i * 2 + 1]) % strlen($alphabet)];
    }
    return substr($out, 0, 5) . '-' . substr($out, 5, 5) . '-' . substr($out, 10, 5) . '-' . substr($out, 15, 5);
}

/** Gerçekte kullanılan depolama türü: 'mysql' | 'file'. */
function sm_storage_mode(): string
{
    static $mode = null;
    if ($mode !== null) {
        return $mode;
    }
    try {
        $pdo = sm_db();
        $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $mode = $drv === 'sqlite' ? 'file' : 'mysql';
    } catch (Throwable $e) {
        $mode = 'none';
    }
    return $mode;
}

function sm_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $cfg = sm_db_settings();
    $fallback = SM_DB_FALLBACK_SQLITE;
    $envFb = getenv('SM_DB_FALLBACK_SQLITE');
    if (is_string($envFb) && $envFb !== '') {
        $fallback = $envFb === '1' || strtolower($envFb) === 'true';
    }
    $try = sm_mysql_try($cfg);
    /* GÜVENLİK: "şifre varyantı" denemesi kaldırıldı. Kaynak kodda yedek
       kimlik bilgisi tutmak ve başarılı olanı diske yazmak gereksiz bir
       saldırı yüzeyi oluşturuyordu. Kimlik bilgisi tek kaynaktan gelir. */
    if ($try['ok'] === true) {
        $pdo = $try['pdo'];
        sm_boot_schema($pdo);
        return $pdo;
    }
    if ($fallback !== true) {
        if (($_SERVER['REQUEST_URI'] ?? '') === '/') {
            http_response_code(503);
            header('Retry-After: 300');
            header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
            header('Content-Type: text/html; charset=utf-8');
            readfile(__DIR__ . '/index.html');
            exit;
        }
        sm_db_error_response($try);
        exit;
    }
    // MySQL yoksa dosya tabanlı depolama (site çalışmaya devam eder)
    $opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $pdo = new PDO('sqlite:' . sm_temp_dir() . '/' . sm_file_store_name('store'), null, null, $opts);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    sm_boot_schema($pdo);
    return $pdo;
}

/** Bağlantı hatası: JSON döner + kurulum ekranı ipucu verir. */
function sm_db_error_response(array $try): void
{
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => false,
        'code' => 'db_unavailable',
        'dbCode' => $try['code'] ?? 'unknown',
        'error' => ($try['human'] ?? 'Veritabanına bağlanılamadı.')
            . (getenv('SM_DEBUG') === '1' ? ' (' . ($try['error'] ?? '') . ')' : ''),
        'canFix' => true,     // arayüz "Bağlantıyı düzenle" ekranını gösterir
    ], JSON_UNESCAPED_UNICODE);
}

/** Şemayı sürücüye göre kurar (MySQL / SQLite). Idempotent. */
function sm_boot_schema(PDO $pdo): void
{
    static $done = [];
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (isset($done[$driver])) {
        return;                 // bu istekte zaten kuruldu
    }
    $done[$driver] = true;      // hata olsa bile tekrar tekrar denemeyi önle

    if ($driver === 'mysql') {
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS admin (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            username VARCHAR(64) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            totp_enc TEXT NULL,
            totp_confirmed TINYINT NOT NULL DEFAULT 0,
            last_totp_step BIGINT NOT NULL DEFAULT 0,
            backup_codes MEDIUMTEXT NULL,
            bound_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS apps (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            description MEDIUMTEXT NOT NULL,
            version VARCHAR(48) NOT NULL DEFAULT '1.0.0',
            category VARCHAR(64) NOT NULL DEFAULT 'Other',
            developer VARCHAR(120) NOT NULL DEFAULT 'DocMind',
            icon VARCHAR(255) NULL,
            file_original VARCHAR(255) NOT NULL,
            file_stored VARCHAR(255) NOT NULL,
            file_mime VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
            blob_uid VARCHAR(40) NULL,
            icon_uid VARCHAR(40) NULL,
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            file_sha256 CHAR(64) NOT NULL,
            mime VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream',
            downloads INT UNSIGNED NOT NULL DEFAULT 0,
            status TINYINT NOT NULL DEFAULT 1,
            platforms VARCHAR(120) NOT NULL DEFAULT '',
            links TEXT NULL,
            photos MEDIUMTEXT NULL,
            kind VARCHAR(16) NOT NULL DEFAULT 'file',
            link_url VARCHAR(500) NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            KEY i_apps (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS dm_verified_votes (
            app_id INT UNSIGNED NOT NULL,
            voter BINARY(8) NOT NULL,
            receipt BINARY(8) NULL,
            stars TINYINT UNSIGNED NOT NULL,
            PRIMARY KEY (app_id, voter),
            FOREIGN KEY (app_id) REFERENCES apps(id) ON DELETE CASCADE
        ) ENGINE=InnoDB
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            scope VARCHAR(32) NOT NULL,
            ip VARCHAR(45) NOT NULL,
            ok TINYINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            KEY i_att (scope, ip, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS meta (
            k VARCHAR(64) NOT NULL PRIMARY KEY,
            v MEDIUMTEXT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS blobs (
            uid VARCHAR(40) NOT NULL PRIMARY KEY,
            mime VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
            bytes BIGINT UNSIGNED NOT NULL DEFAULT 0,
            done TINYINT NOT NULL DEFAULT 0,
            parts INT UNSIGNED NOT NULL DEFAULT 0,
            got INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            created_by CHAR(64) NULL,
            KEY i_blobs (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS blob_parts (
            uid VARCHAR(40) NOT NULL,
            part INT UNSIGNED NOT NULL,
            bytes INT UNSIGNED NOT NULL DEFAULT 0,
            sha CHAR(64) NULL,
            data LONGBLOB NOT NULL,
            PRIMARY KEY (uid, part)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS audit (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            event VARCHAR(64) NOT NULL,
            detail TEXT NULL,
            ip VARCHAR(45) NULL,
            ua VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            KEY i_audit (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL);
        // Eski kurulumlar için eksik sütunlar (otomatik göç)
        foreach ([
            'last_totp_step' => 'BIGINT NOT NULL DEFAULT 0',
            'backup_codes' => 'MEDIUMTEXT NULL',
        ] as $col => $ddl) {
            try {
                $has = $pdo->query("SHOW COLUMNS FROM admin LIKE " . $pdo->quote($col))->fetch();
                if (!$has) {
                    $pdo->exec('ALTER TABLE admin ADD COLUMN ' . $col . ' ' . $ddl);
                }
            } catch (Throwable $e) { /* yoksay */ }
        }
        // apps tablosuna blob sütunlarını ekle (eski kurulum göçü)
        foreach ([
            'file_mime' => "VARCHAR(150) NOT NULL DEFAULT 'application/octet-stream'",
            'blob_uid' => 'VARCHAR(40) NULL',
            'icon_uid' => 'VARCHAR(40) NULL',
            'uploader' => 'CHAR(64) NULL',
        ] as $col => $ddl) {
            try {
                $has = $pdo->query("SHOW COLUMNS FROM apps LIKE " . $pdo->quote($col))->fetch();
                if (!$has) {
                    $pdo->exec('ALTER TABLE apps ADD COLUMN ' . $col . ' ' . $ddl);
                }
            } catch (Throwable $e) { /* yoksay */ }
        }
        // platforms + links sütunları (yeni alanlar; eski kurulum göçü)
        foreach ([
            'platforms' => "VARCHAR(120) NOT NULL DEFAULT ''",
            'links' => 'TEXT NULL',
        ] as $col => $ddl) {
            try {
                $has = $pdo->query("SHOW COLUMNS FROM apps LIKE " . $pdo->quote($col))->fetch();
                if (!$has) {
                    $pdo->exec('ALTER TABLE apps ADD COLUMN ' . $col . ' ' . $ddl);
                }
            } catch (Throwable $e) { /* yoksay */ }
        }
        // photos sütunu (yeni özellik: uygulama fotoğrafları; eski kurulum göçü)
        try {
            $has = $pdo->query("SHOW COLUMNS FROM apps LIKE 'photos'")->fetch();
            if (!$has) {
                $pdo->exec('ALTER TABLE apps ADD COLUMN photos MEDIUMTEXT NULL');
            }
        } catch (Throwable $e) { /* yoksay */ }
        // kind + link_url sütunları (yeni özellik: dosya yerine web sitesi linki)
        foreach ([
            'kind' => "VARCHAR(16) NOT NULL DEFAULT 'file'",
            'link_url' => 'VARCHAR(500) NULL',
        ] as $col => $ddl) {
            try {
                $has = $pdo->query("SHOW COLUMNS FROM apps LIKE " . $pdo->quote($col))->fetch();
                if (!$has) {
                    $pdo->exec('ALTER TABLE apps ADD COLUMN ' . $col . ' ' . $ddl);
                }
            } catch (Throwable $e) { /* yoksay */ }
        }
        // blob_parts.data: MEDIUMBLOB (16 MB) -> LONGBLOB (eski kurulum göçü)
        try {
            $col = $pdo->query("SHOW COLUMNS FROM blob_parts LIKE 'data'")->fetch();
            if ($col && stripos((string)($col['Type'] ?? ''), 'mediumblob') !== false) {
                $pdo->exec('ALTER TABLE blob_parts MODIFY data LONGBLOB NOT NULL');
            }
        } catch (Throwable $e) { /* yoksay */ }
        // blobs.created_by sütunu (eski kurulum göçü)
        try {
            $has = $pdo->query("SHOW COLUMNS FROM blobs LIKE 'created_by'")->fetch();
            if (!$has) {
                $pdo->exec('ALTER TABLE blobs ADD COLUMN created_by VARCHAR(64) NULL');
            }
        } catch (Throwable $e) { /* yoksay */ }
        return;
    }

    $pdo->exec(<<<'SQL'
    CREATE TABLE IF NOT EXISTS admin (
        id INTEGER PRIMARY KEY CHECK (id=1),
        username TEXT NOT NULL,
        password_hash TEXT NOT NULL,
        totp_enc TEXT,
        totp_confirmed INTEGER NOT NULL DEFAULT 0,
        last_totp_step INTEGER NOT NULL DEFAULT 0,
        backup_codes TEXT,
        bound_at TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS apps (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        title TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
        version TEXT NOT NULL DEFAULT '1.0.0', category TEXT NOT NULL DEFAULT 'Other',
        developer TEXT NOT NULL DEFAULT 'DocMind', icon TEXT,
        file_original TEXT NOT NULL, file_stored TEXT NOT NULL,
        file_mime TEXT NOT NULL DEFAULT 'application/octet-stream',
        blob_uid TEXT NULL, icon_uid TEXT NULL,
        file_size INTEGER NOT NULL DEFAULT 0, file_sha256 TEXT NOT NULL,
        mime TEXT NOT NULL DEFAULT 'application/octet-stream',
        downloads INTEGER NOT NULL DEFAULT 0, status INTEGER NOT NULL DEFAULT 1,
        platforms TEXT NOT NULL DEFAULT '', links TEXT NULL, photos TEXT,
        kind TEXT NOT NULL DEFAULT 'file', link_url TEXT,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS dm_verified_votes (
        app_id INTEGER NOT NULL, voter BLOB NOT NULL, receipt BLOB NULL, stars INTEGER NOT NULL CHECK(stars BETWEEN 1 AND 5),
        PRIMARY KEY(app_id,voter)
    ) WITHOUT ROWID;
    CREATE TRIGGER IF NOT EXISTS dm_verified_votes_cleanup AFTER DELETE ON apps
    BEGIN DELETE FROM dm_verified_votes WHERE app_id=OLD.id; END;
    CREATE TABLE IF NOT EXISTS attempts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, ip TEXT NOT NULL,
        ok INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS blobs (
        uid TEXT PRIMARY KEY, mime TEXT NOT NULL DEFAULT 'application/octet-stream',
        bytes INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0,
        parts INTEGER NOT NULL DEFAULT 0, got INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL,
        created_by TEXT
    );
    CREATE TABLE IF NOT EXISTS blob_parts (
        uid TEXT NOT NULL, part INTEGER NOT NULL, bytes INTEGER NOT NULL DEFAULT 0,
        sha TEXT, data BLOB NOT NULL, PRIMARY KEY (uid, part)
    );
    CREATE TABLE IF NOT EXISTS audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT, event TEXT NOT NULL, detail TEXT,
        ip TEXT, ua TEXT, created_at TEXT NOT NULL
    );
    CREATE INDEX IF NOT EXISTS i_att ON attempts(scope, ip, created_at);
    CREATE INDEX IF NOT EXISTS i_apps ON apps(created_at DESC);
    SQL);

    // Eski kurulumlar: blobs.created_by sütunu
    try {
        $haveBlob = false;
        foreach ($pdo->query('PRAGMA table_info(blobs)') as $c) {
            if ((string)($c['name'] ?? '') === 'created_by') { $haveBlob = true; }
        }
        if (!$haveBlob) {
            $pdo->exec('ALTER TABLE blobs ADD COLUMN created_by TEXT');
        }
    } catch (Throwable $e) { /* yoksay */ }

    // Eski SQLite kurulumları için eksik sütun göçü (tablo bazlı)
    $mig = [
        'dm_verified_votes'=>['receipt BLOB NULL'],
        'admin' => ['last_totp_step INTEGER NOT NULL DEFAULT 0', 'backup_codes TEXT'],
        'apps' => ["file_mime TEXT NOT NULL DEFAULT 'application/octet-stream'", 'blob_uid TEXT', 'icon_uid TEXT', 'uploader TEXT',
                   "platforms TEXT NOT NULL DEFAULT ''", 'links TEXT', 'photos TEXT',
                   "kind TEXT NOT NULL DEFAULT 'file'", 'link_url TEXT'],
    ];
    foreach ($mig as $tbl => $cols) {
        $have = [];
        foreach ($pdo->query('PRAGMA table_info(' . $tbl . ')') as $c) {
            $have[(string)($c['name'] ?? '')] = true;
        }
        foreach ($cols as $ddl) {
            $name = strtok($ddl, ' ');
            if (!isset($have[$name])) {
                try { $pdo->exec('ALTER TABLE ' . $tbl . ' ADD COLUMN ' . $ddl); } catch (Throwable $e) { }
            }
        }
    }
}

function sm_one(string $sql, array $p = []): ?array
{
    $st = sm_db()->prepare($sql);
    $st->execute($p);
    $r = $st->fetch();
    return $r === false ? null : $r;
}

function sm_all(string $sql, array $p = []): array
{
    $st = sm_db()->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

function sm_run(string $sql, array $p = []): int
{
    $st = sm_db()->prepare($sql);
    $st->execute($p);
    return $st->rowCount();
}

function sm_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

/**
 * İstemci IP'si. X-Forwarded-For YALNIZCA güvenilir vekil (SM_TRUST_PROXY=1)
 * ve SM_PUBLIC_ORIGIN tanımlıyken dikkate alınır; aksi halde başlık sahtelenebilir
 * ve hız sınırı her istekte yeni IP uydurularak atlatılabilir.
 */
function sm_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (SM_TRUST_PROXY && SM_PUBLIC_ORIGIN !== '') {
        $fwd = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($fwd !== '') {
            $first = trim(explode(',', $fwd)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                $ip = $first;
            }
        }
    }
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = '0.0.0.0';
    }
    return substr($ip, 0, 45);
}

function sm_log(string $event, ?string $detail = null): void
{
    sm_run('INSERT INTO audit (event,detail,ip,ua,created_at) VALUES (?,?,?,?,?)',
        [$event, $detail, sm_ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), sm_now()]);
}

/* ------------------------------------------------------------------ Hız limiti */

function sm_fail_count(string $scope, int $seconds): int
{
    $r = sm_one('SELECT COUNT(*) c FROM attempts WHERE scope=? AND ip=? AND ok=0 AND created_at>=?',
        [$scope, sm_ip(), gmdate('Y-m-d H:i:s', time() - $seconds)]);
    return (int)($r['c'] ?? 0);
}

function sm_locked(string $scope): bool
{
    return sm_fail_count($scope, SM_FAIL_WIN) >= SM_MAX_FAIL;
}

function sm_attempt(string $scope, bool $ok): void
{
    sm_run('INSERT INTO attempts (scope,ip,ok,created_at) VALUES (?,?,?,?)', [$scope, sm_ip(), $ok ? 1 : 0, sm_now()]);
    sm_run('DELETE FROM attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
}

/* ------------------------------------------------------------------ Sunucu sınırları */

/**
 * Hosting'in gerçek sınırlarını okur. "Yükleme çalışmıyor" şikâyetlerinin
 * en yaygın nedeni PHP/MySQL limitleridir; arayüz bunları gösterir.
 */
function sm_ini_bytes(string $v): int
{
    $v = trim($v);
    if ($v === '' || $v === '-1') {
        return -1;
    }
    $unit = strtolower(substr($v, -1));
    $num = (float)$v;
    return (int)($unit === 'g' ? $num * 1073741824 : ($unit === 'm' ? $num * 1048576
        : ($unit === 'k' ? $num * 1024 : $num)));
}

function sm_server_limits(): array
{
    $post = sm_ini_bytes((string)ini_get('post_max_size'));
    $up = sm_ini_bytes((string)ini_get('upload_max_filesize'));
    $mem = sm_ini_bytes((string)ini_get('memory_limit'));
    $max = min(array_filter([SM_CHUNK_MAX, $post > 0 ? $post : PHP_INT_MAX,
        $up > 0 ? $up : PHP_INT_MAX, $mem > 0 ? $mem : PHP_INT_MAX]));
    return [
        'upload' => $max > 0 ? $max : SM_CHUNK_MAX,   // tek istekte güvenli boyut
        'chunk' => $max > 0 ? $max : SM_CHUNK_MAX,
        'hardMax' => SM_HARD_MAX_UPLOAD,
        'icon' => SM_MAX_ICON,
        'postMax' => $post,
        'uploadMax' => $up,
        'memoryLimit' => $mem,
        'gd' => function_exists('imagecreatetruecolor'),
        'pdoMysql' => extension_loaded('pdo_mysql'),
        'sqlite' => extension_loaded('pdo_sqlite'),
        'unlimited' => false,
    ];
}

/* ------------------------------------------------------------------ Yardımcılar */

function sm_json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    /* HATA DÜZELTMESİ: bozuk UTF-8 (ör. bozuk dosya adı) json_encode'u
       sessizce başarısız kılıyor ve istemci BOŞ yanıt alıyordu → arayüz
       "sunucu tanımıyor" gibi davranıyordu. Artık her koşulda geçerli JSON döner. */
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;
    $out = json_encode($data, $flags);
    if ($out === false) {
        $out = json_encode([
            'ok' => false, 'code' => 'json_failed',
            'error' => 'Yanıt kodlanamadı: ' . json_last_error_msg(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    echo $out;
    exit;
}

function sm_err(string $msg, int $status = 400, string $code = 'error', array $extra = []): void
{
    sm_json(array_merge(['ok' => false, 'code' => $code, 'error' => $msg], $extra), $status);
}

function sm_safe_name(string $name): string
{
    $name = str_replace(["\0", '/', '\\'], '_', $name);
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? 'file';
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? 'file', " .\t");
    if ($name === '') {
        $name = 'file';
    }
    if (mb_strlen($name) > 160) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $name = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 120) . ($ext !== '' ? '.' . $ext : '');
    }
    return $name;
}

function sm_human_size(int $b): string
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $v = (float)$b;
    while ($v >= 1024 && $i < 4) {
        $v /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$v : number_format($v, $v < 10 ? 1 : 0, '.', ' ')) . ' ' . $u[$i];
}

/** Simgeyi doğrular, 256x256 PNG'ye kırpar. */
/**
 * Logoyu işler: kare 256x256 PNG üretir. Sonuç veritabanına BLOB olarak yazılır.
 * Disk kullanılmaz. Dönüş: ['data'=>binary, 'mime'=>string]
 */
function sm_icon_blob(string $tmp): ?array
{
    if (!is_file($tmp) || filesize($tmp) === 0) {
        return null;
    }
    $raw = (string)file_get_contents($tmp);
    $info = @getimagesize($tmp);
    if ($info === false) {
        $det = '';
        if (function_exists('finfo_open') && ($fi = finfo_open(FILEINFO_MIME_TYPE))) {
            $det = (string)finfo_file($fi, $tmp);
            finfo_close($fi);
        }
        if (strpos($det, 'image/') !== 0) {
            return null;
        }
        return ['data' => $raw, 'mime' => $det];
    }
    $src = @imagecreatefromstring($raw);
    if ($src === false) {
        return ['data' => $raw, 'mime' => ($info['mime'] ?? 'image/png')];
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $side = max(1, min($w, $h));
    $dst = imagecreatetruecolor(256, 256);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefilledrectangle($dst, 0, 0, 255, 255, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), 256, 256, $side, $side);
    ob_start();
    imagepng($dst, null, 6);
    $png = (string)ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    return $png === '' ? null : ['data' => $png, 'mime' => 'image/png'];
}

/**
 * ==========================================================================
 * FOTOĞRAF İŞLEME (yeni özellik)
 * ==========================================================================
 * Yöneticinin yüklediği uygulama fotoğrafını doğrular, en uzun kenarı
 * SM_PHOTO_SIDE piksele indirger ve JPEG'e çevirir. Böylece 12 MP'lik
 * telefon fotoğrafları bile veritabanında birkaç yüz KB kalır.
 * GD yoksa (hosting'de kapalıysa) dosya olduğu gibi kabul edilir.
 */
function sm_photo_blob(string $tmp): ?array
{
    if (!is_file($tmp) || filesize($tmp) === 0) {
        return null;
    }
    $raw = (string)file_get_contents($tmp);
    $info = @getimagesize($tmp);
    if ($info === false) {
        return null;                       // görsel değil
    }
    $mime = strtolower((string)($info['mime'] ?? ''));
    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/avif'];
    if (!in_array($mime, $allowed, true)) {
        return null;
    }
    $src = @imagecreatefromstring($raw);
    if ($src === false) {
        /* GD dosyayı açamadı (AVIF gibi): ham veri sınır içindeyse kabul et. */
        return strlen($raw) <= SM_MAX_PHOTO_BYTES ? ['data' => $raw, 'mime' => $mime] : null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 1 || $h < 1) {
        imagedestroy($src);
        return null;
    }
    $max = max(320, SM_PHOTO_SIDE);
    $scale = min(1.0, $max / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false);
    imagesavealpha($dst, false);
    /* JPEG saydamlık taşımaz: şeffaf PNG'ler beyaz zemine oturtulur. */
    imagefilledrectangle($dst, 0, 0, $nw, $nh, imagecolorallocate($dst, 255, 255, 255));
    imagealphablending($dst, true);
    if (function_exists('imagecopyresampled')) {
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    } else {
        imagecopyresized($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    }
    $out = '';
    $q = 86;
    do {
        ob_start();
        imagejpeg($dst, null, $q);
        $out = (string)ob_get_clean();
        if ($out !== '' && strlen($out) <= SM_MAX_PHOTO_BYTES) {
            break;
        }
        $q -= 12;
    } while ($q >= 38);
    imagedestroy($src);
    imagedestroy($dst);
    if ($out === '' || strlen($out) > SM_MAX_PHOTO_BYTES) {
        return null;                       // sıkıştırma yetmedi
    }
    return ['data' => $out, 'mime' => 'image/jpeg'];
}

/**
 * apps.photos sütununu güvenli biçimde okur.
 * Beklenen biçim: [{"uid":"<32 hex>","caption":"..."}, ...]
 * Eski/bozuk kayıtlar sessizce atlanır; hiçbir zaman hata fırlatmaz.
 */
function sm_photos_in($raw): array
{
    $out = [];
    if (is_string($raw) && $raw !== '') {
        $dec = json_decode($raw, true);
        $raw = is_array($dec) ? $dec : [];
    }
    if (!is_array($raw)) {
        return $out;
    }
    foreach ($raw as $p) {
        if (is_string($p)) {
            $p = ['uid' => $p, 'caption' => ''];
        }
        if (!is_array($p)) {
            continue;
        }
        $uid = strtolower(trim((string)($p['uid'] ?? '')));
        if (!preg_match('/^[a-f0-9]{32}$/', $uid)) {
            continue;
        }
        $cap = trim((string)($p['caption'] ?? ($p['cap'] ?? '')));
        if (function_exists('mb_substr')) {
            $cap = mb_substr($cap, 0, 160);
        } else {
            $cap = substr($cap, 0, 160);
        }
        $out[] = ['uid' => $uid, 'caption' => $cap];
        if (count($out) >= SM_MAX_PHOTOS) {
            break;
        }
    }
    return $out;
}

/**
 * $_FILES'tan çoklu dosya listesini okur (input adı: photo[] veya photo).
 * PHP 5/7/8 uyumlu: hem dizi hem tek dosya biçimini anlar.
 */
function sm_upload_list(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f)) {
        return [];
    }
    $names = $f['name'] ?? null;
    if (!is_array($names)) {
        return (isset($f['tmp_name']) && is_uploaded_file((string)$f['tmp_name'])) ? [$f] : [];
    }
    $out = [];
    foreach (array_keys($names) as $i) {
        if (!isset($f['tmp_name'][$i]) || !is_uploaded_file((string)$f['tmp_name'][$i])) {
            continue;
        }
        $out[] = [
            'name' => (string)$names[$i],
            'type' => (string)($f['type'][$i] ?? ''),
            'tmp_name' => (string)$f['tmp_name'][$i],
            'error' => (int)($f['error'][$i] ?? 0),
            'size' => (int)($f['size'][$i] ?? 0),
        ];
    }
    return $out;
}

/**
 * Yüklenen fotoğraf dosyalarını doğrular, sıkıştırır ve blob olarak saklar.
 * Dönüş: [['uid'=>..., 'caption'=>...], ...]  — geçersiz dosyalar atlanır.
 */
function sm_photos_save(array $files, int $limit = -1, array $captions = []): array
{
    $max = $limit < 0 ? SM_MAX_PHOTOS : $limit;
    $out = [];
    foreach ($files as $fi => $f) {
        if (count($out) >= $max) {
            break;
        }
        if ((int)($f['error'] ?? 0) !== 0) {
            continue;                       // UPLOAD_ERR_* → atla
        }
        if (SM_MAX_PHOTO_RAW > 0 && (int)($f['size'] ?? 0) > SM_MAX_PHOTO_RAW) {
            continue;                       // çok büyük ham dosya
        }
        $tmp = (string)($f['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            continue;
        }
        $pb = sm_photo_blob($tmp);
        if ($pb === null) {
            continue;                       // görsel değil / işlenemedi
        }
        $uid = sm_blob_put($pb['mime'], $pb['data']);
        /* Açıklama: panelden yazılan metin varsa o kullanılır; yoksa dosya adı. */
        $cap = '';
        if (isset($captions[$fi]) && is_string($captions[$fi])) {
            $cap = trim($captions[$fi]);
        }
        if ($cap === '') {
            $cap = trim(pathinfo(sm_safe_name((string)($f['name'] ?? '')), PATHINFO_FILENAME));
        }
        if (function_exists('mb_substr')) { $cap = mb_substr($cap, 0, 160); }
        else { $cap = substr($cap, 0, 160); }
        $out[] = ['uid' => $uid, 'caption' => $cap];
    }
    return $out;
}

/**
 * Panelden gelen açıklama listesini (photoNewCaption[]) güvenli biçimde okur.
 * Değerler sıra ile eşleşir; eksik/bozuk olanlar boş kabul edilir.
 */
function sm_caption_list($raw): array
{
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach (array_values($raw) as $v) {
        $v = is_string($v) ? trim($v) : '';
        if (function_exists('mb_substr')) { $v = mb_substr($v, 0, 160); }
        else { $v = substr($v, 0, 160); }
        $out[] = $v;
    }
    return $out;
}

/** Bir uygulamanın fotoğraf listesi (kapak sırası korunur). */
function sm_app_photos(array $r): array
{
    return sm_photos_in($r['photos'] ?? '');
}

/** Fotoğraf listesini veritabanına yazılacak JSON'a çevirir. */
function sm_photos_store(array $photos): ?string
{
    $photos = sm_photos_in($photos);
    if (!$photos) {
        return null;
    }
    $out = [];
    foreach ($photos as $p) {
        $item = ['uid' => $p['uid']];
        if (($p['caption'] ?? '') !== '') {
            $item['caption'] = $p['caption'];
        }
        $out[] = $item;
    }
    return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * Fotoğraf adresi: api.php?action=photo&id=<id>&i=<sıra>&v=<damga>
 * Sıra numarası (i) kullanılır; böylece fotoğraf silinip yeniden sıralanınca
 * tarayıcı önbelleği eski görseli göstermez.
 */
function sm_photo_url(int $id, int $index, array $photos): string
{
    $uid = (string)($photos[$index]['uid'] ?? '');
    return 'api.php?action=photo&id=' . $id . '&i=' . $index . '&v=' . substr($uid, 0, 10);
}

/* ------------------------------------------------------------------ Önyükleme */

date_default_timezone_set('Europe/Istanbul');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
@ini_set('output_buffering', '0');

/**
 * Hata raporlama: ASLA boş 500 dönmez.
 * - Dostça mesaj + gerçek sebep + kod konumu
 * - Ayrıntı yalnızca dokunma dosyası yoksa (ilk kurulum) gösterilir
 */
function sm_fail(Throwable $e, bool $fatal = false): void
{
    $detail = $e->getMessage();
    $where = basename($e->getFile()) . ':' . $e->getLine();
    error_log('[DOCMIND] ' . $detail . ' @ ' . $where);

    static $inFail = false;
    if ($inFail) {
        if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }
        echo json_encode(['ok' => false, 'code' => 'server', 'error' => 'Sunucu hatası.']);
        return;
    }
    $inFail = true;
    // GÜVENLİK: ayrıntılar yalnızca SM_DEBUG=1 iken gösterilir.
    // Aksi halde saldırgana dosya yolu, sürüm veya yığın izi sızmaz.
    $devMode = getenv('SM_DEBUG') === '1';
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    $payload = [
        'ok' => false,
        'code' => 'server',
        'error' => 'Sunucu hatası. Lütfen kısa bir süre sonra tekrar deneyin.',
    ];
    if ($devMode) {
        $payload['error'] = 'Sunucu hatası: ' . $detail . ' (' . $where . ')';
        $payload['trace'] = array_slice(explode("\n", $e->getTraceAsString()), 0, 6);
        $payload['php'] = PHP_VERSION;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($fatal) {
        exit;
    }
}

set_exception_handler(static function (Throwable $e): void { sm_fail($e); });
set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    if (in_array($no, [E_WARNING, E_NOTICE, E_DEPRECATED, E_USER_WARNING, E_USER_NOTICE, E_USER_DEPRECATED], true)) {
        error_log('[DOCMIND][warn] ' . $str . ' @ ' . basename($file) . ':' . $line);
        return true;    // uyarılar akışı bozmasın
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if (is_array($err) && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $e = new ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line']);
        if (!headers_sent()) {
            sm_fail($e, true);
        } else {
            echo '\n{"ok":false,"code":"server","error":' . json_encode('Sunucu hatası: ' . $err['message']) . '}';
        }
    }
});

/* Üretimde (MySQL) diske hiçbir şey yazılmaz: klasör oluşturma adımı yok. */

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || ($secure_fwd = (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && SM_PUBLIC_ORIGIN !== ''));

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('DOCMIND_SID');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'secure' => $secure,
    'httponly' => true, 'samesite' => 'Strict',
]);
session_start();

/* GÜVENLİK: oturum sabitleme (session fixation) koruması.
   Girişten önce tarayıcıya verilen kimlik asla yükseltilmiş yetkiyle kullanılmaz. */
if (empty($_SESSION['created_at'])) {
    $_SESSION['created_at'] = time();
    session_regenerate_id(true);
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(), usb=(), payment=()');
header('X-Permitted-Cross-Domain-Policies: none');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
if ($secure) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/* ------------------------------------------------------------------ Kimlik durumu */

function sm_admin(): ?array
{
    return sm_one('SELECT * FROM admin WHERE id=1');
}

function sm_bound(): bool
{
    $a = sm_admin();
    return $a !== null && (int)$a['totp_confirmed'] === 1;
}

function sm_panel_open(): bool
{
    if (empty($_SESSION['panel_at'])) {
        return false;
    }
    if (time() - (int)($_SESSION['panel_last'] ?? 0) > SM_IDLE || time() - (int)$_SESSION['panel_at'] > SM_ABS) {
        unset($_SESSION['panel_at'], $_SESSION['panel_last']);
        return false;
    }
    $_SESSION['panel_last'] = time();
    return true;
}

function sm_authed(): bool
{
    return !empty($_SESSION['authed']) && sm_panel_open();
}

function sm_csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function sm_check_csrf(): void
{
    $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($t) || $t === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        sm_err('CSRF doğrulaması başarısız.', 419, 'csrf');
    }
}

function sm_require_auth(): void
{
    if (!sm_authed()) {
        sm_err('Yetkisiz. Lütfen yeniden giriş yapın.', 401, 'auth_required');
    }
    sm_check_csrf();
}

/**
 * Yalnızca oturum kontrolü (GET ile okunan durum bilgileri için).
 * Yazma işlemleri her zaman sm_require_auth() kullanır.
 */
function sm_require_login(): void
{
    if (!sm_authed()) {
        sm_err('Yetkisiz. Lütfen yeniden giriş yapın.', 401, 'auth_required');
    }
}

/* ------------------------------------------------------------------ İstek gövdesi */

$sm_action = (string)($_GET['action'] ?? '');
$sm_method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$smPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (in_array($sm_method, ['GET','HEAD'], true) && ($smPath === '/' || preg_match('~^/(app|urun)/~', (string)$smPath) || ($sm_action === '' && isset($_GET['u'])))) {
    session_write_close();
    sm_seo_page();
}
if (!in_array($sm_action, ['og','photo','icon','sitemap','robots'], true)) {
    header('X-Robots-Tag: noindex');
}
/* SEO: /robots.txt ve /sitemap.xml api.php'ye yönlendirilir (.htaccess).
   Burada yakalanıp doğrudan metin/XML olarak sunulur. */
if ($sm_method === 'GET' && $sm_action === '') {
    $smUri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (preg_match('#/robots\.txt$#', $smUri)) {
        sm_seo_robots();
    }
    if (preg_match('#/sitemap\.xml$#', $smUri)) {
        sm_seo_sitemap();
    }
}
if (in_array($sm_action,['rate','unrate','bexol-start','bexol-check'],true) && ($sm_method !== 'POST' || (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 128
    || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'application/json'))) {
    sm_err('Small JSON POST required', $sm_method !== 'POST' ? 405 : 400);
}
$sm_body = [];
if (in_array($sm_method, ['POST', 'PUT', 'PATCH'], true)) {
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains($ct, 'application/json')) {
        // GÜVENLİK: 1 MB'tan büyük JSON gövdesi reddedilir (bellek tükenmesi)
        $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($len > 1048576) {
            sm_err('İstek gövdesi çok büyük.', 413, 'too_large');
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 1048577);
        $decoded = json_decode($raw, true);
        $sm_body = is_array($decoded) ? $decoded : [];
    } else {
        $sm_body = $_POST;
    }
}

/* GÜVENLİK: durum değiştiren her işlem POST olmalı (CSRF + ön yükleme koruması). */
$sm_post_actions = ['setup','recover','db-test','db-save','bind-confirm','verify-2fa','verify-key',
                    'create','update','toggle','delete','chunk','chunk-abort','logout'];
if (in_array($sm_action, $sm_post_actions, true) && $sm_method !== 'POST') {
    sm_err('Bu işlem için POST gerekli.', 405, 'method');
}

/* ==================================================================
   EYLEMLER
   ================================================================== */

/* Toplamı ayrı saklamıyoruz. Birincil anahtar hem sorgu hem tek oy kuralı için kullanılır. */
function dm_scores(int $id): array
{
    $row = sm_one('SELECT COUNT(*) AS n, SUM(stars) AS total FROM dm_verified_votes WHERE app_id=?', [$id]);
    $n = (int)$row['n'];
    return ['count'=>$n, 'average'=>$n ? round((int)$row['total'] / $n, 2) : null];
}

function dm_vote_secret(): string
{
    $secret = sm_meta_get('vote_secret_v1');
    if ($secret === null) {
        $sql = sm_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT IGNORE INTO meta(k,v) VALUES (?,?)'
            : 'INSERT OR IGNORE INTO meta(k,v) VALUES (?,?)';
        sm_run($sql, ['vote_secret_v1', bin2hex(random_bytes(32))]);
        $secret = sm_meta_get('vote_secret_v1');
    }
    if (!is_string($secret) || strlen($secret) !== 64) sm_err('Rating unavailable', 503);
    return $secret;
}

const DM_WAIT = 60;
const DM_BURST = 10;
const DM_HOUR = 40;

// Bu oturumda sunucu tarafından gönderimi tamamlanan en son 16 dosya.
function dm_grant(int $id, string $uid): void
{
    $items = $_SESSION['dm_delivered'] ?? [];
    if (($items[$id][0] ?? '') === $uid) return;
    unset($items[$id]);
    $items[$id] = [$uid, microtime(true)];
    $_SESSION['dm_delivered'] = array_slice($items,-16,null,true);
}

function dm_wait_seconds(int $id, string $uid): ?int
{
    $grant = $_SESSION['dm_delivered'][$id] ?? null;
    if (!$grant || $uid === '' || $grant[0] !== $uid) return null;
    return max(0, (int)ceil($grant[1] + DM_WAIT - microtime(true)));
}

// En fazla 40 zaman damgası + duraklama sonu; kullanıcı veya puan bilgisi yok.
function dm_window(int $id): array
{
    $row = sm_one('SELECT v FROM meta WHERE k=?',['burst:'.$id]);
    if (!$row) return [0,[]];
    $values = unpack('N*',base64_decode($row['v'],true));
    $until = array_shift($values);
    return [$until, array_values(array_filter($values, static fn($ts)=>$ts > time()-3600))];
}

function dm_store_window(int $id, int $until, array $times, bool $mysql): void
{
    $sql = 'INSERT INTO meta(k,v) VALUES (?,?) ' . ($mysql
        ? 'ON DUPLICATE KEY UPDATE v=VALUES(v)' : 'ON CONFLICT(k) DO UPDATE SET v=excluded.v');
    sm_run($sql, ['burst:'.$id,base64_encode(pack('N*',$until,...$times))]);
}

// Uygulama satırı kilitliyken sayaç ve oy birlikte güncellenir.
function dm_accept(int $id, string $uid, string $voter, int $stars, bool $mysql, string $bind, string $receipt): array
{
    $db = sm_db();
    $db->beginTransaction();
    try {
        if (!$mysql) sm_run('UPDATE apps SET status=status WHERE id=?',[$id]);
        $app = sm_one('SELECT blob_uid FROM apps WHERE id=? AND status=1'.($mysql?' FOR UPDATE':''),[$id]);
        if (!$app || $app['blob_uid'] !== $uid) {
            $db->rollBack();
            sm_err('Download the current version',403,'download');
        }
        if (sm_one("SELECT 1 FROM dm_verified_votes WHERE app_id=? AND voter=$bind",[$id,$voter])) {
            $db->rollBack();
            return [false,0];
        }
        [$until,$times] = dm_window($id);
        $now = time();
        if ($until <= $now) {
            $until = 0;
            if (count($times) >= DM_HOUR) $until = $times[0]+3600;
            if (count(array_filter($times,static fn($t)=>$t>$now-60)) >= DM_BURST) {
                $until = max($until,$now+300);
            }
            if (!$until) {
                sm_run("INSERT INTO dm_verified_votes (app_id,voter,stars,receipt) VALUES (?,$bind,?,$bind)",[$id,$voter,$stars,$receipt]);
                $times[] = $now;
            }
            dm_store_window($id,$until,$times,$mysql);
        }
        $db->commit();
        return [$until === 0,max(0,$until-$now)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** DocMind Bexol: iş yükü tarayıcıda, durum yalnızca kilitli PHP oturumunda. */
function dm_bexol(string $action, int $id, string $uid, int $stars, array $body): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) sm_err('Session unavailable',503,'bexol');
    $now = time();
    $items = array_filter($_SESSION['bexol'] ?? [], static fn($item) => $item['end'] > $now);
    $_SESSION['bexol'] = $items;
    if ($action === 'bexol-start') {
        $recent = array_values(array_filter($_SESSION['bx_times'] ?? [],static fn($t)=>$t>$now-60));
        if (count($recent) >= 8) {
            $delay = max(1,$recent[0]+60-$now);
            header('Retry-After: '.$delay);
            sm_err('Too many checks',429,'bx_limit',['retry'=>$delay]);
        }
        $recent[] = $now;
        $_SESSION['bx_times'] = $recent;
        $seed = bin2hex(random_bytes(16));
        $answer = random_int(0,8191);
        unset($items[$id]);
        $items[$id] = ['end'=>$now+90,'uid'=>$uid,'stars'=>$stars,'answer'=>$answer,'seed'=>$seed];
        $_SESSION['bexol'] = array_slice($items,-4,null,true);
        sm_json(['ok'=>true,'seed'=>$seed,'target'=>hash('sha256',$seed.':'.$answer)]);
    }
    $item = $items[$id] ?? null;
    if (!$item || $item['uid'] !== $uid || $item['stars'] !== $stars) {
        sm_err('Check required',403,'bexol');
    }
    if ($action === 'bexol-check') {
        if (!isset($item['seed']) || ($body['seed'] ?? null) !== $item['seed']) sm_err('New check required',403,'bexol');
        unset($_SESSION['bexol'][$id]);
        if (($body['answer'] ?? null) !== $item['answer']) sm_err('Check failed',403,'bexol');
        $ticket = bin2hex(random_bytes(16));
        $_SESSION['bexol'][$id] = ['end'=>$now+120,'uid'=>$uid,'stars'=>$stars,'ticket'=>$ticket];
        sm_json(['ok'=>true,'ticket'=>$ticket,'ttl'=>120]);
    }
    if (!isset($item['ticket']) || !is_string($body['ticket'] ?? null) || !hash_equals($item['ticket'],$body['ticket'])) {
        sm_err('New check required',403,'bexol');
    }
    // Aynı doğrulama ikinci kez kullanılamaz. Mükerrer oyu DB anahtarı da engeller.
    unset($_SESSION['bexol'][$id]);
}

// Eski kurulumlar: yalnız puanlama çağrılarında şemayı kontrol et.
function dm_receipt_schema(): void
{
    $db = sm_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
    try {
        $db->query('SELECT receipt FROM dm_verified_votes LIMIT 0');
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1054) throw $e;
        try {
            $db->exec('ALTER TABLE dm_verified_votes ADD COLUMN receipt BINARY(8) NULL');
        } catch (PDOException $migration) {
            if ((int)($migration->errorInfo[1] ?? 0) !== 1060) throw $migration;
        }
    }
}

function dm_rating_api(string $action, array $body): void
{
    $withdraw = $action === 'unrate';
    $write = $action !== 'rating';
    if ($write) {
        sm_check_csrf();
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') sm_err('Forbidden',403);
        $id = $body['id'] ?? null;
        $stars = $body['stars'] ?? null;
        if (!is_int($id) || (!$withdraw && (!is_int($stars) || $stars < 1 || $stars > 5))) sm_err('Invalid rating',422,'invalid');
    } else {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') sm_err('GET required',405);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    }
    if (!$id || $id < 1 || $id > 4294967295) sm_err('Invalid app',422);
    $app = sm_one('SELECT blob_uid FROM apps WHERE id=? AND status=1',[$id]);
    if (!$app) sm_err('Not found',404,'not_found');
    $uid = (string)$app['blob_uid'];
    dm_receipt_schema();
    $wait = dm_wait_seconds($id,$uid);
    if ($write && !$withdraw) {
        if ($wait === null) sm_err('Download required',403,'download');
        $cooldown = max($wait,(int)ceil(($_SESSION['vote_last'] ?? 0)+5-microtime(true)));
        if ($cooldown > 0) {
            header('Retry-After: '.$cooldown);
            sm_err('Please wait',429,'slow',['retry'=>$cooldown]);
        }
        dm_bexol($action,$id,$uid,$stars,$body);
        $_SESSION['vote_last'] = microtime(true);
    }
    $secret = dm_vote_secret();
    $net = inet_pton(sm_ip());
    if ($net === false) sm_err('Network unavailable',503);
    if (strlen($net) === 16) {
        $net = substr($net,0,12) === str_repeat("\0",10)."\xff\xff" ? substr($net,12) : substr($net,0,8);
    }
    // Uygulamalar arasında eşleştirilemeyen 64 bitlik ağ kodu. Ham IP kaydedilmez.
    $key = substr(hash_hmac('sha256', 'net:'.$id.':'.$net, $secret),0,16);
    $mysql = sm_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $bind = $mysql ? 'UNHEX(?)' : 'CAST(? AS BLOB)';
    $voter = $mysql ? $key : hex2bin($key);
    // Eski kayıtlarda geri çekme anahtarı bulunmaz. Ağ eşleşmesi tek başına silme yetkisi değildir.
    $sign = static fn($text) => substr(hash_hmac('sha256','cookie:'.$text,$secret),0,32);
    [$list,$sig] = array_pad(explode('.',(string)($_COOKIE['dm_verified_votes'] ?? ''),2),2,'');
    $records = [];
    if ($list !== '' && hash_equals($sign($list),$sig)) {
        foreach (explode(',',$list) as $entry) {
            $parts = explode(':',$entry);
            $records[(int)$parts[0]] = $entry;
        }
    }
    $persist = static function(array $items) use ($sign): void {
        $text = implode(',',array_slice($items,-32));
        setcookie('dm_verified_votes',$text === '' ? '' : $text.'.'.$sign($text),[
            'expires'=>$text === '' ? 1 : time()+31536000,'path'=>'/',
            'secure'=>!empty($GLOBALS['secure']),'httponly'=>true,'samesite'=>'Strict']);
    };
    $binary = static fn(string $hex) => $mysql ? $hex : hex2bin($hex);
    // İmzalı çerez veya bu oturumda başarıyla verilmiş oyun makbuzu.
    $entry = $_SESSION['dm_receipts'][$id] ?? ($records[$id] ?? '');
    $receipt = explode(':',$entry);
    $legacy = $entry === (string)$id;
    $owner = false;
    $removed = false;
    $mine = null;
    $match = '';
    $args = [];
    if (count($receipt) === 3) {
        $match = "app_id=? AND voter=$bind AND receipt=$bind";
        $args = [$id,$binary($receipt[1]),$binary($receipt[2])];
    } elseif ($legacy) {
        // Eski, geçerli imzalı uygulama numarası + aynı ağ + tek eski kayıt.
        // Birden çok aday varsa ağ numarası tek başına sahiplik kanıtı olamaz.
        $old = sm_all('SELECT voter FROM dm_verified_votes WHERE app_id=? AND receipt IS NULL LIMIT 2',[$id]);
        if (count($old) === 1 && hash_equals($old[0]['voter'],hex2bin($key))) {
            $match = "app_id=? AND voter=$bind AND receipt IS NULL";
            $args = [$id,$voter];
        }
    }
    if ($withdraw) {
        if ($match === '') sm_err('Vote receipt required',403,'not_owner');
        $removed = sm_run("DELETE FROM dm_verified_votes WHERE $match",$args) === 1;
        if (!$removed) sm_err('Vote no longer available',409,'stale_vote');
        unset($records[$id],$_SESSION['dm_receipts'][$id],$_SESSION['bexol'][$id]);
        $persist($records);
    } elseif ($match !== '') {
        $owned = sm_one("SELECT stars FROM dm_verified_votes WHERE $match",$args);
        if ($owned !== null) {
            $owner = true;
            $mine = (int)$owned['stars'];
        }
    }
    $used = $owner || ($legacy && !$removed) || sm_one("SELECT 1 FROM dm_verified_votes WHERE app_id=? AND voter=$bind",[$id,$voter]) !== null;
    $saved = false;
    if ($action === 'rate' && !$used) {
        $nonce = bin2hex(random_bytes(8));
        [$saved,$pause] = dm_accept($id,$uid,$voter,$stars,$mysql,$bind,$binary($nonce));
        if ($pause) {
            header('Retry-After: '.$pause);
            sm_err('Voting temporarily paused',429,'burst',['retry'=>$pause]);
        }
        $used = true;
        if ($saved) {
            $owner = true;
            unset($records[$id]);
            $mine = $stars;
            $records[$id] = $id.':'.$key.':'.$nonce;
            $_SESSION['dm_receipts'][$id] = $records[$id];
            $_SESSION['dm_receipts'] = array_slice($_SESSION['dm_receipts'],-32,null,true);
            $persist($records);
        }
    }
    $pause = !$used && $wait === 0 ? max(0,dm_window($id)[0]-time()) : 0;
    sm_json(['ok'=>true,'rating'=>dm_scores($id),'used'=>$used,'saved'=>$saved,'canWithdraw'=>$owner,'removed'=>$removed,'myStars'=>$mine,
        'wait'=>$wait,'pause'=>$pause,'csrf'=>sm_csrf()]);
}

switch ($sm_action) {
    case 'rating':
    case 'unrate':
    case 'bexol-start':
    case 'bexol-check':
    case 'rate':
        dm_rating_api($sm_action, $sm_body);
        exit;

    /* ------------------------------------------------ Kurulum (tek seferlik) */
    case 'setup':
        // GÜVENLİK: kurulum yalnızca hiç yönetici yokken ve sınırlı denemeyle çalışır.
        if (sm_locked('setup')) {
            sm_err('Çok fazla deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => SM_FAIL_WIN]);
        }
        sm_attempt('setup', false);
        if (sm_admin() !== null) {
            sm_err('Sistem zaten kurulu.', 409, 'installed');
        }
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        $u = trim((string)($sm_body['username'] ?? ''));
        $k = (string)($sm_body['key'] ?? '');
        $k2 = (string)($sm_body['key2'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9._\-]{3,32}$/', $u)) {
            sm_err('Kullanıcı adı 3–32 karakter olmalı.', 422, 'validation');
        }
        if (mb_strlen($k) < 32) {
            sm_err('Ana şifre en az 32 karakter olmalı.', 422, 'validation');
        }
        // GÜVENLİK: yaygın/zayıf şifreleri erken reddet
        if (preg_match('/^(.)\1{31,}$/u', $k) || in_array(strtolower($k), [
                'passwordpasswordpasswordpassword', '12345678901234567890123456789012',
            ], true)) {
            sm_err('Bu ana şifre çok zayıf; farklı karakterler kullanın.', 422, 'weak_key');
        }
        if ($k !== $k2) {
            sm_err('Şifreler eşleşmiyor.', 422, 'validation');
        }
        $now = sm_now();
        sm_run('INSERT INTO admin (id,username,password_hash,totp_enc,totp_confirmed,created_at,updated_at)
                VALUES (1,?,?,?,0,?,?)',
            [$u, password_hash($k, SM_PW_ALGO, SM_PW_OPTS), sm_encrypt(sm_totp_secret()), $now, $now]);
        sm_log('install', 'Yönetici hesabı oluşturuldu');
        sm_json(['ok' => true, 'message' => 'Kurulum tamamlandı.']);

    /* ------------------------------------------------ Durum */
    case 'status':
        $admin = sm_admin();
        $authed = sm_authed();
        $pending = $_SESSION['pending'] ?? null;
        $step = $admin === null ? 'setup'
            : (!sm_bound() ? 'bind'
            : ($authed ? 'open' : ($pending === 'key' ? 'key' : 'totp')));
        sm_json([
            'ok' => true,
            'installed' => $admin !== null,
            'bound' => sm_bound(),
            'authed' => $authed,
            'step' => $step,
            'csrf' => sm_csrf(),
            'account' => sm_authed() ? ($admin['username'] ?? null) : null,
            'site' => SM_APP_NAME,
            'serverTime' => time(),
            'storage' => sm_storage_mode(),
            'limits' => sm_server_limits(),
        ]);

    /* ------------------------------------------------ Veritabanı bağlantısı */
    /* Bu üç uç DB'ye bağlanmadan çalışır; böylece bağlantı bozukken de kullanılabilir. */
    case 'db-status':
        /* ÇALIŞMA SIRASI: bu uç, veritabanına HİÇ dokunmadan çalışmalıdır.
           Aksi halde bağlantı kurulamadığında kurulum ekranı bile açılamaz ve
           site kilitlenir (kurtarma imkânsız olur). Kaba kuvvet koruması burada
           anlamsızdır: dönen bilgi yalnızca "bağlantı kuruldu mu" ve gizli
           olmayan ana bilgisayar / veritabanı / kullanıcı adıdır. Şifre asla
           dönmez. */
        $cfg = sm_db_settings();
        $try = sm_mysql_try($cfg);
        sm_json([
            'ok' => true,
            'connected' => $try['ok'],
            'dbCode' => $try['code'],
            'error' => $try['ok'] ? null
                : (($try['human'] ?? '') . (getenv('SM_DEBUG') === '1' ? ' (' . ($try['error'] ?? '') . ')' : '')),
            /* Ana bilgisayar / veritabanı / kullanıcı adı gizli değildir;
               kurulum ekranı bunları kendisi doldurur. Şifre asla dönmez. */
            /* KURULUM KOLAYLIĞI: ana bilgisayar / veritabanı / kullanıcı adı
               gizli bilgi değildir ve kurulum ekranının kendini doldurması
               gerekir. Şifre HİÇBİR koşulda döndürülmez; yalnızca "dolu mu"
               bilgisi verilir. */
            'settings' => [
                'host' => $cfg['host'],
                'port' => $cfg['port'],
                'name' => $cfg['name'],
                'user' => $cfg['user'],
                'passSet' => $cfg['pass'] !== '',
            ],
            'warnings' => sm_db_warnings($cfg),
            'csrf' => sm_csrf(),
            'php' => PHP_VERSION,
            'database' => $cfg['name'],
            'parts' => (function () { try { return (int)(sm_one('SELECT COUNT(*) c FROM blob_parts')['c'] ?? 0); } catch (Throwable $e) { return 0; } })(),
            'pdoMysql' => extension_loaded('pdo_mysql'),
            /* MySQL kurulamazsa site dosya deposuyla çalışır; arayüz bunu
               "çalışıyor, yedek depolama" olarak gösterir. */
            'storage' => $try['ok'] ? 'mysql'
                : (SM_DB_FALLBACK_SQLITE && extension_loaded('pdo_sqlite') ? 'file' : 'none'),
        ]);

    case 'db-test':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        /* GÜVENLİK (SSRF): bu uç, sunucunun iç ağa bağlantı denemesi yapmasına
           izin veren bir vektördü — kimlik doğrulaması yoktu. Artık yalnızca
           girişli yönetici kullanabilir, dakikada 10 denemeyle sınırlıdır ve
           yalnızca genel (public) IP'ye çözülen ana bilgisayar adları kabul edilir. */
        $smDbUp = true;
        try { sm_admin(); } catch (Throwable $e) { $smDbUp = false; }
        if ($smDbUp) {
            sm_require_auth();          // normalde yalnızca girişli yönetici
        }
        if (sm_fail_count('dbtest', 60) >= 10) {
            sm_err('Çok fazla bağlantı denemesi. Bir dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => 60]);
        }
        sm_attempt('dbtest', false);
        $c = [
            'host' => sm_db_clean((string)($sm_body['host'] ?? '')),
            'port' => sm_db_clean((string)($sm_body['port'] ?? '3306')),
            'name' => sm_db_clean((string)($sm_body['name'] ?? '')),
            'user' => sm_db_clean((string)($sm_body['user'] ?? '')),
            'pass' => (string)($sm_body['pass'] ?? ''),
        ];
        if (($ssrfErr = sm_ssrf_guard($c['host'])) !== null) {
            sm_log('dbtest_blocked', 'SSRF engellendi: ' . substr($c['host'], 0, 100));
            sm_err($ssrfErr, 422, 'host_blocked');
        }
        $try = sm_mysql_try($c);
        sm_json([
            'ok' => true,
            'connected' => $try['ok'],
            'dbCode' => $try['code'],
            'error' => $try['ok'] ? null
                : (($try['human'] ?? '') . (getenv('SM_DEBUG') === '1' ? ' — ' . ($try['error'] ?? '') : '')),
            'warnings' => sm_db_warnings($c),
        ]);

    case 'db-save':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        /* GÜVENLİK: yalnızca kurulum (yönetici yok) veya girişli yönetici.
           Veritabanı erişilemezse giriş mümkün olmadığından kurtarma moduna izin
           verilir; SSRF koruması ve hız sınırı bu uçta da geçerlidir. */
        $smDbUp = true;
        $smHasAdmin = null;
        try { $smHasAdmin = sm_admin() !== null; } catch (Throwable $e) { $smDbUp = false; }
        if ($smDbUp && $smHasAdmin) {
            sm_require_auth();
        }
        if ($smDbUp && $smHasAdmin === null) {
            sm_require_auth();
        }
        if (!$smDbUp) {
            if (sm_fail_count('dbsave', 300) >= 5) {
                sm_err('Çok fazla deneme. 5 dakika sonra tekrar deneyin.', 429, 'locked',
                    ['retryAfter' => 300]);
            }
            sm_attempt('dbsave', false);
        }
        $c = [
            'host' => sm_db_clean((string)($sm_body['host'] ?? '')),
            'port' => sm_db_clean((string)($sm_body['port'] ?? '3306')),
            'name' => sm_db_clean((string)($sm_body['name'] ?? '')),
            'user' => sm_db_clean((string)($sm_body['user'] ?? '')),
            'pass' => (string)($sm_body['pass'] ?? ''),
        ];
        if (($ssrfErr = sm_ssrf_guard($c['host'])) !== null) {
            sm_err($ssrfErr, 422, 'host_blocked');
        }
        // Önce dene: çalışmayan ayar kaydedilmez
        $try = sm_mysql_try($c);
        if ($try['ok'] !== true) {
            sm_json([
                'ok' => false,
                'code' => 'db_test_failed',
                'dbCode' => $try['code'],
                'error' => ($try['human'] ?? 'Bağlantı kurulamadı.') . ' — ' . ($try['error'] ?? ''),
            ], 422);
        }
        if (!sm_db_save_settings($c)) {
            sm_err('Bağlantı ayarları kalıcı olarak kaydedilemedi (sunucu izinleri). '
                . 'Ayarları SM_DB_* ortam değişkenleriyle tanımlayın.', 500, 'write_failed');
        }
        sm_boot_schema($try['pdo']);
        sm_log('db_settings', 'Bağlantı ayarları güncellendi (' . $c['host'] . ' / ' . $c['name'] . ')');
        sm_json(['ok' => true, 'connected' => true, 'message' => 'Bağlantı kuruldu ve kaydedildi.']);

    /* ------------------------------------------------ Panel kapısı */
    case 'open':
        if (!sm_bound()) {
            sm_err('2FA bağlaması tamamlanmamış.', 409, 'unbound');
        }
        if (empty($_SESSION['panel_at'])) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['panel_at'] = time();
            $_SESSION['panel_last'] = time();
        }
        sm_json(['ok' => true, 'step' => sm_authed() ? 'open' : 'totp', 'csrf' => sm_csrf()]);

    /* ------------------------------------------------ 2FA bağlama: QR */
    case 'bind-init':
        // GÜVENLİK: kurulum ekranı kimlik doğrulamasızdır; IP başına sınırla.
        if (sm_locked('bindinit')) {
            sm_log('bindinit_locked', 'Hız limiti');
            sm_err('Çok fazla deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => SM_FAIL_WIN]);
        }
        sm_attempt('bindinit', false);
        if (sm_bound()) {
            sm_err('2FA zaten bağlı.', 409, 'already_bound');
        }
        if (sm_locked('bind')) {
            sm_err('Çok fazla deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked');
        }
        $secret = sm_totp_secret();
        $_SESSION['bind_secret'] = $secret;
        $_SESSION['bind_at'] = time();
        // RFC 6238 / Key Uri Format: label = issuer:account (iki nokta ayırıcıdır, kodlanmaz)
        $label = rawurlencode(SM_APP_NAME) . ':' . rawurlencode('admin');
        $uri = 'otpauth://totp/' . $label
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode(SM_APP_NAME)
            . '&algorithm=SHA1&digits=6&period=30';
        $grouped = trim(chunk_split($secret, 4, ' '));
        sm_json([
            'ok' => true, 'secret' => $secret, 'grouped' => $grouped, 'uri' => $uri,
            'period' => 30, 'serverTime' => time(),
            'qr' => SmQr::svg($uri, 6, 4), 'csrf' => sm_csrf(),
        ]);

    case 'bind-confirm':
        if (sm_bound()) {
            sm_err('2FA zaten bağlı.', 409, 'already_bound');
        }
        if (sm_locked('bind')) {
            sm_err('Çok fazla deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked');
        }
        $secret = $_SESSION['bind_secret'] ?? '';
        if (!is_string($secret) || $secret === '' || time() - (int)($_SESSION['bind_at'] ?? 0) > 1800) {
            sm_err('Kurulum oturumu süresi doldu. QR kodunu yenileyin.', 410, 'expired');
        }
        if (!sm_totp_verify($secret, (string)($sm_body['code'] ?? ''))) {
            sm_attempt('bind', false);
            sm_log('bind_fail', 'Hatalı kod');
            sm_err('Kod doğrulanamadı.', 401, 'bad_code');
        }
        // Tek kullanımlık yedek kurtarma kodları (10 adet). Yalnızca HMAC özeti saklanır.
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        }
        $hashes = array_map(static fn(string $c): string =>
            hash_hmac('sha256', preg_replace('/[^A-Z0-9]/', '', $c), sm_app_key()), $codes);

        sm_run('UPDATE admin SET totp_enc=?, totp_confirmed=1, last_totp_step=0, backup_codes=?, bound_at=?, updated_at=? WHERE id=1',
            [sm_encrypt($secret), json_encode($hashes), sm_now(), sm_now()]);
        unset($_SESSION['bind_secret'], $_SESSION['bind_at']);
        sm_attempt('bind', true);
        sm_log('2fa_bound', 'İlk cihaz bağlandı, 10 yedek kod üretildi');
        sm_json(['ok' => true, 'step' => 'totp', 'csrf' => sm_csrf(), 'backupCodes' => $codes]);

    /* ------------------------------------------------ Giriş: 2FA */
    case 'verify-2fa':
        $admin = sm_admin();
        if ($admin === null || (int)$admin['totp_confirmed'] !== 1) {
            sm_err('2FA kurulumu bulunamadı.', 409, 'unbound');
        }
        if (sm_locked('totp')) {
            sm_log('login_locked', 'Hız limiti');
            sm_err('Çok fazla hatalı deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => SM_FAIL_WIN]);
        }
        try {
            $secret = sm_decrypt((string)$admin['totp_enc']);
        } catch (Throwable $e) {
            /* GÜVENLİK: Burada 2FA'yı otomatik sıfırlamak, ana şifreyi bilen
               herkese ikinci faktörü kaldırma imkânı veriyordu (2FA bypass).
               Bunun yerine istek reddedilir; kurtarma yönetici tarafından
               sunucuda yapılır: meta tablosundaki app_key'i geri yükleyin veya
               SM_APP_SECRET tanımlayın. */
            sm_log('totp_keyfail', 'Şifreleme anahtarı okunamadı — istek reddedildi');
            sm_err('2FA anahtarı çözümlenemiyor. Sunucu yöneticisi SM_APP_SECRET '
                . 'tanımlamalı veya yedek anahtarı geri yüklemeli.', 409, 'key_error');
        }
        $raw = trim((string)($sm_body['code'] ?? ''));
        // Biçime göre ayır: yalnızca 6 rakam → TOTP; harf/tire içeren 8 karakter → yedek kod
        $digits = preg_replace('/\s+/', '', $raw) ?? '';
        $isTotp = (bool)preg_match('/^[0-9]{6}$/', $digits);
        $compact = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $raw) ?? '');
        $isBackup = !$isTotp && (bool)preg_match('/^[0-9A-F]{8}$/', $compact);
        $ok = false;
        $usedBackup = false;

        if ($isTotp) {
            // TOTP: ±1 adım tolerans + aynı kodun ikinci kez kullanılmasını engelle
            $now = time();
            $lastStep = (int)($admin['last_totp_step'] ?? 0);
            for ($i = -1; $i <= 1; $i++) {
                if (hash_equals(sm_totp_code($secret, $now + $i * 30), $digits)) {
                    $step = intdiv($now + $i * 30, 30);
                    if ($step <= $lastStep) {
                        sm_attempt('totp', false);
                        sm_log('totp_replay', 'Daha önce kullanılmış kod reddedildi');
                        sm_json(['ok' => false, 'code' => 'replay',
                                 'error' => 'Bu kod daha önce kullanıldı. Yeni kodu bekleyin.'], 401);
                    }
                    sm_run('UPDATE admin SET last_totp_step=? WHERE id=1', [$step]);
                    $ok = true;
                    break;
                }
            }
        } elseif ($isBackup) {
            // Yedek kurtarma kodu (XXXX-XXXX), tek kullanımlık
            $hashes = json_decode((string)($admin['backup_codes'] ?? '[]'), true);
            if (is_array($hashes) && $compact !== '') {
                $needle = hash_hmac('sha256', $compact, sm_app_key());
                foreach ($hashes as $idx => $h) {
                    /* GÜVENLİK: hash_equals zaten sabit zamanlıdır; ek olarak
                       döngü tüm kodları gezer (zamanlama sızıntısı olmasın). */
                    if (hash_equals((string)$h, $needle)) {
                        unset($hashes[$idx]);
                        sm_run('UPDATE admin SET backup_codes=? WHERE id=1', [json_encode(array_values($hashes))]);
                        sm_log('backup_code_used', 'Kalan yedek kod: ' . count($hashes));
                        $usedBackup = true;
                        $ok = true;
                        break;
                    }
                }
            }
        }

        if (!$ok) {
            sm_attempt('totp', false);
            sm_log('totp_fail', 'Hatalı 2FA kodu');
            sm_json(['ok' => false, 'code' => 'bad_code', 'error' => 'Kod hatalı veya süresi geçmiş.',
                     'remaining' => max(0, SM_MAX_FAIL - sm_fail_count('totp', SM_FAIL_WIN))], 401);
        }
        sm_attempt('totp', true);
        if ($usedBackup) {
            sm_run('UPDATE admin SET last_totp_step=0 WHERE id=1');
        }
        $_SESSION['pending'] = 'key';
        $_SESSION['pending_at'] = time();
        sm_log('2fa_ok', 'İlk faktör doğrulandı');
        sm_json(['ok' => true, 'step' => 'key', 'csrf' => sm_csrf()]);

    /* ------------------------------------------------ Giriş: ana şifre */
    /* ------------------------------------------- Ana şifre kurtarma
     * Ana şifre unutulduğunda: kurtarma anahtarı + yeni ana şifre.
     * Yalnızca oturum yokken çalışır (çalınmış bir oturumla kullanılamaz). */
    case 'recover':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        if (sm_admin() === null) {
            sm_err('Sistem henüz kurulmamış.', 409, 'not_installed');
        }
        if (sm_authed()) {
            sm_err('Zaten giriş yapılmış. Önce çıkış yapın.', 409, 'already_open');
        }
        if (sm_locked('recover')) {
            sm_err('Çok fazla deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => SM_FAIL_WIN]);
        }
        $rk = trim((string)($sm_body['recovery'] ?? ''));
        $nk = (string)($sm_body['key'] ?? '');
        $nk2 = (string)($sm_body['key2'] ?? '');
        if (SM_DB_PASS === '' || !hash_equals(sm_recovery_key(), strtolower($rk))) {
            sm_attempt('recover', false);
            sm_log('recover_fail', 'Hatalı kurtarma anahtarı');
            sm_err('Kurtarma anahtarı hatalı.', 401, 'bad_recovery_key');
        }
        if (mb_strlen($nk) < 32) {
            sm_err('Yeni ana şifre en az 32 karakter olmalı.', 422, 'validation');
        }
        if ($nk !== $nk2) {
            sm_err('Şifreler eşleşmiyor.', 422, 'validation');
        }
        if (preg_match('/^(.)\1{31,}$/u', $nk) || in_array(strtolower($nk), [
                'passwordpasswordpasswordpassword', '12345678901234567890123456789012',
            ], true)) {
            sm_err('Bu ana şifre çok zayıf; farklı karakterler kullanın.', 422, 'weak_key');
        }
        sm_attempt('recover', true);
        sm_run('UPDATE admin SET password_hash=?, updated_at=? WHERE id=1',
            [password_hash($nk, SM_PW_ALGO, SM_PW_OPTS), sm_now()]);
        /* Kurtarma sonrası tüm oturumları düşür: yeni 2FA + yeni şifre ile giriş. */
        sm_run('UPDATE admin SET totp_confirmed=0, totp_enc=?, last_totp_step=0, backup_codes=? WHERE id=1',
            [sm_encrypt(sm_totp_secret()), json_encode([])]);
        $_SESSION = [];
        sm_log('recover', 'Ana şifre kurtarma anahtarıyla sıfırlandı');
        sm_json(['ok' => true, 'message' => 'Ana şifre güncellendi. Yeni iki adımlı doğrulama kurulacak.']);

    case 'verify-key':
        if (($_SESSION['pending'] ?? '') !== 'key') {
            sm_err('Önce iki adımlı doğrulamayı tamamlayın.', 409, 'need_2fa');
        }
        if (time() - (int)($_SESSION['pending_at'] ?? 0) > 300) {
            unset($_SESSION['pending']);
            sm_err('Doğrulama süresi doldu.', 410, 'expired');
        }
        if (sm_locked('key')) {
            sm_log('key_locked', 'Hız limiti');
            sm_err('Çok fazla hatalı deneme. 15 dakika sonra tekrar deneyin.', 429, 'locked',
                ['retryAfter' => SM_FAIL_WIN]);
        }
        $admin = sm_admin();
        $key = (string)($sm_body['key'] ?? '');
        if ($admin === null || $key === '' || !password_verify($key, (string)$admin['password_hash'])) {
            sm_attempt('key', false);
            sm_log('key_fail', 'Hatalı ana şifre');
            sm_json(['ok' => false, 'code' => 'bad_key', 'error' => 'Ana şifre hatalı.',
                     'remaining' => max(0, SM_MAX_FAIL - sm_fail_count('key', SM_FAIL_WIN))], 401);
        }
        if (password_needs_rehash((string)$admin['password_hash'], SM_PW_ALGO, SM_PW_OPTS)) {
            sm_run('UPDATE admin SET password_hash=?, updated_at=? WHERE id=1',
                [password_hash($key, SM_PW_ALGO, SM_PW_OPTS), sm_now()]);
        }
        sm_attempt('key', true);
        unset($_SESSION['pending'], $_SESSION['pending_at']);
        session_regenerate_id(true);
        $_SESSION['authed'] = true;
        $_SESSION['panel_at'] = time();
        $_SESSION['panel_last'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        sm_log('admin_login', 'Panel oturumu açıldı');
        sm_json(['ok' => true, 'step' => 'open', 'csrf' => sm_csrf()]);

    case 'logout':
        if (!empty($_SESSION['authed'])) {
            sm_log('admin_logout', 'Oturum kapatıldı');
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
        session_start();
        sm_json(['ok' => true, 'step' => 'totp', 'csrf' => sm_csrf()]);

    /* ------------------------------------------------ Herkese açık liste */
    case 'public':
        // Bakım: 50 istekte bir yetim yüklemeleri sessizce temizle
        if (random_int(1, 50) === 1) {
            try { sm_blob_gc(20); } catch (Throwable $e) { /* yoksay */ }
        }
        $q = trim((string)($_GET['q'] ?? ''));
        $cat = trim((string)($_GET['category'] ?? ''));
        $sql = 'SELECT * FROM apps WHERE status=1';
        $p = [];
        if ($q !== '') {
            $sql .= ' AND (title LIKE ? OR description LIKE ? OR developer LIKE ? OR category LIKE ?)';
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
            array_push($p, $like, $like, $like, $like);
        }
        if ($cat !== '') {
            $sql .= ' AND category=?';
            $p[] = $cat;
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 300';
        $rows = sm_all($sql, $p);
        $cats = array_column(sm_all('SELECT DISTINCT category FROM apps WHERE status=1 ORDER BY category'), 'category');
        sm_json([
            'ok' => true,
            'apps' => array_map('sm_public_app', $rows),
            'categories' => array_values(array_filter($cats)),
            'stats' => [
                'apps' => (int)(sm_one('SELECT COUNT(*) c FROM apps WHERE status=1')['c'] ?? 0),
                'downloads' => (int)(sm_one('SELECT COALESCE(SUM(downloads),0) c FROM apps WHERE status=1')['c'] ?? 0),
            ],
        ]);

    /* ------------------------------------------------ Site ayarları (herkese açık)
     * SSS / gizlilik / koşullar / iletişim + alt bilgi bağlantıları.
     * Yalnızca yönetici yazar; herkes okur. */
    case 'site':
        $cfg = sm_site_get();
        /* custom=false → yönetici henüz kendi metnini yazmadı; arayüz
           varsayılan metinleri seçili dile göre gösterir. */
        $custom = trim((string)(sm_meta_get('site_json') ?? '')) !== '';
        sm_json(['ok' => true, 'site' => $cfg, 'custom' => $custom]);

    case 'site-save':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        sm_require_auth();
        $in = $sm_body['site'] ?? $sm_body;
        if (is_string($in)) {
            /* Form gönderimi metin olarak gelebilir; JSON ise çöz. */
            $dec = json_decode($in, true);
            $in = is_array($dec) ? $dec : [];
        }
        $in = is_array($in) ? $in : [];
        $clean = [
            'faq' => sm_site_faq($in['faq'] ?? []),
            'privacy' => mb_substr(trim((string)($in['privacy'] ?? '')), 0, 20000),
            'terms' => mb_substr(trim((string)($in['terms'] ?? '')), 0, 20000),
            'contact' => mb_substr(trim((string)($in['contact'] ?? '')), 0, 4000),
            'footerLinks' => sm_links_in($in['footerLinks'] ?? []),
            /* SEO: panelden yazılan başlık/açıklama/anahtar kelimeler.
               Boş bırakılırsa sunucu varsayılanları kullanılır. */
            'seoTitle' => mb_substr(trim((string)($in['seoTitle'] ?? '')), 0, 120),
            'seoDesc' => mb_substr(trim((string)($in['seoDesc'] ?? '')), 0, 300),
            'seoKeywords' => mb_substr(trim((string)($in['seoKeywords'] ?? '')), 0, 300),
        ];
        sm_meta_set('site_json', (string)json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        sm_log('site_save', 'Site metinleri güncellendi');
        sm_json(['ok' => true, 'site' => $clean]);

    case 'support': {
        /* İletişim formu: MySQL yoksa (DB çökmüş olsa bile) çalışsın diye
           ayrı SQLite dosyasına yazar. E-posta göndermez; panelden okunur. */
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        if (sm_locked('support')) {
            sm_err('Çok fazla mesaj. 15 dakika sonra tekrar deneyin.', 429, 'locked', ['retryAfter' => SM_FAIL_WIN]);
        }
        sm_attempt('support', true);
        $name = trim((string)($sm_body['name'] ?? ''));
        $mail = trim((string)($sm_body['email'] ?? ''));
        $subj = trim((string)($sm_body['subject'] ?? ''));
        $msg = trim((string)($sm_body['message'] ?? ''));
        $hp = trim((string)($sm_body['website'] ?? ''));   // bot tuzağı (gizli alan)
        if ($hp !== '') {
            sm_json(['ok' => true, 'message' => 'Mesajınız alındı.']);
        }
        $e = [];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $e['name'] = 'Ad 2–80 karakter olmalı.';
        }
        if ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
            $e['email'] = 'E-posta adresi geçersiz.';
        }
        if (mb_strlen($msg) < 10 || mb_strlen($msg) > 4000) {
            $e['message'] = 'Mesaj 10–4000 karakter olmalı.';
        }
        if ($e) {
            sm_json(['ok' => false, 'code' => 'validation', 'errors' => $e, 'error' => reset($e)], 422);
        }
        sm_support_put([
            'name' => mb_substr($name, 0, 80),
            'email' => mb_substr($mail, 0, 120),
            'subject' => mb_substr($subj, 0, 120),
            'message' => mb_substr($msg, 0, 4000),
            'ip' => sm_ip(),
            'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'created_at' => sm_now(),
        ]);
        sm_log('support_msg', 'Yeni destek mesajı: ' . mb_substr($name, 0, 40));
        sm_json(['ok' => true, 'message' => 'Mesajınız alındı. En kısa sürede yanıtlarız.']);
    }

    case 'support-list':
        sm_require_login();
        sm_json(['ok' => true, 'messages' => sm_support_all(200), 'unread' => sm_support_unread()]);

    case 'support-read':
        sm_require_auth();
        $sid = (int)($sm_body['id'] ?? $_GET['id'] ?? 0);
        if ($sid <= 0) { sm_err('Kayıt bulunamadı.', 404, 'not_found'); }
        sm_support_mark($sid);
        sm_json(['ok' => true]);

    case 'support-delete':
        sm_require_auth();
        $sid = (int)($sm_body['id'] ?? $_GET['id'] ?? 0);
        if ($sid <= 0) { sm_err('Kayıt bulunamadı.', 404, 'not_found'); }
        sm_support_del($sid);
        sm_json(['ok' => true]);

    case 'show':
        $row = sm_one('SELECT * FROM apps WHERE id=? AND status=1', [(int)($_GET['id'] ?? 0)]);
        if ($row === null) {
            sm_err('Bulunamadı.', 404, 'not_found');
        }
        sm_json(['ok' => true, 'app' => sm_public_app($row)]);

    /* ------------------------------------------------ Panel: liste */
    case 'admin-list':
        if (!sm_authed()) {
            sm_err('Yetkisiz.', 401, 'auth_required');
        }
        $rows = sm_all('SELECT * FROM apps ORDER BY created_at DESC, id DESC');
        sm_json([
            'ok' => true,
            'apps' => array_map('sm_public_app', $rows),
            'totals' => [
                'count' => count($rows),
                'downloads' => (int)(sm_one('SELECT COALESCE(SUM(downloads),0) c FROM apps')['c'] ?? 0),
                'bytes' => (int)(sm_one('SELECT COALESCE(SUM(file_size),0) c FROM apps')['c'] ?? 0),
            ],
        ]);

    /* ------------------------------------------------ Panel: oluştur */
    case 'create':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        sm_require_auth();

        $title = trim((string)($sm_body['title'] ?? ''));
        $desc = trim((string)($sm_body['description'] ?? ''));
        $ver = trim((string)($sm_body['version'] ?? ''));
        $cat = trim((string)($sm_body['category'] ?? 'Other')) ?: 'Other';
        $dev = trim((string)($sm_body['developer'] ?? 'DocMind')) ?: 'DocMind';
        $uid = trim((string)($sm_body['uid'] ?? ''));
        $fname = trim((string)($sm_body['fileName'] ?? ''));
        $kind = strtolower(trim((string)($sm_body['kind'] ?? 'file')));
        if ($kind !== 'link') { $kind = 'file'; }
        $linkUrl = trim((string)($sm_body['linkUrl'] ?? ''));
        $plats = sm_platforms_in($sm_body['platforms'] ?? '');
        $links = sm_links_in($sm_body['links'] ?? '');
        /* YENİ: form ile birlikte gelen fotoğraflar (photo[] alanı) */
        $photoFiles = sm_upload_list('photo');

        $err = [];
        if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
            $err['title'] = 'Başlık 2–120 karakter olmalı.';
        }
        if (mb_strlen($desc) > 4000) {
            $err['description'] = 'Açıklama en fazla 4000 karakter.';
        }
        if (!preg_match('/^[0-9A-Za-z._\-+ ]{1,32}$/', $ver)) {
            $err['version'] = 'Sürüm 1–32 karakter (örn. 1.0.0).';
        }
        if (mb_strlen($cat) > 48 || mb_strlen($dev) > 80) {
            $err['category'] = 'Kategori/geliştirici çok uzun.';
        }
        if ($kind === 'file' && !preg_match('/^[a-f0-9]{32}$/', $uid)) {
            $err['file'] = 'Dosya yüklenmedi.';
        }
        if ($kind === 'link' && !sm_valid_link($linkUrl)) {
            $err['link'] = 'Geçerli bir web sitesi adresi girin (http:// veya https://).';
        }
        if (count($photoFiles) > SM_MAX_PHOTOS) {
            $err['photos'] = 'En fazla ' . SM_MAX_PHOTOS . ' fotoğraf ekleyebilirsiniz.';
        }
        if ($err) {
            sm_json(['ok' => false, 'code' => 'validation', 'errors' => $err, 'error' => reset($err)], 422);
        }

        $orig = '';
        $stored = '';
        $mime = 'text/html';
        $blobUid = null;
        $size = 0;
        $sha = '';
        if ($kind === 'file') {
            // GÜVENLİK: yüklenen blob bu yönetici oturumuna ait olmalı; başka bir
            // oturumun yükleme kimliği kullanılamaz (IDOR koruması).
            if (!sm_blob_owned($uid)) {
                sm_err('Yükleme bu oturuma ait değil; dosyayı yeniden yükleyin.', 409, 'not_owned');
            }
            try {
                $asm = sm_assemble($uid);
            } catch (Throwable $e) {
                sm_err($e->getMessage(), 422, 'upload_incomplete');
            }
            $orig = sm_safe_name($fname !== '' ? $fname : 'file');
            $stored = $asm['uid'];
            $blobUid = $asm['uid'];
            $mime = sm_blob_mime($asm['uid']);
            $size = (int)$asm['size'];
            $sha = (string)$asm['sha256'];
        } else {
            $orig = mb_substr($linkUrl, 0, 255);
        }

        /* Logo zorunlu: logosu olmayan yeni uygulama yayınlanamaz.
           HATA DÜZELTMESİ: burada yüklenen blob silinmemeli — kullanıcı logo
           ekleyip tekrar denediğinde tüm dosyayı yeniden yüklemek zorunda
           kalıyordu. Blob olduğu gibi bırakılır; sahipsiz kalırsa
           sm_blob_gc() 24 saat sonra temizler. */
        if (empty($_FILES['icon']['tmp_name']) || !is_uploaded_file($_FILES['icon']['tmp_name'])) {
            sm_err('Yayınlamak için bir logo yüklemelisiniz (PNG, JPG, GIF veya WEBP).', 422, 'icon_required');
        }

        $icon = null;
        if (!empty($_FILES['icon']['tmp_name']) && is_uploaded_file($_FILES['icon']['tmp_name'])) {
            if (SM_MAX_ICON > 0 && (int)$_FILES['icon']['size'] > SM_MAX_ICON) {
                sm_err('Simge çok büyük (en fazla ' . round(SM_MAX_ICON / 1048576, 1) . ' MB).', 422, 'icon_size');
            }
            $ib = sm_icon_blob($_FILES['icon']['tmp_name']);
            if ($ib === null) {
                sm_err('Simge geçersiz (JPG/PNG/GIF/WEBP).', 422, 'icon_invalid');
            }
            $icon = sm_blob_put($ib['mime'], $ib['data']);
        }

        /* YENİ ÖZELLİK: fotoğraflar. Dosya yükleme zaten başarılı olduktan
           sonra tek bir fotoğraf yüzünden tüm paylaşım iptal edilmesin diye
           hatalı fotoğraflar sessizce atlanır; hepsi geçersizse uyarı döner. */
        $photos = sm_photos_save($photoFiles, -1, sm_caption_list($sm_body['photoNewCaption'] ?? []));
        $photoJson = sm_photos_store($photos);

        $now = sm_now();
        sm_run('INSERT INTO apps (title,description,version,category,developer,icon,file_original,file_stored,
                file_mime,blob_uid,icon_uid,file_size,file_sha256,mime,downloads,status,platforms,links,photos,kind,link_url,created_at,updated_at,uploader)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,1,?,?,?,?,?,?,?,?)',
            [$title, $desc, $ver, $cat, $dev, $icon, $orig, $stored,
             $mime, $blobUid, $icon, $size, $sha, $mime,
             implode(',', $plats), $links ? json_encode($links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
             $photoJson, $kind, $kind === 'link' ? $linkUrl : null, $now, $now, sm_owner_tag()]);
        $id = (int)sm_db()->lastInsertId();
        sm_log('app_create', "#$id $title ($ver)" . ($photos ? ' +' . count($photos) . ' foto' : ''));
        sm_json([
            'ok' => true,
            'app' => sm_public_app(sm_one('SELECT * FROM apps WHERE id=?', [$id])),
            'photos' => count($photos),
            'photosSkipped' => max(0, count($photoFiles) - count($photos)),
        ]);

    /* ------------------------------------------------ Panel: güncelle */
    case 'update':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        sm_require_auth();
        $id = (int)($sm_body['id'] ?? 0);
        $row = sm_one('SELECT * FROM apps WHERE id=?', [$id]);
        if ($row === null) {
            sm_err('Uygulama bulunamadı.', 404, 'not_found');
        }
        $kindCur = (string)($row['kind'] ?? 'file');
        $kind = strtolower(trim((string)($sm_body['kind'] ?? $kindCur)));
        if ($kind !== 'link') { $kind = 'file'; }
        $linkUrl = trim((string)($sm_body['linkUrl'] ?? ($row['link_url'] ?? '')));
        $title = trim((string)($sm_body['title'] ?? $row['title']));
        $desc = trim((string)($sm_body['description'] ?? $row['description']));
        $ver = trim((string)($sm_body['version'] ?? $row['version']));
        $cat = trim((string)($sm_body['category'] ?? $row['category'])) ?: 'Other';
        $dev = trim((string)($sm_body['developer'] ?? $row['developer'])) ?: 'DocMind';
        $status = isset($sm_body['status']) ? ((int)$sm_body['status'] === 1 ? 1 : 0) : (int)$row['status'];
        /* Platform + bağlantılar: alan gönderilmediyse mevcut değer korunur. */
        $plats = array_key_exists('platforms', $sm_body)
            ? sm_platforms_in($sm_body['platforms'])
            : sm_app_platforms($row);
        if (array_key_exists('links', $sm_body)) {
            $links = sm_links_in($sm_body['links']);
        } else {
            $links = sm_app_links($row);
        }

        /* YENİ ÖZELLİK: fotoğraf galerisi.
           photoKeep[] → korunacak mevcut fotoğrafların uid listesi (sıra=galeri sırası)
           photoCaption[] → her uid için açıklama
           photo[] → yeni eklenecek dosyalar
           Hiçbiri gönderilmezse mevcut galeri olduğu gibi kalır. */
        $curPhotos = sm_app_photos($row);
        $photosTouched = array_key_exists('photoKeep', $sm_body)
            || array_key_exists('photoKeepPresent', $sm_body)
            || !empty($_FILES['photo']);
        $newPhotoFiles = sm_upload_list('photo');
        $kept = [];
        $removedPhotos = [];
        if ($photosTouched) {
            $keepRaw = $sm_body['photoKeep'] ?? [];
            if (!is_array($keepRaw)) {
                $keepRaw = $keepRaw === '' ? [] : explode(',', (string)$keepRaw);
            }
            $keepSet = [];
            foreach ($keepRaw as $k) {
                $k = strtolower(trim((string)$k));
                if (preg_match('/^[a-f0-9]{32}$/', $k)) {
                    $keepSet[$k] = true;
                }
            }
            $capRaw = $sm_body['photoCaption'] ?? [];
            $caps = is_array($capRaw) ? $capRaw : [];
            foreach ($curPhotos as $p) {
                if (isset($keepSet[$p['uid']])) {
                    $cap = array_key_exists($p['uid'], $caps) ? (string)$caps[$p['uid']] : (string)$p['caption'];
                    $cap = trim($cap);
                    if (function_exists('mb_substr')) { $cap = mb_substr($cap, 0, 160); }
                    else { $cap = substr($cap, 0, 160); }
                    $kept[] = ['uid' => $p['uid'], 'caption' => $cap];
                } else {
                    $removedPhotos[] = $p['uid'];
                }
            }
            $added = sm_photos_save($newPhotoFiles, max(0, SM_MAX_PHOTOS - count($kept)),
                sm_caption_list($sm_body['photoNewCaption'] ?? []));
            $kept = array_merge($kept, $added);
        }

        if (mb_strlen($title) < 2 || mb_strlen($title) > 120 || mb_strlen($desc) > 4000
            || !preg_match('/^[0-9A-Za-z._\-+ ]{1,32}$/', $ver)) {
            sm_err('Alanları kontrol edin.', 422, 'validation');
        }
        if ($kind === 'link' && !sm_valid_link($linkUrl)) {
            sm_err('Geçerli bir web sitesi adresi girin (http:// veya https://).', 422, 'bad_link');
        }

        $stored = (string)$row['file_stored'];
        $orig = (string)$row['file_original'];
        $size = (int)$row['file_size'];
        $sha = (string)$row['file_sha256'];
        $mime = (string)$row['mime'];
        $blobUid = (string)($row['blob_uid'] ?? '');
        $oldBlob = null;

        if ($kind === 'link') {
            $oldBlob = $blobUid;
            $blobUid = '';
            $stored = '';
            $orig = mb_substr($linkUrl, 0, 255);
            $size = 0;
            $sha = '';
            $mime = 'text/html';
        } else {
            $uid = trim((string)($sm_body['uid'] ?? ''));
            if ($uid !== '') {
                if (!preg_match('/^[a-f0-9]{32}$/', $uid)) {
                    sm_err('Geçersiz yükleme kimliği.', 422, 'bad_uid');
                }
                if (!sm_blob_owned($uid)) {
                    sm_err('Yükleme bu oturuma ait değil; dosyayı yeniden yükleyin.', 409, 'not_owned');
                }
                $asm = sm_assemble($uid);
                $orig = sm_safe_name(trim((string)($sm_body['fileName'] ?? 'file')));
                $oldBlob = $blobUid;
                $stored = $asm['uid'];
                $blobUid = $asm['uid'];
                $size = $asm['size'];
                $sha = $asm['sha256'];
                $mime = sm_blob_mime($asm['uid']);
            } elseif ($blobUid === '') {
                sm_err('Dosya yüklenmedi.', 422, 'file_required');
            }
        }

        $icon = $row['icon'];
        $iconUid = (string)($row['icon_uid'] ?? '');
        if (!empty($_FILES['icon']['tmp_name']) && is_uploaded_file($_FILES['icon']['tmp_name'])) {
            $ib = sm_icon_blob($_FILES['icon']['tmp_name']);
            if ($ib === null) {
                sm_err('Simge geçersiz.', 422, 'icon_invalid');
            }
            $oldIcon = $iconUid;
            $iconUid = sm_blob_put($ib['mime'], $ib['data']);
            $icon = $iconUid;
            if ($oldIcon !== '') { sm_blob_discard($oldIcon); }
        }

        $photosJson = $photosTouched ? sm_photos_store($kept) : ($row['photos'] ?? null);

        sm_run('UPDATE apps SET title=?,description=?,version=?,category=?,developer=?,icon=?,
                file_original=?,file_stored=?,file_mime=?,blob_uid=?,icon_uid=?,
                file_size=?,file_sha256=?,mime=?,status=?,platforms=?,links=?,photos=?,kind=?,link_url=?,updated_at=? WHERE id=?',
            [$title, $desc, $ver, $cat, $dev, $icon, $orig, $stored, $mime, $blobUid, $iconUid,
             $size, $sha, $mime, $status, implode(',', $plats),
             $links ? json_encode($links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
             $photosJson, $kind, $kind === 'link' ? $linkUrl : null, sm_now(), $id]);
        /* Galeriden çıkarılan fotoğrafların blob'ları hemen silinir (yer kaplamasın). */
        foreach ($removedPhotos as $ruid) {
            sm_blob_discard($ruid);
        }
        if ($oldBlob !== null && $oldBlob !== '' && $oldBlob !== $blobUid) {
            sm_blob_discard($oldBlob);
        }
        sm_log('app_update', "#$id $title");
        sm_json([
            'ok' => true,
            'app' => sm_public_app(sm_one('SELECT * FROM apps WHERE id=?', [$id])),
            'photos' => count(sm_app_photos(sm_one('SELECT * FROM apps WHERE id=?', [$id]) ?? [])),
            'photosSkipped' => max(0, count($newPhotoFiles) - ($photosTouched
                ? count($kept) - (count($curPhotos) - count($removedPhotos)) : 0)),
        ]);

    /* ------------------------------------------------ Panel: yayın durumu */
    case 'toggle':
        sm_require_auth();
        $id = (int)($sm_body['id'] ?? 0);
        $row = sm_one('SELECT status,title FROM apps WHERE id=?', [$id]);
        if ($row === null) {
            sm_err('Bulunamadı.', 404, 'not_found');
        }
        $new = (int)$row['status'] === 1 ? 0 : 1;
        sm_run('UPDATE apps SET status=?, updated_at=? WHERE id=?', [$new, sm_now(), $id]);
        sm_log('app_toggle', "#$id " . ($new ? 'yayında' : 'gizli'));
        sm_json(['ok' => true, 'status' => $new]);

    /* ------------------------------------------------ Panel: sil */
    case 'delete':
        sm_require_auth();
        $id = (int)($sm_body['id'] ?? 0);
        $row = sm_one('SELECT * FROM apps WHERE id=?', [$id]);
        if ($row === null) {
            sm_err('Bulunamadı.', 404, 'not_found');
        }
        sm_run('DELETE FROM apps WHERE id=?', [$id]);
        sm_run('DELETE FROM meta WHERE k=?',['burst:'.$id]);
        if (!empty($row['blob_uid'])) { sm_blob_discard((string)$row['blob_uid']); }
        if (!empty($row['icon_uid'])) { sm_blob_discard((string)$row['icon_uid']); }
        /* YENİ: uygulamaya ait tüm galeri fotoğraflarını da temizle. */
        foreach (sm_app_photos($row) as $pp) {
            sm_blob_discard($pp['uid']);
        }
        sm_log('app_delete', "#$id {$row['title']}");
        sm_json(['ok' => true]);

    /* ------------------------------------------------ Panel: denetim */
    case 'audit':
        if (!sm_authed()) {
            sm_err('Yetkisiz.', 401, 'auth_required');
        }
        sm_json(['ok' => true, 'log' => sm_all('SELECT * FROM audit ORDER BY id DESC LIMIT 120')]);

    /* ------------------------------------------------ Parçalı yükleme */
    case 'chunk':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        /* GÜVENLİK: kimlik doğrulama oturum açıkken yapılmalı.
           Önce session_write_close() çağırmak $_SESSION'ı boşaltıp
           sm_require_auth()'un her zaman 401 dönmesine yol açıyordu. */
        sm_require_auth();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();     // paralel parçalar oturum kilidinde beklemesin
        }
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        @ini_set('output_buffering', '0');
        $uid = (string)($_SERVER['HTTP_X_UPLOAD_ID'] ?? '');
        $idx = (int)($_SERVER['HTTP_X_CHUNK_INDEX'] ?? -1);
        $total = (int)($_SERVER['HTTP_X_TOTAL_SIZE'] ?? 0);
        if (!preg_match('/^[a-f0-9]{32}$/', $uid)) {
            sm_err('Geçersiz yükleme kimliği.', 400, 'bad_uid');
        }
        if ($idx < 0 || $idx > 40000) {
            sm_err('Geçersiz parça.', 400, 'bad_index');
        }
        if ($total <= 0) {
            sm_err('Geçersiz toplam boyut.', 400, 'bad_size');
        }
        if (SM_MAX_UPLOAD > 0 && $total > SM_MAX_UPLOAD) {
            sm_err('Dosya çok büyük (maks. ' . sm_human_size(SM_MAX_UPLOAD) . ').', 413, 'too_large');
        }
        /* GÜVENLİK: SM_MAX_UPLOAD=0 "sınırsız" demek, ancak saldırgan
           bildirdiği toplam boyutu düşük tutup 40.000 parça yükleyerek
           disk/bellek tüketebilirdi. Gerçek üst sınır uygulanır. */
        if ($total > SM_HARD_MAX_UPLOAD) {
            sm_err('Dosya çok büyük (maks. ' . sm_human_size(SM_HARD_MAX_UPLOAD) . ').', 413, 'too_large');
        }
        // Parça doğrudan veritabanına yazılır — geçici dosya yok
        $raw = (string)file_get_contents('php://input');
        $written = strlen($raw);
        // GÜVENLİK: yüklenen parçaların toplamı bildirilen boyutu aşamaz
        $bRow = sm_one('SELECT COALESCE(SUM(bytes),0) b FROM blob_parts WHERE uid=?', [$uid]);
        if ($bRow !== null && (int)$bRow['b'] + $written > $total) {
            sm_err('Parça toplam boyutu aşıyor.', 413, 'too_large');
        }
        if (SM_CHUNK_MAX > 0 && $written > SM_CHUNK_MAX) {
            sm_err('Parça çok büyük.', 413, 'chunk_io');
        }
        if ($written === 0) {
            sm_err('Boş parça gönderildi.', 400, 'empty_chunk');
        }
        $row = sm_one('SELECT * FROM blobs WHERE uid=?', [$uid]);
        if ($row === null) {
            sm_run('INSERT INTO blobs (uid,mime,bytes,done,parts,got,created_at,created_by) VALUES (?,?,?,0,0,0,?,?)',
                [$uid, 'application/octet-stream', $total, sm_now(), sm_owner_tag()]);
        } elseif ((int)$row['bytes'] !== $total) {
            sm_err('Yükleme kimliği başka dosyaya ait.', 409, 'uid_mismatch');
        }
        if ($idx > SM_MAX_PARTS) {
            sm_err('Çok fazla parça.', 413, 'too_many_parts');
        }
        $dupe = sm_one('SELECT part FROM blob_parts WHERE uid=? AND part=?', [$uid, $idx]);
        if ($dupe === null) {
            /* HATA DÜZELTMESİ: MySQL MEDIUMBLOB 16 MB ile sınırlıdır ve eski
               şema parçayı 64 MB'a kadar kabul ediyordu → yükleme sessizce
               yarıda kalıyordu. Artık şema LONGBLOB, parça başına sınır da
               MEDIUMBLOB'un güvenli altında tutuluyor. */
            $st = sm_db()->prepare('INSERT INTO blob_parts (uid,part,bytes,sha,data) VALUES (?,?,?,?,?)');
            $st->bindValue(1, $uid, PDO::PARAM_STR);
            $st->bindValue(2, $idx, PDO::PARAM_INT);
            $st->bindValue(3, $written, PDO::PARAM_INT);
            $st->bindValue(4, hash('sha256', $raw), PDO::PARAM_STR);
            try {
                $st->bindValue(5, $raw, PDO::PARAM_LOB);
                $st->execute();
            } catch (Throwable $e) {
                sm_log('chunk_fail', 'Parça yazılamadı: ' . substr($e->getMessage(), 0, 180));
                sm_err('Parça veritabanına yazılamadı. Dosya çok büyük olabilir veya disk doldu.',
                    507, 'write_failed');
            }
            sm_run('UPDATE blobs SET parts=parts+1, got=got+? WHERE uid=?', [$written, $uid]);
        }
        $agg = sm_one('SELECT COUNT(*) c, COALESCE(SUM(bytes),0) b FROM blob_parts WHERE uid=?', [$uid]);
        sm_run('UPDATE blobs SET got=? WHERE uid=?', [(int)$agg['b'], $uid]);
        sm_json(['ok' => true, 'index' => $idx, 'written' => $written,
                 'received' => (int)$agg['b'], 'total' => $total]);
    case 'chunk-abort':
        sm_require_auth();
        $uid = (string)($_SERVER['HTTP_X_UPLOAD_ID'] ?? ($sm_body['uid'] ?? ''));
        // GÜVENLİK: yalnızca bu oturumun yüklemesi iptal edilebilir
        if (preg_match('/^[a-f0-9]{32}$/', $uid) && sm_blob_owned($uid)) {
            sm_blob_discard($uid);
        }
        sm_json(['ok' => true]);

    /* ------------------------------------------------ İndirme (veritabanından) */
    /* ------------------------------------------------ SEO: sosyal kart görseli
     * WhatsApp / X / Facebook linki paylaşınca görünen 1200x630 resim.
     * GD varsa PNG üretir; yoksa SVG döner (yine de geçerli görsel). */
    case 'og':
        sm_seo_og_image();
        exit;

    /* SEO: doğrudan erişim (yönlendirme çalışmayan sunucularda yedek yol).
       /api.php?action=sitemap  ve  /api.php?action=robots */
    case 'sitemap':
        sm_seo_sitemap();
        exit;

    case 'robots':
        sm_seo_robots();
        exit;

    /* ------------------------------------------------ SEO: tek ürün detayı
     * Adresten (slug-<id>) ürünü bulur; index.html "?u=app/..." adresini
     * açtığında doğru ürünü otomatik açar ve <title> günceller. */
    case 'seo-app':
        if ($sm_method !== 'GET') {
            sm_err('GET gerekli.', 405, 'method');
        }
        $slug = (string)($_GET['slug'] ?? '');
        $app = null;
        if (preg_match('/-([0-9]+)$/', $slug, $mm)) {
            $id = (int)$mm[1];
            $row = sm_one('SELECT * FROM apps WHERE id=? AND status=1', [$id]);
            if ($row !== null) {
                $app = sm_public_app($row);
                $app['slug'] = sm_seo_slug((string)$row['title']) . '-' . (int)$row['id'];
            }
        }
        if ($app === null) {
            sm_err('Uygulama bulunamadı.', 404, 'not_found');
        }
        sm_json(['ok' => true, 'app' => $app]);

    /* ------------------------------------------------ YENİ: galeri fotoğrafı
     * api.php?action=photo&id=<uygulama>&i=<sıra>
     * Yayınlanmamış bir uygulamanın fotoğrafı yalnızca yöneticiye açıktır.
     * Görsel her zaman satır içi (inline) servis edilir, dosya indirilmez. */
    case 'photo':
        $id = (int)($_GET['id'] ?? 0);
        $idx = (int)($_GET['i'] ?? 0);
        $row = $id > 0 ? sm_one('SELECT * FROM apps WHERE id=?', [$id]) : null;
        if ($row === null || ((int)$row['status'] !== 1 && !sm_authed())) {
            http_response_code(404);
            exit;
        }
        $ps = sm_app_photos($row);
        if (!isset($ps[$idx])) {
            http_response_code(404);
            exit;
        }
        sm_stream_blob($ps[$idx]['uid'], 'inline', null);

    /* ------------------------------------------------ YENİ: fotoğraf sil
     * Panelden tek bir fotoğrafı kaldırır (form kaydetmeden). */
    case 'photo-del':
        if ($sm_method !== 'POST') {
            sm_err('POST gerekli.', 405, 'method');
        }
        sm_require_auth();
        $id = (int)($sm_body['id'] ?? 0);
        $uid = strtolower(trim((string)($sm_body['uid'] ?? '')));
        $row = sm_one('SELECT * FROM apps WHERE id=?', [$id]);
        if ($row === null) {
            sm_err('Uygulama bulunamadı.', 404, 'not_found');
        }
        $ps = sm_app_photos($row);
        $keep = [];
        $found = false;
        foreach ($ps as $pp) {
            if ($pp['uid'] === $uid) {
                $found = true;
                continue;
            }
            $keep[] = $pp;
        }
        if (!$found) {
            sm_err('Fotoğraf bulunamadı.', 404, 'not_found');
        }
        sm_run('UPDATE apps SET photos=?, updated_at=? WHERE id=?', [sm_photos_store($keep), sm_now(), $id]);
        sm_blob_discard($uid);
        sm_log('photo_del', "#$id foto kaldırıldı");
        sm_json(['ok' => true, 'app' => sm_public_app(sm_one('SELECT * FROM apps WHERE id=?', [$id]))]);

    case 'download':
    case 'icon':
        $id = (int)($_GET['id'] ?? 0);
        $row = $id > 0 ? sm_one('SELECT * FROM apps WHERE id=?', [$id]) : null;
        if ($row === null || ((int)$row['status'] !== 1 && !sm_authed())) {
            http_response_code(404);
            exit;
        }

        if ($sm_action === 'download' && (string)($row['kind'] ?? 'file') === 'link') {
            $link = (string)($row['link_url'] ?? '');
            if (!sm_valid_link($link)) { http_response_code(404); exit; }
            $hit = sm_one('SELECT COUNT(*) c FROM attempts WHERE scope=? AND ip=? AND created_at>=?',
                ['dl' . $id, sm_ip(), gmdate('Y-m-d H:i:s', time() - 21600)]);
            if ((int)($hit['c'] ?? 0) === 0) {
                sm_attempt('dl' . $id, true);
                sm_run('UPDATE apps SET downloads=downloads+1 WHERE id=?', [$id]);
                sm_log('visit', "#$id {$row['title']}");
            }
            header('Location: ' . $link, true, 302);
            exit;
        }

        if ($sm_action === 'icon') {
            $buid = (string)($row['icon_uid'] ?? '');
            if ($buid === '') {
                sm_placeholder_svg();
            }
            sm_stream_blob($buid, 'inline', null);
        }
        // GÜVENLİK: yayında olmayan dosyanın ikonu da yalnızca yöneticiye açıktır.

        $buid = (string)($row['blob_uid'] ?? '');
        if ($buid === '') {
            http_response_code(410);
            exit;
        }

        if ($sm_method !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
        /* GÜVENLİK/DOĞRULUK: sayaç IP başına 6 saatte bir artar; tek oturumla
           (veya çerez atarak) indirme sayısını sınırsız şişirmek engellenir. */
        $hit = sm_one('SELECT COUNT(*) c FROM attempts WHERE scope=? AND ip=? AND created_at>=?',
            ['dl' . $id, sm_ip(), gmdate('Y-m-d H:i:s', time() - 21600)]);
        if ((int)($hit['c'] ?? 0) === 0) {
            sm_attempt('dl' . $id, true);
            sm_run('UPDATE apps SET downloads=downloads+1 WHERE id=?', [$id]);
            sm_log('download', "#$id {$row['title']}");
        }
        sm_stream_blob($buid, 'attachment', sm_safe_name((string)$row['file_original']),
            (int)$row['status'] === 1 ? $row : null);

    /* ------------------------------------------------ Teşhis (self-check) */
    /**
     * GÜVENLİK: yalnızca girişli yönetici. "Yükleme çalışmıyor / kayıtlar
     * görünmüyor" sorunlarının nedenini tek yanıtta gösterir.
     * Varsayılan: yalnızca özet. ?deep=1 → blob bütünlüğü denetimi + parça testi.
     */
    case 'diag':
        // Salt-okunur uç: CSRF gerekmez (diğer GET uçları gibi yalnızca oturum aranır)
        if (!sm_authed()) {
            sm_err('Yetkisiz.', 401, 'auth_required');
        }
        $deep = (string)($_GET['deep'] ?? '') === '1';
        $out = ['ok' => true, 'php' => PHP_VERSION, 'limits' => sm_server_limits(), 'checks' => []];

        $checks = &$out['checks'];
        $checks[] = ['name' => 'pdo_mysql', 'ok' => extension_loaded('pdo_mysql'),
                     'detail' => extension_loaded('pdo_mysql') ? 'ok' : 'missing'];
        $checks[] = ['name' => 'gd', 'ok' => function_exists('imagecreatetruecolor'),
                     'detail' => function_exists('imagecreatetruecolor') ? 'ok' : 'missing'];

        $drv = 'unknown';
        $tbl = [];
        try {
            $pdo = sm_db();
            $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            foreach (['admin', 'apps', 'blobs', 'blob_parts', 'attempts', 'meta', 'audit'] as $t) {
                try {
                    $tbl[$t] = (int)(sm_one('SELECT COUNT(*) c FROM ' . $t)['c'] ?? 0);
                } catch (Throwable $e) {
                    $tbl[$t] = 'none';
                }
            }
        } catch (Throwable $e) {
            $checks[] = ['name' => 'database', 'ok' => false, 'detail' => 'no connection'];
        }
        $out['driver'] = $drv;
        $out['tables'] = $tbl;
        $checks[] = ['name' => 'database', 'ok' => ($tbl['apps'] ?? false) !== 'none',
                     'detail' => $drv . ' · apps: ' . ($tbl['apps'] ?? '?') . ' rows'];

        // Parça sütunu yeterince büyük mü? (16 MB MEDIUMBLOB sessiz veri kaybı nedeniydi)
        $dataType = '';
        try {
            if ($drv === 'mysql') {
                $c = sm_one("SHOW COLUMNS FROM blob_parts LIKE 'data'");
                $dataType = (string)($c['Type'] ?? '');
            } else {
                $dataType = 'sqlite (TEXT/BLOB)';
            }
        } catch (Throwable $e) { }
        $out['blobColumn'] = $dataType;
        $checks[] = ['name' => 'chunk column', 'ok' => $drv !== 'mysql' || stripos($dataType, 'longblob') !== false,
                     'detail' => $dataType !== '' ? $dataType : 'unknown'];

        // Eksik/bozuk yükleme var mı?
        $broken = [];
        try {
            $rows = sm_all('SELECT uid, bytes, parts, done FROM blobs WHERE done=0 ORDER BY created_at DESC LIMIT 20');
            foreach ($rows as $r) {
                $agg = sm_one('SELECT COUNT(*) c, COALESCE(SUM(bytes),0) b FROM blob_parts WHERE uid=?', [$r['uid']]);
                $broken[] = ['uid' => $r['uid'], 'beklenen' => (int)$r['bytes'],
                             'gelen' => (int)($agg['b'] ?? 0), 'parça' => (int)($agg['c'] ?? 0)];
            }
        } catch (Throwable $e) { }
        $out['incompleteUploads'] = $broken;
        $checks[] = ['name' => 'incomplete uploads', 'ok' => count($broken) === 0,
                     'detail' => count($broken) . ''];

        // Bağlantı kalıcılığı: yazma/okuma denemesi
        $probe = 'diag_' . bin2hex(random_bytes(4));
        try {
            sm_meta_set($probe, 'ok');
            $back = sm_meta_get($probe);
            sm_run('DELETE FROM meta WHERE k=?', [$probe]);
            $checks[] = ['name' => 'write/read', 'ok' => $back === 'ok', 'detail' => $back === 'ok' ? 'ok' : 'failed'];
        } catch (Throwable $e) {
            $checks[] = ['name' => 'write/read', 'ok' => false, 'detail' => substr($e->getMessage(), 0, 120)];
        }

        if ($deep) {
            // Gerçek bir parça yazıp geri oku: yükleme hattının tamamını dener
            $uid = bin2hex(random_bytes(16));
            $probeData = random_bytes(64 * 1024);
            try {
                sm_run('INSERT INTO blobs (uid,mime,bytes,done,parts,got,created_at,created_by) VALUES (?,?,?,0,0,0,?,?)',
                    [$uid, 'application/octet-stream', strlen($probeData), sm_now(), 'diag']);
                $st = sm_db()->prepare('INSERT INTO blob_parts (uid,part,bytes,sha,data) VALUES (?,0,?,?,?)');
                $st->bindValue(1, $uid, PDO::PARAM_STR);
                $st->bindValue(2, strlen($probeData), PDO::PARAM_INT);
                $st->bindValue(3, hash('sha256', $probeData), PDO::PARAM_STR);
                $st->bindValue(4, $probeData, PDO::PARAM_LOB);
                $st->execute();
                $back = sm_one('SELECT data FROM blob_parts WHERE uid=? AND part=0', [$uid]);
                $same = $back !== null && hash('sha256', (string)$back['data']) === hash('sha256', $probeData);
                $checks[] = ['name' => 'chunk write (64 KB)', 'ok' => $same,
                             'detail' => $same ? 'identical' : 'CORRUPTED'];
                sm_blob_discard($uid);
            } catch (Throwable $e) {
                $checks[] = ['name' => 'chunk write (64 KB)', 'ok' => false,
                             'detail' => substr($e->getMessage(), 0, 160)];
                try { sm_blob_discard($uid); } catch (Throwable $x) { }
            }
        }

        $out['allOk'] = !in_array(false, array_column($checks, 'ok'), true);
        sm_json($out);

    /* ------------------------------------------------ Sağlık kontrolü */
    case 'ping':
        $p = 0;
        try { $p = (int)(sm_one('SELECT COUNT(*) c FROM blob_parts')['c'] ?? 0); } catch (Throwable $e) { }
        sm_json(['ok' => true, 'time' => time(), 'storage' => 'mysql', 'parts' => $p]);

    default:
        sm_err('Bilinmeyen işlem.', 404, 'no_action');
}

/* ==================================================================
   YARDIMCI FONKSİYONLAR (aşağıda tanımlı — PHP hoisted)
   ================================================================== */

/* ---------------------------------------------------------------- Site metinleri (SSS / gizlilik / koşullar) */

/** Varsayılan site metinleri — yönetici panelinden düzenlenebilir. */
function sm_site_defaults(): array
{
    return [
        'faq' => [
            ['q' => 'How do I download a file?', 'a' => 'Open the file, then press the download button. The file is served from private storage and is never executed in your browser.'],
            ['q' => 'Do I need an account?', 'a' => 'No. Browsing and downloading need no account at all.'],
            ['q' => 'Which platforms are supported?', 'a' => 'Every file shows its supported systems (Windows, macOS, Linux, Android) on its page.'],
        ],
        'privacy' => "We keep the least data possible.\n\n• No accounts, no cookies for tracking, no advertising networks.\n• Server logs and download counters are kept only to operate the site.\n• Logo and file uploads are stored privately and never executed.\n• Support messages you send are stored so we can reply to you.\n\nIf you want your data removed, write to the support address in the footer.",
        'terms' => "Files are provided as-is, without any warranty.\n\n• Use each file according to its own licence.\n• Do not upload illegal, harmful or copyrighted material you do not own.\n• The site owner may remove any file at any time.\n• Downloading and using a file is your own responsibility.",
        'contact' => "Write to us for anything: broken links, file requests, copyright notices or suggestions. We answer every message.",
        'footerLinks' => [
            ['t' => 'FAQ', 'u' => '#faq'],
            ['t' => 'Privacy policy', 'u' => '#privacy'],
            ['t' => 'Terms of use', 'u' => '#terms'],
            ['t' => 'Contact', 'u' => '#contact'],
        ],
        'seoTitle' => '',
        'seoDesc' => '',
        'seoKeywords' => '',
    ];
}

/** DB'deki site metinlerini varsayılanlarla birleştirir. Bozuk JSON → varsayılan. */
function sm_site_get(): array
{
    $def = sm_site_defaults();
    $raw = sm_meta_get('site_json');
    if ($raw === null || trim($raw) === '') {
        return $def;
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        return $def;
    }
    return [
        'faq' => sm_site_faq($d['faq'] ?? $def['faq']),
        'privacy' => isset($d['privacy']) && trim((string)$d['privacy']) !== '' ? (string)$d['privacy'] : $def['privacy'],
        'terms' => isset($d['terms']) && trim((string)$d['terms']) !== '' ? (string)$d['terms'] : $def['terms'],
        'contact' => isset($d['contact']) && trim((string)$d['contact']) !== '' ? (string)$d['contact'] : $def['contact'],
        'footerLinks' => sm_links_in($d['footerLinks'] ?? $def['footerLinks']),
        'seoTitle' => mb_substr((string)($d['seoTitle'] ?? ''), 0, 120),
        'seoDesc' => mb_substr((string)($d['seoDesc'] ?? ''), 0, 300),
        'seoKeywords' => mb_substr((string)($d['seoKeywords'] ?? ''), 0, 300),
    ];
}

function sm_site_faq($raw): array
{
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $it) {
        if (!is_array($it)) {
            continue;
        }
        $q = trim((string)($it['q'] ?? ''));
        $a = trim((string)($it['a'] ?? ''));
        if ($q === '' || $a === '') {
            continue;
        }
        $out[] = ['q' => mb_substr($q, 0, 200), 'a' => mb_substr($a, 0, 2000)];
        if (count($out) >= 30) {
            break;
        }
    }
    return $out;
}

/* ---------------------------------------------------------------- Destek mesajları (ayrı SQLite) */

/**
 * Destek mesajları MySQL'e DEĞİL, kendi SQLite dosyasına yazılır.
 * Böylece veritabanı bağlantısı çökmüş olsa bile iletişim formu çalışır
 * (kullanıcı "hiçbir şey olmuyor" demesin).
 */
function sm_support_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    /* Yazılabilir bir dizin bul (paylaşımlı hostinglerde sys_temp kapalı olabilir). */
    $dir = rtrim(sm_temp_dir(), '/') . '/support';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $file = $dir . '/' . sm_file_store_name('support');
    $pdo = new PDO('sqlite:' . $file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE IF NOT EXISTS messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL, email TEXT, subject TEXT, message TEXT NOT NULL,
        ip TEXT, ua TEXT, created_at TEXT NOT NULL, is_read INTEGER NOT NULL DEFAULT 0
    )');
    return $pdo;
}

function sm_support_put(array $m): void
{
    $st = sm_support_db()->prepare('INSERT INTO messages (name,email,subject,message,ip,ua,created_at,is_read)
        VALUES (?,?,?,?,?,?,?,0)');
    $st->execute([$m['name'], $m['email'], $m['subject'], $m['message'], $m['ip'], $m['ua'], $m['created_at']]);
}

function sm_support_all(int $limit = 200): array
{
    $st = sm_support_db()->prepare('SELECT * FROM messages ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function sm_support_unread(): int
{
    try {
        return (int)sm_support_db()->query('SELECT COUNT(*) c FROM messages WHERE is_read=0')->fetch(PDO::FETCH_ASSOC)['c'];
    } catch (Throwable $e) {
        return 0;
    }
}

function sm_support_mark(int $id): void
{
    $st = sm_support_db()->prepare('UPDATE messages SET is_read=1 WHERE id=?');
    $st->execute([$id]);
}

function sm_support_del(int $id): void
{
    $st = sm_support_db()->prepare('DELETE FROM messages WHERE id=?');
    $st->execute([$id]);
}

/* ---------------------------------------------------------------- Platform + bağlantılar
 * "Sistem gereksinimi" ve "başka linkler" alanları.
 * platforms: ["windows","macos","linux","android"] (boş = belirtilmedi)
 * links:     [{t: başlık, u: https adresi}, ...]   (en fazla 8)
 */

function sm_platforms_in($raw): array
{
    $allowed = ['windows', 'macos', 'linux', 'android'];
    $in = $raw;
    if (is_string($in)) {
        $in = explode(',', $in);
    }
    if (!is_array($in)) {
        return [];
    }
    $out = [];
    foreach ($in as $v) {
        $v = strtolower(trim((string)$v));
        if (in_array($v, $allowed, true) && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    }
    return $out;
}

function sm_valid_link(string $u): bool
{
    if ($u === '' || mb_strlen($u) > 500) { return false; }
    if (!preg_match('~^https?://[^\s<>"\']{4,500}$~i', $u)) { return false; }
    $host = parse_url($u, PHP_URL_HOST);
    return is_string($host) && $host !== '';
}

function sm_links_in($raw): array
{
    $in = $raw;
    if (is_string($in)) {
        $in = json_decode($in, true);
    }
    if (!is_array($in)) {
        return [];
    }
    $out = [];
    foreach ($in as $k => $it) {
        if (!is_array($it)) {
            continue;
        }
        $t = trim((string)($it['t'] ?? $it['title'] ?? ''));
        $u = trim((string)($it['u'] ?? $it['url'] ?? ''));
        if ($u === '') {
            continue;
        }
        if (!preg_match('~^https?://[^\s<>"]{4,300}$~i', $u)) {
            continue;
        }
        if (mb_strlen($t) > 60) {
            $t = mb_substr($t, 0, 60);
        }
        $out[] = ['t' => $t !== '' ? $t : $u, 'u' => $u];
        if (count($out) >= 8) {
            break;
        }
    }
    return $out;
}

/** apps.platforms / apps.links sütunlarını okur (eski kurulumda yoksa boş). */
function sm_app_platforms(array $r): array
{
    return sm_platforms_in($r['platforms'] ?? '');
}

function sm_app_links(array $r): array
{
    $raw = $r['links'] ?? '';
    if (is_string($raw) && $raw !== '') {
        $d = json_decode($raw, true);
        return is_array($d) ? sm_links_in($d) : [];
    }
    return [];
}

function sm_public_app(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'kind' => (string)($r['kind'] ?? 'file') === 'link' ? 'link' : 'file',
        'linkUrl' => (string)($r['kind'] ?? 'file') === 'link' ? (string)($r['link_url'] ?? '') : null,
        'title' => $r['title'],
        'description' => $r['description'],
        'version' => $r['version'],
        'category' => $r['category'],
        'developer' => $r['developer'],
        /* HATA DÜZELTMESİ: logo değiştirildiğinde tarayıcı eski görseli
           24 saat önbellekten gösteriyordu. Adrese içerik damgası eklenir. */
        'icon' => !empty($r['icon_uid'])
            ? 'api.php?action=icon&id=' . (int)$r['id'] . '&v=' . substr((string)$r['icon_uid'], 0, 10)
            : null,
        'fileName' => $r['file_original'],
        'fileSize' => (int)$r['file_size'],
        'fileSizeText' => sm_human_size((int)$r['file_size']),
        'sha256' => $r['file_sha256'],
        'downloads' => (int)$r['downloads'],
        'status' => (int)$r['status'],
        'platforms' => sm_app_platforms($r),
        'links' => sm_app_links($r),
        /* YENİ: ürün galerisi. Kullanıcılar kart ve detay sayfasında görür. */
        'photos' => (function () use ($r) {
            $ps = sm_app_photos($r);
            $out = [];
            foreach ($ps as $i => $p) {
                $out[] = [
                    'index' => $i,
                    'url' => sm_photo_url((int)$r['id'], $i, $ps),
                    'caption' => $p['caption'],
                ];
            }
            return $out;
        })(),
        'photoCount' => count(sm_app_photos($r)),
        /* uid listesi yalnızca yöneticiye döner (panel formu için) */
        'photosRaw' => sm_authed() ? sm_app_photos($r) : [],
        'createdAt' => $r['created_at'],
    ];
}

/** Tek parçalık blob yazar (logo gibi küçük veriler). uid döner. */
function sm_blob_put(string $mime, string $data): string
{
    $uid = bin2hex(random_bytes(16));
    sm_run('INSERT INTO blobs (uid,mime,bytes,done,parts,got,created_at) VALUES (?,?,?,1,1,?,?)',
        [$uid, $mime, strlen($data), strlen($data), sm_now()]);
    $st = sm_db()->prepare('INSERT INTO blob_parts (uid,part,bytes,sha,data) VALUES (?,0,?,?,?)');
    $st->bindValue(1, $uid, PDO::PARAM_STR);
    $st->bindValue(2, strlen($data), PDO::PARAM_INT);
    $st->bindValue(3, hash('sha256', $data), PDO::PARAM_STR);
    $st->bindValue(4, $data, PDO::PARAM_LOB);
    $st->execute();
    return $uid;
}

/**
 * GÜVENLİK/BAKIM: 24 saatten eski, hiçbir uygulamaya bağlanmamış blob'ları siler.
 * Yetim blob'lar dolandırıcı ya da yarı kalmış yüklemelerle alan tüketimine yol açar.
 */
function sm_blob_gc(int $limit = 40): int
{
    $cut = gmdate('Y-m-d H:i:s', time() - 86400);
    /* GÜNCELLEME (fotoğraflar): galeri görselleri de birer blob'dur; bu JOIN'e
       eklenmezlerse 24 saat sonra fotoğraflar sessizce silinirdi. */
    $like = ((string)sm_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql')
        ? "CONCAT('%', b.uid, '%')"      // MySQL
        : "('%' || b.uid || '%')";       // SQLite
    $rows = sm_all('SELECT b.uid FROM blobs b
                    LEFT JOIN apps a ON a.blob_uid = b.uid OR a.icon_uid = b.uid
                        OR a.photos LIKE ' . $like .
                 ' WHERE a.id IS NULL AND b.created_at < ?
                   ORDER BY b.created_at ASC LIMIT ' . max(1, min(200, $limit)), [$cut]);
    $n = 0;
    foreach ($rows as $r) {
        sm_blob_discard((string)$r['uid']);
        $n++;
    }
    if ($n > 0) {
        sm_log('blob_gc', $n . ' yetim yükleme temizlendi');
    }
    return $n;
}

/**
 * GÜVENLİK: yükleme kimliğinin bu yöneticiye ait olup olmadığını denetler.
 * Damga oturumda değil veritabanında tutulur: parçalı yüklemede oturum kilidi
 * erken kapatıldığı için oturum içi liste güvenilir değildir.
 */
function sm_blob_owned(string $uid): bool
{
    if (!preg_match('/^[a-f0-9]{32}$/', $uid)) {
        return false;
    }
    $r = sm_one('SELECT created_by FROM blobs WHERE uid=?', [$uid]);
    if ($r === null) {
        return false;       // henüz parça gelmemiş: chunk ucu oluşturur
    }
    $owner = (string)($r['created_by'] ?? '');
    return $owner === '' || hash_equals($owner, sm_owner_tag());
}

/** Yükleme sahipliği damgası: yönetici kimliği + oturum kimliği özeti. */
function sm_owner_tag(): string
{
    $sid = (string)($_SESSION['created_at'] ?? '');
    return substr(hash('sha256', 'owner|' . (string)($_SESSION['admin_id'] ?? '1') . '|' . $sid), 0, 40);
}

/** Blob'u ve parçalarını siler. */
function sm_blob_discard(string $uid): void
{
    if ($uid === '' || !preg_match('/^[a-f0-9]{32}$/', $uid)) {
        return;
    }
    sm_run('DELETE FROM blob_parts WHERE uid=?', [$uid]);
    sm_run('DELETE FROM blobs WHERE uid=?', [$uid]);
}

/** Yüklenen parçaları doğrular; eksik/bozuk varsa anlaşılır hata döner. */
function sm_assemble(string $uid): array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $uid)) {
        throw new RuntimeException('Geçersiz yükleme kimliği.');
    }
    $b = sm_one('SELECT * FROM blobs WHERE uid=?', [$uid]);
    if ($b === null) {
        throw new RuntimeException('Yükleme oturumu bulunamadı; dosyayı yeniden yükleyin.');
    }
    $row = sm_one('SELECT COUNT(*) c, COALESCE(SUM(bytes),0) b, COALESCE(MAX(part),0) m FROM blob_parts WHERE uid=?', [$uid]);
    $count = (int)$row['c'];
    $total = (int)$row['b'];
    if ($count === 0 || $count !== (int)$row['m'] + 1) {
        throw new RuntimeException('Eksik parça var; dosyayı yeniden yükleyin.');
    }
    if ($total !== (int)$b['bytes']) {
        throw new RuntimeException('Boyut doğrulanamadı (beklenen ' . (int)$b['bytes'] . ', gelen ' . $total . ').');
    }
    $sha = sm_blob_sha($uid);
    sm_run('UPDATE blobs SET done=1, got=? WHERE uid=?', [$total, $uid]);
    return ['uid' => $uid, 'size' => $total, 'sha256' => $sha, 'mime' => (string)$b['mime']];
}

/** Parçaları sırayla okuyup SHA-256 hesaplar (bellek dostu). */
function sm_blob_sha(string $uid): string
{
    $ctx = hash_init('sha256');
    $st = sm_db()->prepare('SELECT data FROM blob_parts WHERE uid=? ORDER BY part');
    $st->execute([$uid]);
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        hash_update($ctx, (string)$r['data']);
    }
    return hash_final($ctx);
}


/** Blob'un MIME türünü ilk parçadan tespit eder (dosya sistemi kullanmaz). */
function sm_blob_mime(string $uid): string
{
    $r = sm_one('SELECT data FROM blob_parts WHERE uid=? ORDER BY part LIMIT 1', [$uid]);
    if ($r === null) {
        return 'application/octet-stream';
    }
    $head = (string)$r['data'];
    if ($head === '') {
        return 'application/octet-stream';
    }
    if (function_exists('finfo_open') && ($fi = finfo_open(FILEINFO_MIME_TYPE))) {
        $det = finfo_buffer($fi, $head);
        finfo_close($fi);
        if (is_string($det) && $det !== '') {
            return $det;
        }
    }
    return 'application/octet-stream';
}

/** Blobu parça parça tarayıcıya akıtır; Content-Length doğru olur. */
function sm_stream_blob(string $uid, string $disposition, ?string $filename, ?array $download = null): void
{
    $b = sm_one('SELECT * FROM blobs WHERE uid=?', [$uid]);
    if ($b === null) {
        http_response_code(410);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Dosya veritabanında bulunamadı.';
        exit;
    }
    /* GÜVENLİK: depolanan MIME istemciden gelebilir. Dosya her zaman indirme
       olarak sunulur ve HTML/SVG gibi etkin içerik türleri nötrlenir. */
    $mime = strtolower((string)$b['mime']);
    $dangerous = ['text/html', 'application/xhtml+xml', 'application/xml', 'text/xml'];
    if ($mime === '' || (strpos($mime, 'svg') !== false) || in_array($mime, $dangerous, true)) {
        $mime = 'application/octet-stream';
    }
    header('Content-Type: ' . $mime);
    if ($disposition === 'attachment' && $filename !== null && $filename !== '') {
        // GÜVENLİK: başlık enjeksiyonunu önlemek için yalnızca güvenli ASCII
        $ascii = preg_replace('/[^A-Za-z0-9._ ()+\-]/', '_', $filename) ?? 'file';
        if (trim($ascii, ' ._') === '') {
            $ascii = 'file';
        }
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('Cache-Control: private, max-age=0, must-revalidate');
    } else {
        $stamp = (string)($_GET['v'] ?? '');
        header('Content-Disposition: inline');
        /* Damgalı adres (v=...) değişmez içeriktir: uzun önbellek güvenli.
           Damgasız istek kısa önbelleklenir ki logo güncellemesi hemen görünsün. */
        header('Cache-Control: ' . ($stamp !== ''
            ? 'public, max-age=31536000, immutable'
            : 'public, max-age=60'));
    }
    header('Content-Length: ' . (int)$b['bytes']);
    header('X-Content-Type-Options: nosniff');
    if (strpos($mime, 'svg') !== false) {
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
    }
    while (ob_get_level() > 0) { @ob_end_clean(); }
    $st = sm_db()->prepare('SELECT data FROM blob_parts WHERE uid=? ORDER BY part');
    $st->execute([$uid]);
    $sent = 0;
    $hash = $download ? hash_init('sha256') : null;
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        if ($hash) hash_update($hash,$r['data']);
        $sent += strlen($r['data']);
        echo $r['data'];
        flush();
    }
    if ($download && (int)$b['done'] === 1 && $sent > 0 && $sent === (int)$b['bytes']
        && $sent === (int)$download['file_size'] && connection_status() === CONNECTION_NORMAL
        && hash_equals(strtolower($download['file_sha256']),hash_final($hash))) {
        dm_grant((int)$download['id'],$uid);
    }
    exit;
}

/** Logosu olmayan kayıtlar için nötr yer tutucu. */
function sm_placeholder_svg(): void
{
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"><rect width="256" height="256" fill="#d8d4c8"/><text x="128" y="148" font-family="monospace" font-size="88" fill="#6b7080" text-anchor="middle">?</text></svg>';
    header('Content-Type: image/svg+xml');
    header('Content-Length: ' . strlen($svg));
    header('Cache-Control: public, max-age=3600');
    echo $svg;
    exit;
}

/* ==========================================================================
   SEO YARDIMCILARI  (sitemap.xml · robots.txt · paylaşım görseli)
   ========================================================================== */

/** Türkçe karakterleri sadeleştirip adres parçası üretir. */
function sm_seo_slug(string $s): string
{
    $map = ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u',
            'Ç' => 'c', 'Ğ' => 'g', 'İ' => 'i', 'Ö' => 'o', 'Ş' => 's', 'Ü' => 'u'];
    $s = strtr($s, $map);
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $slug = trim(substr($s, 0, 60), '-');
    return $slug === '' ? 'uygulama' : $slug;
}

/** Tek kaynak: paylaşım, canonical ve site haritası aynı adresi kullanır. */
function sm_seo_base(): string
{
    return 'https://store.docmindhq.com';
}

function sm_seo_path(array $row): string
{
    return '/?u=app/' . sm_seo_slug($row['title']) . '-' . (int)$row['id'];
}

function sm_seo_page(): void
{
    $base = sm_seo_base();
    $path = '/';
    $app = null;
    $esc = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (isset($_GET['u'])) {
        $route = $_GET['u'];
        if (is_string($route) && preg_match('~^(?:app|urun)/[^/]*-([0-9]+)$~D', $route, $m)) {
            $app = sm_one('SELECT title,id,description,version,developer,category,platforms,kind,link_url FROM apps WHERE status=1 AND id=?', [(int)$m[1]]);
        }
        if (!$app) {
            http_response_code(404);
            header('X-Robots-Tag: noindex');
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="en"><title>Not found | DocMind Store</title><h1>File not found</h1><a href="/">DocMind Store</a></html>';
            exit;
        }
        $path = sm_seo_path($app);
        if ($_SERVER['REQUEST_URI'] !== $path) {
            header('Location: ' . $base . $path, true, 301);
            exit;
        }
    }
    $html = file_get_contents(__DIR__ . '/index.html');
    if ($html === false) { http_response_code(503); exit; }
    $site = sm_site_get();
    $title = trim($site['seoTitle']) ?: 'Free Software Downloads for PC, Mac & Android | DocMind Store';
    $desc = trim($site['seoDesc']) ?: 'Browse free apps and tools for Windows, macOS, Linux and Android. Check the version, file size and SHA-256 checksum before downloading. No account required.';
    $image = $base . '/api.php?action=og';
    $ld = ['@context'=>'https://schema.org', '@type'=>'WebSite', 'name'=>'DocMind Store', 'url'=>$base . '/'];
    $cards = '';
    if ($app) {
        $isLink = (string)($app['kind'] ?? 'file') === 'link';
        $name = $app['title'] . ($isLink ? '' : ' v' . $app['version']);
        $title = $name . ($isLink ? ' – Visit | DocMind Store' : ' – Free Download | DocMind Store');
        $desc = mb_substr(trim(preg_replace('/\s+/u', ' ', $app['description'])), 0, 160);
        if ($desc === '') $desc = $isLink
            ? 'Visit ' . $app['title'] . ' from DocMind Store.'
            : 'Download ' . $name . ' from DocMind Store. Check the file size and SHA-256 checksum before downloading.';
        $image .= '&id=' . (int)$app['id'];
        $labels = ['windows'=>'Windows','macos'=>'macOS','linux'=>'Linux','android'=>'Android'];
        $os = array_map(static fn($p) => $labels[$p], sm_app_platforms($app));
        $ld = $isLink
            ? array_filter(['@context'=>'https://schema.org', '@type'=>'WebApplication',
                'name'=>$app['title'], 'url'=>sm_valid_link((string)($app['link_url'] ?? '')) ? (string)$app['link_url'] : $base . $path,
                'description'=>$desc, 'operatingSystem'=>$os, 'applicationCategory'=>$app['category'],
                'offers'=>['@type'=>'Offer','price'=>'0','priceCurrency'=>'USD']])
            : array_filter(['@context'=>'https://schema.org', '@type'=>'SoftwareApplication',
                'name'=>$app['title'], 'softwareVersion'=>$app['version'], 'url'=>$base . $path,
                'description'=>$desc, 'operatingSystem'=>$os, 'applicationCategory'=>$app['category'],
                'offers'=>['@type'=>'Offer','price'=>'0','priceCurrency'=>'USD']]);
        $rating = dm_scores((int)$app['id']);
        $summary = '<small>Only sessions with a completed server-side download can rate after 60 seconds.</small>';
        if ($rating['count']) {
            $ld['aggregateRating'] = ['@type'=>'AggregateRating', 'ratingValue'=>$rating['average'],
                'ratingCount'=>$rating['count'], 'bestRating'=>5, 'worstRating'=>1];
            $summary .= '<p>★ ' . $rating['average'] . ' / 5 (' . $rating['count'] . ')</p>';
        }
        $cards = '<article class="card"><h2>' . $esc($name) . '</h2>' . $summary . '<p>' . $esc($app['description']) . '</p><a href="/">DocMind Store</a></article>';
    } else {
        foreach (sm_all('SELECT id,title,version FROM apps WHERE status=1 ORDER BY updated_at DESC LIMIT 500') as $row) {
            $cards .= '<article class="card"><h3><a href="' . sm_seo_path($row) . '">' . $esc($row['title']) . '</a></h3>v' . $esc($row['version']) . '</article>';
        }
    }
    // Değişimler tek geçişte yapılır; kullanıcı metni tekrar şablon olarak yorumlanmaz.
    $json = json_encode($ld, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    [$head, $body] = explode('</head>', $html, 2);
    $head = strtr($head, [
        'Free Software Downloads for PC, Mac &amp; Android | DocMind Store'=>$esc($title),
        'Browse free apps and tools for Windows, macOS, Linux and Android. Check the version, file size and SHA-256 checksum before downloading. No account required.'=>$esc($desc),
        'id="seoCanonical" rel="canonical" href="' . $base . '/"'=>'id="seoCanonical" rel="canonical" href="' . $base . $path . '"',
        'id="seoOgUrl" property="og:url" content="' . $base . '/"'=>'id="seoOgUrl" property="og:url" content="' . $base . $path . '"',
        'content="' . $base . '/api.php?action=og"'=>'content="' . $esc($image) . '"',
        '{"@context":"https://schema.org","@type":"WebSite","name":"DocMind Store","url":"https://store.docmindhq.com/"}'=>$json,
    ]);
    $html = $head . '</head>' . strtr($body, [
        '<div class="grid" id="grid"></div>'=>'<div class="grid" id="grid">' . $cards . '</div>',
    ]);
    header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    header('Content-Type: text/html; charset=utf-8');
    echo $html;
    exit;
}

/** sitemap.xml — arama motorlarına tüm yayındaki dosyaları bildirir. */
function sm_seo_sitemap(): void
{
    $base = sm_seo_base();
    $rows = [];
    try {
        $rows = sm_all("SELECT id,title,updated_at,created_at FROM apps WHERE status=1 ORDER BY updated_at DESC LIMIT 49999");
    } catch (Throwable $e) { http_response_code(503); header('Retry-After: 300'); exit; }
    $x  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $x .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $x .= '  <url><loc>' . htmlspecialchars($base . '/', ENT_QUOTES) . '</loc>'
        . '</url>' . "\n";
    foreach ($rows as $r) {
        $mod = substr((string)($r['updated_at'] ?? $r['created_at'] ?? ''), 0, 10);
        $x .= '  <url><loc>' . htmlspecialchars($base . sm_seo_path($r), ENT_QUOTES) . '</loc>'
            . (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $mod) && $mod !== '0000-00-00' ? '<lastmod>' . $mod . '</lastmod>' : '')
            . '</url>' . "\n";
    }
    $x .= '</urlset>';
    header('Content-Type: application/xml; charset=utf-8');
    header('Cache-Control: private, max-age=3600');
    echo $x;
    exit;
}

/** robots.txt — her şey açık, yalnızca yönetim uçları kapalı. */
function sm_seo_robots(): void
{
    $base = sm_seo_base();
    $t  = "User-agent: *\n";
    $t .= "Allow: /\n";
    $t .= "Disallow: /api.php?action=admin-list\n";
    $t .= "Disallow: /api.php?action=diag\n";
    $t .= "Disallow: /.docmind-tmp/\n";
    $t .= "\nSitemap: " . $base . "/sitemap.xml\n";
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, max-age=86400');
    echo $t;
    exit;
}

/** Paylaşım kartı görseli (1200x630). GD yoksa SVG döner. */
function sm_seo_og_image(): void
{
    $title = 'DocMind Store';
    $sub = 'Free software | Windows, macOS, Linux, Android';
    try {
        $id = (int)($_GET['id'] ?? 0);
        $row = $id > 0
            ? sm_one('SELECT title,version,category,platforms FROM apps WHERE id=? AND status=1', [$id])
            : null;
        if ($row !== null) {
            $title = (string)$row['title'];
            $sub = 'v' . $row['version'] . ' · ' . $row['category']
                 . ($row['platforms'] !== '' ? ' · ' . strtoupper(str_replace(',', ' · ', (string)$row['platforms'])) : '');
        }
    } catch (Throwable $e) { /* yoksay: genel kart */ }

    header('Cache-Control: public, max-age=86400');
    if (!function_exists('imagecreatetruecolor')) {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="630" viewBox="0 0 1200 630">'
             . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
             . '<stop offset="0" stop-color="#12c2c2"/><stop offset="1" stop-color="#0fae7d"/></linearGradient></defs>'
             . '<rect width="1200" height="630" fill="#ffffff"/>'
             . '<rect width="1200" height="10" fill="url(#g)"/>'
             . '<rect x="70" y="230" width="110" height="110" rx="26" fill="url(#g)"/>'
             . '<text x="210" y="300" font-family="Arial,Helvetica,sans-serif" font-size="58" font-weight="bold" fill="#082b27">'
             . htmlspecialchars(mb_substr($title, 0, 26) ?: 'DocMind Store', ENT_QUOTES, 'UTF-8') . '</text>'
             . '<text x="212" y="352" font-family="Arial,Helvetica,sans-serif" font-size="30" fill="#6a8c86">'
             . htmlspecialchars(mb_substr($sub, 0, 60), ENT_QUOTES, 'UTF-8') . '</text>'
             . '<text x="70" y="560" font-family="Arial,Helvetica,sans-serif" font-size="30" fill="#0fae7d">store.docmindhq.com</text>'
             . '</svg>';
        header('Content-Type: image/svg+xml; charset=utf-8');
        echo $svg;
        exit;
    }

    $w = 1200; $h = 630;
    $im = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($im, 255, 255, 255);
    $ink   = imagecolorallocate($im, 8, 43, 39);
    $muted = imagecolorallocate($im, 106, 140, 134);
    $teal  = imagecolorallocate($im, 18, 194, 194);
    $emrd  = imagecolorallocate($im, 15, 174, 125);
    imagefilledrectangle($im, 0, 0, $w, $h, $white);
    for ($i = 0; $i < $w; $i++) {   // üstte turkuaz→zümrüt şerit
        $p = $i / max(1, $w - 1);
        $c = imagecolorallocate($im,
            (int)(18 + (15 - 18) * $p),
            (int)(194 + (174 - 194) * $p),
            (int)(194 + (125 - 194) * $p));
        imagefilledrectangle($im, $i, 0, $i, 14, $c);
    }
    /* Yazı tipi dosyası sunucuda garanti değil: GD'nin yerleşik fontuyla
       küçük yazıp büyütüyoruz (harfler net kalır). */
    $yazi = static function ($dst, int $x, int $y, string $text, int $font, int $rgb, float $scale) use ($im) {
        $tw = max(1, imagefontwidth($font) * strlen($text));
        $th = imagefontheight($font);
        $tmp = imagecreatetruecolor($tw, $th);
        $bg = imagecolorallocate($tmp, 255, 255, 255);
        imagefilledrectangle($tmp, 0, 0, $tw, $th, $bg);
        imagestring($tmp, $font, 0, 0, $text, imagecolorallocate($tmp, 0, 0, 0));
        imagecopyresampled($dst, $tmp, $x, $y, 0, 0,
            (int)($tw * $scale), (int)($th * $scale), $tw, $th);
        imagedestroy($tmp);
    };
    /* Renkli metin: önce siyah çizilir, sonra hedef renkle boyanır. */
    $renkli = static function (int $x, int $y, string $text, int $font, int $rgb, float $scale) use ($im) {
        $tw = max(1, imagefontwidth($font) * strlen($text));
        $th = imagefontheight($font);
        $tmp = imagecreatetruecolor($tw, $th);
        $bg = imagecolorallocate($tmp, 255, 255, 255);
        imagefilledrectangle($tmp, 0, 0, $tw, $th, $bg);
        imagestring($tmp, $font, 0, 0, $text, imagecolorallocate($tmp, 0, 0, 0));
        $tw2 = (int)($tw * $scale); $th2 = (int)($th * $scale);
        imagecopyresampled($im, $tmp, $x, $y, 0, 0, $tw2, $th2, $tw, $th);
        imagedestroy($tmp);
        /* Siyahlığı hedef renge çevir */
        for ($yy = $y; $yy < $y + $th2; $yy++) {
            for ($xx = $x; $xx < $x + $tw2; $xx++) {
                $c = imagecolorat($im, $xx, $yy);
                $r = ($c >> 16) & 0xFF; $g = ($c >> 8) & 0xFF; $b = $c & 0xFF;
                $k = 255 - (int)(($r + $g + $b) / 3);          // siyahlık oranı
                if ($k <= 8) { continue; }
                $o = $k / 255;
                $nr = (int)(255 + (($rgb >> 16 & 0xFF) - 255) * $o);
                $ng = (int)(255 + (($rgb >> 8 & 0xFF) - 255) * $o);
                $nb = (int)(255 + (($rgb & 0xFF) - 255) * $o);
                imagesetpixel($im, $xx, $yy, imagecolorallocate($im, $nr, $ng, $nb));
            }
        }
        return [$tw2, $th2];
    };
    /* Logo karesi */
    imagefilledrectangle($im, 70, 210, 190, 330, $teal);
    imagefilledrectangle($im, 92, 232, 168, 308, $emrd);
    imagefilledpolygon($im, [118, 258, 118, 288, 146, 273], $ink);   // oynat üçgeni

    $ascii = static function (string $t): string {
        $m = ['ç'=>'c','ğ'=>'g','ı'=>'i','ö'=>'o','ş'=>'s','ü'=>'u','Ç'=>'C','Ğ'=>'G','İ'=>'I','Ö'=>'O','Ş'=>'S','Ü'=>'U'];
        $t = strtr($t, $m);
        return preg_replace('/[^\x20-\x7E]/', '', $t) ?? '';
    };
    $renkli(232, 232, substr($ascii($title), 0, 30), 5, 0x082b27, 3.0);
    $renkli(236, 296, substr($ascii($sub), 0, 58), 3, 0x6a8c86, 2.2);
    $renkli(70, 540, (string)(parse_url(sm_seo_base(), PHP_URL_HOST) ?: 'store.docmindhq.com'), 4, 0x0fae7d, 2.0);
    /* alt ince çizgi */
    imagefilledrectangle($im, 70, 512, 1130, 514, 0xdcefeb);
    header('Content-Type: image/png');
    imagepng($im);
    imagedestroy($im);
    exit;
}

