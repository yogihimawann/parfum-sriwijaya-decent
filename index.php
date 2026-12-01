<?php
declare(strict_types=1);
/**
 * index.php – halaman pembeli (TANPA login), tampilan Butik Premium (style.css) + PWA.
 * Katalog + filter (termasuk filter per Brand), pencarian (parser sama dengan AI),
 * Paket Discovery Set, Flash Sale + countdown, AI Scent Advisor, bandingkan,
 * review bintang + foto, keranjang slide-over + peta Leaflet, lacak pesanan, chat preloved.
 */
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/ai_advisor.php';

const WA_TOKO = '6282179618320'; // tombol "Hubungi WhatsApp" (permanen)

$db = db();
$set = pengaturan();
$aksi = (string)($_GET['aksi'] ?? $_POST['aksi'] ?? '');

// =============================================================== API kecil (JSON)
function detail_pesanan(PDO $db, array $o): array
{
    $it = $db->prepare('SELECT nama_snapshot, ukuran_ml, qty, jenis_botol, tipe, detail_json FROM pesanan_item WHERE pesanan_kode = ?');
    $it->execute([$o['kode']]);
    $items = array_map(fn($i) => ['label' => item_label($i), 'qty' => (int)$i['qty']], $it->fetchAll());
    $kurir = null;
    if ((int)$o['status'] === 3 && $o['kurir_id']) {
        $k = $db->prepare('SELECT nama, no_wa, foto_profil, plat_nomor FROM users WHERE id = ?');
        $k->execute([$o['kurir_id']]);
        if ($r = $k->fetch()) {
            $kurir = [
                'nama' => $r['nama'],
                'plat' => $r['plat_nomor'],
                'foto' => $r['foto_profil'],
                'wa' => wa_link((string)$r['no_wa'], 'Halo kak, saya pemesan ' . $o['kode']),
                'lat' => $o['kurir_lat'] !== null ? (float)$o['kurir_lat'] : null,
                'lng' => $o['kurir_lng'] !== null ? (float)$o['kurir_lng'] : null,
                'eta' => $o['eta_menit'] !== null ? (int)$o['eta_menit'] : null,
                'update' => $o['kurir_update'] ? max(0, time() - strtotime((string)$o['kurir_update'])) : null,
            ];
        }
    }
    return [
        'kode' => $o['kode'],
        'status' => (int)$o['status'],
        'status_label' => STATUS_LABEL[(int)$o['status']] ?? '',
        'total' => (int)$o['total'],
        'ongkir' => (int)$o['ongkir'],
        'jarak' => (float)$o['jarak_km'],
        'jam' => $o['keterangan_jam'],
        'dibuat' => $o['dibuat_pada'],
        'items' => $items,
        'lat' => (float)$o['lat'],
        'lng' => (float)$o['lng'],
        'kurir' => $kurir,
        'bukti_terima' => (int)$o['status'] === 4 ? $o['bukti_terima'] : null,
    ];
}
if ($aksi === 'lacak' || $aksi === 'track') {
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 4) { json_out(['ok' => false, 'err' => 'Masukkan nomor HP atau kode pesanan.']); }
    $st = $db->prepare('SELECT * FROM pesanan WHERE kode = ?');
    $st->execute([strtoupper($q)]);
    if ($o = $st->fetch()) { json_out(['ok' => true, 'mode' => 'detail', 'pesanan' => detail_pesanan($db, $o)]); }
    $telp = preg_replace('/\D/', '', $q);
    if (str_starts_with($telp, '0')) { $telp = '62' . substr($telp, 1); }
    if ($aksi === 'lacak' && strlen($telp) >= 10) {
        $st = $db->prepare('SELECT kode, status, total, dibuat_pada FROM pesanan WHERE telepon = ? ORDER BY dibuat_pada DESC LIMIT 10');
        $st->execute([$telp]);
        $rows = $st->fetchAll();
        foreach ($rows as &$r) { $r['status_label'] = STATUS_LABEL[(int)$r['status']] ?? ''; }
        json_out(['ok' => true, 'mode' => 'list', 'daftar' => $rows]);
    }
    json_out(['ok' => false, 'err' => 'Pesanan tidak ditemukan.']);
}
if ($aksi === 'review_list') {
    $st = $db->prepare('SELECT nama, rating, komentar, foto_review, dibuat_pada FROM review WHERE produk_id = ? ORDER BY id DESC LIMIT 30');
    $st->execute([(int)($_GET['id'] ?? 0)]);
    json_out(['ok' => true, 'review' => $st->fetchAll()]);
}
if ($aksi === 'review_kirim') {
    csrf_wajib(true);
    $nama = mb_substr(trim((string)($_POST['nama'] ?? '')), 0, 60);
    $kom = mb_substr(trim((string)($_POST['komentar'] ?? '')), 0, 500);
    $rat = (int)($_POST['rating'] ?? 0);
    $pid = (int)($_POST['produk_id'] ?? 0);
    $ada = $db->prepare('SELECT 1 FROM produk WHERE id = ?'); $ada->execute([$pid]);
    if ($nama === '' || $kom === '' || $rat < 1 || $rat > 5 || !$ada->fetchColumn()) { json_out(['ok' => false, 'err' => 'Isi nama, rating 1–5, dan komentar.']); }
    $_SESSION['rv'] = array_filter($_SESSION['rv'] ?? [], fn($t) => $t > time() - 3600);
    if (count($_SESSION['rv']) >= 5) { json_out(['ok' => false, 'err' => 'Batas 5 review per jam tercapai.']); }
    try {
        $foto = simpan_upload($_FILES['foto'] ?? null, 'review', 2097152);
    } catch (RuntimeException $e) {
        json_out(['ok' => false, 'err' => $e->getMessage()]);
    }
    $_SESSION['rv'][] = time();
    $db->prepare('INSERT INTO review (produk_id,nama,rating,komentar,foto_review,dibuat_pada) VALUES (?,?,?,?,?,?)')->execute([$pid, $nama, $rat, $kom, $foto, date('Y-m-d H:i:s')]);
    json_out(['ok' => true]);
}
// ---- chat preloved (thread = sesi browser pembeli) ----
if (empty($_SESSION['thread'])) { $_SESSION['thread'] = 'T' . bin2hex(random_bytes(6)); }
if ($aksi === 'chat_ambil') {
    $st = $db->prepare('SELECT id, pengirim, pesan, nama_parfum, kondisi, harga_tawar, foto, status_deal, dibuat_pada FROM preloved_chat WHERE thread = ? ORDER BY id');
    $st->execute([$_SESSION['thread']]);
    json_out(['ok' => true, 'pesan' => $st->fetchAll()]);
}
if ($aksi === 'chat_kirim' || $aksi === 'chat_status') {
    csrf_wajib(true);
    $last = $db->prepare('SELECT status_deal FROM preloved_chat WHERE thread = ? ORDER BY id DESC LIMIT 1');
    $last->execute([$_SESSION['thread']]);
    $status = $last->fetchColumn() ?: 'nego';
    try {
        if ($aksi === 'chat_status') {
            $s = in_array($_POST['status'] ?? '', ['deal', 'batal'], true) ? $_POST['status'] : null;
            if (!$s) { json_out(['ok' => false, 'err' => 'Status tidak valid.']); }
            $db->prepare("INSERT INTO preloved_chat (thread,pengirim,pesan,status_deal,dibuat_pada) VALUES (?,'sistem',?,?,?)")
                ->execute([$_SESSION['thread'], $s === 'deal' ? 'Deal – Lanjut COD Unsri' : 'Batal / Belum Cocok', $s, date('Y-m-d H:i:s')]);
            json_out(['ok' => true]);
        }
        $pesan = mb_substr(trim((string)($_POST['pesan'] ?? '')), 0, 600);
        $np = mb_substr(trim((string)($_POST['nama_parfum'] ?? '')), 0, 120);
        $harga = (int)preg_replace('/\D/', '', (string)($_POST['harga_tawar'] ?? '0'));
        $foto = simpan_upload($_FILES['foto'] ?? null, 'chat');
        if ($pesan === '' && $np === '') { json_out(['ok' => false, 'err' => 'Tulis pesan atau isi kartu penawaran.']); }
        if ($np !== '' && $harga <= 0) { json_out(['ok' => false, 'err' => 'Isi harga yang ditawarkan.']); }
        $db->prepare("INSERT INTO preloved_chat (thread,pengirim,pesan,nama_parfum,kondisi,harga_tawar,foto,status_deal,dibuat_pada) VALUES (?,'pengguna',?,?,?,?,?,?,?)")
            ->execute([$_SESSION['thread'], $pesan ?: null, $np ?: null, mb_substr(trim((string)($_POST['kondisi'] ?? '')), 0, 80) ?: null, $np ? $harga : null, $foto, $np ? 'nego' : $status, date('Y-m-d H:i:s')]);
        json_out(['ok' => true]);
    } catch (RuntimeException $e) {
        json_out(['ok' => false, 'err' => $e->getMessage()]);
    }
}

