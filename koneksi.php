<?php
declare(strict_types=1);
/**
 * koneksi.php – konfigurasi PDO MySQL + fungsi bersama (harga, ongkir, jam aktif, upload, CSRF).
 * Dipakai oleh semua file lain. Sesuaikan DB_* di bawah dengan server Anda.
 */
const DB_HOST = '127.0.0.1';
const DB_NAME = 'sriwijaya_scent';
const DB_USER = 'root';
const DB_PASS = '';
const DB_CHARSET = 'utf8mb4';

// ---- Aturan bisnis ----
const TOKO_NAMA = 'Pindang Umak, Bukit Kecil, Palembang';
const TOKO_LAT = -2.9909;
const TOKO_LNG = 104.7465;
const JAM_BUKA = 9;                // 09:00 WIB
const JAM_TUTUP = 16;              // 16:00 WIB
const ONGKIR_GRATIS_KM = 5.0;      // <= 5 km gratis
const ONGKIR_FLAT = 5000;          // > 5 km: tambah Rp 5.000
const DISKON_BELANJA_MIN = 100000; // subtotal decant > Rp 100.000
const DISKON_BELANJA_NILAI = 5000; // otomatis potong Rp 5.000
const BONUS_MIN = 250000;          // subtotal decant > Rp 250.000 = bonus 2 decant 2 ml
const KECEPATAN_KURIR_KMH = 25.0;  // dasar perhitungan ETA
const FAKTOR_JALAN = 1.3;          // jarak garis lurus x 1.3 = perkiraan jarak jalan
const METODE_BAYAR = [
    'Transfer Bank (BCA / Mandiri / BRI)',
    'QRIS / E-Wallet (DANA, OVO, GoPay, ShopeePay)',
    'COD',
    'Google Checkout / Google Pay',
];
const BOTOL = [
    ['nama' => 'Botol Kaca Standar', 'biaya' => 0],
    ['nama' => 'Upgrade Travel Spray Kaca Tebal', 'biaya' => 3000],
    ['nama' => 'Upgrade Botol Metal Putar / Lipstick Luxury', 'biaya' => 5000],
];
const TIER_HARGA = [
    'A' => [1 => 25000, 2 => 41000, 3 => 48000, 5 => 75000, 10 => 180000, 15 => 280000],
    'B' => [1 => 12000, 2 => 22000, 3 => 30000, 5 => 50000, 10 => 110000, 15 => 150000],
    'C' => [1 => 10000, 2 => 18000, 3 => 26000, 5 => 42000, 10 => 90000, 15 => 130000],
    'D' => [1 => 8000, 2 => 15000, 3 => 20000, 5 => 30000, 10 => 75000, 15 => 100000],
];
const SEMPROT = [
    1 => '≈ 12–15x semprot · Coba wangi 2–3 hari', 2 => '≈ 25–30x semprot · Pakai ±1 minggu',
    3 => '≈ 40–45x semprot · Pakai ±10 hari', 5 => '≈ 70–75x semprot · Pakai 2–3 minggu',
    10 => '≈ 140–150x semprot · Pakai >1 bulan', 15 => '≈ 210x semprot · Travel size awet',
];

const DISCOVERY_TIER = ['C', 'D']; // Discovery Set hanya untuk parfum lokal (Tier C & D)

