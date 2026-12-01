<?php
declare(strict_types=1);
/**
 * ai_advisor.php – AI Scent Advisor (Strict Multi-Token Matcher), port dari versi JavaScript.
 *  - Dipakai sebagai pustaka oleh index.php (filter katalog = hasil yang sama dengan AI)
 *  - Dipanggil langsung sebagai endpoint JSON:  POST ai_advisor.php  {"q":"fresh nanas"}
 *
 * Aturan inti:
 *  1. Setiap NOTE spesifik yang disebut pengguna WAJIB ada di parfum (logika AND).
 *  2. VIBE (karakter umum) juga wajib; kalau tidak ada yang cocok, sistem memberi tahu dan
 *     menawarkan tombol "hapus kriteria" (tidak pernah melonggarkan diam-diam).
 *  3. Waktu: pencarian siang menyingkirkan parfum Night (dan sebaliknya); spesialis waktu
 *     selalu diurutkan di atas All-rounder.
 *  4. Skor: note +12, vibe +5, spesialis waktu +6, lingkungan +4, gender +4, versatility +2.
 */
require_once __DIR__ . '/koneksi.php';

const AI_VIBE_DEF=[['fresh','Fresh',['fresh','segar']],['sweet','Sweet',['sweet','manis']],['warm','Warm',['warm','hangat']],['clean','Clean',['clean','bersih']],['powdery','Powdery',['powdery','bedak']],['aquatic','Aquatic',['aquatic']],['sporty','Sporty',['sporty','olahraga']],['creamy','Creamy',['creamy']],['smoky','Smoky',['smoky','asap']],['woody','Woody',['woody','kayu']],['floral','Floral',['floral','bunga']],['fruity','Fruity',['fruity','buah']],['gourmand','Gourmand',['gourmand','dessert']],['spicy','Spicy',['spicy','rempah','pedas']],['musky','Musky',['musky']]];
const AI_NOTE_DEF=[['pineapple','Pineapple',['nanas','pineapple']],['mango','Mango',['mangga','mango']],['apple','Apple',['apel','apple']],['green apple','Green Apple',['apel hijau','green apple']],['coconut','Coconut',['kelapa','coconut']],['banana','Banana',['pisang','banana']],['berries','Berries',['berries','beri','red berries']],['peach','Peach',['persik','peach']],['plum','Plum',['plum']],['fig','Fig',['fig','ara']],['blackcurrant','Blackcurrant',['blackcurrant','kismis hitam']],['raspberry','Raspberry',['raspberry','frambos']],['bergamot','Bergamot',['bergamot']],['grapefruit','Grapefruit',['grapefruit','jeruk bali']],['lemon','Lemon',['lemon']],['lime','Lime',['lime','jeruk nipis']],['mandarin','Mandarin',['mandarin','jeruk mandarin']],['orange','Orange',['orange','jeruk']],['citron','Citron',['citron']],['jasmine','Jasmine',['jasmine','melati']],['rose','Rose',['rose','mawar']],['tuberose','Tuberose',['tuberose','sedap malam']],['lily','Lily',['lily','bunga lily','white lily']],['lavender','Lavender',['lavender']],['orange blossom','Orange Blossom',['orange blossom','bunga jeruk']],['ylang-ylang','Ylang-ylang',['ylang-ylang','ylang ylang','ylang']],['neroli','Neroli',['neroli']],['orchid','Orchid',['orchid','anggrek']],['vanilla','Vanilla',['vanilla','vanila']],['pistachio','Pistachio',['pistachio','kacang pistachio']],['coffee','Coffee',['coffee','kopi','latte']],['caramel','Caramel',['caramel','karamel']],['honey','Honey',['honey','madu']],['hazelnut','Hazelnut',['hazelnut']],['chocolate','Chocolate',['chocolate','cokelat','coklat']],['tonka','Tonka',['tonka']],['tea','Tea',['tea','teh']],['black tea','Black Tea',['black tea','teh hitam']],['green tea','Green Tea',['green tea','teh hijau']],['ginger','Ginger',['ginger','jahe']],['cinnamon','Cinnamon',['cinnamon','kayu manis']],['clove','Clove',['clove','cengkeh']],['cardamom','Cardamom',['cardamom','kapulaga']],['black pepper','Black Pepper',['black pepper','lada hitam','pepper','lada']],['turmeric','Turmeric',['turmeric','kunyit']],['sandalwood','Sandalwood',['sandalwood','cendana','kayu cendana']],['cedarwood','Cedarwood',['cedarwood','cedar','kayu cedar']],['oud','Oud',['oud','gaharu']],['vetiver','Vetiver',['vetiver']],['patchouli','Patchouli',['patchouli','nilam']],['oakmoss','Oakmoss',['oakmoss']],['amberwood','Amberwood',['amberwood']],['tobacco','Tobacco',['tobacco','tembakau']],['amber','Amber',['amber']],['musk','Musk',['musk']],['ambroxan','Ambroxan',['ambroxan']],['suede','Suede',['suede']],['mint','Mint',['mint']],['sage','Sage',['sage','clary sage']],['galbanum','Galbanum',['galbanum']],['labdanum','Labdanum',['labdanum']],['birch','Birch',['birch']]];
const AI_CTX_DEF=[[['siang','pagi','daytime','day','jogging'],['k'=>'time','v'=>'day']],[['kuliah','kampus','panas'],['k'=>'time','v'=>'day','env'=>'outdoor']],[['kantor','office'],['k'=>'time','v'=>'day','env'=>'indoor']],[['malam','night','nighttime','clubbing','party','nongkrong'],['k'=>'time','v'=>'night']],[['ngedate','date','kencan','dinner','romantis'],['k'=>'time','v'=>'night','env'=>'indoor']],[['sore','afternoon'],['k'=>'time','v'=>'sore']],[['cowok','cowo','pria','laki-laki','laki','men','man','masculine','maskulin','male'],['k'=>'gender','v'=>'masculine']],[['cewek','cewe','wanita','perempuan','women','woman','feminine','feminin','female'],['k'=>'gender','v'=>'feminine']],[['unisex'],['k'=>'gender','v'=>'unisex']],[['indoor','ac','ruangan','mall'],['k'=>'env','v'=>'indoor']],[['outdoor','motor','luar ruangan'],['k'=>'env','v'=>'outdoor']],[['versatile','versatil','serbaguna','fleksibel','segala cuaca','allround','all-round','all round'],['k'=>'vs','v'=>'high']],[['dupe','clone','kw','mirip','inspired','alternatif'],['k'=>'flag','v'=>'dupe']],[['murah','hemat','budget','terjangkau','irit','mahasiswa','pelajar'],['k'=>'flag','v'=>'cheap']],[['premium','niche','luxury','eksklusif','mahal'],['k'=>'flag','v'=>'premium']],[['tahan lama','awet','longlasting','long lasting','projection','nendang'],['k'=>'flag','v'=>'long']],[['preloved','bekas','second','segel','sealed'],['k'=>'flag','v'=>'pre']]];
const AI_STOP=['parfum','parfume','perfume','fragrance','scent','wangi','aroma','yang','untuk','buat','utk','yg','dengan','dan','atau','di','ke','dari','ada','apa','ya','nih','dong','mau','cari','carikan','rekomendasi','rekomendasikan','tolong','paling','terbaik','bagus','enak','for','the','a','an','with','and','or','of','in','to','me','my','i','want','need','looking','recommend','recommendation','that','is','are','kayak','seperti','sama','aku','saya','kamu','dipakai','pakai','cocok','bisa','banget','sekali','juga','tapi'];
const AI_NOTE_PARENT = ['black tea' => 'tea', 'green tea' => 'tea']; // "tea" mencakup black/green tea; apple != green apple
const AI_NEG = ['tanpa', 'without', 'non'];
const AI_VSLV = ['sangat tinggi' => 4, 'tinggi' => 3, 'menengah-tinggi' => 2, 'menengah' => 1, 'rendah-menengah' => 0];
const AI_SLOT = ['day' => '☀️ Day (siang)', 'night' => '🌙 Night (malam)', 'all' => '🔄 All-rounder'];

