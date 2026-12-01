<?php
declare(strict_types=1);
/**
 * keuangan.php – laporan keuangan Admin: omzet, diskon, HPP, pengeluaran operasional, LABA BERSIH.
 * Rumus:  LABA BERSIH = Omzet − Diskon + Pemasukan lain − HPP − Pengeluaran operasional
 *   Omzet = Σ (subtotal + biaya botol) pesanan terverifikasi · HPP = Σ modal/ml × ml (snapshot saat checkout)
 *   Ongkir TIDAK dihitung sebagai omzet (diteruskan ke kurir) dan hanya ditampilkan sebagai info.
 * Export:  keuangan.php?export=csv&bulan=YYYY-MM  (pemisah titik koma, siap dibuka di Excel Indonesia)
 */
require_once __DIR__ . '/koneksi.php';

$db = db();
if (isset($_GET['logout'])) { logout_role('admin'); }
$err = null;
if (($_POST['aksi'] ?? '') === 'login') { $err = proses_login('admin'); }
$admin = user_login('admin');
if (!$admin) { form_login('Login Admin', $err); exit; }

$bulan = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['bulan'] ?? '')) ? $_GET['bulan'] : date('Y-m');
$awal = $bulan . '-01'; $akhir = date('Y-m-t', strtotime($awal));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_wajib();
    try {
        if ($_POST['aksi'] === 'catat') {
            $nom = (int)preg_replace('/\D/', '', (string)$_POST['nominal']);
            $tgl = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_POST['tanggal']) ? $_POST['tanggal'] : date('Y-m-d');
            if (trim((string)$_POST['keterangan']) === '' || $nom <= 0) { throw new RuntimeException('Isi keterangan dan nominal.'); }
            $nota = simpan_upload($_FILES['nota'] ?? null, 'nota');
            $db->prepare('INSERT INTO keuangan (tanggal,tipe,kategori,keterangan,nominal,foto_nota,dibuat_pada) VALUES (?,?,?,?,?,?,?)')
                ->execute([$tgl, $_POST['tipe'] === 'pemasukan' ? 'pemasukan' : 'pengeluaran', mb_substr(trim((string)$_POST['kategori']), 0, 30) ?: 'operasional', mb_substr(trim((string)$_POST['keterangan']), 0, 200), $nom, $nota, date('Y-m-d H:i:s')]);
            flash('Catatan keuangan disimpan.');
        } elseif ($_POST['aksi'] === 'hapus') {
            $db->prepare('DELETE FROM keuangan WHERE id = ? AND pesanan_kode IS NULL')->execute([(int)$_POST['id']]); flash('Catatan manual dihapus.');
        }
    } catch (RuntimeException $e) { flash($e->getMessage(), 'e'); }
    redirect('keuangan.php?bulan=' . $bulan);
}