// ============================================================ data halaman
const NCHIPS = [
    'nanas' => ['🍍 Nanas', ['pineapple'], []], 'mangga' => ['🥭 Mangga', ['mango'], []], 'apel' => ['🍏 Apel', ['apple', 'green apple'], []],
    'kelapa' => ['🥥 Kelapa', ['coconut'], []], 'tehjahe' => ['🍵 Teh & Jahe', ['tea', 'ginger'], []], 'jasmine' => ['🌸 Jasmine / Melati', ['jasmine'], []],
    'rose' => ['🌹 Rose', ['rose'], []], 'madu' => ['🍯 Madu & Tobacco', ['honey', 'tobacco'], []], 'kopi' => ['☕ Kopi & Caramel', ['coffee', 'caramel'], []],
    'pistachio' => ['🥜 Pistachio', ['pistachio'], []], 'vanilla' => ['🍦 Vanilla', ['vanilla'], []], 'oud' => ['🪵 Oud & Woody', ['oud'], ['woody']],
];
$produk = muat_produk();
ai_register_custom($produk);
$kat = $db->query('SELECT kode, nama FROM kategori ORDER BY kode')->fetchAll(PDO::FETCH_KEY_PAIR);
$rating = [];
foreach ($db->query('SELECT produk_id, AVG(rating) a, COUNT(*) n FROM review GROUP BY produk_id') as $r) {
    $rating[(int)$r['produk_id']] = ['a' => round((float)$r['a'], 1), 'n' => (int)$r['n']];
}

// Daftar brand unik untuk combo box filter brand (Mykonos, Louis Vuitton, YSL, dll.)
$brands = [];
foreach ($produk as $p) {
    $b = trim((string)($p['brand'] ?? ''));
    if ($b !== '') {
        $brands[$b] = $b;
    }
}
natcasesort($brands);

$f = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'brand' => trim((string)($_GET['brand'] ?? '')),
    'tier' => (string)($_GET['tier'] ?? ''),
    'waktu' => (string)($_GET['waktu'] ?? ''),
    'ling' => (string)($_GET['ling'] ?? ''),
    'gender' => (string)($_GET['gender'] ?? ''),
    'n' => array_values(array_intersect((array)($_GET['n'] ?? []), array_keys(NCHIPS))),
];
$pq = ai_parse($f['q']);
$daftar = array_values(array_filter($produk, function ($p) use ($f, $pq) {
    if ($f['brand'] !== '' && strcasecmp((string)$p['brand'], $f['brand']) !== 0) { return false; }
    if ($f['tier'] !== '' && $p['tier'] !== $f['tier']) { return false; }
    if (in_array($f['waktu'], ['day', 'night', 'all'], true) && $p['time_slot'] !== $f['waktu']) { return false; }
    if ($f['ling'] !== '' && !in_array($f['ling'], $p['lingkungan'], true)) { return false; }
    if ($f['gender'] !== '' && !in_array($f['gender'], $p['gender'], true)) { return false; }
    foreach ($f['n'] as $k) {
        [, $notes, $vibes] = NCHIPS[$k];
        $ok = false;
        foreach ($notes as $n) { if (ai_has_note($p, $n)) { $ok = true; } }
        foreach ($vibes as $v) { if (ai_has_vibe($p, $v)) { $ok = true; } }
        if (!$ok) { return false; }
    }
    return ai_cat_hit($p, $pq);
}));

function foto_url(array $p): ?string
{
    $id = (int)($p['id'] ?? 0);
    $exts = ['jpg', 'jpeg', 'png', 'webp', 'avif'];
    $folder = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'produk' . DIRECTORY_SEPARATOR;
    $root = realpath(__DIR__);

    $foto = trim((string)($p['foto'] ?? ''));
    if ($foto !== '') {
        if (preg_match('#^https?://#i', $foto)) {
            return $foto;
        }
        $path = parse_url(str_replace('\\', '/', $foto), PHP_URL_PATH);
        $lokal = is_string($path) ? realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim($path, '/')) : false;
        if ($root && $lokal && is_file($lokal)
            && strncasecmp($lokal, $root . DIRECTORY_SEPARATOR, strlen($root . DIRECTORY_SEPARATOR)) === 0) {
            return $foto;
        }
    }

    $namaBersih = strtolower(trim((string)($p['nama'] ?? '')));
    $brandBersih = strtolower(trim((string)($p['brand'] ?? '')));
    $brandInti = trim((string)(preg_replace('/\s*\([^)]*\)/', '', $brandBersih) ?? $brandBersih));
    $slugNama = trim((string)(preg_replace('/[^a-z0-9]+/', '-', $namaBersih) ?? ''), '-');
    $slugBrand = trim((string)(preg_replace('/[^a-z0-9]+/', '-', $brandInti) ?? ''), '-');
    $kandidat = [$slugNama, trim($slugBrand . '-' . $slugNama, '-')];

    if (str_contains($brandBersih, 'xerjoff')) {
        $kandidat[] = str_replace('xerjoff-', '', $slugNama);
    }
    if (str_contains($brandBersih, 'louis vuitton')) {
        $kandidat[] = 'lv-' . $slugNama;
    }
    $aliasNama = [
        '7-am' => '7am',
        'california-og' => 'calif-og',
        'monaco-royal' => 'monaco-royale',
        'opulince' => 'opulence',
    ];
    if (isset($aliasNama[$slugNama])) {
        $kandidat[] = $aliasNama[$slugNama];
    }
    if ($brandBersih === 'ysl' && $slugNama === 'myslf') {
        $kandidat[] = 'myself';
    }
    if ($brandBersih === 'ysl' && $slugNama === 'myslf-le-parfum') {
        $kandidat[] = 'myself-le-parfume';
    }
    if ($brandBersih === 'fragrance world' && $slugNama === 'one-self-le-parfum') {
        $kandidat[] = 'one-self';
    }
    if ($brandBersih === 'mykonos' && $slugNama === 'absolu') {
        $kandidat[] = 'cq-absolu';
    }
    $kandidat = array_values(array_unique(array_filter($kandidat)));

    foreach ($kandidat as $k) {
        foreach ($exts as $e) {
            $rel = 'uploads/produk/' . $k . '.' . $e;
            if (is_file($folder . $k . '.' . $e)) {
                return $rel;
            }
        }
        $relTanpaExt = 'uploads/produk/' . $k;
        if (is_file($folder . $k)) {
            return $relTanpaExt;
        }
    }

    if ($id > 0) {
        foreach ($exts as $e) {
            $f = 'uploads/produk/' . $id . '.' . $e;
            if (is_file($folder . $id . '.' . $e)) {
                return $f;
            }
        }
    }

    return null;
}