function &ai_kamus(): array
{
    static $k = null;
    if ($k === null) {
        $k = ['alias' => [], 'note' => [], 'vibe' => [], 'stop' => AI_STOP];
        foreach (AI_VIBE_DEF as [$id, $l, $al]) {
            $k['vibe'][$id] = $l;
            foreach ($al as $a) { $k['alias'][$a][] = ['k' => 'vibe', 'id' => $id]; }
        }
        foreach (AI_NOTE_DEF as [$id, $l, $al]) {
            $k['note'][$id] = $l;
            foreach ($al as $a) { $k['alias'][$a][] = ['k' => 'note', 'id' => $id]; }
        }
        foreach (AI_CTX_DEF as [$al, $e]) {
            foreach ($al as $a) { $k['alias'][$a][] = $e; }
        }
    }
    return $k;
}
/** Daftarkan notes buatan Admin (di luar kamus) agar ikut bisa dicari. */
function ai_register_custom(array $produk): void
{
    $k = &ai_kamus();
    foreach ($produk as $p) {
        foreach ($p['notes'] as $id) {
            if (!isset($k['note'][$id])) {
                $k['note'][$id] = ucwords($id);
                $k['alias'][$id][] = ['k' => 'note', 'id' => $id];
            }
        }
    }
}
function ai_label_note(string $id): string { return ai_kamus()['note'][$id] ?? ucwords($id); }
function ai_label_vibe(string $id): string { return ai_kamus()['vibe'][$id] ?? ucwords($id); }