date_default_timezone_set('Asia/Jakarta');
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $env = getenv('SS_DSN'); // hanya untuk pengujian otomatis; kosongkan di produksi
    $dsn = $env ?: sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, DB_CHARSET);
    $pdo = new PDO($dsn, $env ? null : DB_USER, $env ? null : DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

// ---------------------------------------------------------------- umum
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function rp($n): string { return 'Rp ' . number_format((float)$n, 0, ',', '.'); }
function json_out(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function redirect(string $url): never { header('Location: ' . $url); exit; }
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}
function csrf_ok(): bool
{
    $t = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    return is_string($t) && $t !== '' && hash_equals($_SESSION['csrf'] ?? '', $t);
}
function csrf_wajib(bool $json = false): void
{
    if (!csrf_ok()) {
        if ($json) {
            json_out(['ok' => false, 'err' => 'Sesi kedaluwarsa. Muat ulang halaman.'], 419);
        }
        http_response_code(419);
        exit('Token keamanan tidak valid. Muat ulang halaman.');
    }
}
function user_login(string $role): ?array
{
    $id = $_SESSION[$role . '_id'] ?? null;
    if (!$id) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND role = ? AND aktif = 1');
    $st->execute([$id, $role]);
    return $st->fetch() ?: null;
}
/** Proses form login; return pesan error atau null. */
function proses_login(string $role): ?string
{
    csrf_wajib();
    $st = db()->prepare('SELECT * FROM users WHERE username = ? AND role = ? AND aktif = 1');
    $st->execute([trim((string)($_POST['username'] ?? '')), $role]);
    $u = $st->fetch();
    if ($u && password_verify((string)($_POST['password'] ?? ''), $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION[$role . '_id'] = (int)$u['id'];
        redirect($_SERVER['PHP_SELF']);
    }
    usleep(600000);
    return 'Username atau password salah.';
}
function logout_role(string $role): never
{
    unset($_SESSION[$role . '_id']);
    redirect($_SERVER['PHP_SELF']);
}

// ---------------------------------------------------------- pengaturan
function pengaturan(): array
{
    static $c = null;
    if ($c === null) {
        $c = db()->query('SELECT * FROM pengaturan WHERE id = 1')->fetch() ?: [
            'nama_toko' => 'Sriwijaya Scent', 'wa_admin' => '', 'instagram_url' => '', 'shopee_url' => '',
            'rekening_teks' => '', 'min_belanja' => 15000, 'min_qty' => 1, 'max_km' => 25, 'discovery_harga' => 60000, 'discovery_aktif' => 1,
        ];
    }
    return $c;
}

// ------------------------------------------------- jam aktif pengiriman
function jam_status(?DateTimeInterface $now = null): array
{
    $now = $now ?: new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $jam = (int)$now->format('G') + (int)$now->format('i') / 60;
    $aktif = $jam >= JAM_BUKA && $jam < JAM_TUTUP;
    return [
        'aktif' => $aktif,
        'teks' => $aktif
            ? '🟢 Jam Aktif Pengiriman (09:00–16:00 WIB) — Pesanan langsung diantar hari ini'
            : '🕒 Di Luar Jam Aktif Kirim (09:00–16:00 WIB) — Pesanan ditampung & dikirim besok jam 09:00',
        'wib' => $now->format('H:i'),
    ];
}

// ------------------------------------------------------ jarak & ongkir
function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371.0088;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1, sqrt($a)));
}
function hitung_ongkir(float $km): int { return $km <= ONGKIR_GRATIS_KM ? 0 : ONGKIR_FLAT; }
function hitung_eta(float $kmLurus): int
{
    return (int)ceil(($kmLurus * FAKTOR_JALAN) / KECEPATAN_KURIR_KMH * 60) + 2;
}

// --------------------------------------------------------------- produk
function json_arr($v): array
{
    $d = is_string($v) ? json_decode($v, true) : $v;
    return is_array($d) ? $d : [];
}
function muat_produk(): array
{
    $rows = db()->query('SELECT * FROM produk ORDER BY id')->fetchAll();
    foreach ($rows as &$p) {
        foreach (['vibe', 'notes', 'lingkungan', 'gender', 'ukuran', 'harga_custom'] as $k) {
            $p[$k] = json_arr($p[$k] ?? '[]');
        }
        $p['ukuran'] = array_map('intval', $p['ukuran']);
        foreach (['id', 'harga_fb', 'stok_ml', 'modal_per_ml', 'modal_fb', 'time_est', 'fb_aktif', 'sold_out', 'sealed', 'preloved', 'harga_flash_sale'] as $k) {
            $p[$k] = (int)$p[$k];
        }
        $p['hype'] = (float)$p['hype'];
    }
    return $rows;
}
/** Harga ukuran baku (tabel tier x hype, atau harga custom Admin). 0 bila ukuran itu tidak punya harga. */
function harga_titik(array $p, int $ml): int
{
    $c = $p['harga_custom'] ?? [];
    if (isset($c[(string)$ml]) && (int)$c[(string)$ml] > 0) {
        return (int)$c[(string)$ml];
    }
    $tbl = TIER_HARGA[$p['tier']] ?? TIER_HARGA['C'];
    return (int)(round(($tbl[$ml] ?? 0) * (float)$p['hype'] / 1000) * 1000);
}
/** Titik harga ukuran baku yang dijual produk ini: ml => harga normal (urut naik). */
function titik_harga(array $p): array
{
    $out = [];
    foreach ($p['ukuran'] as $u) {
        $u = (int)$u;
        if ($u > 0 && ($h = harga_titik($p, $u)) > 0) { $out[$u] = $h; }
    }
    ksort($out);
    return $out;
}
/**
 * Harga dasar per 1 ml: diambil dari (harga 10 ml / 10) sesuai Tier produk (atau harga custom 10 ml).
 * Jika produk tidak punya ukuran decant sama sekali (kosong), mengembalikan 0.
 */
