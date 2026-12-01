<?php
declare(strict_types=1);
/**
 * kurir.php – dashboard Kurir (wajib login): pesanan siap antar (status 3), peta Leaflet, tombol
 * "Update Lokasi Saya (GPS)" (ETA real-time untuk pembeli), unggah bukti terima, profil + foto + plat.
 */
require_once __DIR__ . '/koneksi.php';

$db = db();
if (isset($_GET['logout'])) { logout_role('kurir'); }
$err = null;
if (($_POST['aksi'] ?? '') === 'login') { $err = proses_login('kurir'); }
$kurir = user_login('kurir');
if (!$kurir) { form_login('Login Kurir', $err); exit; }

$ambil = function (string $kode) use ($db, $kurir) {
    $s = $db->prepare('SELECT * FROM pesanan WHERE kode = ? AND kurir_id = ? AND status = 3'); $s->execute([$kode, $kurir['id']]);
    return $s->fetch() ?: null;
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = (string)($_POST['aksi'] ?? '');
    if ($a === 'gps') { // dipanggil via fetch (JSON)
        csrf_wajib(true);
        $o = $ambil((string)($_POST['kode'] ?? ''));
        if (!$o || !is_numeric($_POST['lat'] ?? null) || !is_numeric($_POST['lng'] ?? null) || abs((float)$_POST['lat']) > 90 || abs((float)$_POST['lng']) > 180) { json_out(['ok' => false, 'err' => 'Data lokasi tidak valid.'], 400); }
        $km = haversine((float)$_POST['lat'], (float)$_POST['lng'], (float)$o['lat'], (float)$o['lng']);
        $eta = hitung_eta($km);
        $db->prepare('UPDATE pesanan SET kurir_lat = ?, kurir_lng = ?, kurir_update = ?, eta_menit = ? WHERE kode = ?')->execute([(float)$_POST['lat'], (float)$_POST['lng'], date('Y-m-d H:i:s'), $eta, $o['kode']]);
        json_out(['ok' => true, 'eta' => $eta, 'jarak' => round($km, 2)]);
    }
    csrf_wajib();
    try {
        if ($a === 'profil') {
            $foto = simpan_upload($_FILES['foto'] ?? null, 'kurir') ?? $kurir['foto_profil'];
            $db->prepare('UPDATE users SET nama = ?, no_wa = ?, plat_nomor = ?, foto_profil = ? WHERE id = ?')
                ->execute([mb_substr(trim((string)$_POST['nama']), 0, 80) ?: $kurir['nama'], preg_replace('/\D/', '', (string)$_POST['no_wa']), mb_substr(strtoupper(trim((string)$_POST['plat'])), 0, 20), $foto, $kurir['id']]);
            flash('Profil disimpan. Pembeli akan melihat foto, nama, plat, dan WA ini saat pesanan diantar.');
        } elseif ($a === 'selesai') {
            $o = $ambil((string)$_POST['kode']);
            if (!$o) { throw new RuntimeException('Pesanan tidak ditemukan atau bukan tugasmu.'); }
            $bukti = simpan_upload($_FILES['bukti'] ?? null, 'terima');
            if (!$bukti) { throw new RuntimeException('Unggah foto bukti pengiriman & penerimaan dulu.'); }
            $db->prepare('UPDATE pesanan SET status = 4, bukti_terima = ?, selesai_pada = ? WHERE kode = ? AND status = 3')->execute([$bukti, date('Y-m-d H:i:s'), $o['kode']]);
            flash('Pesanan ' . $o['kode'] . ' selesai.');
        }
    } catch (RuntimeException $e) { flash($e->getMessage(), 'e'); }
    redirect('kurir.php');
}

$st = $db->prepare('SELECT * FROM pesanan WHERE kurir_id = ? AND status = 3 ORDER BY dibuat_pada'); $st->execute([$kurir['id']]);
$tugas = $st->fetchAll();
panel_awal('Kurir – Sriwijaya Scent', '<a href="kurir.php" class="on">Pengiriman</a><a href="kurir.php?logout=1">Logout (' . h($kurir['username']) . ')</a>', true);
$tok = '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">';
$jam = jam_status();
echo '<h2>Halo, ' . h($kurir['nama']) . '</h2><div class="kecil ' . ($jam['aktif'] ? 'ok' : '') . '">' . h($jam['teks']) . '</div>';
echo '<details class="card"' . (!$kurir['foto_profil'] || !$kurir['plat_nomor'] ? ' open' : '') . '><summary><b>Profil kurir (tampil ke pembeli)</b></summary><form method="post" enctype="multipart/form-data" class="row">' . $tok . '<input type="hidden" name="aksi" value="profil">'
    . ($kurir['foto_profil'] ? '<img class="thumb" src="' . h($kurir['foto_profil']) . '" alt="Foto">' : '') . '<div><label>Nama</label><input name="nama" value="' . h($kurir['nama']) . '"></div><div><label>No. WhatsApp</label><input name="no_wa" value="' . h($kurir['no_wa']) . '"></div><div><label>Plat nomor</label><input name="plat" value="' . h($kurir['plat_nomor']) . '" placeholder="BG 1234 XX"></div><div><label>Foto profil</label><input type="file" name="foto" accept="image/*"></div><button class="btn" style="align-self:end">Simpan</button></form></details>';