function ringkasan(PDO $db, string $awal, string $akhir): array
{
    $s = $db->prepare('SELECT COALESCE(SUM(omzet),0) omzet, COALESCE(SUM(diskon),0) diskon, COALESCE(SUM(hpp),0) hpp, COALESCE(SUM(ongkir),0) ongkir, COALESCE(SUM(jml_decant),0) dec, COALESCE(SUM(jml_fb),0) fb, COUNT(*) n FROM keuangan WHERE tanggal BETWEEN ? AND ? AND pesanan_kode IS NOT NULL');
    $s->execute([$awal, $akhir]); $r = $s->fetch();
    $l = $db->prepare("SELECT COALESCE(SUM(nominal),0) FROM keuangan WHERE tanggal BETWEEN ? AND ? AND pesanan_kode IS NULL AND tipe = 'pemasukan'"); $l->execute([$awal, $akhir]);
    $p = $db->prepare("SELECT COALESCE(SUM(nominal),0) FROM keuangan WHERE tanggal BETWEEN ? AND ? AND pesanan_kode IS NULL AND tipe = 'pengeluaran'"); $p->execute([$awal, $akhir]);
    $r = array_map('intval', $r);
    $r['lain'] = (int)$l->fetchColumn(); $r['opr'] = (int)$p->fetchColumn();
    $r['bersih_jual'] = $r['omzet'] - $r['diskon'];
    $r['laba'] = $r['omzet'] - $r['diskon'] + $r['lain'] - $r['hpp'] - $r['opr'];
    return $r;
}
function csv_cell($v): string
{
    $v = (string)$v;
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) { $v = "'" . $v; } // cegah formula injection di Excel
    return preg_match('/[";\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
}
$R = ringkasan($db, $awal, $akhir);
$st = $db->prepare('SELECT * FROM keuangan WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal DESC, id DESC'); $st->execute([$awal, $akhir]);
$baris = $st->fetchAll();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="laporan-keuangan-' . $bulan . '.csv"');
    $o = fopen('php://output', 'w');
    fwrite($o, "\xEF\xBB\xBFsep=;\r\n");
    $w = fn(array $a) => fwrite($o, implode(';', array_map('csv_cell', $a)) . "\r\n");
    $w(['LAPORAN KEUANGAN & PENJUALAN', $bulan]); $w([]);
    foreach ([['Total Omzet', $R['omzet']], ['Total Diskon', $R['diskon']], ['Pendapatan Bersih Penjualan', $R['bersih_jual']], ['Pendapatan Lain (manual)', $R['lain']],
        ['Total HPP (Modal)', $R['hpp']], ['Pengeluaran Operasional', $R['opr']], ['LABA BERSIH (Net Profit)', $R['laba']], ['Pesanan terverifikasi', $R['n']],
        ['Decant terjual (pcs)', $R['dec']], ['Full Bottle terjual (pcs)', $R['fb']], ['Ongkir diterima (diteruskan ke kurir, bukan omzet)', $R['ongkir']]] as $x) { $w($x); }
    $w([]);
    $w(['Tanggal', 'ID Order/Transaksi', 'Keterangan', 'Tipe', 'Kategori', 'Decant Terjual', 'Full Bottle Terjual', 'Omzet', 'Diskon', 'HPP', 'Nominal Kas', 'Laba Transaksi']);
    foreach (array_reverse($baris) as $b) {
        $order = $b['pesanan_kode'] !== null;
        $w([$b['tanggal'], $b['pesanan_kode'] ?? ('MNL-' . $b['id']), $b['keterangan'], $b['tipe'], $b['kategori'], $b['jml_decant'], $b['jml_fb'], $b['omzet'], $b['diskon'], $b['hpp'], $b['nominal'],
            $order ? $b['omzet'] - $b['diskon'] - $b['hpp'] : ($b['tipe'] === 'pemasukan' ? $b['nominal'] : -$b['nominal'])]);
    }
    $w([]); $w(['LABA BERSIH BULAN ' . $bulan . ' (Omzet - Diskon + Pendapatan Lain - HPP - Operasional)', '', '', '', '', '', '', $R['omzet'], $R['diskon'], $R['hpp'] + $R['opr'] . '', '', $R['laba']]);
    fclose($o); exit;
}

$sa = $db->query('SELECT stok_ml, sold_out, ukuran, fb_aktif, modal_per_ml FROM produk')->fetchAll();
$aktif = $tipis = $habis = $hppKosong = 0;
foreach ($sa as $p) {
    $p['ukuran'] = json_arr($p['ukuran']);
    if ($p['sold_out'] || (!$p['fb_aktif'] && !array_filter($p['ukuran'], fn($u) => $u <= $p['stok_ml']))) { $habis++; } else { $aktif++; if ($p['ukuran'] && $p['stok_ml'] > 0 && $p['stok_ml'] < 15) { $tipis++; } }
    if ((int)$p['modal_per_ml'] === 0) { $hppKosong++; }
}
$nav = '<a href="admin.php">Pesanan</a><a href="admin.php?tab=produk">Produk & Stok</a><a href="admin.php?tab=voucher">Voucher</a><a href="admin.php?tab=pengaturan">Pengaturan</a><a href="keuangan.php" class="on">💰 Keuangan</a><a href="admin.php?logout=1">Logout</a>';
panel_awal('Laporan Keuangan', $nav);
$K = fn($l, $v, $c = '') => '<div class="card" style="margin:0"><div class="kecil mu">' . $l . '</div><div style="font-size:1.35rem;font-weight:700" class="' . $c . '">' . $v . '</div></div>';
echo '<h2>Laporan Keuangan</h2><form method="get" class="row"><input type="month" name="bulan" value="' . h($bulan) . '" style="width:auto"><button class="btn2">Tampilkan</button>'
    . '<a class="btn" style="text-decoration:none" href="keuangan.php?export=csv&bulan=' . h($bulan) . '">📊 Download Laporan Keuangan & Penjualan (.CSV / Excel)</a><button type="button" class="btn2" onclick="print()">🖨 Cetak</button></form>';