function harga_per_ml_dasar(array $p): float
{
    $c = $p['harga_custom'] ?? [];
    if (isset($c['10']) && (int)$c['10'] > 0) {
        return (int)$c['10'] / 10;
    }
    if (empty($p['ukuran'])) {
        return 0.0;
    }
    $tbl = TIER_HARGA[$p['tier']] ?? TIER_HARGA['C'];
    $h10 = round(($tbl[10] ?? 0) * (float)$p['hype'] / 1000) * 1000;
    return $h10 > 0 ? $h10 / 10 : 0.0;
}
/** Batas bawah ml yang boleh dipilih pembeli (1 ml jika produk dijual decant). */
function ml_min(array $p): int
{
    return harga_per_ml_dasar($p) > 0 ? 1 : 0;
}
/** Batas atas ml: maksimal 50 ml, dibatasi sisa cairan. 0 = tidak bisa dibeli per ml. */
function ml_maks(array $p): int
{
    if ($p['sold_out'] || harga_per_ml_dasar($p) <= 0) {
        return 0;
    }
    $maks = min(50, (int)$p['stok_ml']);
    return $maks >= 1 ? $maks : 0;
}
function ml_valid(array $p, int $ml): bool
{
    $mx = ml_maks($p);
    return $mx > 0 && $ml >= 1 && $ml <= $mx;
}
/**
 * Harga decant untuk 1–50 ml: (harga 10 ml / 10) * ml.
 */
function harga_ukuran(array $p, int $ml): int
{
    if ($ml <= 0) {
        return 0;
    }
    $perMl = harga_per_ml_dasar($p);
    if ($perMl <= 0) {
        return 0;
    }
    return (int)round($perMl * $ml);
}
function harga_fb(array $p): int
{
    $c = $p['harga_custom'] ?? [];
    return isset($c['FB']) && (int)$c['FB'] > 0 ? (int)$c['FB'] : (int)$p['harga_fb'];
}
/** Ukuran yang bisa dibeli: angka ml (1..ml_maks) dan 'FB'. */
function ukuran_tersedia(array $p): array
{
    if ($p['sold_out']) {
        return [];
    }
    $out = [];
    $mx = ml_maks($p);
    for ($ml = 1; $ml <= $mx; $ml++) {
        if (harga_ukuran($p, $ml) > 0) {
            $out[] = $ml;
        }
    }
    if ($p['fb_aktif'] && harga_fb($p) > 0) {
        $out[] = 'FB';
    }
    return $out;
}
function harga_referensi(array $p): int
{
    $ml = array_values(array_filter(ukuran_tersedia($p), 'is_int'));
    if (!$ml) {
        return 0;
    }
    return harga_efektif($p, in_array(5, $ml, true) ? 5 : (in_array(3, $ml, true) ? 3 : $ml[0]));
}

