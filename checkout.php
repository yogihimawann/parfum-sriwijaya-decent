<?php
declare(strict_types=1);
/**
 * checkout.php – seluruh logika harga dihitung ULANG di server (harga dari klien tidak dipercaya).
 *   POST aksi=hitung  payload={...}            -> pratinjau total (dipanggil saat keranjang/peta berubah)
 *   POST aksi=kirim   payload={...} + file bukti (+ stiker) -> simpan pesanan ke database
 * payload: {items:[{id,ml,qty,bt} | {tipe:'discovery',picks:[id,id,id],qty}], lat, lng, voucher, bonus:[id,id], nama, telepon, alamat,
 *           metode, catatan, label}   (ml = 0 berarti Full Bottle)
 */
require_once __DIR__ . '/koneksi.php';

function hitung_pesanan(PDO $db, array $in): array
{
    $set = pengaturan();
    $items = $in['items'] ?? null;
    if (!is_array($items) || !$items || count($items) > 60) {
        return ['err' => 'Keranjang kosong.'];
    }
    $prod = [];
    foreach (muat_produk() as $p) { $prod[$p['id']] = $p; }

    $baris = []; $subtotal = 0; $decant = 0; $qtyTotal = 0; $botol = 0; $perProduk = []; $mlPerProduk = [];
    $subReguler = 0; $qtyReguler = 0; $decantReguler = 0; // item reguler SAJA (tanpa Discovery Set) untuk dasar diskon
    foreach ($items as $it) {
        $q = (int)($it['qty'] ?? 0);
        if (($it['tipe'] ?? '') === 'discovery') { // Paket Discovery Set: harga flat, WAJIB 3 parfum berbeda (2 ml)
            if (!(int)$set['discovery_aktif']) { return ['err' => 'Paket Discovery Set sedang tidak tersedia.']; }
            if ($q < 1 || $q > 20) { return ['err' => 'Jumlah paket Discovery Set tidak valid.']; }
            $picks = array_values(array_unique(array_map('intval', (array)($it['picks'] ?? []))));
            $ok = count($picks) === 3;
            foreach ($picks as $pid) {
                if (isset($prod[$pid]) && !in_array($prod[$pid]['tier'], DISCOVERY_TIER, true)) { // Tier A (Niche) & B (Timur Tengah) dilarang
                    return ['err' => $prod[$pid]['brand'] . ' ' . $prod[$pid]['nama'] . ' tidak bisa dipilih: Paket Discovery Set hanya untuk parfum lokal Tier C dan D.'];
                }
                if (!isset($prod[$pid]) || !discovery_layak($prod[$pid])) { $ok = false; }
            }
            if (!$ok) { return ['err' => 'Paket Discovery Set: pilih tepat 3 parfum berbeda (Tier C/D, ukuran 2 ml) yang tersedia.']; }
            $harga = (int)$set['discovery_harga'];
            $detail = []; $modal = 0;
            foreach ($picks as $pid) {
                $detail[] = ['id' => $pid, 'nama' => $prod[$pid]['brand'] . ' – ' . $prod[$pid]['nama']];
                $modal += (int)$prod[$pid]['modal_per_ml'] * 2;
                $mlPerProduk[$pid] = ($mlPerProduk[$pid] ?? 0) + 2 * $q;
            }
            $subtotal += $harga * $q; $decant += $harga * $q; $qtyTotal += $q;
            $baris[] = ['tipe' => 'discovery', 'id' => null, 'nama' => 'Paket Discovery Set (3 × 2 ml)', 'ml' => 0, 'qty' => $q, 'harga' => $harga,
                'bt' => 0, 'biaya_botol' => 0, 'modal' => $modal, 'detail' => $detail];
            continue;
        }
        $id = (int)($it['id'] ?? 0); $ml = (int)($it['ml'] ?? 0); $bt = (int)($it['bt'] ?? 0);
        $p = $prod[$id] ?? null;
        if (!$p || $q < 1 || $q > 99 || $ml < 0) { return ['err' => 'Item keranjang tidak valid.']; }
        if (!($ml === 0 ? in_array('FB', ukuran_tersedia($p), true) : ml_valid($p, $ml))) {
            return ['err' => $p['brand'] . ' ' . $p['nama'] . ($ml === 0 ? ' (Full Bottle)' : " $ml ml") . ' sudah tidak tersedia / stok habis.'];
        }
        $harga = $ml === 0 ? harga_fb($p) : harga_efektif($p, $ml); // memakai harga flash sale bila masih berlaku
        if ($ml === 0 || $bt < 0 || $bt >= count(BOTOL)) { $bt = 0; }
        $biayaBotol = BOTOL[$bt]['biaya'] * $q;
        $subtotal += $harga * $q; $qtyTotal += $q; $botol += $biayaBotol;
        $subReguler += $harga * $q; $qtyReguler += $q;
        if ($ml > 0) { $decant += $harga * $q; $decantReguler += $harga * $q; $mlPerProduk[$id] = ($mlPerProduk[$id] ?? 0) + $ml * $q; }
        $perProduk[$id] = ($perProduk[$id] ?? 0) + $q;
        $baris[] = ['tipe' => 'produk', 'id' => $id, 'nama' => $p['brand'] . ' – ' . $p['nama'], 'ml' => $ml, 'qty' => $q, 'harga' => $harga,
            'bt' => $bt, 'biaya_botol' => $biayaBotol, 'modal' => $ml === 0 ? $p['modal_fb'] : (int)round($p['modal_per_ml'] * $ml), 'detail' => null];
    }

    // Bonus 2 pcs decant 2 ml jika belanja decant > Rp 250.000
    $bonusOk = $decant > BONUS_MIN; $bonus = [];
    if ($bonusOk) {
        foreach (array_slice((array)($in['bonus'] ?? []), 0, 2) as $bid) {
            $bid = (int)$bid; $p = $prod[$bid] ?? null;
            if (!$p || !array_filter(ukuran_tersedia($p), 'is_int') || $p['preloved'] || $p['sealed']) { continue; }
            $bonus[] = $bid; $mlPerProduk[$bid] = ($mlPerProduk[$bid] ?? 0) + 2;
        }
    }
    foreach ($mlPerProduk as $id => $ml) {
        if ($ml > $prod[$id]['stok_ml']) { return ['err' => 'Sisa cairan ' . $prod[$id]['brand'] . ' ' . $prod[$id]['nama'] . ' hanya ' . $prod[$id]['stok_ml'] . ' ml.']; }
    }
    // Minimum pembelian
    if ($subtotal < (int)$set['min_belanja']) { return ['err' => 'Minimum belanja ' . rp($set['min_belanja']) . '.']; }
    foreach ($perProduk as $id => $q) {
        if ($q < (int)$set['min_qty']) { return ['err' => 'Minimal ' . $set['min_qty'] . ' pcs untuk ' . $prod[$id]['brand'] . ' ' . $prod[$id]['nama'] . '.']; }
    }
    // Jarak dari titik pusat toko (Pindang Umak) & ongkir
    $lat = isset($in['lat']) && is_numeric($in['lat']) ? (float)$in['lat'] : null;
    $lng = isset($in['lng']) && is_numeric($in['lng']) ? (float)$in['lng'] : null;
    $jarak = null; $ongkir = 0;
    if ($lat !== null && $lng !== null) {
        if (abs($lat) > 90 || abs($lng) > 180) { return ['err' => 'Koordinat lokasi tidak valid.']; }
        $jarak = round(haversine(TOKO_LAT, TOKO_LNG, $lat, $lng), 2);
        if ($jarak > (float)$set['max_km']) { return ['err' => "Lokasi {$jarak} km dari toko, di luar jangkauan layanan ({$set['max_km']} km)."]; }
        $ongkir = hitung_ongkir($jarak);
    }
    // Diskon kuantitas & belanja decant > Rp 100.000 HANYA dari item reguler (Discovery Set tidak ikut), lalu voucher berkuota
    $pct = $qtyReguler >= 5 ? 0.10 : ($qtyReguler >= 3 ? 0.05 : 0.0);
    $dKuantitas = (int)round($subReguler * $pct);
    $dBelanja = $decantReguler > DISKON_BELANJA_MIN ? DISKON_BELANJA_NILAI : 0;
    $setelah = max(0, $subtotal - $dKuantitas - $dBelanja);
    $voucher = null; $dVoucher = 0;
    $kode = strtoupper(trim((string)($in['voucher'] ?? '')));
    if ($kode !== '') {
        $st = $db->prepare('SELECT * FROM voucher WHERE kode = ?');
        $st->execute([$kode]);
        $voucher = $st->fetch() ?: null;
        if (!$voucher || !(int)$voucher['aktif']) { return ['err' => 'Kode voucher tidak valid.']; }
        if ((int)$voucher['terpakai'] >= (int)$voucher['kuota_maks']) { return ['err' => 'Kuota voucher ' . $kode . ' sudah habis.']; }
        $dVoucher = $voucher['tipe'] === 'persen' ? (int)round($setelah * (int)$voucher['nilai'] / 100) : min($setelah, (int)$voucher['nilai']);
    }
    $total = max(0, $setelah - $dVoucher) + $botol + $ongkir;
    return ['baris' => $baris, 'subtotal' => $subtotal, 'decant' => $decant, 'qty' => $qtyTotal, 'pct' => $pct,
        'd_kuantitas' => $dKuantitas, 'd_belanja' => $dBelanja, 'd_voucher' => $dVoucher, 'voucher' => $voucher,
        'biaya_botol' => $botol, 'ongkir' => $ongkir, 'jarak' => $jarak, 'lat' => $lat, 'lng' => $lng,
        'total' => $total, 'bonus' => $bonus, 'bonus_ok' => $bonusOk, 'jam' => jam_status()];
}
function ringkas_pesanan(array $r): array
{
    return ['subtotal' => $r['subtotal'], 'diskon_kuantitas' => $r['d_kuantitas'], 'diskon_belanja' => $r['d_belanja'],
        'diskon_voucher' => $r['d_voucher'], 'voucher' => $r['voucher']['kode'] ?? '', 'biaya_botol' => $r['biaya_botol'],
        'ongkir' => $r['ongkir'], 'jarak' => $r['jarak'], 'total' => $r['total'], 'bonus_ok' => $r['bonus_ok'],
        'jam_aktif' => $r['jam']['aktif'], 'jam_teks' => $r['jam']['teks']];
}

