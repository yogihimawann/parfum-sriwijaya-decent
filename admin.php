<?php
declare(strict_types=1);
/**
 * admin.php – dashboard Admin (wajib login).
 * Tab: pesanan (verifikasi, tolak, kirim ke kurir + peta) · produk (stok, HPP, harga, quick upload foto, CRUD)
 *      voucher (CRUD + kuota) · pengaturan (WA, IG, Shopee, rekening, minimum, kategori, akun kurir) · chat preloved
 */
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/ai_advisor.php';

$db = db();
if (isset($_GET['logout'])) { logout_role('admin'); }
$err = null;
if (($_POST['aksi'] ?? '') === 'login') { $err = proses_login('admin'); }
$admin = user_login('admin');
if (!$admin) { form_login('Login Admin', $err); exit; }

$tab = in_array($_GET['tab'] ?? '', ['pesanan', 'produk', 'voucher', 'pengaturan', 'chat', 'review'], true) ? $_GET['tab'] : 'pesanan';

// ------------------------------------------------------------------ logika
function verifikasi_pesanan(PDO $db, string $kode): string
{
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM pesanan WHERE kode = ?'); $st->execute([$kode]);
        $o = $st->fetch();
        if (!$o || (int)$o['status'] !== 1) { throw new RuntimeException('Pesanan tidak berstatus "menunggu verifikasi".'); }
        $it = $db->prepare('SELECT * FROM pesanan_item WHERE pesanan_kode = ?'); $it->execute([$kode]);
        $getP = $db->prepare('SELECT * FROM produk WHERE id = ?');
        $hpp = 0; $dec = 0; $fb = 0;
        foreach ($it->fetchAll() as $i) {
            if (($i['tipe'] ?? 'produk') === 'discovery') { // Paket Discovery Set: 3 parfum x 2 ml x jumlah paket
                foreach (json_arr($i['detail_json']) as $d) {
                    $getP->execute([(int)$d['id']]); $p = $getP->fetch();
                    $pakai = 2 * (int)$i['qty'];
                    if (!$p) { throw new RuntimeException('Parfum paket Discovery sudah dihapus.'); }
                    if ((int)$p['stok_ml'] < $pakai) { throw new RuntimeException('Sisa cairan ' . $d['nama'] . ' tinggal ' . $p['stok_ml'] . ' ml (butuh ' . $pakai . ' ml).'); }
                    $baru = (int)$p['stok_ml'] - $pakai;
                    $db->prepare('UPDATE produk SET stok_ml = ?, sold_out = ? WHERE id = ?')->execute([$baru, ($baru <= 0 && !(int)$p['fb_aktif']) ? 1 : (int)$p['sold_out'], $p['id']]);
                }
                $dec += 3 * (int)$i['qty'];
                $hpp += (int)$i['modal_satuan'] * (int)$i['qty'];
                continue;
            }
            $getP->execute([$i['produk_id']]); $p = $getP->fetch();
            if (!$p) { throw new RuntimeException('Produk ' . $i['nama_snapshot'] . ' sudah dihapus.'); }
            if ((int)$i['ukuran_ml'] > 0) {
                $pakai = (int)$i['ukuran_ml'] * (int)$i['qty'];
                if ((int)$p['stok_ml'] < $pakai) { throw new RuntimeException('Sisa cairan ' . $i['nama_snapshot'] . ' tinggal ' . $p['stok_ml'] . ' ml (butuh ' . $pakai . ' ml).'); }
                $baru = (int)$p['stok_ml'] - $pakai;
                $db->prepare('UPDATE produk SET stok_ml = ?, sold_out = ? WHERE id = ?')->execute([$baru, ($baru <= 0 && !(int)$p['fb_aktif']) ? 1 : (int)$p['sold_out'], $p['id']]);
                $dec += (int)$i['qty'];
            } else {
                $db->prepare('UPDATE produk SET fb_aktif = 0 WHERE id = ?')->execute([$p['id']]); // botol penuh terjual
                $fb += (int)$i['qty'];
            }
            $hpp += (int)$i['modal_satuan'] * (int)$i['qty'];
        }
        foreach (json_arr($o['bonus_json']) as $bid) { // bonus 2 ml ikut memotong stok & HPP
            $getP->execute([(int)$bid]); $p = $getP->fetch();
            if ($p && (int)$p['stok_ml'] >= 2) {
                $db->prepare('UPDATE produk SET stok_ml = stok_ml - 2 WHERE id = ?')->execute([$p['id']]);
                $hpp += (int)round((int)$p['modal_per_ml'] * 2);
            }
        }
        $diskon = (int)$o['diskon_kuantitas'] + (int)$o['diskon_belanja'] + (int)$o['diskon_voucher'];
        $db->prepare('INSERT INTO keuangan (tanggal,tipe,kategori,keterangan,nominal,omzet,diskon,hpp,ongkir,jml_decant,jml_fb,pesanan_kode,dibuat_pada) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([date('Y-m-d'), 'pemasukan', 'penjualan', 'Pesanan ' . $kode . ' – ' . $o['nama'], $o['total'], (int)$o['subtotal'] + (int)$o['biaya_botol'], $diskon, $hpp, $o['ongkir'], $dec, $fb, $kode, date('Y-m-d H:i:s')]);
        $db->prepare('UPDATE pesanan SET status = 2, hpp = ?, diverifikasi_pada = ? WHERE kode = ?')->execute([$hpp, date('Y-m-d H:i:s'), $kode]);
        $db->commit();
        return "Pesanan $kode diverifikasi: stok cairan berkurang dan masuk laporan keuangan.";
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}
/** Validasi input Flash Sale (harga promo untuk ukuran acuan + batas waktu WIB). Kosong = tanpa promo. */
function flash_dari_form(array $in, int $id): array
{
    $harga = (int)preg_replace('/\D/', '', (string)($in['harga_flash_sale'] ?? ''));
    $batas = trim((string)($in['batas_flash_sale'] ?? ''));
    if ($harga <= 0 && $batas === '') { return [null, null]; }
    if ($harga <= 0 || $batas === '') { throw new RuntimeException('Flash Sale: isi harga promo DAN tanggal/jam berakhir (atau kosongkan keduanya).'); }
    $ts = strtotime(str_replace('T', ' ', $batas));
    if (!$ts) { throw new RuntimeException('Format tanggal/jam promo tidak valid.'); }
    foreach (muat_produk() as $p) {
        if ($p['id'] === $id) {
            $acuan = harga_ukuran($p, ukuran_acuan($p));
            if ($acuan > 0 && $harga >= $acuan) { throw new RuntimeException('Harga promo harus lebih murah dari harga normal ' . ukuran_acuan($p) . ' ml (' . rp($acuan) . ').'); }
        }
    }
    return [$harga, date('Y-m-d H:i:s', $ts)];
}
function data_produk_form(array $in, ?array $lama = null): array
{
    [$vibe, ] = ai_vibe_ids((string)($in['vibe_text'] ?? ''));
    [$notes, $vx] = ai_notes_ids((string)($in['notes_text'] ?? ''));
    $vibe = array_values(array_unique(array_merge($vibe, $vx)));
    $slot = in_array($in['time_slot'] ?? '', ['day', 'night', 'all'], true) ? $in['time_slot'] : 'all';
    $env = ($in['lingkungan'] ?? 'both') === 'both' ? ['indoor', 'outdoor'] : [in_array($in['lingkungan'] ?? '', ['indoor', 'outdoor'], true) ? $in['lingkungan'] : 'indoor'];
    $gender = array_values(array_intersect(explode('+', (string)($in['gender'] ?? 'unisex')), ['masculine', 'feminine', 'unisex'])) ?: ['unisex'];
    $uk = [];
    foreach ([1, 2, 3, 5, 10, 15] as $ml) { if (!empty($in['uk'][$ml])) { $uk[] = $ml; } }
    $cust = [];
    foreach ([1, 2, 3, 5, 10, 15, 'FB'] as $k) { $v = (int)preg_replace('/\D/', '', (string)($in['hc'][$k] ?? '')); if ($v > 0) { $cust[(string)$k] = $v; } }
    return ['tier' => (string)($in['tier'] ?? 'C'), 'brand' => mb_substr(trim((string)($in['brand'] ?? '')), 0, 80), 'nama' => mb_substr(trim((string)($in['nama'] ?? '')), 0, 100),
        'dupe' => mb_substr(trim((string)($in['dupe'] ?? '')), 0, 120), 'aroma_teks' => mb_substr(trim((string)($in['vibe_text'] ?? '')), 0, 200),
        'vibe' => json_encode($vibe), 'notes' => json_encode($notes), 'notes_confidence' => in_array($in['conf'] ?? '', ['verified', 'estimated', 'unverified'], true) ? $in['conf'] : 'unverified',
        'time_slot' => $slot, 'time_est' => 0, 'waktu_label' => ['day' => 'Pagi-sore', 'night' => 'Sore-malam', 'all' => 'Pagi-malam'][$slot], 'lingkungan' => json_encode($env),
        'gender' => json_encode($gender), 'versatility' => in_array($in['versatility'] ?? '', ['low', 'medium', 'high'], true) ? $in['versatility'] : 'medium', 'vs_raw' => '',
        'ukuran' => json_encode($uk), 'fb_aktif' => !empty($in['fb_aktif']) ? 1 : 0, 'harga_fb' => max(0, (int)preg_replace('/\D/', '', (string)($in['harga_fb'] ?? '0'))),
        'stok_ml' => max(0, (int)($in['stok_ml'] ?? 0)), 'sold_out' => !empty($in['sold_out']) ? 1 : 0, 'sealed' => ($in['tipe'] ?? '') === 'seg' ? 1 : 0, 'preloved' => ($in['tipe'] ?? '') === 'pre' ? 1 : 0,
        'harga_custom' => json_encode((object)$cust), 'modal_per_ml' => max(0, (int)($in['modal_per_ml'] ?? 0)), 'modal_fb' => max(0, (int)($in['modal_fb'] ?? 0)),
        'deskripsi' => mb_substr(trim((string)($in['deskripsi'] ?? '')), 0, 400)];
}

// ------------------------------------------------------------------ aksi POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_wajib();
    $a = (string)($_POST['aksi'] ?? '');
    $kembali = 'admin.php?tab=' . $tab;
    try {
        switch ($a) {
            case 'verifikasi': flash(verifikasi_pesanan($db, (string)$_POST['kode'])); $kembali = 'admin.php?tab=pesanan'; break;
            case 'tolak':
                $db->beginTransaction();
                $st = $db->prepare('SELECT voucher_kode FROM pesanan WHERE kode = ? AND status = 1'); $st->execute([$_POST['kode']]);
                if ($o = $st->fetch()) {
                    $db->prepare('UPDATE pesanan SET status = 9 WHERE kode = ?')->execute([$_POST['kode']]);
                    if ($o['voucher_kode']) { $db->prepare('UPDATE voucher SET terpakai = terpakai - 1 WHERE kode = ? AND terpakai > 0')->execute([$o['voucher_kode']]); }
                }
                $db->commit(); flash('Pesanan ditolak; kuota voucher dikembalikan.'); $kembali = 'admin.php?tab=pesanan'; break;
            case 'kirim':
                $k = $db->prepare("SELECT id FROM users WHERE id = ? AND role = 'kurir' AND aktif = 1"); $k->execute([(int)$_POST['kurir_id']]);
                if (!$k->fetchColumn()) { throw new RuntimeException('Pilih kurir.'); }
                $u = $db->prepare('UPDATE pesanan SET status = 3, kurir_id = ?, dikirim_pada = ? WHERE kode = ? AND status = 2');
                $u->execute([(int)$_POST['kurir_id'], date('Y-m-d H:i:s'), $_POST['kode']]);
                flash($u->rowCount() ? 'Pesanan diteruskan ke kurir.' : 'Pesanan harus berstatus "diracik" dulu.', $u->rowCount() ? 'ok' : 'e'); $kembali = 'admin.php?tab=pesanan'; break;
            case 'produk_cepat':
                [$hf, $bf] = flash_dari_form($_POST, (int)$_POST['id']);
                $db->prepare('UPDATE produk SET stok_ml = ?, sold_out = ?, modal_per_ml = ?, modal_fb = ?, harga_fb = ?, harga_flash_sale = ?, batas_flash_sale = ? WHERE id = ?')
                    ->execute([max(0, (int)$_POST['stok_ml']), empty($_POST['sold_out']) ? 0 : 1, max(0, (int)$_POST['modal_per_ml']), max(0, (int)$_POST['modal_fb']), max(0, (int)$_POST['harga_fb']), $hf, $bf, (int)$_POST['id']]);
                flash($hf ? 'Stok, HPP, dan Flash Sale disimpan.' : 'Stok & HPP disimpan.'); break;
            case 'produk_foto':
                $path = simpan_upload($_FILES['foto'] ?? null, 'produk');
                if (!$path) { throw new RuntimeException('Pilih file foto.'); }
                $db->prepare('UPDATE produk SET foto = ? WHERE id = ?')->execute([$path, (int)$_POST['id']]); flash('Foto produk diperbarui.'); break;
            case 'produk_simpan':
                $d = data_produk_form($_POST); if ($d['brand'] === '' || $d['nama'] === '') { throw new RuntimeException('Brand dan nama wajib diisi.'); }
                $set = implode(',', array_map(fn($k) => "$k = ?", array_keys($d)));
                $db->prepare("UPDATE produk SET $set WHERE id = ?")->execute([...array_values($d), (int)$_POST['id']]); flash('Produk diperbarui.'); break;
            case 'produk_tambah':
                $d = data_produk_form($_POST); if ($d['brand'] === '' || $d['nama'] === '') { throw new RuntimeException('Brand dan nama wajib diisi.'); }
                if (($d['sealed'] || $d['preloved']) && !($d['fb_aktif'] && $d['harga_fb'] > 0)) { throw new RuntimeException('Segel/Preloved wajib mengaktifkan Full Bottle + harga.'); }
                $db->prepare('INSERT INTO produk (' . implode(',', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d)); flash('Parfum ditambahkan.'); break;
            case 'produk_hapus':
                try { $db->prepare('DELETE FROM produk WHERE id = ?')->execute([(int)$_POST['id']]); flash('Produk dihapus.'); }
                catch (PDOException) { flash('Produk punya riwayat pesanan/review. Tandai Sold Out saja.', 'e'); } break;
            case 'voucher_tambah':
                $kode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$_POST['kode']));
                if ($kode === '' || (int)$_POST['nilai'] <= 0 || (int)$_POST['kuota_maks'] < 1) { throw new RuntimeException('Isi kode, nilai, dan kuota (min. 1).'); }
                $db->prepare('INSERT INTO voucher (kode,tipe,nilai,kuota_maks,terpakai,aktif) VALUES (?,?,?,?,0,1)')->execute([$kode, $_POST['tipe'] === 'persen' ? 'persen' : 'nominal', (int)$_POST['nilai'], (int)$_POST['kuota_maks']]); flash("Voucher $kode ditambahkan."); break;
            case 'voucher_simpan':
                $db->prepare('UPDATE voucher SET tipe = ?, nilai = ?, kuota_maks = ?, aktif = ?, terpakai = ? WHERE id = ?')
                    ->execute([$_POST['tipe'] === 'persen' ? 'persen' : 'nominal', max(1, (int)$_POST['nilai']), max(1, (int)$_POST['kuota_maks']), empty($_POST['aktif']) ? 0 : 1, max(0, (int)$_POST['terpakai']), (int)$_POST['id']]); flash('Voucher disimpan.'); break;
            case 'voucher_hapus':
                try { $db->prepare('DELETE FROM voucher WHERE id = ?')->execute([(int)$_POST['id']]); flash('Voucher dihapus.'); }
                catch (PDOException) { flash('Voucher sudah dipakai pesanan. Nonaktifkan saja.', 'e'); } break;
            case 'pengaturan':
                $db->prepare('UPDATE pengaturan SET nama_toko=?, wa_admin=?, instagram_url=?, shopee_url=?, rekening_teks=?, min_belanja=?, min_qty=?, max_km=?, discovery_harga=?, discovery_aktif=? WHERE id = 1')
                    ->execute([mb_substr(trim($_POST['nama_toko']), 0, 80) ?: 'Sriwijaya Scent', preg_replace('/\D/', '', (string)$_POST['wa_admin']),
                        filter_var(trim((string)$_POST['instagram_url']), FILTER_VALIDATE_URL) ?: '', filter_var(trim((string)$_POST['shopee_url']), FILTER_VALIDATE_URL) ?: '',
                        trim((string)$_POST['rekening_teks']), max(0, (int)$_POST['min_belanja']), max(1, (int)$_POST['min_qty']), max(1, (float)$_POST['max_km']),
                        max(1000, (int)preg_replace('/\D/', '', (string)$_POST['discovery_harga'])), empty($_POST['discovery_aktif']) ? 0 : 1]);
                flash('Pengaturan disimpan.'); break;
            case 'kategori_tambah':
                $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$_POST['kode'])); if ($k === '' || trim((string)$_POST['nama']) === '') { throw new RuntimeException('Isi kode & nama kategori.'); }
                $db->prepare('INSERT INTO kategori (kode,nama) VALUES (?,?)')->execute([$k, trim((string)$_POST['nama'])]); flash('Kategori ditambahkan (harga default memakai tabel tier C).'); break;
            case 'kurir_tambah':
                if (strlen((string)$_POST['password']) < 6 || trim((string)$_POST['username']) === '') { throw new RuntimeException('Username wajib dan password minimal 6 karakter.'); }
                $db->prepare("INSERT INTO users (username,password_hash,role,nama,no_wa,plat_nomor,aktif,dibuat_pada) VALUES (?,?,'kurir',?,?,?,1,?)")
                    ->execute([trim($_POST['username']), password_hash((string)$_POST['password'], PASSWORD_DEFAULT), trim($_POST['nama']), preg_replace('/\D/', '', (string)$_POST['no_wa']), trim($_POST['plat']), date('Y-m-d H:i:s')]); flash('Akun kurir dibuat.'); break;
            case 'review_hapus': // moderasi: hapus review (dan fotonya)
                $r = $db->prepare('SELECT foto_review FROM review WHERE id = ?'); $r->execute([(int)$_POST['id']]); $fr = $r->fetchColumn();
                $db->prepare('DELETE FROM review WHERE id = ?')->execute([(int)$_POST['id']]);
                if ($fr && str_starts_with((string)$fr, 'uploads/review/')) { @unlink(__DIR__ . '/' . $fr); }
                flash('Review dihapus.'); break;
            case 'chat_balas':
                $th = (string)$_POST['thread']; $kembali = 'admin.php?tab=chat&thread=' . urlencode($th);
                $pesan = mb_substr(trim((string)$_POST['pesan']), 0, 600);
                if ($pesan === '') { throw new RuntimeException('Tulis balasan.'); }
                $l = $db->prepare('SELECT status_deal FROM preloved_chat WHERE thread = ? ORDER BY id DESC LIMIT 1'); $l->execute([$th]);
                $db->prepare("INSERT INTO preloved_chat (thread,pengirim,pesan,status_deal,dibuat_pada) VALUES (?,'admin',?,?,?)")->execute([$th, $pesan, $l->fetchColumn() ?: 'nego', date('Y-m-d H:i:s')]); break;
            case 'chat_status':
                $th = (string)$_POST['thread']; $s = $_POST['status'] === 'deal' ? 'deal' : 'batal'; $kembali = 'admin.php?tab=chat&thread=' . urlencode($th);
                $db->prepare("INSERT INTO preloved_chat (thread,pengirim,pesan,status_deal,dibuat_pada) VALUES (?,'sistem',?,?,?)")->execute([$th, $s === 'deal' ? 'Deal – Lanjut COD Unsri' : 'Batal / Belum Cocok', $s, date('Y-m-d H:i:s')]); break;
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        flash($e instanceof RuntimeException || $e instanceof PDOException ? $e->getMessage() : 'Terjadi kesalahan.', 'e');
    }
    redirect($kembali);
}