// ------------------------------------------------------ flash sale & discovery set
/** Flash sale aktif bila harga promo diisi dan waktu sekarang (WIB) < batas_flash_sale. */
function flash_aktif(array $p): bool
{
    return (int)($p['harga_flash_sale'] ?? 0) > 0 && !empty($p['batas_flash_sale']) && (string)$p['batas_flash_sale'] > date('Y-m-d H:i:s');
}
function flash_sisa_detik(array $p): int
{
    return flash_aktif($p) ? max(0, strtotime((string)$p['batas_flash_sale']) - time()) : 0;
}
/** Ukuran acuan promo: 10 ml bila ada, lalu 5 ml, jika tidak ukuran terkecil. */
function ukuran_acuan(array $p): int
{
    return in_array(10, $p['ukuran'], true) ? 10 : (in_array(5, $p['ukuran'], true) ? 5 : (int)min($p['ukuran'] ?: [1]));
}
/**
 * Harga yang DIBAYAR pembeli. Harga flash sale = harga promo untuk ukuran acuan;
 * ukuran lain mendapat potongan dengan persentase yang sama. Full Bottle tidak ikut promo.
 */
function harga_efektif(array $p, int $ml): int
{
    $normal = harga_ukuran($p, $ml);
    if ($ml <= 0 || !flash_aktif($p)) {
        return $normal;
    }
    $acuan = harga_ukuran($p, ukuran_acuan($p));
    $promo = (int)$p['harga_flash_sale'];
    if ($acuan <= 0 || $promo >= $acuan) {
        return $normal;
    }
    return max(1000, (int)(round($normal * $promo / $acuan / 1000) * 1000));
}
/** Parfum yang boleh dipilih untuk Paket Discovery Set: Tier C/D (lokal) dan tersedia dalam ukuran 2 ml. */
function discovery_layak(array $p): bool
{
    return in_array($p['tier'], DISCOVERY_TIER, true) && !$p['preloved'] && !$p['sealed'] && in_array(2, ukuran_tersedia($p), true);
}
/** Teks baris item pesanan (produk biasa atau Discovery Set). */
function item_label(array $i): string
{
    if (($i['tipe'] ?? 'produk') === 'discovery') {
        $n = array_map(fn($x) => $x['nama'] ?? '', json_arr($i['detail_json'] ?? '[]'));
        return 'Paket Discovery Set (3 × 2 ml): ' . implode(', ', $n);
    }
    return $i['nama_snapshot'] . ' (' . ((int)$i['ukuran_ml'] ? (int)$i['ukuran_ml'] . ' ml' : 'Full Bottle') . ')';
}