// ============================================================ endpoint
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['ok' => false, 'err' => 'Metode tidak diizinkan.'], 405);
}
csrf_wajib(true);
$in = json_decode((string)($_POST['payload'] ?? '{}'), true);
if (!is_array($in)) {
    json_out(['ok' => false, 'err' => 'Data tidak valid.'], 400);
}
$db = db();
$aksi = $_POST['aksi'] ?? 'hitung';

if ($aksi === 'hitung') {
    $r = hitung_pesanan($db, $in);
    isset($r['err']) ? json_out(['ok' => false, 'err' => $r['err']]) : json_out(['ok' => true, 'ringkasan' => ringkas_pesanan($r)]);
}
if ($aksi !== 'kirim') {
    json_out(['ok' => false, 'err' => 'Aksi tidak dikenal.'], 400);
}

// ---- kirim pesanan ----
if (time() - (int)($_SESSION['order_ts'] ?? 0) < 8) {
    json_out(['ok' => false, 'err' => 'Terlalu cepat. Tunggu beberapa detik lalu coba lagi.'], 429);
}
$nama = trim((string)($in['nama'] ?? ''));
$telp = preg_replace('/\D/', '', (string)($in['telepon'] ?? ''));
if (str_starts_with($telp, '0')) { $telp = '62' . substr($telp, 1); }
$alamat = trim((string)($in['alamat'] ?? ''));
$metode = (string)($in['metode'] ?? '');
$catatan = mb_substr(trim((string)($in['catatan'] ?? '')), 0, 400);
$label = mb_substr(trim((string)($in['label'] ?? '')), 0, 80);
if (mb_strlen($nama) < 2 || mb_strlen($nama) > 80) { json_out(['ok' => false, 'err' => 'Isi nama pengguna (2–80 karakter).']); }
if (!preg_match('/^62\d{8,13}$/', $telp)) { json_out(['ok' => false, 'err' => 'Nomor telepon/WhatsApp tidak valid.']); }
if (mb_strlen($alamat) < 5 || mb_strlen($alamat) > 300) { json_out(['ok' => false, 'err' => 'Isi alamat lengkap.']); }
if (!in_array($metode, METODE_BAYAR, true)) { json_out(['ok' => false, 'err' => 'Pilih metode pembayaran.']); }
if (!isset($in['lat'], $in['lng'])) { json_out(['ok' => false, 'err' => 'Tentukan lokasi pengantaran di peta.']); }