// ------------------------------------------------------------------ tampilan
$nav = '';
foreach (['pesanan' => 'Pesanan', 'produk' => 'Produk & Stok', 'voucher' => 'Voucher', 'pengaturan' => 'Pengaturan', 'chat' => 'Chat Preloved', 'review' => 'Review'] as $k => $n) { $nav .= '<a href="admin.php?tab=' . $k . '" class="' . ($tab === $k ? 'on' : '') . '">' . $n . '</a>'; }
$nav .= '<a href="keuangan.php">💰 Keuangan</a><a href="index.php" target="_blank">Toko</a><a href="admin.php?logout=1">Logout (' . h($admin['username']) . ')</a>';
panel_awal('Admin – Sriwijaya Scent', $nav, $tab === 'pesanan');
$tok = '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';

if ($tab === 'pesanan') {
    $filter = (int)($_GET['st'] ?? 0);
    if ($filter) {
        $q = $db->prepare('SELECT * FROM pesanan WHERE status = ? ORDER BY dibuat_pada DESC LIMIT 100');
        $q->execute([$filter]);
    } else {
        $q = $db->query('SELECT * FROM pesanan ORDER BY (status = 1) DESC, dibuat_pada DESC LIMIT 100');
    }
    $pesanan = $q->fetchAll();
    $kurir = $db->query("SELECT id, nama, plat_nomor FROM users WHERE role = 'kurir' AND aktif = 1")->fetchAll();
    $pin = [];
    foreach ($pesanan as $o) { if ((int)$o['status'] >= 1 && (int)$o['status'] <= 3) { $pin[] = ['kode' => $o['kode'], 'nama' => $o['nama'], 'lat' => (float)$o['lat'], 'lng' => (float)$o['lng'], 's' => (int)$o['status'], 'kl' => $o['kurir_lat'], 'kg' => $o['kurir_lng']]; } }
    echo '<h2>Pesanan</h2><div class="row">';
    foreach ([0 => 'Semua', 1 => 'Menunggu verifikasi', 2 => 'Diracik', 3 => 'Diantar', 4 => 'Selesai', 9 => 'Ditolak'] as $s => $n) { echo '<a class="btn2" style="text-decoration:none" href="admin.php?tab=pesanan&st=' . $s . '">' . $n . '</a>'; }
    echo '</div><div id="petaAdm" class="peta"></div>';
    foreach ($pesanan as $o) {
        $it = $db->prepare('SELECT * FROM pesanan_item WHERE pesanan_kode = ?'); $it->execute([$o['kode']]);
        $s = (int)$o['status'];
        echo '<div class="card"><div class="rr"><b>' . h($o['kode']) . '</b><span class="bdg">' . h(STATUS_LABEL[$s] ?? $s) . '</span></div>';
        echo '<div>' . h($o['nama']) . ' · <a href="' . h(wa_link($o['telepon'])) . '" target="_blank" rel="noopener">' . h($o['telepon']) . '</a><br>' . h($o['alamat']) . ' <span class="mu">(' . h($o['jarak_km']) . ' km · <a target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat=' . h($o['lat']) . '&mlon=' . h($o['lng']) . '#map=16/' . h($o['lat']) . '/' . h($o['lng']) . '">peta</a>)</span></div>';
        echo '<div class="kecil ' . ($o['jam_aktif'] ? 'ok' : '') . '">' . h($o['keterangan_jam']) . '</div><ul>';
        foreach ($it->fetchAll() as $i) { echo '<li>' . h($i['qty']) . '× ' . h(item_label($i)) . ($i['jenis_botol'] ? ' · ' . h(BOTOL[(int)$i['jenis_botol']]['nama'] ?? '') : '') . '</li>'; }
        echo '</ul><div class="kecil mu">Subtotal ' . rp($o['subtotal']) . ' · diskon ' . rp((int)$o['diskon_kuantitas'] + (int)$o['diskon_belanja'] + (int)$o['diskon_voucher']) . ($o['voucher_kode'] ? ' (voucher ' . h($o['voucher_kode']) . ')' : '') . ' · botol ' . rp($o['biaya_botol']) . ' · ongkir ' . rp($o['ongkir']) . '</div>';
        echo '<div><b>Total ' . rp($o['total']) . '</b> · ' . h($o['metode_bayar']) . '</div>';
        if (json_arr($o['bonus_json'])) { echo '<div class="kecil ok">Bonus 2 ml: produk #' . h(implode(', #', json_arr($o['bonus_json']))) . '</div>'; }
        if ($o['label_botol']) { echo '<div class="kecil">Label botol: ' . h($o['label_botol']) . '</div>'; }
        if ($o['catatan']) { echo '<div class="kecil">Catatan: ' . h($o['catatan']) . '</div>'; }
        echo '<div class="row">' . ($o['bukti_bayar'] ? '<a href="' . h($o['bukti_bayar']) . '" target="_blank"><img class="thumb" src="' . h($o['bukti_bayar']) . '" alt="Bukti bayar"></a>' : '')
            . ($o['stiker'] ? '<a href="' . h($o['stiker']) . '" target="_blank"><img class="thumb" src="' . h($o['stiker']) . '" alt="Stiker"></a>' : '')
            . ($o['bukti_terima'] ? '<a href="' . h($o['bukti_terima']) . '" target="_blank"><img class="thumb" src="' . h($o['bukti_terima']) . '" alt="Bukti terima"></a>' : '') . '</div>';
        echo '<div class="row" style="margin-top:8px">';
        if ($s === 1) {
            echo '<form method="post">' . $tok . '<input type="hidden" name="aksi" value="verifikasi"><input type="hidden" name="kode" value="' . h($o['kode']) . '"><button class="btn">Verifikasi pembayaran & racik</button></form>'
                . '<form method="post" onsubmit="return confirm(\'Tolak pesanan ini?\')">' . $tok . '<input type="hidden" name="aksi" value="tolak"><input type="hidden" name="kode" value="' . h($o['kode']) . '"><button class="btn r">Tolak</button></form>';
        } elseif ($s === 2) {
            echo '<form method="post" class="row">' . $tok . '<input type="hidden" name="aksi" value="kirim"><input type="hidden" name="kode" value="' . h($o['kode']) . '"><select name="kurir_id" style="width:auto" required><option value="">Pilih kurir</option>';
            foreach ($kurir as $k) { echo '<option value="' . $k['id'] . '">' . h($k['nama'] . ' · ' . $k['plat_nomor']) . '</option>'; }
            echo '</select><button class="btn">Teruskan ke kurir (st=3)</button></form>';
        } elseif ($s === 3 && $o['kurir_update']) {
            echo '<span class="kecil ok">Kurir terakhir update GPS: ' . h($o['kurir_update']) . ' · ETA ±' . h($o['eta_menit']) . ' menit</span>';
        }
        echo '</div></div>';
    }
    if (!$pesanan) { echo '<div class="card mu">Belum ada pesanan.</div>'; }
    echo '<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script><script>const PIN=' . json_encode($pin, JSON_HEX_TAG | JSON_HEX_AMP) . ',TOKO=[' . TOKO_LAT . ',' . TOKO_LNG . '];
const m=L.map("petaAdm").setView(TOKO,12);L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png",{maxZoom:19,attribution:"&copy; OpenStreetMap"}).addTo(m);
L.marker(TOKO).addTo(m).bindPopup("Pusat toko: Pindang Umak, Bukit Kecil");L.circle(TOKO,{radius:5000,color:"#d4af37",fillOpacity:.05}).addTo(m);
const esc=s=>String(s).replace(/[&<>"]/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",\'"\':"&quot;"}[c]));
PIN.forEach(p=>{L.marker([p.lat,p.lng]).addTo(m).bindPopup("<b>"+esc(p.kode)+"</b><br>"+esc(p.nama)+" · status "+p.s);if(p.kl)L.circleMarker([p.kl,p.kg],{radius:8,color:"#25d366"}).addTo(m).bindPopup("Kurir "+esc(p.kode))});</script>';
}

if ($tab === 'produk') {
    $kat = $db->query('SELECT kode, nama FROM kategori ORDER BY kode')->fetchAll(PDO::FETCH_KEY_PAIR);
    $produk = muat_produk();
    $kosong = count(array_filter($produk, fn($p) => $p['modal_per_ml'] === 0));
    echo '<h2>Produk, Stok & HPP</h2><p class="mu kecil">' . count($produk) . ' produk · <b class="' . ($kosong ? 'bad' : 'ok') . '">' . $kosong . ' produk HPP/ml belum diisi</b> (laba bersih akan tampak terlalu besar sampai HPP diisi).</p>';
    $opsKat = '';
    foreach ($kat as $k => $n) { $opsKat .= '<option value="' . h($k) . '">' . h($k . ' – ' . $n) . '</option>'; }
    $formFields = function (?array $p) use ($opsKat) {
        $v = fn($k, $d = '') => h($p[$k] ?? $d);
        $gen = $p ? implode('+', $p['gender']) : 'unisex'; $env = $p ? (count($p['lingkungan']) > 1 ? 'both' : $p['lingkungan'][0]) : 'both';
        $opt = fn(array $a, $cur) => implode('', array_map(fn($x) => '<option value="' . $x[0] . '"' . ($cur === $x[0] ? ' selected' : '') . '>' . $x[1] . '</option>', $a));
        $o = '<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr))"><div><label>Brand</label><input name="brand" value="' . $v('brand') . '" required></div><div><label>Nama</label><input name="nama" value="' . $v('nama') . '" required></div>'
            . '<div><label>Kategori</label><select name="tier">' . str_replace('value="' . ($p['tier'] ?? 'C') . '"', 'value="' . ($p['tier'] ?? 'C') . '" selected', $opsKat) . '</select></div><div><label>Dupe / inspired by</label><input name="dupe" value="' . $v('dupe') . '"></div>'
            . '<div style="grid-column:1/-1"><label>Karakter Aroma Umum (VIBE), pisahkan koma</label><input name="vibe_text" value="' . h($p ? implode(', ', array_map('ai_label_vibe', $p['vibe'])) : '') . '" placeholder="Fresh, Sweet, Fruity, Woody"></div>'
            . '<div style="grid-column:1/-1"><label>Notes Spesifik, pisahkan koma</label><input name="notes_text" value="' . h($p ? implode(', ', array_map('ai_label_note', $p['notes'])) : '') . '" placeholder="Pineapple, Bergamot, Ginger, Green Apple"></div>'
            . '<div><label>Waktu Pemakaian</label><select name="time_slot">' . $opt([['day', 'Day'], ['night', 'Night'], ['all', 'All']], $p['time_slot'] ?? 'all') . '</select></div>'
            . '<div><label>Lingkungan</label><select name="lingkungan">' . $opt([['indoor', 'Indoor'], ['outdoor', 'Outdoor'], ['both', 'Both']], $env) . '</select></div>'
            . '<div><label>Gender</label><select name="gender">' . $opt([['masculine', 'Masculine'], ['feminine', 'Feminine'], ['unisex', 'Unisex'], ['masculine+unisex', 'Masculine / unisex'], ['feminine+unisex', 'Feminine / unisex']], $gen) . '</select></div>'
            . '<div><label>Versatility</label><select name="versatility">' . $opt([['low', 'Low'], ['medium', 'Medium'], ['high', 'High']], $p['versatility'] ?? 'medium') . '</select></div>'
            . '<div><label>Status keakuratan notes</label><select name="conf">' . $opt([['verified', 'Verified (data pemilik)'], ['estimated', 'Estimated'], ['unverified', 'Unverified']], $p['notes_confidence'] ?? 'unverified') . '</select></div>'
            . '<div><label>Tipe</label><select name="tipe">' . $opt([['dec', 'Decant'], ['seg', 'Full Bottle Segel (BNIB)'], ['pre', 'Preloved']], $p ? ($p['sealed'] ? 'seg' : ($p['preloved'] ? 'pre' : 'dec')) : 'dec') . '</select></div>'
            . '<div><label>Sisa cairan induk (ml)</label><input type="number" name="stok_ml" min="0" value="' . $v('stok_ml', '100') . '"></div><div><label>HPP / ml (Rp)</label><input type="number" name="modal_per_ml" min="0" value="' . $v('modal_per_ml', '0') . '"></div>'
            . '<div><label>HPP Full Bottle (Rp)</label><input type="number" name="modal_fb" min="0" value="' . $v('modal_fb', '0') . '"></div><div><label>Harga Full Bottle (Rp)</label><input type="number" name="harga_fb" min="0" value="' . $v('harga_fb', '0') . '"></div></div>';
        $o .= '<div class="row" style="margin:6px 0"><span class="kecil mu">Ukuran tersedia:</span>';
        foreach ([1, 2, 3, 5, 10, 15] as $ml) { $o .= '<label style="display:inline"><input type="checkbox" name="uk[' . $ml . ']" value="1" ' . (!$p ? ($ml <= 10 && $ml != 15 ? 'checked' : '') : (in_array($ml, $p['ukuran'], true) ? 'checked' : '')) . '> ' . $ml . ' ml</label>'; }
        $o .= '<label style="display:inline"><input type="checkbox" name="fb_aktif" value="1" ' . ($p && $p['fb_aktif'] ? 'checked' : '') . '> Full Bottle</label><label style="display:inline"><input type="checkbox" name="sold_out" value="1" ' . ($p && $p['sold_out'] ? 'checked' : '') . '> Sold Out</label></div>';
        $o .= '<div class="kecil mu">Harga pasar khusus (kosong = rumus tier):</div><div class="row">';
        foreach ([1, 2, 3, 5, 10, 15, 'FB'] as $k) { $o .= '<div style="width:90px"><label>' . $k . '</label><input type="number" min="0" name="hc[' . $k . ']" value="' . h($p['harga_custom'][(string)$k] ?? '') . '"></div>'; }
        return $o . '</div><label>Deskripsi</label><input name="deskripsi" value="' . $v('deskripsi') . '" maxlength="400">';
    };
    echo '<details class="card"><summary><b>+ Tambah parfum baru</b></summary><form method="post">' . $tok . '<input type="hidden" name="aksi" value="produk_tambah">' . $formFields(null) . '<button class="btn" style="margin-top:8px">Simpan parfum</button></form></details>';
    echo '<input id="cari" placeholder="Cari produk…" oninput="document.querySelectorAll(\'.pr\').forEach(e=>e.style.display=e.dataset.n.includes(this.value.toLowerCase())?\'\':\'none\')" style="max-width:340px"><div class="grid">';
    foreach ($produk as $p) {
        $id = $p['id'];
        echo '<div class="card pr" data-n="' . h(mb_strtolower($p['brand'] . ' ' . $p['nama'])) . '"><div class="row">'
            . ($p['foto'] ? '<img class="thumb" src="' . h($p['foto']) . '" alt="">' : '<div class="thumb"></div>')
            . '<div><b>' . h($p['brand'] . ' – ' . $p['nama']) . '</b><br><span class="kecil mu">' . h(AI_SLOT[$p['time_slot']]) . ' · ' . h(implode('/', $p['gender'])) . '</span></div></div>'
            // QUICK UPLOAD FOTO: otomatis terkirim begitu file dipilih
            . '<form method="post" enctype="multipart/form-data" style="margin:6px 0">' . $tok . '<input type="hidden" name="aksi" value="produk_foto"><input type="hidden" name="id" value="' . $id . '"><label>📷 Quick upload foto (JPG/PNG/WEBP, maks 3 MB)</label><input type="file" name="foto" accept="image/*" onchange="this.form.submit()"></form>'
            . '<form method="post">' . $tok . '<input type="hidden" name="aksi" value="produk_cepat"><input type="hidden" name="id" value="' . $id . '"><div class="grid" style="grid-template-columns:repeat(2,1fr);gap:6px">'
            . '<div><label>Sisa cairan (ml)</label><input type="number" min="0" name="stok_ml" value="' . $p['stok_ml'] . '"></div><div><label>Harga Full Bottle</label><input type="number" min="0" name="harga_fb" value="' . $p['harga_fb'] . '"></div>'
            . '<div><label>HPP / ml (Rp)</label><input type="number" min="0" name="modal_per_ml" value="' . $p['modal_per_ml'] . '"></div><div><label>HPP Full Bottle (Rp)</label><input type="number" min="0" name="modal_fb" value="' . $p['modal_fb'] . '"></div>'
            . '<div><label>🔥 Harga promo (' . ukuran_acuan($p) . ' ml)</label><input type="number" min="0" name="harga_flash_sale" value="' . h($p['harga_flash_sale'] ?: '') . '" placeholder="normal ' . harga_ukuran($p, ukuran_acuan($p)) . '"></div>'
            . '<div><label>Promo berakhir (WIB)</label><input type="datetime-local" name="batas_flash_sale" value="' . h($p['batas_flash_sale'] ? date('Y-m-d\\TH:i', strtotime((string)$p['batas_flash_sale'])) : '') . '"></div></div>'
            . '<div class="kecil ' . (flash_aktif($p) ? 'ok' : 'mu') . '">' . (flash_aktif($p) ? '🔥 Flash Sale AKTIF sampai ' . h($p['batas_flash_sale']) . ' (ukuran lain diskon proporsional, Full Bottle tidak ikut)' : ($p['harga_flash_sale'] ? 'Promo sudah berakhir (' . h($p['batas_flash_sale']) . ')' : 'Kosongkan harga & waktu untuk menonaktifkan promo')) . '</div>'
            . '<div class="row" style="margin-top:6px"><label style="display:inline"><input type="checkbox" name="sold_out" value="1" ' . ($p['sold_out'] ? 'checked' : '') . '> Sold Out</label><button class="btn">Simpan stok & HPP</button></div></form>'
            . '<details style="margin-top:6px"><summary class="kecil">Edit lengkap / hapus</summary><form method="post">' . $tok . '<input type="hidden" name="aksi" value="produk_simpan"><input type="hidden" name="id" value="' . $id . '">' . $formFields($p) . '<button class="btn" style="margin-top:6px">Simpan perubahan</button></form>'
            . '<form method="post" onsubmit="return confirm(\'Hapus produk ini?\')" style="margin-top:6px">' . $tok . '<input type="hidden" name="aksi" value="produk_hapus"><input type="hidden" name="id" value="' . $id . '"><button class="btn r">Hapus produk</button></form></details></div>';
    }
    echo '</div>';
}

if ($tab === 'voucher') {
    echo '<h2>Voucher berkuota</h2><p class="mu kecil">Voucher ditolak otomatis bila <code>terpakai ≥ kuota_maks</code> atau dinonaktifkan. Kuota dikembalikan jika pesanan ditolak.</p>';
    echo '<form method="post" class="card row">' . $tok . '<input type="hidden" name="aksi" value="voucher_tambah"><div><label>Kode</label><input name="kode" placeholder="UNSRIJAYA101" required></div><div><label>Tipe</label><select name="tipe"><option value="nominal">Nominal (Rp)</option><option value="persen">Persen (%)</option></select></div><div><label>Nilai</label><input type="number" name="nilai" min="1" required></div><div><label>Kuota maks</label><input type="number" name="kuota_maks" min="1" value="10" required></div><button class="btn" style="align-self:end">Tambah voucher</button></form>';
    foreach ($db->query('SELECT * FROM voucher ORDER BY id DESC') as $v) {
        echo '<div class="card"><form method="post" class="row">' . $tok . '<input type="hidden" name="aksi" value="voucher_simpan"><input type="hidden" name="id" value="' . $v['id'] . '"><b style="min-width:130px">' . h($v['kode']) . '</b>'
            . '<select name="tipe" style="width:auto"><option value="nominal" ' . ($v['tipe'] === 'nominal' ? 'selected' : '') . '>Nominal</option><option value="persen" ' . ($v['tipe'] === 'persen' ? 'selected' : '') . '>Persen</option></select>'
            . '<div style="width:110px"><label>Nilai</label><input type="number" name="nilai" min="1" value="' . $v['nilai'] . '"></div><div style="width:100px"><label>Kuota maks</label><input type="number" name="kuota_maks" min="1" value="' . $v['kuota_maks'] . '"></div><div style="width:100px"><label>Terpakai</label><input type="number" name="terpakai" min="0" value="' . $v['terpakai'] . '"></div>'
            . '<label style="display:inline"><input type="checkbox" name="aktif" value="1" ' . ($v['aktif'] ? 'checked' : '') . '> Aktif</label><span class="' . ((int)$v['terpakai'] >= (int)$v['kuota_maks'] ? 'bad' : 'ok') . ' kecil">' . ((int)$v['terpakai'] >= (int)$v['kuota_maks'] ? 'KUOTA HABIS' : 'sisa ' . ((int)$v['kuota_maks'] - (int)$v['terpakai'])) . '</span><button class="btn">Simpan</button></form>'
            . '<form method="post" onsubmit="return confirm(\'Hapus voucher?\')">' . $tok . '<input type="hidden" name="aksi" value="voucher_hapus"><input type="hidden" name="id" value="' . $v['id'] . '"><button class="btn2">Hapus</button></form></div>';
    }
}

if ($tab === 'pengaturan') {
    $s = pengaturan();
    echo '<h2>Pengaturan toko</h2><form method="post" class="card">' . $tok . '<input type="hidden" name="aksi" value="pengaturan"><div class="grid">'
        . '<div><label>Nama toko</label><input name="nama_toko" value="' . h($s['nama_toko']) . '"></div><div><label>Nomor WhatsApp Admin (62812…)</label><input name="wa_admin" value="' . h($s['wa_admin']) . '"></div>'
        . '<div><label>Link Instagram</label><input name="instagram_url" value="' . h($s['instagram_url']) . '" placeholder="https://instagram.com/…"></div><div><label>Link Shopee (kosong = "Segera Hadir")</label><input name="shopee_url" value="' . h($s['shopee_url']) . '" placeholder="https://shopee.co.id/…"></div>'
        . '<div><label>Minimum total belanja (Rp)</label><input type="number" name="min_belanja" min="0" value="' . h($s['min_belanja']) . '"></div><div><label>Minimum qty per produk</label><input type="number" name="min_qty" min="1" value="' . h($s['min_qty']) . '"></div>'
        . '<div><label>Jangkauan maksimum (km dari toko)</label><input type="number" step="0.5" name="max_km" min="1" value="' . h($s['max_km']) . '"></div>'
        . '<div><label>Harga Paket Discovery Set (Rp, flat 3 × 2 ml)</label><input type="number" name="discovery_harga" min="1000" value="' . h($s['discovery_harga']) . '"></div>'
        . '<div><label>&nbsp;</label><label style="display:inline"><input type="checkbox" name="discovery_aktif" value="1" ' . ($s['discovery_aktif'] ? 'checked' : '') . '> Tampilkan Paket Discovery Set di toko</label></div></div>'
        . '<label style="margin-top:8px">Rekening / E-Wallet / QRIS (tampil di checkout)</label><textarea name="rekening_teks" rows="4">' . h($s['rekening_teks']) . '</textarea><button class="btn" style="margin-top:8px">Simpan pengaturan</button></form>';
    echo '<div class="card"><h3>Kategori</h3><form method="post" class="row">' . $tok . '<input type="hidden" name="aksi" value="kategori_tambah"><div><label>Kode</label><input name="kode" maxlength="8" placeholder="E" required></div><div><label>Nama</label><input name="nama" required></div><button class="btn" style="align-self:end">Tambah kategori</button></form></div>';
    echo '<div class="card"><h3>Akun kurir</h3><table><tr><th>Username</th><th>Nama</th><th>Plat</th><th>WA</th></tr>';
    foreach ($db->query("SELECT * FROM users WHERE role = 'kurir'") as $k) { echo '<tr><td>' . h($k['username']) . '</td><td>' . h($k['nama']) . '</td><td>' . h($k['plat_nomor']) . '</td><td>' . h($k['no_wa']) . '</td></tr>'; }
    echo '</table><form method="post" class="row" style="margin-top:8px">' . $tok . '<input type="hidden" name="aksi" value="kurir_tambah"><div><label>Username</label><input name="username" required></div><div><label>Password (min 6)</label><input type="password" name="password" required></div><div><label>Nama</label><input name="nama" required></div><div><label>No. WA</label><input name="no_wa"></div><div><label>Plat nomor</label><input name="plat"></div><button class="btn" style="align-self:end">Buat akun kurir</button></form><p class="kecil mu">Foto profil kurir diunggah kurir sendiri di kurir.php.</p></div>';
}

if ($tab === 'review') {
    echo '<h2>Moderasi Review</h2><p class="mu kecil">Review (termasuk foto) dari pembeli tampil langsung di toko. Hapus yang tidak pantas.</p>';
    foreach ($db->query('SELECT r.*, p.brand, p.nama AS pn FROM review r JOIN produk p ON p.id = r.produk_id ORDER BY r.id DESC LIMIT 60') as $r) {
        echo '<div class="card"><div class="rr"><b>' . h($r['brand'] . ' – ' . $r['pn']) . '</b><span>' . str_repeat('★', (int)$r['rating']) . str_repeat('☆', 5 - (int)$r['rating']) . '</span></div><div>' . h($r['nama']) . ' · <span class="mu kecil">' . h($r['dibuat_pada']) . '</span></div><div>' . h($r['komentar']) . '</div>'
            . ($r['foto_review'] ? '<a href="' . h($r['foto_review']) . '" target="_blank"><img class="thumb" src="' . h($r['foto_review']) . '" alt="Foto review"></a>' : '')
            . '<form method="post" onsubmit="return confirm(\'Hapus review ini?\')" style="margin-top:6px">' . $tok . '<input type="hidden" name="aksi" value="review_hapus"><input type="hidden" name="id" value="' . $r['id'] . '"><button class="btn r">Hapus</button></form></div>';
    }
}
if ($tab === 'chat') {
    echo '<h2>Chat Jual Parfum (Preloved / Segel)</h2><div class="grid" style="grid-template-columns:260px 1fr">';
    $th = $db->query('SELECT thread, MAX(id) mid, COUNT(*) n FROM preloved_chat GROUP BY thread ORDER BY mid DESC LIMIT 50')->fetchAll();
    $pilih = (string)($_GET['thread'] ?? ($th[0]['thread'] ?? ''));
    echo '<div class="card">';
    foreach ($th as $t) { echo '<div><a href="admin.php?tab=chat&thread=' . urlencode($t['thread']) . '">' . ($t['thread'] === $pilih ? '▶ ' : '') . h($t['thread']) . '</a> <span class="mu kecil">(' . $t['n'] . ' pesan)</span></div>'; }
    echo $th ? '' : '<span class="mu">Belum ada percakapan.</span>';
    echo '</div><div class="card">';
    if ($pilih !== '') {
        $m = $db->prepare('SELECT * FROM preloved_chat WHERE thread = ? ORDER BY id'); $m->execute([$pilih]);
        $last = 'nego';
        foreach ($m->fetchAll() as $x) {
            $last = $x['status_deal'];
            if ($x['pengirim'] === 'sistem') { echo '<div class="kecil mu" style="text-align:center">' . h($x['pesan']) . '</div>'; continue; }
            echo '<div class="card" style="margin:4px 0;' . ($x['pengirim'] === 'admin' ? 'background:#1d2740' : '') . '"><span class="kecil mu">' . ($x['pengirim'] === 'admin' ? 'Admin' : 'Pembeli') . ' · ' . h($x['dibuat_pada']) . '</span>'
                . ($x['nama_parfum'] ? '<br><b>Tawaran:</b> ' . h($x['nama_parfum']) . ' · ' . h($x['kondisi']) . ' · ' . rp($x['harga_tawar']) : '') . ($x['foto'] ? '<br><a href="' . h($x['foto']) . '" target="_blank"><img class="thumb" src="' . h($x['foto']) . '" alt=""></a>' : '') . ($x['pesan'] ? '<br>' . h($x['pesan']) : '') . '</div>';
        }
        echo '<div class="kecil">Status: <b>' . h($last) . '</b></div><form method="post" class="row" style="margin-top:6px">' . $tok . '<input type="hidden" name="aksi" value="chat_balas"><input type="hidden" name="thread" value="' . h($pilih) . '"><input name="pesan" placeholder="Balas / nego…" style="flex:1" required><button class="btn">Kirim</button></form>'
            . '<div class="row" style="margin-top:6px"><form method="post">' . $tok . '<input type="hidden" name="aksi" value="chat_status"><input type="hidden" name="thread" value="' . h($pilih) . '"><input type="hidden" name="status" value="deal"><button class="btn">Deal – Lanjut COD Unsri</button></form><form method="post">' . $tok . '<input type="hidden" name="aksi" value="chat_status"><input type="hidden" name="thread" value="' . h($pilih) . '"><input type="hidden" name="status" value="batal"><button class="btn2">Batal / Belum Cocok</button></form></div>';
    }
    echo '</div></div>';
}
panel_akhir();