// --------------------------------------------------------------- upload
function simpan_upload(?array $f, string $sub, int $maxByte = 3145728): ?string
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > $maxByte) {
        throw new RuntimeException('Upload gagal atau file lebih dari ' . round($maxByte / 1048576) . ' MB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
    if (!$ext) {
        throw new RuntimeException('Format file harus JPG, PNG, atau WEBP.');
    }
    $dir = __DIR__ . '/uploads/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Folder upload tidak bisa dibuat.');
    }
    $nama = bin2hex(random_bytes(10)) . '.' . $ext;
    $ok = is_uploaded_file($f['tmp_name']) ? move_uploaded_file($f['tmp_name'], "$dir/$nama") : copy($f['tmp_name'], "$dir/$nama");
    if (!$ok) {
        throw new RuntimeException('File tidak bisa disimpan.');
    }
    return "uploads/$sub/$nama";
}
function kode_order(PDO $db): string
{
    do {
        $k = 'SS-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        $st = $db->prepare('SELECT 1 FROM pesanan WHERE kode = ?');
        $st->execute([$k]);
    } while ($st->fetchColumn());
    return $k;
}
const STATUS_LABEL = [1 => 'Menunggu Konfirmasi Pembayaran', 2 => 'Admin Sedang Meracik Decant', 3 => 'Pengirim Sedang di Jalan', 4 => 'Pesanan Selesai & Bukti Diterima', 9 => 'Pesanan Ditolak'];
function wa_link(string $no, string $teks = ''): string
{
    $no = preg_replace('/\D/', '', $no);
    if (str_starts_with($no, '0')) {
        $no = '62' . substr($no, 1);
    }
    return 'https://wa.me/' . $no . ($teks !== '' ? '?text=' . rawurlencode($teks) : '');
}
function ikon_ig(): string { return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1" fill="currentColor"/></svg>'; }
function ikon_shopee(): string { return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 8h14l-1 12H6L5 8z"/><path d="M9 8a3 3 0 0 1 6 0"/></svg>'; }

// ------------------------------------------------------ tata letak panel (admin / keuangan / kurir)
function panel_awal(string $judul, string $nav = '', bool $peta = false): void
{
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($judul) . '</title>';
    if ($peta) {
        echo '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">';
    }
    echo '<style>:root{--bg:#0c1018;--cd:#141b28;--bd:#26324a;--tx:#ebe8df;--mu:#8e99ad;--g:#d4af37;color-scheme:dark}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.5 system-ui,Segoe UI,sans-serif}'
        . 'a{color:var(--g)}h1,h2,h3{font-family:Georgia,serif;margin:.3em 0}.mu{color:var(--mu)}.kecil{font-size:.8rem}main{max-width:1150px;margin:0 auto;padding:12px 14px 60px}'
        . '.top{display:flex;gap:6px;flex-wrap:wrap;align-items:center;padding:10px 14px;border-bottom:1px solid var(--bd);position:sticky;top:0;background:var(--bg);z-index:5}.top a{text-decoration:none;border:1px solid var(--bd);border-radius:8px;padding:.3rem .7rem;color:var(--tx)}.top a.on,.top a:hover{border-color:var(--g);color:var(--g)}'
        . '.card{background:var(--cd);border:1px solid var(--bd);border-radius:10px;padding:12px;margin:10px 0}.grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(300px,1fr))}.row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.rr{display:flex;justify-content:space-between;gap:8px}'
        . '.btn{background:var(--g);color:#1a1405;border:0;border-radius:8px;padding:.45rem .85rem;font-weight:600;cursor:pointer}.btn.r{background:#b3261e;color:#fff}.btn2{background:none;color:var(--tx);border:1px solid var(--bd);border-radius:8px;padding:.3rem .65rem;cursor:pointer}'
        . 'input,select,textarea{width:100%;background:#0c1018;color:var(--tx);border:1px solid var(--bd);border-radius:8px;padding:.4rem .6rem;font:inherit}input[type=checkbox],input[type=radio]{width:auto}label{display:block;font-size:.78rem;color:var(--mu)}'
        . '.bdg{display:inline-block;font-size:.7rem;padding:.1rem .5rem;border-radius:99px;border:1px solid var(--bd);color:var(--mu)}.ok{color:#8ee6ae}.bad{color:#ff8a80}.flash{background:#12301f;border:1px solid #2e7d4f;color:#8ee6ae;padding:8px 12px;border-radius:8px;margin:8px 0}.flash.e{background:#3a1512;border-color:#8a3030;color:#ff8a80}'
        . '.peta{height:300px;border-radius:10px;border:1px solid var(--bd);margin:8px 0}table{width:100%;border-collapse:collapse}th,td{border-bottom:1px solid var(--bd);padding:6px;text-align:left;vertical-align:top}.thumb{width:56px;height:56px;object-fit:cover;border-radius:6px;background:var(--bd)}'
        . '@media print{.top,.btn,.btn2{display:none}body{background:#fff;color:#000}.card{border-color:#999;background:#fff}}</style></head><body>';
    echo '<div class="top"><b style="color:var(--g)">Sriwijaya Scent</b>' . $nav . '</div><main>';
    if (!empty($_SESSION['flash'])) {
        [$tipe, $msg] = $_SESSION['flash']; unset($_SESSION['flash']);
        echo '<div class="flash' . ($tipe === 'e' ? ' e' : '') . '">' . h($msg) . '</div>';
    }
}
function panel_akhir(): void { echo '</main></body></html>'; }
function flash(string $msg, string $tipe = 'ok'): void { $_SESSION['flash'] = [$tipe, $msg]; }
function form_login(string $judul, ?string $err): void
{
    panel_awal($judul);
    echo '<div class="card" style="max-width:360px;margin:40px auto"><h2>' . h($judul) . '</h2>' . ($err ? '<div class="flash e">' . h($err) . '</div>' : '')
        . '<form method="post"><input type="hidden" name="aksi" value="login"><input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">'
        . '<label>Username</label><input name="username" autocomplete="username" required><label style="margin-top:8px">Password</label><input type="password" name="password" autocomplete="current-password" required>'
        . '<button class="btn" style="width:100%;margin-top:12px">Masuk</button></form><p class="kecil mu"><a href="index.php">← Kembali ke toko</a></p></div>';
    panel_akhir();
}