$files = [];
try {
    $bukti = simpan_upload($_FILES['bukti'] ?? null, 'bukti');
    if (!$bukti) { json_out(['ok' => false, 'err' => 'Unggah bukti pembayaran.']); }
    $files[] = $bukti;
    $stiker = simpan_upload($_FILES['stiker'] ?? null, 'stiker');
    if ($stiker) { $files[] = $stiker; }
} catch (RuntimeException $e) {
    foreach ($files as $f) { @unlink(__DIR__ . '/' . $f); }
    json_out(['ok' => false, 'err' => $e->getMessage()]);
}

$kode = kode_order($db);
try {
    $db->beginTransaction();
    $r = hitung_pesanan($db, $in);
    if (isset($r['err'])) { throw new RuntimeException($r['err']); }
    if ($r['jarak'] === null) { throw new RuntimeException('Tentukan lokasi pengantaran di peta.'); }
    if ($r['voucher']) { // kuota dikonsumsi atomik: gagal bila sudah penuh
        $u = $db->prepare('UPDATE voucher SET terpakai = terpakai + 1 WHERE id = ? AND terpakai < kuota_maks AND aktif = 1');
        $u->execute([$r['voucher']['id']]);
        if ($u->rowCount() !== 1) { throw new RuntimeException('Kuota voucher ' . $r['voucher']['kode'] . ' sudah habis.'); }
    }
    $now = date('Y-m-d H:i:s');
    $db->prepare('INSERT INTO pesanan (kode,nama,telepon,alamat,lat,lng,jarak_km,ongkir,subtotal,diskon_kuantitas,diskon_belanja,diskon_voucher,voucher_kode,biaya_botol,total,metode_bayar,bukti_bayar,catatan,label_botol,stiker,bonus_json,status,jam_aktif,keterangan_jam,dibuat_pada)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?)')
        ->execute([$kode, $nama, $telp, $alamat, $r['lat'], $r['lng'], $r['jarak'], $r['ongkir'], $r['subtotal'], $r['d_kuantitas'],
            $r['d_belanja'], $r['d_voucher'], $r['voucher']['kode'] ?? null, $r['biaya_botol'], $r['total'], $metode, $bukti, $catatan,
            $label, $stiker, json_encode($r['bonus']), $r['jam']['aktif'] ? 1 : 0, $r['jam']['teks'], $now]);
    $ins = $db->prepare('INSERT INTO pesanan_item (pesanan_kode,produk_id,tipe,detail_json,nama_snapshot,ukuran_ml,qty,harga_satuan,jenis_botol,biaya_botol,modal_satuan) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($r['baris'] as $b) {
        $ins->execute([$kode, $b['id'], $b['tipe'], $b['detail'] ? json_encode($b['detail'], JSON_UNESCAPED_UNICODE) : null, $b['nama'], $b['ml'], $b['qty'], $b['harga'], $b['bt'], $b['biaya_botol'], $b['modal']]);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    foreach ($files as $f) { @unlink(__DIR__ . '/' . $f); }
    json_out(['ok' => false, 'err' => $e instanceof RuntimeException ? $e->getMessage() : 'Gagal menyimpan pesanan. Coba lagi.'], $e instanceof RuntimeException ? 200 : 500);
}
$_SESSION['order_ts'] = time();

$baris = array_map(fn($b) => '- ' . $b['qty'] . 'x ' . $b['nama'] . ($b['tipe'] === 'discovery' ? ': ' . implode(', ', array_column($b['detail'], 'nama')) : ' (' . ($b['ml'] ? $b['ml'] . ' ml' : 'Full Bottle') . ')'), $r['baris']);
$teks = "Halo Admin, saya konfirmasi pesanan *$kode*\nNama: $nama\nAlamat: $alamat (" . $r['jarak'] . " km dari toko)\n\n" . implode("\n", $baris)
    . "\n\nOngkir: " . ($r['ongkir'] ? rp($r['ongkir']) : 'Gratis') . "\n*TOTAL: " . rp($r['total']) . "*\nBayar: $metode\n" . $r['jam']['teks']
    . "\n\nBukti pembayaran sudah saya unggah di website.";
json_out(['ok' => true, 'kode' => $kode, 'total' => $r['total'], 'ongkir' => $r['ongkir'], 'jarak' => $r['jarak'],
    'jam_aktif' => $r['jam']['aktif'], 'jam_teks' => $r['jam']['teks'], 'wa_url' => wa_link((string)pengaturan()['wa_admin'], $teks)]);