function ai_norm(string $s): string
{
    return str_replace(['(', ')'], '', str_replace('louis vuitton', 'lv', mb_strtolower($s)));
}
function ai_tokens(string $q): array
{
    $q = preg_replace('/[^a-z0-9\x{00c0}-\x{024f}\-\s]/u', ' ', mb_strtolower($q)) ?? '';
    return array_values(array_filter(preg_split('/\s+/u', $q) ?: [], fn($t) => $t !== ''));
}
/** Pemindai frasa terpanjang-dulu (maks 3 kata) + negasi "tanpa". */
function ai_scan(array $tk): array
{
    $K = &ai_kamus();
    $r = ['notes' => [], 'vibes' => [], 'ctx' => [], 'unk' => [], 'negN' => [], 'negV' => []];
    $i = 0; $n = count($tk); $neg = false;
    while ($i < $n) {
        if (in_array($tk[$i], AI_NEG, true)) { $neg = true; $i++; continue; }
        $hit = false;
        for ($len = min(3, $n - $i); $len >= 1 && !$hit; $len--) {
            $ph = implode(' ', array_slice($tk, $i, $len));
            if (isset($K['alias'][$ph])) {
                foreach ($K['alias'][$ph] as $e) {
                    if ($e['k'] === 'note') {
                        $key = $neg ? 'negN' : 'notes';
                        if (!in_array($e['id'], $r[$key], true)) { $r[$key][] = $e['id']; }
                    } elseif ($e['k'] === 'vibe') {
                        $key = $neg ? 'negV' : 'vibes';
                        if (!in_array($e['id'], $r[$key], true)) { $r[$key][] = $e['id']; }
                    } elseif (!$neg) {
                        $r['ctx'][] = $e;
                    }
                }
                $i += $len; $hit = true;
            }
        }
        if (!$hit) {
            if (!$neg && !in_array($tk[$i], $K['stop'], true)) { $r['unk'][] = $tk[$i]; }
            $i++;
        }
        $neg = false;
    }
    return $r;
}
function ai_parse(string $q): array
{
    $s = mb_strtolower($q); $bud = 0;
    if (preg_match('/(\d{2,3})\s*(?:rb|ribu|k)\b/u', $s, $m)) {
        $bud = (int)$m[1] * 1000; $s = str_replace($m[0], ' ', $s);
    } elseif (preg_match('/rp\.?\s*([\d.]+)/u', $s, $m)) {
        $bud = (int)str_replace('.', '', $m[1]); $s = str_replace($m[0], ' ', $s);
    }
    $r = ai_scan(ai_tokens($s));
    $c = ['notes' => $r['notes'], 'vibes' => $r['vibes'], 'negN' => $r['negN'], 'negV' => $r['negV'], 'unk' => $r['unk'],
        'bud' => $bud, 'time' => [], 'env' => [], 'gender' => '', 'vs' => '', 'flags' => []];
    foreach ($r['ctx'] as $x) {
        if ($x['k'] === 'time') { $c['time'][$x['v']] = true; }
        if (isset($x['env'])) { $c['env'][$x['env']] = true; }
        if ($x['k'] === 'env') { $c['env'][$x['v']] = true; }
        if ($x['k'] === 'gender') { $c['gender'] = $x['v']; }
        if ($x['k'] === 'vs') { $c['vs'] = $x['v']; }
        if ($x['k'] === 'flag') { $c['flags'][$x['v']] = true; }
    }
    if ($bud) { $c['flags']['cheap'] = true; }
    $c['day'] = isset($c['time']['day']);
    $c['night'] = isset($c['time']['night']);
    return $c;
}