$pin = [];
foreach ($tugas as $o) {
    $pin[] = ['kode' => $o['kode'], 'lat' => (float)$o['lat'], 'lng' => (float)$o['lng']];
    $it = $db->prepare('SELECT * FROM pesanan_item WHERE pesanan_kode = ?'); $it->execute([$o['kode']]);
    echo '<div class="card"><div class="rr"><b>' . h($o['kode']) . '</b><span class="bdg">' . h(STATUS_LABEL[3]) . '</span></div><div><b>' . h($o['nama']) . '</b> · <a href="' . h(wa_link($o['telepon'])) . '" target="_blank" rel="noopener">' . h($o['telepon']) . '</a></div>'
        . '<div>' . h($o['alamat']) . ' <span class="mu">(' . h($o['jarak_km']) . ' km dari Pindang Umak)</span></div><div class="kecil ' . ($o['jam_aktif'] ? 'ok' : '') . '">' . h($o['keterangan_jam']) . '</div><ul>';
    foreach ($it->fetchAll() as $i) { echo '<li>' . h($i['qty']) . '× ' . h(item_label($i)) . '</li>'; }
    echo '</ul>' . ($o['label_botol'] ? '<div class="kecil">Label botol: ' . h($o['label_botol']) . '</div>' : '') . ($o['catatan'] ? '<div class="kecil">Catatan: ' . h($o['catatan']) . '</div>' : '')
        . '<div class="row" style="margin:8px 0"><button class="btn" onclick="kirimGPS(\'' . h($o['kode']) . '\')">📍 Update Lokasi Saya (GPS)</button><label style="display:inline"><input type="checkbox" onchange="auto(this,\'' . h($o['kode']) . '\')"> otomatis tiap 15 detik</label><span class="kecil ' . ($o['eta_menit'] !== null ? 'ok' : 'mu') . '" id="eta-' . h($o['kode']) . '">' . ($o['eta_menit'] !== null ? 'ETA ±' . h($o['eta_menit']) . ' menit (update ' . h($o['kurir_update']) . ')' : 'Lokasi belum dibagikan') . '</span></div>'
        . '<form method="post" enctype="multipart/form-data" class="row">' . $tok . '<input type="hidden" name="aksi" value="selesai"><input type="hidden" name="kode" value="' . h($o['kode']) . '"><div><label>Foto Bukti Pengiriman & Penerimaan</label><input type="file" name="bukti" accept="image/*" capture="environment" required></div><button class="btn" style="align-self:end">Tandai Selesai / Diterima</button></form></div>';
}
echo $tugas ? '<div id="petaK" class="peta"></div>' : '<div class="card mu">Belum ada pesanan yang ditugaskan ke kamu (status 3).</div>';
echo '<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script><script>
const CSRF=' . json_encode(csrf_token()) . ',PIN=' . json_encode($pin, JSON_HEX_TAG | JSON_HEX_AMP) . ',TOKO=[' . TOKO_LAT . ',' . TOKO_LNG . '];let saya=null,peta=null,timers={};
if(document.getElementById("petaK")){peta=L.map("petaK").setView(TOKO,13);L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png",{maxZoom:19,attribution:"&copy; OpenStreetMap"}).addTo(peta);L.marker(TOKO).addTo(peta).bindPopup("Pusat toko: Pindang Umak");
 const b=[TOKO];PIN.forEach(p=>{L.marker([p.lat,p.lng]).addTo(peta).bindPopup(p.kode);b.push([p.lat,p.lng])});peta.fitBounds(b,{padding:[30,30]})}
function kirimGPS(kode){if(!navigator.geolocation)return alert("Browser tidak mendukung GPS.");navigator.geolocation.getCurrentPosition(async p=>{const f=new FormData();f.append("aksi","gps");f.append("kode",kode);f.append("lat",p.coords.latitude);f.append("lng",p.coords.longitude);f.append("_csrf",CSRF);
 const r=await (await fetch("kurir.php",{method:"POST",body:f})).json();const e=document.getElementById("eta-"+kode);if(r.ok){e.className="kecil ok";e.textContent="ETA ±"+r.eta+" menit · "+r.jarak+" km lagi (terkirim ke pembeli)";if(peta){if(saya)saya.setLatLng([p.coords.latitude,p.coords.longitude]);else saya=L.circleMarker([p.coords.latitude,p.coords.longitude],{radius:9,color:"#25d366",fillOpacity:.9}).addTo(peta).bindPopup("Posisi saya")}}else{e.className="kecil bad";e.textContent=r.err||"Gagal mengirim lokasi."}},()=>alert("Izin lokasi ditolak. Aktifkan GPS & izinkan lokasi untuk situs ini."),{enableHighAccuracy:true,timeout:15000})}
function auto(cb,kode){if(cb.checked){kirimGPS(kode);timers[kode]=setInterval(()=>kirimGPS(kode),15000)}else clearInterval(timers[kode])}
</script>';
panel_akhir();