if ($hppKosong) { echo '<div class="flash e">' . $hppKosong . ' produk belum punya HPP/ml. Isi di Admin → Produk & Stok agar laba bersih akurat.</div>'; }
echo '<div class="grid" style="margin-top:10px">' . $K('Total Omzet', rp($R['omzet'])) . $K('Total Diskon', '− ' . rp($R['diskon']), 'bad') . $K('Total HPP (Modal)', '− ' . rp($R['hpp']), 'bad')
    . $K('Pengeluaran Operasional', '− ' . rp($R['opr']), 'bad') . $K('Pendapatan Lain', rp($R['lain'])) . $K('LABA BERSIH (Net Profit)', rp($R['laba']), $R['laba'] >= 0 ? 'ok' : 'bad')
    . $K('Pesanan terverifikasi', (string)$R['n']) . $K('Item terjual', $R['dec'] . ' decant · ' . $R['fb'] . ' full bottle') . $K('Ongkir (info, bukan omzet)', rp($R['ongkir']))
    . $K('Parfum aktif', (string)$aktif) . $K('Stok menipis (&lt; 15 ml)', (string)$tipis, $tipis ? 'bad' : '') . $K('Sold out', (string)$habis) . '</div>';
echo '<p class="kecil mu">Laba bersih = Omzet − Diskon + Pendapatan lain − HPP − Pengeluaran operasional.</p>';
echo '<div class="card"><h3>Catat keuangan manual</h3><form method="post" enctype="multipart/form-data" class="row">' . '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="aksi" value="catat">'
    . '<div><label>Tipe</label><select name="tipe"><option value="pengeluaran">Pengeluaran</option><option value="pemasukan">Pemasukan</option></select></div><div><label>Kategori</label><input name="kategori" placeholder="operasional / kulakan / penjualan offline"></div>'
    . '<div style="flex:1;min-width:200px"><label>Keterangan</label><input name="keterangan" required placeholder="Kulakan botol decant"></div><div><label>Nominal (Rp)</label><input name="nominal" inputmode="numeric" required></div><div><label>Tanggal</label><input type="date" name="tanggal" value="' . date('Y-m-d') . '"></div>'
    . '<div><label>Foto nota (opsional)</label><input type="file" name="nota" accept="image/*"></div><button class="btn" style="align-self:end">Simpan</button></form></div>';
echo '<div class="card" style="overflow-x:auto"><h3>Riwayat transaksi ' . h($bulan) . '</h3><table><tr><th>Tanggal</th><th>ID / Keterangan</th><th>Tipe</th><th>Omzet</th><th>Diskon</th><th>HPP</th><th>Kas</th><th>Nota</th><th></th></tr>';
foreach ($baris as $b) {
    echo '<tr><td>' . h($b['tanggal']) . '</td><td>' . h($b['pesanan_kode'] ?? 'MNL-' . $b['id']) . '<br><span class="kecil mu">' . h($b['keterangan']) . '</span></td><td class="' . ($b['tipe'] === 'pemasukan' ? 'ok' : 'bad') . '">' . h($b['tipe']) . '</td><td>' . ($b['omzet'] ? rp($b['omzet']) : '–') . '</td><td>' . ($b['diskon'] ? rp($b['diskon']) : '–') . '</td><td>' . ($b['hpp'] ? rp($b['hpp']) : '–') . '</td><td>' . rp($b['nominal']) . '</td>'
        . '<td>' . ($b['foto_nota'] ? '<a href="' . h($b['foto_nota']) . '" target="_blank"><img class="thumb" src="' . h($b['foto_nota']) . '" alt="Nota"></a>' : '') . '</td><td>' . ($b['pesanan_kode'] === null ? '<form method="post" onsubmit="return confirm(\'Hapus?\')"><input type="hidden" name="_csrf" value="' . h(csrf_token()) . '"><input type="hidden" name="aksi" value="hapus"><input type="hidden" name="id" value="' . $b['id'] . '"><button class="btn2">✕</button></form>' : '') . '</td></tr>';
}
echo $baris ? '' : '<tr><td colspan="9" class="mu">Belum ada transaksi di bulan ini.</td></tr>';
echo '</table></div>';
panel_akhir();