// ------------------------------------------------------------ data produk
function ai_pnotes(array $p): array
{
    $s = array_flip($p['notes']);
    foreach ($p['notes'] as $n) { if (isset(AI_NOTE_PARENT[$n])) { $s[AI_NOTE_PARENT[$n]] = 1; } }
    return $s;
}
function ai_has_note(array $p, string $id): bool { return isset(ai_pnotes($p)[$id]); }
function ai_has_vibe(array $p, string $id): bool { return in_array($id, $p['vibe'], true); }
function ai_gender_ok(array $p, string $g): bool
{
    return in_array($g, $p['gender'], true) || ($g !== 'unisex' && in_array('unisex', $p['gender'], true));
}
function ai_name_text(array $p): string
{
    return ai_norm($p['brand'] . ' ' . $p['nama'] . ' ' . preg_replace('/\(.*?\)/u', '', (string)$p['dupe']));
}
function ai_token_hit(string $text, string $t): bool
{
    return (bool)preg_match('/(^|[^a-z0-9])' . preg_quote($t, '/') . '/u', $text);
}
function ai_name_hit(array $p, string $t): bool { return ai_token_hit(ai_name_text($p), $t); }
function ai_vs_level(array $p): int
{
    $r = mb_strtolower((string)$p['vs_raw']);
    return AI_VSLV[$r] ?? ['high' => 3, 'medium' => 1, 'low' => 0][$p['versatility']] ?? 0;
}
function ai_vs_text(array $p): string
{
    return $p['vs_raw'] !== '' ? $p['vs_raw'] : ['high' => 'Tinggi', 'medium' => 'Menengah', 'low' => 'Rendah'][$p['versatility']];
}
function ai_slot_ok(array $p, array $c): bool
{
    return !($c['day'] && !$c['night'] && $p['time_slot'] === 'night') && !($c['night'] && !$c['day'] && $p['time_slot'] === 'day');
}
/** Filter katalog (Search Bar) memakai parser yang sama dengan AI. */
function ai_cat_hit(array $p, array $c): bool
{
    foreach ($c['notes'] as $n) { if (!ai_has_note($p, $n)) { return false; } }
    foreach ($c['vibes'] as $v) { if (!ai_has_vibe($p, $v)) { return false; } }
    foreach ($c['negN'] as $n) { if (ai_has_note($p, $n)) { return false; } }
    foreach ($c['negV'] as $v) { if (ai_has_vibe($p, $v)) { return false; } }
    if ($c['gender'] !== '' && !ai_gender_ok($p, $c['gender'])) { return false; }
    if (!ai_slot_ok($p, $c)) { return false; }
    if ($c['env'] && !array_intersect(array_keys($c['env']), $p['lingkungan'])) { return false; }
    if (isset($c['flags']['dupe']) && $p['dupe'] === '') { return false; }
    $aroma = ai_norm((string)$p['aroma_teks']);
    foreach ($c['unk'] as $t) {
        if (!ai_name_hit($p, $t) && !ai_token_hit($aroma, $t)) { return false; }
    }
    return true;
}
/** Normalisasi teks admin -> id vibe (kembalikan juga kata yang tidak dikenali). */
function ai_vibe_ids(string $text): array
{
    $ids = []; $warn = [];
    foreach (preg_split('/[,\/]/u', $text) ?: [] as $seg) {
        $seg = trim($seg);
        if ($seg === '') { continue; }
        $r = ai_scan(ai_tokens($seg));
        if ($r['vibes']) { foreach ($r['vibes'] as $v) { if (!in_array($v, $ids, true)) { $ids[] = $v; } } }
        else { $warn[] = $seg; }
    }
    return [$ids, $warn];
}
/** Normalisasi teks admin -> id notes. Notes di luar kamus disimpan apa adanya (huruf kecil). */
function ai_notes_ids(string $text): array
{
    $notes = []; $vibeExtra = [];
    foreach (explode(',', $text) as $seg) {
        $seg = trim($seg);
        if ($seg === '') { continue; }
        $r = ai_scan(ai_tokens($seg));
        if ($r['notes']) { foreach ($r['notes'] as $n) { if (!in_array($n, $notes, true)) { $notes[] = $n; } } }
        elseif ($r['vibes']) { foreach ($r['vibes'] as $v) { $vibeExtra[] = $v; } }
        else { $id = mb_strtolower(preg_replace('/\s+/u', ' ', $seg)); if (!in_array($id, $notes, true)) { $notes[] = $id; } }
    }
    return [$notes, $vibeExtra];
}