function avatar_hue(array $p): int { return array_sum(array_map('ord', str_split($p['brand'] . $p['nama']))) % 360; }
function avatar_ini(array $p): string
{
    $w = preg_split('/\s+/', trim($p['nama'])) ?: [];
    return mb_strtoupper(mb_substr($w[0] ?? '?', 0, 1) . mb_substr($w[1] ?? '', 0, 1));
}
function avatar_svg(array $p): string
{
    $hue = avatar_hue($p); $h2 = ($hue + 40) % 360; $id = (int)$p['id'];
    $brand = h(mb_strtoupper(mb_substr((string)$p['brand'], 0, 18)));
    return '<svg viewBox="0 0 240 168" preserveAspectRatio="xMidYMid meet" class="foto" role="img" aria-label="' . h($p['nama']) . '" style="background:linear-gradient(hsl(' . $hue . ' 35% 20%),hsl(' . $hue . ' 40% 8%))">'
        . '<defs><linearGradient id="lq' . $id . '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="hsl(' . $hue . ' 70% 62%)"/><stop offset="1" stop-color="hsl(' . $h2 . ' 65% 36%)"/></linearGradient></defs>'
        . '<ellipse cx="120" cy="152" rx="54" ry="6" fill="#000" opacity=".35"/>'
        . '<rect x="108" y="10" width="24" height="16" rx="3" fill="#d4af37"/><rect x="112" y="26" width="16" height="10" fill="#a8892a"/>'
        . '<rect x="86" y="36" width="68" height="108" rx="12" fill="url(#lq' . $id . ')" stroke="#d4af37" stroke-width="1.5"/>'
        . '<rect x="94" y="42" width="8" height="94" rx="4" fill="#fff" opacity=".18"/>'
        . '<rect x="100" y="74" width="40" height="40" rx="4" fill="#0c1018" opacity=".55" stroke="#d4af37" stroke-opacity=".6"/>'
        . '<text x="120" y="100" text-anchor="middle" font-family="Georgia,serif" font-size="20" fill="#f0d77a">' . h(avatar_ini($p)) . '</text>'
        . '<text x="120" y="164" text-anchor="middle" font-family="Georgia,serif" font-size="8" letter-spacing="2" fill="#d4af37" opacity=".85">' . $brand . '</text></svg>';
}
$js = []; $discovery = [];
foreach ($produk as $p) {
    $tersedia = ukuran_tersedia($p);
    $harga = [];
    foreach ($tersedia as $u) { $harga[(string)$u] = $u === 'FB' ? harga_fb($p) : harga_efektif($p, $u); }
    $js[$p['id']] = [
        'id' => $p['id'],
        'brand' => $p['brand'],
        'nama' => $p['nama'],
        'tier' => $kat[$p['tier']] ?? $p['tier'],
        'dupe' => $p['dupe'],
        'vibe' => array_map('ai_label_vibe', $p['vibe']),
        'notes' => array_map('ai_label_note', $p['notes']),
        'conf' => $p['notes_confidence'],
        'slot' => AI_SLOT[$p['time_slot']],
        'waktu' => $p['waktu_label'],
        'env' => implode(' / ', array_map('ucfirst', $p['lingkungan'])),
        'gender' => implode(' / ', array_map('ucfirst', $p['gender'])),
        'vs' => ai_vs_text($p),
        'harga' => $harga,
        'flash' => flash_aktif($p),
        'rating' => $rating[$p['id']] ?? ['a' => 0, 'n' => 0],
        'foto' => foto_url($p),
        'hue' => avatar_hue($p),
        'ini' => avatar_ini($p),
        'pts' => (object)titik_harga($p),
        'perMl' => harga_per_ml_dasar($p),
        'mlMin' => ml_min($p),
        'mlMax' => ml_maks($p),
        'fb' => in_array('FB', $tersedia, true) ? harga_fb($p) : 0,
        'fPromo' => flash_aktif($p) ? (int)$p['harga_flash_sale'] : 0,
        'fAcuan' => flash_aktif($p) ? harga_ukuran($p, ukuran_acuan($p)) : 0,
    ];
    if (discovery_layak($p)) {
        $discovery[] = [
            'id' => $p['id'],
            'brand' => $p['brand'],
            'nama' => $p['nama'],
            'tier' => $kat[$p['tier']] ?? $p['tier'],
            'cat' => implode(', ', array_map('ai_label_vibe', array_slice($p['vibe'], 0, 3))),
        ];
    }
}
$jam = jam_status();
$cfg = [
    'csrf' => csrf_token(),
    'produk' => $js,
    'toko' => [TOKO_LAT, TOKO_LNG],
    'tokoNama' => TOKO_NAMA,
    'botol' => BOTOL,
    'metode' => METODE_BAYAR,
    'rek' => (string)$set['rekening_teks'],
    'semprot' => SEMPROT,
    'maxKm' => (float)$set['max_km'],
    'minBelanja' => (int)$set['min_belanja'],
    'discovery' => ['aktif' => (bool)(int)$set['discovery_aktif'], 'harga' => (int)$set['discovery_harga'], 'eligible' => $discovery],
    'jamBuka' => JAM_BUKA,
    'jamTutup' => JAM_TUTUP,
    'teksAktif' => jam_status(new DateTimeImmutable('2026-01-01 12:00', new DateTimeZone('Asia/Jakarta')))['teks'],
    'teksTutup' => jam_status(new DateTimeImmutable('2026-01-01 20:00', new DateTimeZone('Asia/Jakarta')))['teks'],
];
$ig = $set['instagram_url'] ? '<a href="' . h($set['instagram_url']) . '" target="_blank" rel="noopener" title="Instagram" aria-label="Instagram">' . ikon_ig() . '</a>' : '<span title="Instagram segera hadir">' . ikon_ig() . '</span>';
$sp = $set['shopee_url'] ? '<a href="' . h($set['shopee_url']) . '" target="_blank" rel="noopener" title="Shopee" aria-label="Shopee">' . ikon_shopee() . '</a>' : '<span title="Shopee: Segera Hadir">' . ikon_shopee() . '</span><span class="kecil mu" style="border:0;width:auto">Shopee: Segera Hadir</span>';
?>
<!DOCTYPE html>
<html lang="id"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= h($set['nama_toko']) ?> – Unsri Decant Hub</title>
<meta name="description" content="Butik parfum decant, full bottle, dan preloved di sekitar Universitas Sriwijaya.">
<!-- PWA -->
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#0c1018">
<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><meta name="apple-mobile-web-app-title" content="Sriwijaya Scent">
<link rel="apple-touch-icon" href="icons/icon-192.png"><link rel="icon" type="image/png" href="icons/icon-192.png">
<script>
if ('serviceWorker' in navigator) { addEventListener('load', () => navigator.serviceWorker.register('sw.js').catch(() => {})); }
let tundaPasang = null;
addEventListener('beforeinstallprompt', e => { e.preventDefault(); tundaPasang = e; const b = document.getElementById('btnInstall'); if (b) b.style.display = 'inline-flex'; });
</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&display=swap">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<link rel="stylesheet" href="style.css">
<style>
.fab{bottom:calc(16px + env(safe-area-inset-bottom,0px))}
.fab-wa{position:fixed;right:16px;bottom:calc(72px + env(safe-area-inset-bottom,0px));z-index:30;display:inline-flex;align-items:center;gap:8px;padding:.72rem 1.1rem;border-radius:99px;font:700 .88rem var(--sans);color:#06260f;text-decoration:none;background:linear-gradient(135deg,#7bf3a8,#25d366 55%,#128c4a);box-shadow:0 10px 24px -8px #25d366aa;transition:transform .25s var(--ease),box-shadow .25s var(--ease)}
.fab-wa:hover{transform:translateY(-2px);box-shadow:0 14px 28px -8px #25d366}
.fab-wa svg{flex:none}
.bar{bottom:calc(132px + env(safe-area-inset-bottom,0px))}
@media (max-width:420px){.fab-wa span{display:none}.fab-wa{padding:.8rem}}
.produk .media{background:var(--navy-700)}
.beli-ml{display:flex;flex-direction:column;gap:6px;margin-top:6px}
.harga-live{min-height:2.7em}.harga-live b{font:700 1.2rem var(--serif);color:var(--gold-2)}.harga-live.err{color:var(--bad)}
.item-r{display:flex;gap:10px;align-items:flex-start}
.thumb-c{width:58px;height:58px;border-radius:10px;overflow:hidden;flex:none;border:1px solid var(--navy-600);background:var(--navy-700);object-fit:cover;display:block}
.thumb-c svg{width:100%;height:100%;display:block}
</style>
</head><body>
<header class="site-head"><div>
 <a class="brand" href="index.php"><span class="logo">S</span><div><b><?= h($set['nama_toko']) ?></b><span>Unsri Decant Hub</span></div></a>
 <div id="jamBadge" class="jam <?= $jam['aktif'] ? 'ya' : 'tdk' ?>" role="status"><?= h($jam['teks']) ?></div>
 <div class="row"><span class="row social"><?= $ig ?><?= $sp ?></span>
  <button class="btn2" id="btnInstall" style="display:none" onclick="pasangApp()">⬇ Install Aplikasi</button>
  <button class="btn" onclick="bukaKeranjang()" aria-label="Buka keranjang">🛒 Keranjang (<span id="cartN">0</span>)</button></div>
</div></header>

<section class="hero"><div class="hero-in">
 <span class="eyebrow">Butik Parfum Decant · Universitas Sriwijaya</span>
 <h2>Wangi Mewah untuk Setiap <em>Momenmu</em></h2>
 <p>Koleksi <?= count($produk) ?> parfum pilihan, dari niche hingga lokal favorit, tersedia mulai 1 ml. Kurasi karakter aroma, notes, dan waktu pakai yang jujur, lengkap dengan AI Scent Advisor yang membantu memilih wangi paling tepat.</p>
 <div class="row"><a class="btn btn-lg" href="#katalog" onclick="pilihTab('katalog')">Belanja Sekarang</a><button class="btn-ghost btn-lg" onclick="pilihTab('ai')">🤖 Tanya AI Parfum</button></div>
 <div class="trust"><span><b>Gratis ongkir</b> ≤ 5 km dari <?= h(TOKO_NAMA) ?></span><span><b>Decant</b> 1–50 ml</span><span><b>Antar</b> 09:00–16:00 WIB</span><span><b>Diskon</b> belanja decant &gt; Rp 100.000</span></div>
</div></section>

<main>
<nav class="tab"><button class="btn2 on" data-t="katalog">Katalog</button><button class="btn2" data-t="ai">🤖 AI Scent Advisor</button><button class="btn2" data-t="preloved">Jual Parfum (Preloved/Segel)</button><button class="btn2" data-t="lacak">Pesanan Saya</button></nav>

<section id="katalog" class="sec on">
 <?php if ((int)$set['discovery_aktif'] && $discovery): ?>
 <div class="disc card" id="discovery">
  <div><span class="eyebrow">Paket Discovery Set</span><h2>Coba 3 Wangi, Satu Harga</h2><p>Pilih bebas <b>3 parfum berbeda</b> dari koleksi <b>lokal (Tier C &amp; D)</b> dalam ukuran <b>2 ml</b>. Cara termudah menemukan signature scent-mu sebelum membeli ukuran besar.</p></div>
  <div class="row" style="gap:18px"><div class="harga" style="flex-direction:column;align-items:flex-start"><b><?= rp($set['discovery_harga']) ?></b><span class="kecil mu">per paket · 3 × 2 ml</span></div><button class="btn btn-lg" onclick="bukaDiscovery()">Pilih 3 Parfum</button></div>
 </div>
 <?php endif; ?>
 <div class="judul"><h2>Katalog Parfum</h2><span class="mu kecil"><?= count($daftar) ?> dari <?= count($produk) ?> parfum</span></div>
 <form method="get" class="card" id="fKat">
  <div class="row"><input name="q" value="<?= h($f['q']) ?>" placeholder="Cari: fresh nanas, green apple, dupe LV Symphony, cowok malam…" style="flex:1;min-width:220px"><button class="btn">Cari</button><a class="btn2" href="index.php">Reset</a></div>
  <div class="row" style="margin-top:8px">
   <select name="brand" onchange="this.form.submit()" style="width:auto">
    <option value="">Semua brand</option>
    <?php foreach ($brands as $b): ?>
     <option value="<?= h($b) ?>" <?= strcasecmp($f['brand'], $b) === 0 ? 'selected' : '' ?>><?= h($b) ?></option>
    <?php endforeach; ?>
   </select>
   <select name="tier" onchange="this.form.submit()" style="width:auto"><option value="">Semua kategori</option><?php foreach ($kat as $k => $n): ?><option value="<?= h($k) ?>" <?= $f['tier'] === $k ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?></select>
   <select name="waktu" onchange="this.form.submit()" style="width:auto"><option value="">Waktu: semua</option><option value="day" <?= $f['waktu'] === 'day' ? 'selected' : '' ?>>Day (siang)</option><option value="night" <?= $f['waktu'] === 'night' ? 'selected' : '' ?>>Night (malam)</option><option value="all" <?= $f['waktu'] === 'all' ? 'selected' : '' ?>>All-rounder</option></select>
   <select name="ling" onchange="this.form.submit()" style="width:auto"><option value="">Lingkungan: semua</option><option value="indoor" <?= $f['ling'] === 'indoor' ? 'selected' : '' ?>>Indoor</option><option value="outdoor" <?= $f['ling'] === 'outdoor' ? 'selected' : '' ?>>Outdoor</option></select>
   <select name="gender" onchange="this.form.submit()" style="width:auto"><option value="">Gender: semua</option><?php foreach (['masculine', 'feminine', 'unisex'] as $g): ?><option value="<?= $g ?>" <?= $f['gender'] === $g ? 'selected' : '' ?>><?= ucfirst($g) ?></option><?php endforeach; ?></select>
  </div>
  <div class="kecil mu" style="margin:10px 0 4px">Pilih Notes Populer (beberapa tombol harus terpenuhi semua):</div>
  <div class="row"><?php foreach (NCHIPS as $k => $c): ?><label class="btn2 <?= in_array($k, $f['n'], true) ? 'on' : '' ?>"><input type="checkbox" name="n[]" value="<?= $k ?>" <?= in_array($k, $f['n'], true) ? 'checked' : '' ?> onchange="this.form.submit()" style="display:none"><?= h($c[0]) ?></label><?php endforeach; ?></div>
 </form>
 <div class="grid" style="margin-top:18px">
 <?php foreach ($daftar as $p):
     $t = ukuran_tersedia($p); $id = $p['id']; $r = $rating[$id] ?? ['a' => 0, 'n' => 0];
     $flash = flash_aktif($p); $acuan = ukuran_acuan($p); ?>
  <article class="card produk" id="p<?= $id ?>">
   <div class="media"><?= ($fu = foto_url($p)) ? '<img class="foto" loading="lazy" src="' . h($fu) . '" alt="' . h($p['nama']) . '" onerror="this.onerror=null;this.src=\'data:image/svg+xml,' . rawurlencode(avatar_svg($p)) . '\'">' : avatar_svg($p) ?>
    <div class="ribbon"><?= $flash ? '<span class="bdg merah">🔥 FLASH SALE</span>' : '' ?><?= !$t ? '<span class="bdg merah">SOLD OUT / HABIS</span>' : '' ?><?= $p['preloved'] ? '<span class="bdg gold">Preloved</span>' : ($p['sealed'] ? '<span class="bdg gold">Full Bottle Segel (BNIB)</span>' : '') ?></div></div>
   <div class="isi">
   <div><span class="bdg"><?= h($kat[$p['tier']] ?? $p['tier']) ?></span><?= $p['brand'] === 'Bjorka' ? '<span class="bdg g">Underrated Local Brand</span>' : '' ?></div>
   <div class="mu kecil"><?= h($p['brand']) ?></div><h3><?= h($p['nama']) ?></h3>
   <?= $p['dupe'] ? '<div><span class="bdg g">Dupe / Inspired by: ' . h($p['dupe']) . '</span></div>' : '<div><span class="bdg">Original</span></div>' ?>
   <?php if ($flash && $t): ?>
    <div class="flash"><span class="bdg merah">⏱ Promo</span><span class="cd" data-sisa="<?= flash_sisa_detik($p) ?>">Promo Berakhir Dalam --:--:--</span></div>
    <div class="harga"><span class="coret"><?= rp(harga_ukuran($p, $acuan)) ?></span><b><?= rp(harga_efektif($p, $acuan)) ?></b><span class="kecil mu">/ <?= $acuan ?> ml</span></div>
   <?php endif; ?>
   <div><span class="bdg g"><?= h(AI_SLOT[$p['time_slot']]) ?><?= $p['time_est'] ? ' (estimasi)' : '' ?></span><span class="bdg"><?= h(implode(' / ', array_map('ucfirst', $p['lingkungan']))) ?></span><span class="bdg"><?= h(implode(' / ', array_map('ucfirst', $p['gender']))) ?></span><span class="bdg">Versatility: <?= h(ai_vs_text($p)) ?></span></div>
   <div><?php foreach ($p['vibe'] as $v): ?><span class="bdg"><?= h(ai_label_vibe($v)) ?></span><?php endforeach; ?></div>
   <div class="kecil"><span class="mu">Notes:</span> <?= $p['notes'] ? h(implode(', ', array_map('ai_label_note', $p['notes']))) : '<span class="mu">belum tercatat</span>' ?><?= $p['notes_confidence'] === 'estimated' ? ' <span class="bdg warn" title="Diestimasi dari karakter aroma/inspirasi">estimasi</span>' : ($p['notes_confidence'] === 'unverified' ? ' <span class="bdg warn">belum terverifikasi</span>' : '') ?></div>
   <?= $p['deskripsi'] ? '<div class="kecil mu">' . h($p['deskripsi']) . '</div>' : '' ?>
   <button class="btn-ulas" onclick="bukaReview(<?= $id ?>)"><?= $r['n'] ? '★ ' . $r['a'] . ' (' . $r['n'] . ')' : '☆ Belum ada rating' ?> · Lihat / Tulis Review (<?= $r['n'] ?>)</button>
   <?php $mlMin = ml_min($p); $mlMax = ml_maks($p); $fbOk = in_array('FB', $t, true); ?>
   <?php if ($mlMax > 0): ?>
    <div class="beli-ml">
     <label class="kecil mu" for="ml<?= $id ?>">Pilih ukuran decant <span>(1–<?= $mlMax ?> ml)</span></label>
     <select id="ml<?= $id ?>" onchange="hitungMl(<?= $id ?>)">
      <?php for ($u = 1; $u <= $mlMax; $u++): $hOpt = harga_efektif($p, $u); ?>
       <option value="<?= $u ?>"><?= $u ?> ml — <?= rp($hOpt) ?></option>
      <?php endfor; ?>
     </select>
     <div id="hm<?= $id ?>" class="harga-live"></div>
     <button class="btn" style="width:100%" onclick="tambahKatalog(<?= $id ?>)">Tambah ke keranjang</button>
    </div>
   <?php endif; ?>
   <?php if ($fbOk): ?><button class="btn2" style="width:100%;margin-top:6px;justify-content:center" onclick="tambahFB(<?= $id ?>)">Beli Full Bottle<?= $p['sealed'] ? ' Segel (BNIB)' : '' ?><?= $p['preloved'] ? ' Preloved' : '' ?> – <?= rp(harga_fb($p)) ?></button><?php endif; ?>
   <?php if ($mlMax <= 0 && !$fbOk): ?><button class="btn" style="width:100%;margin-top:6px" disabled>Stok Habis</button><?php endif; ?>
   <button class="btn2 kecil" style="width:100%;margin-top:6px;justify-content:center" id="cmp<?= $id ?>" onclick="togCmp(<?= $id ?>)">⚖️ Bandingkan</button>
   </div>
  </article>
 <?php endforeach; ?>
 </div>
 <?php if (!$daftar): ?><div class="card mu kosong">Tidak ada parfum yang cocok. Pencarian ini ketat: semua notes/karakter yang kamu tulis harus ada. Coba hapus salah satu kata.</div><?php endif; ?>
</section>

<section id="ai" class="sec">
 <div class="judul"><h2>AI Scent Advisor</h2></div>
 <div class="card">
  <div class="row" id="aiChips"></div>
  <div id="aiBox" class="chat"></div>
  <div class="row"><input id="aiIn" placeholder="Mis. parfum cowok pagi outdoor yang versatile / fresh nanas / dupe LV Symphony" style="flex:1"><button class="btn" onclick="tanyaAI()">Kirim</button></div>
 </div>
</section>

<section id="preloved" class="sec">
 <div class="judul"><h2>Jual Parfum Kamu (Preloved/Segel)</h2></div>
 <div class="card">
  <p class="mu kecil">Tawarkan parfum botol penuh (segel atau preloved) ke Admin, lalu nego di chat. Jika cocok: Deal – Lanjut COD Unsri.</p>
  <div id="chatBox" class="chat"></div>
  <div class="row" style="margin:6px 0"><input id="chPesan" placeholder="Tulis pesan…" style="flex:1"><button class="btn" onclick="kirimChat(false)">Kirim</button></div>
  <details class="card"><summary>Kartu penawaran cepat</summary>
   <input id="chNama" placeholder="Nama parfum" style="margin:6px 0"><select id="chKondisi"><option>Segel</option><option>Preloved – sisa 90%</option><option>Preloved – sisa 70%</option><option>Preloved – sisa 50%</option><option>Preloved – sisa 30%</option></select>
   <input id="chHarga" inputmode="numeric" placeholder="Harga jual yang ditawarkan (Rp)" style="margin:6px 0"><input id="chFoto" type="file" accept="image/*"><button class="btn" style="margin-top:6px" onclick="kirimChat(true)">Kirim penawaran</button></details>
  <div class="row" style="margin-top:8px"><button class="btn" onclick="statusChat('deal')">Deal – Lanjut COD Unsri</button><button class="btn2" onclick="statusChat('batal')">Batal / Belum Cocok</button></div>
 </div>
</section>

<section id="lacak" class="sec">
 <div class="judul"><h2>Pesanan Saya</h2></div>
 <div class="card"><div class="row"><input id="lcQ" placeholder="Nomor HP (0812…) atau kode pesanan (SS-261114-AB12)" style="flex:1"><button class="btn" onclick="lacak()">Cek status</button></div><div id="lcOut" style="margin-top:10px"></div></div>
</section>
</main>
<footer>
 <div class="kecil">© <?= date('Y') ?> <?= h($set['nama_toko']) ?> · <a href="admin.php">Admin</a> · <a href="kurir.php">Kurir</a></div>
 <div class="row social"><?= $ig ?><?= $sp ?></div>
</footer>

<button class="btn bar" id="cmpBar" onclick="lihatCmp()"></button>
<a class="fab-wa" href="https://wa.me/<?= WA_TOKO ?>" target="_blank" rel="noopener" aria-label="Hubungi WhatsApp"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2a9.9 9.9 0 0 0-8.5 14.9L2 22l5.25-1.38A9.9 9.9 0 1 0 12.04 2zm5.8 14.1c-.25.7-1.45 1.33-2 1.4-.52.07-1.17.1-1.88-.12a17 17 0 0 1-1.7-.63c-3-1.3-4.95-4.3-5.1-4.5-.15-.2-1.2-1.6-1.2-3.05s.76-2.16 1.03-2.46c.27-.3.6-.37.8-.37h.57c.18 0 .43-.07.67.52l.93 2.27c.07.15.12.32.02.5-.1.2-.15.32-.3.5l-.45.52c-.15.15-.3.3-.13.6.17.3.77 1.27 1.65 2.05 1.13 1 2.1 1.32 2.4 1.47.3.15.47.12.65-.07.17-.2.75-.87.95-1.17.2-.3.4-.25.67-.15l2.12 1c.28.15.47.22.54.35.07.12.07.7-.17 1.4z"/></svg><span>Hubungi WhatsApp</span></a>
<button class="btn fab" onclick="pilihTab('ai');scrollTo({top:0,behavior:'smooth'})">🤖 Tanya AI Parfum</button>
<div id="md" onclick="if(event.target.id==='md')tutupModal()"><div class="card" id="mdIsi"></div></div>

<div id="cartOv" onclick="tutupKeranjang()"></div>
<aside id="cart" aria-label="Keranjang belanja" aria-hidden="true">
 <div class="rr cart-h"><h2>Keranjang & Checkout</h2><button class="btn2" onclick="tutupKeranjang()" aria-label="Tutup keranjang">✕</button></div>
 <div id="cartList"></div>
 <div id="cartForm" style="display:none">
  <div class="row" style="margin-top:8px"><input id="kVoucher" placeholder="Kode voucher" style="flex:1"><button class="btn2" onclick="hitung()">Pakai</button></div>
  <div id="ringkas" class="card" style="margin:8px 0"></div>
  <div id="bonusBox"></div>
  <input id="kNama" placeholder="Nama pengguna" style="margin:4px 0"><input id="kTelp" inputmode="tel" placeholder="Nomor telepon (WhatsApp)" style="margin:4px 0">
  <textarea id="kAlamat" rows="2" placeholder="Alamat lengkap pengantaran"></textarea>
  <div class="kecil mu" style="margin-top:6px">Klik peta untuk menentukan titik antar. Jarak dihitung otomatis dari <?= h(TOKO_NAMA) ?> (≤ 5 km gratis, &gt; 5 km +Rp 5.000).</div>
  <div class="row"><button class="btn2" onclick="lokasiSaya()">📍 Gunakan Lokasi Saya</button><span id="jarakInfo" class="kecil"></span></div>
  <div id="petaBeli" class="peta"></div>
  <input id="kLabel" placeholder="Custom teks label botol decant (opsional)" style="margin:4px 0"><textarea id="kCatatan" rows="2" placeholder="Note / Catatan request (opsional)"></textarea>
  <label class="kecil mu">Stiker custom (opsional)</label><input id="kStiker" type="file" accept="image/*">
  <select id="kMetode" onchange="infoBayar()" style="margin-top:6px"><option value="">Pilih metode pembayaran</option></select>
  <div id="infoBayar" class="card kecil" style="margin:6px 0">Pilih metode pembayaran untuk melihat instruksi.</div>
  <label class="kecil mu">Unggah bukti pembayaran</label><input id="kBukti" type="file" accept="image/*">
  <button class="btn" style="width:100%;margin-top:10px" id="btnKirim" onclick="kirim()">Kirim Pesanan</button>
 </div>
</aside>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
const SS=<?= json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const $=id=>document.getElementById(id),rp=n=>'Rp '+Number(n).toLocaleString('id-ID');
const esc=s=>String(s==null?'':s).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(url,fd){const o=fd?{method:'POST',body:fd,headers:{'X-CSRF':SS.csrf}}:{};const r=await fetch(url,o);return r.json()}
function fdata(obj){const f=new FormData();f.append('_csrf',SS.csrf);Object.entries(obj).forEach(([k,v])=>f.append(k,v));return f}
function modal(h){$('mdIsi').innerHTML=h;$('md').style.display='block'}function tutupModal(){$('md').style.display='none'}
function toast(m){alert(m)}
function pasangApp(){if(!tundaPasang)return;tundaPasang.prompt();tundaPasang.userChoice.finally(()=>{tundaPasang=null;$('btnInstall').style.display='none'})}
/* tab */
function pilihTab(t){document.querySelectorAll('nav.tab button').forEach(x=>x.classList.toggle('on',x.dataset.t===t));document.querySelectorAll('.sec').forEach(s=>s.classList.toggle('on',s.id===t));if(t==='preloved')ambilChat()}
document.querySelectorAll('nav.tab button').forEach(b=>b.onclick=()=>pilihTab(b.dataset.t));
/* jam aktif (WIB) */
function jamBadge(){const p=new Intl.DateTimeFormat('en-GB',{timeZone:'Asia/Jakarta',hour:'2-digit',minute:'2-digit',hour12:false}).formatToParts(new Date()),h=+p.find(x=>x.type==='hour').value+(+p.find(x=>x.type==='minute').value)/60,a=h>=SS.jamBuka&&h<SS.jamTutup,e=$('jamBadge');e.className='jam '+(a?'ya':'tdk');e.textContent=a?SS.teksAktif:SS.teksTutup}
jamBadge();setInterval(jamBadge,60000);
/* countdown flash sale */
const T0=Date.now();
function tickCD(){document.querySelectorAll('.cd').forEach(e=>{const s=Math.max(0,Math.round(+e.dataset.sisa-(Date.now()-T0)/1000));
 if(s<=0){e.textContent='Promo berakhir';const f=e.closest('.flash');if(f)f.classList.add('habis');if(!window._rl){window._rl=1;setTimeout(()=>location.reload(),1500)}return}
 const d=Math.floor(s/86400),h=Math.floor(s%86400/3600),m=Math.floor(s%3600/60),x=s%60,p=n=>String(n).padStart(2,'0');e.textContent='Promo Berakhir Dalam '+(d?d+'h ':'')+p(h)+':'+p(m)+':'+p(x)})}
tickCD();setInterval(tickCD,1000);
/* keranjang (slide-over) */
let cart=JSON.parse(localStorage.getItem('ss_cart')||'[]').filter(x=>x.tipe==='discovery'?(x.picks||[]).length===3&&SS.discovery.aktif&&x.picks.every(i=>SS.discovery.eligible.some(e=>e.id===i)):SS.produk[x.id]);
function simpan(){localStorage.setItem('ss_cart',JSON.stringify(cart));$('cartN').textContent=cart.reduce((a,c)=>a+c.qty,0)}
function tambah(id,ml,q=1){const e=cart.find(c=>!c.tipe&&c.id===id&&c.ml===ml);if(e)e.qty+=q;else cart.push({id,ml,qty:q,bt:0});simpan();renderCart()}
function tambahKatalog(id){const p=SS.produk[id],ml=hitungMl(id);if(!ml){toast('Pilih ukuran 1–'+p.mlMax+' ml dulu.');return}tambah(id,ml);bukaKeranjang()}
function tambahFB(id){tambah(id,0);bukaKeranjang()}
/* harga ml (1–50 ml): (harga 10 ml / 10) * ml */
function hargaNormalMl(p,ml){if(!p.perMl||ml<1||ml>p.mlMax)return 0;return Math.round(p.perMl*ml)}
function hargaMl(p,ml){if(!Number.isInteger(ml)||ml<1||ml>p.mlMax)return 0;const n=hargaNormalMl(p,ml);if(!n)return 0;if(!p.flash||!p.fAcuan||p.fPromo>=p.fAcuan)return n;return Math.max(1000,Math.round(n*p.fPromo/p.fAcuan/1000)*1000)}
function nilaiHarga(c){const p=SS.produk[c.id];return c.ml===0?(p.fb||0):hargaMl(p,c.ml)}
function botolSvg(p){const h=p.hue,h2=(h+40)%360;return `<svg viewBox="62 6 116 142" preserveAspectRatio="xMidYMid meet" aria-hidden="true" style="background:linear-gradient(hsl(${h} 35% 20%),hsl(${h} 40% 8%))"><defs><linearGradient id="lc${p.id}" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="hsl(${h} 70% 62%)"/><stop offset="1" stop-color="hsl(${h2} 65% 36%)"/></linearGradient></defs><rect x="108" y="10" width="24" height="16" rx="3" fill="#d4af37"/><rect x="112" y="26" width="16" height="10" fill="#a8892a"/><rect x="86" y="36" width="68" height="108" rx="12" fill="url(#lc${p.id})" stroke="#d4af37" stroke-width="2"/><rect x="100" y="74" width="40" height="40" rx="4" fill="#0c1018" opacity=".55" stroke="#d4af37" stroke-opacity=".6"/><text x="120" y="100" text-anchor="middle" font-family="Georgia,serif" font-size="20" fill="#f0d77a">${esc(p.ini)}</text></svg>`}
function thumbHtml(p){return p.foto?`<img class="thumb-c" src="${esc(p.foto)}" alt="${esc(p.nama)}" loading="lazy">`:`<span class="thumb-c">${botolSvg(p)}</span>`}
function hitungMl(id){const p=SS.produk[id],o=$('hm'+id),el=$('ml'+id);if(!el)return 0;
 const ml=Number(el.value);
 if(!Number.isInteger(ml)||ml<1||ml>p.mlMax){o.className='harga-live kecil err';o.textContent='Pilih ukuran 1–'+p.mlMax+' ml.';return 0}
 const h=hargaMl(p,ml),n=hargaNormalMl(p,ml);
 o.className='harga-live';
 o.innerHTML='<b>'+rp(h)+'</b> '+(p.flash&&h<n?'<span class="coret">'+rp(n)+'</span> ':'')+'<span class="mu kecil">('+rp(Math.round(h/ml))+' / ml)</span><div class="kecil mu">± '+Math.round(ml*14)+'x semprot</div>';
 return ml}
Object.keys(SS.produk).forEach(id=>{if($('ml'+id))hitungMl(id)});
function renderCart(){
 $('cartN').textContent=cart.reduce((a,c)=>a+c.qty,0);
 if(!cart.length){$('cartList').innerHTML='<div class="card mu kosong">Keranjang masih kosong.</div>';$('cartForm').style.display='none';return}
 $('cartList').innerHTML=cart.map((c,i)=>{
  if(c.tipe==='discovery')return `<div class="card item" style="border-color:#d4af3766"><div class="rr"><b>Paket Discovery Set (3 × 2 ml)</b><button class="btn2" onclick="hapus(${i})" aria-label="Hapus">✕</button></div><div class="kecil mu">${c.picks.map(id=>esc(SS.produk[id].nama)).join(' · ')}</div><div class="kecil">${rp(SS.discovery.harga)} / paket</div><div class="row" style="margin-top:6px"><button class="btn2" onclick="ubahQty(${i},-1)">−</button><b>${c.qty}</b><button class="btn2" onclick="ubahQty(${i},1)">+</button><button class="btn2" onclick="bukaDiscovery(${i})">Ganti pilihan</button></div></div>`;
  const p=SS.produk[c.id];return `<div class="card item"><div class="item-r">${thumbHtml(p)}<div style="flex:1;min-width:0"><div class="rr"><b>${esc(p.brand)} – ${esc(p.nama)}</b><button class="btn2" onclick="hapus(${i})" aria-label="Hapus">✕</button></div><div class="kecil mu">${c.ml?c.ml+' ml · '+rp(Math.round(nilaiHarga(c)/c.ml))+' / ml':'Full Bottle'} · ${rp(nilaiHarga(c))}${p.flash&&c.ml?' 🔥':''}</div>${c.ml?`<select onchange="cart[${i}].bt=+this.value;simpan();hitung()">${SS.botol.map((b,k)=>`<option value="${k}" ${c.bt===k?'selected':''}>${esc(b.nama)} (${b.biaya?'+'+rp(b.biaya)+' / botol':'Gratis'})</option>`).join('')}</select>`:''}<div class="row" style="margin-top:6px"><button class="btn2" onclick="ubahQty(${i},-1)">−</button><b>${c.qty}</b><button class="btn2" onclick="ubahQty(${i},1)">+</button></div></div></div></div>`}).join('');
 $('cartForm').style.display='block';hitung();
}
function hapus(i){cart.splice(i,1);simpan();renderCart()}function ubahQty(i,d){cart[i].qty+=d;if(cart[i].qty<1)cart.splice(i,1);simpan();renderCart()}
let lokasi=null,peta=null,pin=null,bonus=[];
function payload(){return {items:cart.map(c=>c.tipe==='discovery'?{tipe:'discovery',picks:c.picks,qty:c.qty}:{id:c.id,ml:c.ml,qty:c.qty,bt:c.bt}),lat:lokasi?lokasi.lat:null,lng:lokasi?lokasi.lng:null,voucher:$('kVoucher').value,bonus,nama:$('kNama').value,telepon:$('kTelp').value,alamat:$('kAlamat').value,metode:$('kMetode').value,catatan:$('kCatatan').value,label:$('kLabel').value}}
async function hitung(){if(!cart.length)return;const r=await api('checkout.php',fdata({aksi:'hitung',payload:JSON.stringify(payload())}));const b=$('ringkas');
 if(!r.ok){b.innerHTML='<span style="color:#ff8a80">'+esc(r.err)+'</span>';return}const s=r.ringkasan,row=(l,v,c)=>`<div class="rr kecil"><span class="${c?'':'mu'}" ${c?'style="color:#8ee6ae"':''}>${l}</span><span>${v}</span></div>`;
 b.innerHTML=row('Subtotal',rp(s.subtotal))+(s.diskon_kuantitas?row('Diskon kuantitas','− '+rp(s.diskon_kuantitas),1):'')+(s.diskon_belanja?row('Diskon belanja decant &gt; Rp 100.000','− '+rp(s.diskon_belanja),1):'')+(s.diskon_voucher?row('Voucher '+esc(s.voucher),'− '+rp(s.diskon_voucher),1):'')+(s.biaya_botol?row('Upgrade botol','+ '+rp(s.biaya_botol)):'')+row('Ongkir',s.jarak===null?'Tentukan lokasi di peta':(s.ongkir?rp(s.ongkir):'Gratis')+' ('+s.jarak+' km)')+`<div class="rr"><b>Total</b><b style="color:var(--gold-2)">${rp(s.total)}</b></div><div class="jam ${s.jam_aktif?'ya':'tdk'}" style="margin-top:6px;font-size:.72rem;border-radius:10px">${esc(s.jam_teks)}</div>`;
 $('jarakInfo').textContent=s.jarak===null?'':s.jarak+' km dari toko · ongkir '+(s.ongkir?rp(s.ongkir):'gratis');
 $('bonusBox').innerHTML=s.bonus_ok?`<div class="card" style="background:#12301f"><b>Selamat! Anda berhak mendapat BONUS 2 pcs Decant (masing-masing 2 ml) Gratis!</b><select id="bn1" onchange="setBonus()"></select><select id="bn2" onchange="setBonus()" style="margin-top:4px"></select></div>`:'';
 if(s.bonus_ok){const o='<option value="">– pilih parfum bonus –</option>'+Object.values(SS.produk).filter(p=>Object.keys(p.harga).some(k=>k!=='FB')).map(p=>`<option value="${p.id}">${esc(p.brand+' '+p.nama)}</option>`).join('');['bn1','bn2'].forEach((id,i)=>{$(id).innerHTML=o;$(id).value=bonus[i]||''})}else bonus=[];
}
function setBonus(){bonus=[$('bn1').value,$('bn2').value].filter(Boolean).map(Number)}
function bukaKeranjang(){$('cart').classList.add('on');$('cartOv').classList.add('on');$('cart').setAttribute('aria-hidden','false');document.body.classList.add('noscroll');renderCart();initPetaBeli()}
function tutupKeranjang(){$('cart').classList.remove('on');$('cartOv').classList.remove('on');$('cart').setAttribute('aria-hidden','true');document.body.classList.remove('noscroll')}
addEventListener('keydown',e=>{if(e.key==='Escape'){tutupKeranjang();tutupModal()}});
function initPetaBeli(){if(peta){setTimeout(()=>peta.invalidateSize(),450);return}
 peta=L.map('petaBeli').setView(SS.toko,13);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap'}).addTo(peta);
 L.marker(SS.toko).addTo(peta).bindPopup('<b>Pusat toko</b><br>'+esc(SS.tokoNama));L.circle(SS.toko,{radius:5000,color:'#d4af37',fillOpacity:.05}).addTo(peta);
 peta.on('click',e=>setLokasi(e.latlng.lat,e.latlng.lng));setTimeout(()=>peta.invalidateSize(),450)}
function setLokasi(lat,lng){lokasi={lat:+lat.toFixed(6),lng:+lng.toFixed(6)};if(pin)pin.setLatLng([lat,lng]);else pin=L.marker([lat,lng]).addTo(peta);hitung()}
function lokasiSaya(){if(!navigator.geolocation)return toast('Browser tidak mendukung GPS.');navigator.geolocation.getCurrentPosition(p=>{setLokasi(p.coords.latitude,p.coords.longitude);peta.setView([p.coords.latitude,p.coords.longitude],15)},()=>toast('Lokasi tidak diizinkan. Klik titik di peta secara manual.'),{enableHighAccuracy:true,timeout:10000})}
SS.metode.forEach(m=>{const o=document.createElement('option');o.value=m;o.textContent=m;$('kMetode').appendChild(o)});
function infoBayar(){const m=$('kMetode').value;$('infoBayar').innerHTML=m?'<b>'+esc(m)+'</b><br>'+(SS.rek?esc(SS.rek).replace(/\n/g,'<br>'):'Hubungi admin untuk nomor rekening / QRIS.'):'Pilih metode pembayaran untuk melihat instruksi.'}
async function kirim(){const fd=fdata({aksi:'kirim',payload:JSON.stringify(payload())});if($('kBukti').files[0])fd.append('bukti',$('kBukti').files[0]);if($('kStiker').files[0])fd.append('stiker',$('kStiker').files[0]);
 $('btnKirim').disabled=true;try{const r=await api('checkout.php',fd);if(!r.ok){toast(r.err);return}
  cart=[];simpan();bonus=[];tutupKeranjang();renderCart();
  modal(`<h2 style="color:var(--gold)">Pesanan ${esc(r.kode)} tersimpan</h2><p>Total <b>${rp(r.total)}</b> · jarak ${r.jarak} km · ongkir ${r.ongkir?rp(r.ongkir):'Gratis'}</p><div class="jam ${r.jam_aktif?'ya':'tdk'}" style="border-radius:10px">${esc(r.jam_teks)}</div><div class="row" style="margin-top:10px"><a class="btn" style="background:#25d366" href="${esc(r.wa_url)}" target="_blank" rel="noopener">📲 Konfirmasi ke WhatsApp Admin</a><button class="btn2" onclick="$('lcQ').value='${esc(r.kode)}';tutupModal();pilihTab('lacak');lacak()">Lacak pesanan</button><button class="btn2" onclick="tutupModal()">Tutup</button></div><p class="kecil mu">Simpan kode pesananmu untuk melacak status.</p>`);
 }catch(e){toast('Gagal mengirim pesanan.')}finally{$('btnKirim').disabled=false}}
/* Paket Discovery Set: pilih tepat 3 parfum (2 ml) */
let dsPicks=[],dsEdit=-1;
function bukaDiscovery(idx=-1){dsEdit=idx;dsPicks=idx>=0?[...cart[idx].picks]:[];
 modal(`<h2>Paket Discovery Set</h2><p class="kecil mu">Pilih tepat <b>3 parfum berbeda</b> dari <b>lokal Tier C &amp; D</b> (ukuran 2 ml). Harga flat ${rp(SS.discovery.harga)} per paket.</p><input id="dsCari" placeholder="Cari parfum…" oninput="dsRender()"><div id="dsList" class="ds-list"></div><div class="rr"><span id="dsInfo" class="kecil"></span><div class="row"><button class="btn2" onclick="tutupModal()">Batal</button><button class="btn" id="dsOk" onclick="dsSimpan()">Simpan ke keranjang</button></div></div>`);dsRender()}
function dsRender(){const q=($('dsCari').value||'').toLowerCase();$('dsList').innerHTML=SS.discovery.eligible.filter(p=>(p.brand+' '+p.nama+' '+p.cat+' '+p.tier).toLowerCase().includes(q)).map(p=>`<label class="ds-item ${dsPicks.includes(p.id)?'on':''}"><input type="checkbox" ${dsPicks.includes(p.id)?'checked':''} onchange="dsToggle(${p.id},this)"><span><b>${esc(p.nama)}</b> <span class="mu kecil">${esc(p.brand)} · ${esc(p.tier)}${p.cat?' · '+esc(p.cat):''}</span></span></label>`).join('')||'<div class="mu">Tidak ada parfum yang cocok.</div>';dsInfo()}
function dsToggle(id,cb){const i=dsPicks.indexOf(id);if(i>=0)dsPicks.splice(i,1);else if(dsPicks.length>=3){cb.checked=false;return toast('Maksimal 3 parfum untuk satu paket.')}else dsPicks.push(id);dsRender()}
function dsInfo(){$('dsInfo').textContent='Terpilih '+dsPicks.length+'/3'+(dsPicks.length?': '+dsPicks.map(i=>SS.produk[i].nama).join(', '):'');$('dsOk').disabled=dsPicks.length!==3}
function dsSimpan(){if(dsPicks.length!==3)return toast('Pilih tepat 3 parfum.');if(dsEdit>=0)cart[dsEdit].picks=[...dsPicks];else cart.push({tipe:'discovery',picks:[...dsPicks],qty:1,id:0,ml:0,bt:0});simpan();tutupModal();bukaKeranjang()}
/* bandingkan */
let cmp=[];
function togCmp(id){const i=cmp.indexOf(id);if(i>=0)cmp.splice(i,1);else if(cmp.length>=3)return toast('Maksimal 3 parfum untuk dibandingkan.');else cmp.push(id);document.querySelectorAll('[id^=cmp]').forEach(b=>{if(b.id!=='cmpBar')b.textContent=cmp.includes(+b.id.slice(3))?'✓ Dibandingkan':'⚖️ Bandingkan'});const b=$('cmpBar');b.style.display=cmp.length>=2?'block':'none';b.textContent='⚖️ Bandingkan ('+cmp.length+'/3 Parfum) – Klik untuk Lihat Perbandingan'}
function lihatCmp(){const L2=cmp.map(i=>SS.produk[i]);const row=(l,f)=>`<tr><th style="text-align:left" class="mu kecil">${l}</th>${L2.map(p=>`<td style="padding:6px;vertical-align:top">${f(p)}</td>`).join('')}</tr>`;
 const hg=(p,k)=>p.harga[k]?rp(p.harga[k])+(k==='FB'?'':'<div class="kecil mu">'+rp(Math.round(p.harga[k]/k))+' / ml</div>'):'–';
 modal(`<h2>Bandingkan Parfum</h2><div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;min-width:420px">${row('Nama & Brand',p=>`<b>${esc(p.brand)}</b><br>${esc(p.nama)}`)}${row('Kategori',p=>esc(p.tier))}${row('Status',p=>p.dupe?'Dupe / inspired by: '+esc(p.dupe):'Original')}${row('Karakter (Vibe)',p=>esc(p.vibe.join(', ')||'–'))}${row('Notes',p=>esc(p.notes.join(', ')||'–')+(p.conf!=='verified'?' <span class="bdg warn">'+(p.conf==='estimated'?'estimasi':'belum terverifikasi')+'</span>':''))}${row('Waktu',p=>esc(p.slot)+' · '+esc(p.waktu))}${row('Lingkungan',p=>esc(p.env))}${row('Gender',p=>esc(p.gender))}${row('Versatility',p=>esc(p.vs))}${row('Rating',p=>p.rating.n?'★ '+p.rating.a+' ('+p.rating.n+')':'–')}${[1,2,3,5,10,15,'FB'].map(k=>row(k==='FB'?'Harga Full Bottle':'Harga '+k+' ml',p=>hg(p,k))).join('')}</table></div><div class="row" style="margin-top:8px"><button class="btn2" onclick="tutupModal()">Tutup</button></div>`)}
/* review bintang + foto */
async function bukaReview(id){const p=SS.produk[id],r=await api('index.php?aksi=review_list&id='+id);
 modal(`<h2>${esc(p.brand)} – ${esc(p.nama)}</h2><div style="max-height:260px;overflow:auto">${(r.review||[]).map(x=>`<div class="card ulasan"><div class="rr"><b>${esc(x.nama)}</b><span style="color:var(--gold)">${'★'.repeat(x.rating)}${'☆'.repeat(5-x.rating)}</span></div><div class="kecil">${esc(x.komentar)}</div>${x.foto_review?`<a href="${esc(x.foto_review)}" target="_blank" rel="noopener"><img class="thumb-r" loading="lazy" src="${esc(x.foto_review)}" alt="Foto review ${esc(x.nama)}"></a>`:''}</div>`).join('')||'<div class="mu">Belum ada review.</div>'}</div><input id="rvNama" placeholder="Nama" style="margin-top:8px"><select id="rvRat">${[5,4,3,2,1].map(n=>`<option value="${n}">${n} bintang</option>`).join('')}</select><textarea id="rvKom" rows="2" placeholder="Komentar tentang wangi / ketahanan"></textarea><label class="kecil mu">Foto barang yang kamu terima (opsional, maks 2 MB)</label><input id="rvFoto" type="file" accept="image/*"><div class="row" style="margin-top:6px"><button class="btn" onclick="kirimReview(${id})">Kirim review</button><button class="btn2" onclick="tutupModal()">Tutup</button></div>`)}
async function kirimReview(id){const fd=fdata({aksi:'review_kirim',produk_id:id,nama:$('rvNama').value,rating:$('rvRat').value,komentar:$('rvKom').value});if($('rvFoto').files[0])fd.append('foto',$('rvFoto').files[0]);const r=await api('index.php',fd);if(!r.ok)return toast(r.err);toast('Terima kasih! Review tersimpan.');location.reload()}
/* AI */
const AQ=[['☀️ Parfum Pagi/Siang Kuliah (Outdoor)','Rekomendasi parfum untuk pagi dan siang buat kuliah di outdoor yang versatile'],['🌙 Parfum Malam / Ngedate (Indoor)','Parfum malam buat ngedate indoor'],['🔥 Paling Versatile (Segala Cuaca)','Parfum paling versatile segala cuaca'],['👨 Rekomendasi Cowok Maskulin','Rekomendasi parfum cowok maskulin'],['👩 Rekomendasi Cewek Manis/Floral','Rekomendasi parfum cewek manis floral'],['💎 Dupe Parfum Mahal Terbaik','Dupe parfum mahal terbaik'],['🍍 Fresh Nanas','Parfum fresh nanas'],['☕ Kopi & Caramel Malam','Parfum kopi caramel untuk malam']];
$('aiChips').innerHTML=AQ.map(([l,q])=>`<button class="btn2 kecil" data-q="${esc(q)}">${l}</button>`).join('');$('aiChips').onclick=e=>{if(e.target.dataset.q)tanyaAI(e.target.dataset.q)};
function aiMsg(h,cls){const d=document.createElement('div');d.className='bub '+cls;d.innerHTML=h;$('aiBox').appendChild(d);return d}
aiMsg('Halo! Aku <b>Scent Advisor</b>. Ceritakan parfum yang kamu cari: notes (nanas, vanilla…), karakter (fresh, manis…), waktu, gender, lingkungan, atau parfum mahal yang mau dicari dupe-nya.','bot');
function kartuAI(x){const gold=l=>l.hit?'bdg gold':'bdg';return `<div class="card kecil"><div class="mu">${esc(x.brand)}</div><h3>${esc(x.nama)}</h3>${x.dupe?`<span class="bdg g">Dupe: ${esc(x.dupe)}</span>`:''}<div>${x.vibe.map(v=>`<span class="${gold(v)}">${esc(v.l)}</span>`).join('')||'<span class="mu">karakter belum tercatat</span>'}</div><div><span class="mu">Notes:</span> ${x.notes.map(n=>`<span class="${gold(n)}">${esc(n.l)}</span>`).join('')||'<span class="mu">belum tercatat</span>'}${x.conf==='estimated'?'<span class="bdg warn">estimasi</span>':x.conf==='unverified'?'<span class="bdg warn">belum terverifikasi</span>':''}</div><div><span class="bdg g">${esc(x.slot)}${x.slot_est?' (estimasi)':''} · ${esc(x.waktu)}</span><span class="bdg">${esc(x.env)}</span><span class="bdg">${esc(x.gender)}</span><span class="bdg">Versatility: ${esc(x.vs)}</span></div>${x.alasan?`<div style="color:var(--gold)">Alasan: ${esc(x.alasan)}</div>`:''}${x.tersedia?`<button class="btn" style="width:100%;margin-top:6px" onclick="tambah(${x.id},${x.uk==='FB'?0:x.uk});bukaKeranjang()">Tambah ke Keranjang (${x.uk==='FB'?'Full Bottle':x.uk+' ml'} · ${rp(x.harga)}${x.flash?' 🔥':''})</button>`:'<div class="mu">Stok habis</div>'}</div>`}
async function tanyaAI(q){q=(q||$('aiIn').value).trim();if(!q)return;$('aiIn').value='';aiMsg(esc(q),'me');
 try{const r=await (await fetch('ai_advisor.php',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF':SS.csrf},body:JSON.stringify({q})})).json();
  const d=aiMsg(r.h,'bot');if((r.recs||[]).length){const g=document.createElement('div');g.className='grid';g.style.marginTop='6px';g.innerHTML=r.recs.map(kartuAI).join('');d.appendChild(g)}
  if((r.btns||[]).length){const b=document.createElement('div');b.className='row';b.style.marginTop='6px';r.btns.forEach(([l,qq])=>{const x=document.createElement('button');x.className='btn2 kecil';x.textContent=l;x.onclick=()=>qq.startsWith('@cat:')?(location.href='index.php?q='+encodeURIComponent(qq.slice(5))):tanyaAI(qq);b.appendChild(x)});d.appendChild(b)}
 }catch(e){aiMsg('Maaf, AI sedang tidak bisa dihubungi.','bot')}$('aiBox').scrollTop=1e9}
$('aiIn').addEventListener('keydown',e=>{if(e.key==='Enter')tanyaAI()});
/* chat preloved */
async function ambilChat(){const r=await api('index.php?aksi=chat_ambil');if(!r.ok)return;$('chatBox').innerHTML=r.pesan.map(m=>m.pengirim==='sistem'?`<div class="kecil mu" style="text-align:center">${esc(m.pesan)}</div>`:`<div class="bub ${m.pengirim==='pengguna'?'me':'bot'}"><div class="kecil mu">${m.pengirim==='admin'?'Admin':'Kamu'}</div>${m.nama_parfum?`<b>Tawaran jual parfum</b><br>Parfum: ${esc(m.nama_parfum)}<br>Kondisi: ${esc(m.kondisi||'-')}<br>Harga: ${rp(m.harga_tawar||0)}<br>`:''}${m.foto?`<img src="${esc(m.foto)}" style="max-height:110px;border-radius:6px"><br>`:''}${esc(m.pesan||'')}</div>`).join('')||'<div class="mu kecil">Belum ada pesan. Kirim kartu penawaran atau tulis pesan.</div>';$('chatBox').scrollTop=1e9}
async function kirimChat(kartu){const o={aksi:'chat_kirim'};if(kartu){o.nama_parfum=$('chNama').value;o.kondisi=$('chKondisi').value;o.harga_tawar=$('chHarga').value}else o.pesan=$('chPesan').value;const fd=fdata(o);if(kartu&&$('chFoto').files[0])fd.append('foto',$('chFoto').files[0]);const r=await api('index.php',fd);if(!r.ok)return toast(r.err);$('chPesan').value='';if(kartu){$('chNama').value='';$('chHarga').value='';$('chFoto').value=''}ambilChat()}
async function statusChat(s){const r=await api('index.php',fdata({aksi:'chat_status',status:s}));if(!r.ok)return toast(r.err);ambilChat()}
setInterval(()=>{if($('preloved').classList.contains('on'))ambilChat()},8000);
/* lacak pesanan + ETA kurir */
let lcTimer=null,lcMap=null;
async function lacak(q){q=q||$('lcQ').value.trim();clearInterval(lcTimer);const r=await api('index.php?aksi=lacak&q='+encodeURIComponent(q));const o=$('lcOut');if(!r.ok){o.innerHTML='<div class="mu">'+esc(r.err)+'</div>';return}
 if(r.mode==='list'){o.innerHTML=r.daftar.map(d=>`<div class="card rr" style="margin:4px 0"><span><b>${esc(d.kode)}</b> · ${esc(d.status_label)} · ${rp(d.total)}</span><button class="btn2" onclick="lacak('${esc(d.kode)}')">Detail</button></div>`).join('')||'<div class="mu">Belum ada pesanan untuk nomor ini.</div>';return}
 tampilDetail(r.pesanan);if(r.pesanan.status===3)lcTimer=setInterval(async()=>{const x=await api('index.php?aksi=track&q='+encodeURIComponent(r.pesanan.kode));if(x.ok)tampilDetail(x.pesanan)},10000)}
function tampilDetail(p){const st=[1,2,3,4].map(i=>`<span style="flex:1;height:6px;border-radius:3px;background:${i<=p.status?'var(--gold)':'var(--navy-600)'}"></span>`).join('');
 const k=p.kurir,eta=k&&k.eta!==null?`<div class="jam ya">⏱ Perkiraan sampai ±${k.eta} menit${k.update!==null?' (lokasi kurir diperbarui '+k.update+' dtk lalu)':''}</div>`:(k?'<div class="jam tdk">Kurir belum membagikan lokasi GPS.</div>':'');
 $('lcOut').innerHTML=`<div class="card"><div class="rr"><b>${esc(p.kode)}</b><b>${rp(p.total)}</b></div><div class="row" style="margin:6px 0">${st}</div><div style="color:var(--gold)">${esc(p.status_label)}</div><div class="kecil mu">${esc(p.jam)}</div>${p.items.map(i=>`<div class="kecil mu">${i.qty}× ${esc(i.label)}</div>`).join('')}${k?`<div class="card row" style="margin:8px 0;background:#10192a">${k.foto?`<img src="${esc(k.foto)}" alt="Foto kurir" style="width:64px;height:64px;border-radius:50%;object-fit:cover">`:'<div style="width:64px;height:64px;border-radius:50%;background:var(--navy-600)"></div>'}<div><b>${esc(k.nama)}</b><br><span class="kecil">Plat: ${esc(k.plat||'-')}</span><br><a href="${esc(k.wa)}" target="_blank" rel="noopener" class="kecil">💬 Chat WA Kurir</a></div></div>${eta}`:''}${p.status===3?'<div id="lcPeta" class="peta"></div>':''}${p.bukti_terima?`<img src="${esc(p.bukti_terima)}" alt="Bukti diterima" style="max-height:140px;border-radius:8px">`:''}</div>`;
 if(p.status===3){lcMap=L.map('lcPeta').setView([p.lat,p.lng],14);L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap'}).addTo(lcMap);L.marker(SS.toko).addTo(lcMap).bindPopup('Toko');L.marker([p.lat,p.lng]).addTo(lcMap).bindPopup('Tujuan');const pts=[SS.toko,[p.lat,p.lng]];if(k&&k.lat!==null){L.circleMarker([k.lat,k.lng],{radius:9,color:'#25d366',fillOpacity:.9}).addTo(lcMap).bindPopup('Kurir');pts.push([k.lat,k.lng])}lcMap.fitBounds(pts,{padding:[30,30]})}}
renderCart();simpan();
</script>
</body></html>