// ------------------------------------------------------------ mesin AI
function ai_crit_q(array $c, string $omit, array $known): string
{
    $p = [];
    foreach ($c['notes'] as $n) { if ($omit !== 'n:' . $n) { $p[] = $n; } }
    foreach ($c['vibes'] as $v) { if ($omit !== 'v:' . $v) { $p[] = $v; } }
    if ($omit !== 't') { if ($c['day'] && !$c['night']) { $p[] = 'siang'; } elseif ($c['night'] && !$c['day']) { $p[] = 'malam'; } }
    if ($c['env']) { $p[] = implode(' ', array_keys($c['env'])); }
    if ($omit !== 'g' && $c['gender'] !== '') { $p[] = $c['gender']; }
    if ($c['vs'] !== '') { $p[] = 'versatile'; }
    foreach (['dupe' => 'dupe', 'long' => 'tahan lama', 'pre' => 'preloved'] as $f => $w) { if (isset($c['flags'][$f])) { $p[] = $w; } }
    if ($c['bud']) { $p[] = 'budget ' . ($c['bud'] / 1000) . 'k'; } elseif (isset($c['flags']['cheap'])) { $p[] = 'murah'; }
    return implode(' ', array_merge($p, $known));
}
function ai_kartu(array $p, array $x): array
{
    $tersedia = ukuran_tersedia($p);
    $ml = array_values(array_filter($tersedia, 'is_int'));
    $uk = in_array(5, $ml, true) ? 5 : (in_array(3, $ml, true) ? 3 : ($tersedia[0] ?? null));
    $nm = $x['nm']; $vm = $x['vm'];
    $why = [];
    if ($nm) { $why[] = 'notes cocok: ' . implode(', ', array_map('ai_label_note', $nm)); }
    if ($vm) { $why[] = 'karakter cocok: ' . implode(', ', array_map('ai_label_vibe', $vm)); }
    if ($x['spec']) { $why[] = 'spesialis ' . ($p['time_slot'] === 'day' ? 'siang' : 'malam'); }
    if ($x['ev']) { $why[] = 'lingkungan ' . implode('/', $p['lingkungan']); }
    if ($x['gm']) { $why[] = 'gender ' . implode('/', $p['gender']); }
    return [
        'id' => $p['id'], 'brand' => $p['brand'], 'nama' => $p['nama'], 'dupe' => $p['dupe'],
        'vibe' => array_map(fn($v) => ['l' => ai_label_vibe($v), 'hit' => in_array($v, $vm, true)], $p['vibe']),
        'notes' => array_map(fn($n) => ['l' => ai_label_note($n), 'hit' => in_array($n, $nm, true) || (isset(AI_NOTE_PARENT[$n]) && in_array(AI_NOTE_PARENT[$n], $nm, true))], $p['notes']),
        'conf' => $p['notes_confidence'], 'slot' => AI_SLOT[$p['time_slot']], 'slot_est' => (bool)$p['time_est'],
        'waktu' => $p['waktu_label'], 'env' => implode(' / ', array_map('ucfirst', $p['lingkungan'])),
        'gender' => implode(' / ', array_map('ucfirst', $p['gender'])), 'vs' => ai_vs_text($p),
        'alasan' => implode(' · ', $why), 'tersedia' => (bool)$tersedia, 'foto' => $p['foto'] ?? null,
        'uk' => $uk, 'harga' => $uk === null ? 0 : ($uk === 'FB' ? harga_fb($p) : harga_efektif($p, (int)$uk)), 'flash' => flash_aktif($p),
    ];
}
/** Mesin utama. $produk = hasil muat_produk(). */
function ai_advise(string $q, array $produk): array
{
    ai_register_custom($produk);
    $K = ai_kamus();
    $c = ai_parse($q);
    $known = []; $ign = [];
    foreach ($c['unk'] as $t) {
        $ada = false;
        foreach ($produk as $p) { if (ai_name_hit($p, $t)) { $ada = true; break; } }
        if ($ada) { $known[] = $t; } else { $ign[] = $t; }
    }
    $L = fn(array $a, array $m) => implode(' + ', array_map(fn($x) => h($m[$x] ?? $x), $a));
    $crit = [];
    if ($c['notes']) { $crit[] = 'wajib note: ' . $L($c['notes'], $K['note']); }
    if ($c['vibes']) { $crit[] = 'karakter: ' . $L($c['vibes'], $K['vibe']); }
    if ($c['day'] && !$c['night']) { $crit[] = 'siang (Day)'; }
    elseif ($c['night'] && !$c['day']) { $crit[] = 'malam (Night)'; }
    elseif ($c['day'] && $c['night']) { $crit[] = 'siang & malam'; }
    if ($c['env']) { $crit[] = implode('/', array_keys($c['env'])); }
    if ($c['gender'] !== '') { $crit[] = $c['gender']; }
    if ($c['vs'] !== '') { $crit[] = 'versatile'; }
    if (isset($c['flags']['dupe'])) { $crit[] = 'dupe'; }
    if ($c['bud']) { $crit[] = 'budget ≤ ' . rp($c['bud']); } elseif (isset($c['flags']['cheap'])) { $crit[] = 'hemat'; }
    if (isset($c['flags']['premium']) && !isset($c['flags']['dupe'])) { $crit[] = 'premium'; }
    if (isset($c['flags']['long'])) { $crit[] = 'tahan lama'; }
    foreach ($c['negN'] as $n) { $crit[] = 'tanpa ' . h(ai_label_note($n)); }
    foreach ($c['negV'] as $v) { $crit[] = 'tanpa ' . h(ai_label_vibe($v)); }
    foreach ($known as $t) { $crit[] = '“' . h($t) . '”'; }
    $ignMsg = $ign ? '<br><span class="kecil redup">Kata yang tidak dikenali dan diabaikan: ' . implode(', ', array_map('h', $ign)) . '.</span>' : '';
    if (!$crit) {
        return ['h' => 'Aku belum menangkap kriteria yang bisa dicocokkan. Sebut notes (mis. nanas, vanilla, jasmine), karakter (fresh, manis), waktu (siang/malam), gender, atau lingkungan (indoor/outdoor).' . $ignMsg, 'recs' => [], 'btns' => []];
    }
    $wantPre = isset($c['flags']['pre']);
    $pool = array_values(array_filter($produk, function ($p) use ($c, $known, $wantPre) {
        if (!ukuran_tersedia($p)) { return false; }
        if (($p['preloved'] || $p['sealed']) && !$wantPre) { return false; }
        if ($c['gender'] !== '' && !ai_gender_ok($p, $c['gender'])) { return false; }
        if (isset($c['flags']['dupe']) && $p['dupe'] === '') { return false; }
        foreach ($known as $t) { if (!ai_name_hit($p, $t)) { return false; } }
        foreach ($c['negN'] as $n) { if (ai_has_note($p, $n)) { return false; } }
        foreach ($c['negV'] as $v) { if (ai_has_vibe($p, $v)) { return false; } }
        if ($c['bud']) { $r = harga_referensi($p); if (!$r || $r > $c['bud']) { return false; } }
        return true;
    }));
    $nOK = function ($p) use ($c) { foreach ($c['notes'] as $n) { if (!ai_has_note($p, $n)) { return false; } } return true; };
    $vOK = function ($p) use ($c) { foreach ($c['vibes'] as $v) { if (!ai_has_vibe($p, $v)) { return false; } } return true; };
    $tOK = fn($p) => ai_slot_ok($p, $c);
    $set = array_values(array_filter($pool, fn($p) => $nOK($p) && $vOK($p) && $tOK($p)));
    $mode = 'strict';
    if (!$set) {
        if ($c['notes'] && $c['vibes']) {
            $x = array_values(array_filter($pool, fn($p) => $nOK($p) && $tOK($p)));
            if ($x) { $set = $x; $mode = 'noVibe'; }
        } elseif (!$c['notes'] && count($c['vibes']) > 1) {
            $x = array_values(array_filter($pool, fn($p) => $tOK($p) && array_filter($c['vibes'], fn($v) => ai_has_vibe($p, $v))));
            if ($x) { $set = $x; $mode = 'partialVibe'; }
        }
    }
    if (!$set && $c['day'] !== $c['night']) {
        $x = array_values(array_filter($pool, fn($p) => $nOK($p) && $vOK($p)));
        if ($x) { $set = $x; $mode = 'offTime'; }
    }
    $btnRelax = function () use ($c, $known) {
        $b = [];
        foreach ($c['notes'] as $n) { $b[] = ['Hapus note: ' . ai_label_note($n), ai_crit_q($c, 'n:' . $n, $known)]; }
        foreach ($c['vibes'] as $v) { $b[] = ['Hapus karakter: ' . ai_label_vibe($v), ai_crit_q($c, 'v:' . $v, $known)]; }
        if ($c['day'] !== $c['night']) { $b[] = ['Hapus filter waktu', ai_crit_q($c, 't', $known)]; }
        if ($c['gender'] !== '') { $b[] = ['Hapus filter gender', ai_crit_q($c, 'g', $known)]; }
        return $b;
    };
    if (!$set) {
        $det = [];
        foreach ($c['notes'] as $n) { $det[] = ai_label_note($n) . ': ' . count(array_filter($pool, fn($p) => ai_has_note($p, $n))) . ' parfum'; }
        foreach ($c['vibes'] as $v) { $det[] = ai_label_vibe($v) . ': ' . count(array_filter($pool, fn($p) => ai_has_vibe($p, $v))) . ' parfum'; }
        return ['h' => 'Belum ada parfum yang memenuhi <b>semua</b> kriteria (' . implode(', ', $crit) . ').'
            . ($det ? '<br><span class="kecil">Rincian di koleksi yang tersedia: ' . h(implode(' · ', $det)) . '.</span>' : '')
            . '<br>Pencarian tidak saya longgarkan otomatis. Pilih kriteria yang mau dihapus:' . $ignMsg, 'recs' => [], 'btns' => $btnRelax()];
    }
    $spec = fn($p) => ($c['day'] && !$c['night'] && $p['time_slot'] === 'day') || ($c['night'] && !$c['day'] && $p['time_slot'] === 'night');
    $ranked = array_map(function ($p) use ($c, $spec) {
        $nm = array_values(array_filter($c['notes'], fn($n) => ai_has_note($p, $n)));
        $vm = array_values(array_filter($c['vibes'], fn($v) => ai_has_vibe($p, $v)));
        $s = 12 * count($nm) + 5 * count($vm);
        $sp = $spec($p);
        if ($sp) { $s += 6; } elseif ($c['day'] && $c['night'] && $p['time_slot'] === 'all') { $s += 4; }
        $ev = $c['env'] && array_intersect(array_keys($c['env']), $p['lingkungan']);
        if ($ev) { $s += 4; }
        $gm = $c['gender'] !== '' && in_array($c['gender'], $p['gender'], true);
        if ($c['gender'] !== '') { $s += $gm ? 4 : 2; }
        $vl = ai_vs_level($p);
        if ($c['vs'] !== '') { $s += $vl >= 3 ? 2 : ($vl >= 1 ? 1 : 0); }
        if (isset($c['time']['sore']) && ai_covers_sore($p)) { $s += 3; }
        if (isset($c['flags']['dupe']) && $p['dupe'] !== '') { $s += 3; }
        if (isset($c['flags']['cheap']) && !$c['bud']) { $s += ['D' => 3, 'C' => 1.5, 'B' => .5][$p['tier']] ?? 0; }
        if (isset($c['flags']['premium']) && !isset($c['flags']['dupe'])) { $s += ['A' => 3, 'B' => 1][$p['tier']] ?? 0; }
        if (isset($c['flags']['long']) && (ai_has_note($p, 'oud') || ai_has_note($p, 'amber') || ai_has_note($p, 'vanilla') || ai_has_note($p, 'tobacco') || ai_has_note($p, 'honey'))) { $s += 2; }
        $s += $vl * .2;
        return ['p' => $p, 's' => $s, 'nm' => $nm, 'vm' => $vm, 'spec' => $sp, 'ev' => (bool)$ev, 'gm' => $gm];
    }, $set);
    usort($ranked, fn($a, $b) => ((int)$b['spec'] <=> (int)$a['spec']) ?: ($b['s'] <=> $a['s']));
    $cap = $c['notes'] ? 8 : 5; $n = count($ranked); $top = array_slice($ranked, 0, $cap);
    $vL = $L($c['vibes'], $K['vibe']); $nL = $L($c['notes'], $K['note']);
    $head = [
        'strict' => 'Siap! Dari permintaanmu (<b>' . implode(', ', $crit) . '</b>), ditemukan <b>' . $n . '</b> parfum yang memenuhi semua kriteria' . ($n > $cap ? ' (menampilkan ' . $cap . ' teratas)' : '') . ':',
        'noVibe' => 'Belum ada parfum yang memenuhi <b>' . $nL . '</b> sekaligus karakter <b>' . $vL . '</b>. Ini ' . $n . ' parfum yang mengandung note tersebut (karakter itu tidak tercatat pada parfum ini):',
        'partialVibe' => 'Belum ada parfum dengan semua karakter <b>' . $vL . '</b>. Ini ' . $n . ' parfum yang memenuhi sebagian:',
        'offTime' => 'Tidak ada parfum ' . ($c['day'] ? 'Day (siang)' : 'Night (malam)') . ' yang memenuhi kriteria. Ini ' . $n . ' parfum yang memenuhi note/karakter, tetapi <b>di luar waktu yang kamu minta</b>:',
    ][$mode];
    $h = $head; $btns = [];
    if ($mode === 'strict' && $c['notes'] && $c['vibes']) {
        $ex = array_filter($pool, fn($p) => $nOK($p) && $tOK($p) && !$vOK($p));
        if ($ex) {
            $h .= '<br><span class="kecil redup">' . count($ex) . ' parfum lain mengandung ' . $nL . ' tetapi tanpa karakter ' . $vL . ' (tidak ditampilkan).</span>';
            foreach ($c['vibes'] as $v) { $btns[] = ['Tampilkan juga yang tanpa karakter ' . ai_label_vibe($v), ai_crit_q($c, 'v:' . $v, $known)]; }
        }
    }
    foreach ($top as $t) {
        if ($t['p']['notes_confidence'] !== 'verified' && $t['nm']) {
            $h .= '<br><span class="kecil redup">Penanda “estimasi” = notes diturunkan dari karakter aroma atau parfum inspirasi, bukan data pasti.</span>';
            break;
        }
    }
    if (isset($c['flags']['long'])) { $h .= '<br><span class="kecil redup">Database belum punya data ketahanan; dinilai dari notes pekat (oud, amber, vanilla, tobacco, honey).</span>'; }
    if ($n > $cap) { $btns[] = ['Lihat semua ' . $n . ' di Katalog', '@cat:' . $q]; }
    return [
        'h' => $h . $ignMsg . '<br><span class="kecil redup">Klik Tambah ke Keranjang, atau tanya lagi untuk mempersempit.</span>',
        'recs' => array_map(fn($t) => ai_kartu($t['p'], $t), $top), 'btns' => $btns,
    ];
}
function ai_covers_sore(array $p): bool
{
    $t = array_map('trim', explode('-', mb_strtolower((string)$p['waktu_label'])));
    $w = ['pagi', 'siang', 'sore', 'malam'];
    $a = array_search($t[0], $w, true); $b = array_search(end($t), $w, true);
    return $a !== false && $b !== false && 2 >= $a && 2 <= $b;
}

// ---------------------------------------------------------- endpoint JSON
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    csrf_wajib(true);
    $in = json_decode((string)file_get_contents('php://input'), true);
    $q = trim((string)(is_array($in) ? ($in['q'] ?? '') : ($_POST['q'] ?? '')));
    if ($q === '' || mb_strlen($q) > 300) {
        json_out(['h' => 'Tulis pertanyaanmu dulu (maks. 300 karakter).', 'recs' => [], 'btns' => []], 400);
    }
    json_out(ai_advise($q, muat_produk()));
}
