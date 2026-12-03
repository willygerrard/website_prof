<?php
// rekap_nilai_akhir.php - Gabungan nilai kuis + nilai tugas menjadi satu nilai akhir per kelas (khusus admin)
require_once 'session.php';
require 'koneksi.php';

// ============================================================
// AUTH
// ============================================================
checkLogin();
checkRole(['admin']);

const KKM = 75;
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

/** Nilai ringkas: 85,00 -> 85 ; 70,50 -> 70,5 */
function fmt_nilai(?float $n): string {
    if ($n === null) return '—';
    return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
}

/** Cegah CSV injection: sel teks yang diawali = + - @ dibuat jadi teks biasa di Excel. */
function csv_aman($v) {
    if (!is_string($v)) return $v;
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
}

/** Status akhir berdasarkan KKM. */
function status_akhir(?float $final): array {
    if ($final === null) return ['Belum lengkap', 'secondary'];
    return $final >= KKM ? ['Lulus', 'success'] : ['Belum lulus', 'danger'];
}

// ============================================================
// PILIH KELAS & PENGATURAN BOBOT
// ============================================================
$daftar_kelas = $pdo->query(
    "SELECT DISTINCT kelas FROM users
     WHERE kelas IS NOT NULL AND kelas <> ''
       AND status = 'aktif'
       AND (role IS NULL OR role <> 'admin')
     ORDER BY kelas ASC"
)->fetchAll(PDO::FETCH_COLUMN);

$kelas = trim((string)($_GET['kelas'] ?? ''));
if (!in_array($kelas, $daftar_kelas, true)) {
    $kelas = $daftar_kelas[0] ?? '';
}

$bobot_kuis = (int)($_GET['bobot_kuis'] ?? 50);
$bobot_kuis = max(0, min(100, $bobot_kuis));
$bobot_tugas = 100 - $bobot_kuis;

// Default: komponen yang belum dikerjakan TIDAK dihitung 0 (lebih aman untuk sesi kuis
// yang di-deploy ulang/remedial). Admin bisa menyalakan opsi ini lewat form.
$kosong_nol = (($_GET['kosong_nol'] ?? '0') === '1');

// ============================================================
// AMBIL DATA SATU KELAS
// ============================================================
$siswa         = [];   // siswa aktif di kelas
$tugas         = [];   // tugas yang di-deploy ke kelas
$peng          = [];   // $peng[user_id][tugas_id] = baris pengumpulan
$komponen_kuis = [];   // key => ['label', 'sesi_ids', 'tanggal_awal', 'tanggal_akhir', 'legacy']
$peta_sesi     = [];   // sesi_id => key komponen kuis
$best          = [];   // $best[user_id][komponen_key] = skor terbaik lintas sesi

if ($kelas !== '') {
    $st = $pdo->prepare("
        SELECT id, username, nama_asli
        FROM users
        WHERE kelas = ?
          AND (role IS NULL OR role <> 'admin')
          AND status = 'aktif'
        ORDER BY COALESCE(NULLIF(nama_asli, ''), username) ASC
    ");
    $st->execute([$kelas]);
    $siswa = $st->fetchAll(PDO::FETCH_ASSOC);

    $st = $pdo->prepare("
        SELECT t.id, t.judul, t.deadline
        FROM tugas t
        JOIN tugas_kelas tk ON tk.tugas_id = t.id
        WHERE tk.kelas = ?
        GROUP BY t.id, t.judul, t.deadline
        ORDER BY (t.deadline IS NULL), t.deadline ASC, t.id ASC
    ");
    $st->execute([$kelas]);
    $tugas = $st->fetchAll(PDO::FETCH_ASSOC);

    if ($siswa && $tugas) {
        $st = $pdo->prepare("
            SELECT pt.user_id, pt.tugas_id, pt.nilai
            FROM pengumpulan_tugas pt
            JOIN tugas_kelas tk ON tk.tugas_id = pt.tugas_id AND tk.kelas = ?
            JOIN users u ON u.id = pt.user_id AND u.kelas = ? AND u.status = 'aktif'
        ");
        $st->execute([$kelas, $kelas]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $peng[(int)$r['user_id']][(int)$r['tugas_id']] = $r;
        }
    }

    if ($siswa) {
        /*
         * Satu komponen kuis = kategori + level + set materi yang sama.
         * Jika guru men-deploy ulang kuis yang sama ke sesi baru (mis. PTS remedial),
         * sesi-sesi itu digabung menjadi SATU komponen dan dipakai skor terbaik siswa.
         * Dengan begitu siswa yang sudah tuntas di sesi lama tidak dianggap mengerjakan
         * sesi baru (tidak dihitung 0 dan tidak menambah pembagi rata-rata).
         */
        $st = $pdo->prepare("
            SELECT ks.id, ks.kategori, ks.level, ks.dibuka_at,
                   ks.materi AS materi_sesi,
                   (SELECT GROUP_CONCAT(materi ORDER BY materi SEPARATOR '||')
                      FROM kuis_sesi_materi
                     WHERE sesi_id = ks.id) AS materi_list
            FROM kuis_sesi ks
            JOIN kuis_sesi_kelas ksk ON ksk.sesi_id = ks.id
            WHERE ksk.kelas = ?
            GROUP BY ks.id, ks.kategori, ks.level, ks.dibuka_at, ks.materi
            ORDER BY (ks.dibuka_at IS NULL), ks.dibuka_at ASC, ks.id ASC
        ");
        $st->execute([$kelas]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid         = (int)$r['id'];
            $kategori    = trim((string)($r['kategori'] ?? ''));
            $level       = trim((string)($r['level'] ?? ''));
            $materi_list = trim((string)($r['materi_list'] ?? ''));
            $materi_sesi = trim((string)($r['materi_sesi'] ?? ''));
            $materi_key  = $materi_list !== '' ? $materi_list : $materi_sesi;
            $materi_txt  = $materi_key !== '' ? str_replace('||', ', ', $materi_key) : '';

            $group_key = 'K:' . json_encode([$kategori, $level, $materi_key], JSON_UNESCAPED_UNICODE);

            if (!isset($komponen_kuis[$group_key])) {
                $label_parts = [];
                if ($kategori !== '') {
                    $label_parts[] = $kategori . ($level !== '' ? ' (' . ucfirst($level) . ')' : '');
                }
                if ($materi_txt !== '') $label_parts[] = $materi_txt;
                $label = $label_parts ? implode(' — ', $label_parts) : 'Kuis #' . $sid;

                $komponen_kuis[$group_key] = [
                    'label'         => $label,
                    'sesi_ids'      => [],
                    'tanggal_awal'  => $r['dibuka_at'],
                    'tanggal_akhir' => $r['dibuka_at'],
                    'legacy'        => false,
                ];
            } else {
                if (!empty($r['dibuka_at'])) {
                    if (empty($komponen_kuis[$group_key]['tanggal_awal'])
                        || strtotime($r['dibuka_at']) < strtotime($komponen_kuis[$group_key]['tanggal_awal'])) {
                        $komponen_kuis[$group_key]['tanggal_awal'] = $r['dibuka_at'];
                    }
                    if (empty($komponen_kuis[$group_key]['tanggal_akhir'])
                        || strtotime($r['dibuka_at']) > strtotime($komponen_kuis[$group_key]['tanggal_akhir'])) {
                        $komponen_kuis[$group_key]['tanggal_akhir'] = $r['dibuka_at'];
                    }
                }
            }
            $komponen_kuis[$group_key]['sesi_ids'][] = $sid;
            $peta_sesi[$sid] = $group_key;
        }

        // Skor terbaik per siswa per sesi (hanya sesi kelas ini), lalu digabung ke komponen
        $st = $pdo->prepare("
            SELECT kh.user_id, kh.sesi_id, MAX(COALESCE(kh.skor, 0)) AS best
            FROM kuis_hasil kh
            JOIN kuis_sesi_kelas ksk ON ksk.sesi_id = kh.sesi_id AND ksk.kelas = ?
            JOIN users u ON u.id = kh.user_id AND u.kelas = ? AND u.status = 'aktif'
            GROUP BY kh.user_id, kh.sesi_id
        ");
        $st->execute([$kelas, $kelas]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid = (int)$r['sesi_id'];
            if (!isset($peta_sesi[$sid])) continue;
            $uid   = (int)$r['user_id'];
            $gkey  = $peta_sesi[$sid];
            $nilai = (float)$r['best'];
            if (!isset($best[$uid][$gkey]) || $nilai > $best[$uid][$gkey]) {
                $best[$uid][$gkey] = $nilai;
            }
        }

        // Hasil kuis lama tanpa sesi (sesi_id NULL) dikelompokkan per kategori+level
        $st = $pdo->prepare("
            SELECT kh.user_id, kh.kategori, kh.level, MAX(COALESCE(kh.skor, 0)) AS best
            FROM kuis_hasil kh
            JOIN users u ON u.id = kh.user_id AND u.kelas = ? AND u.status = 'aktif'
            WHERE kh.sesi_id IS NULL
            GROUP BY kh.user_id, kh.kategori, kh.level
        ");
        $st->execute([$kelas]);
        $legacy_meta = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $kategori = trim((string)($r['kategori'] ?? ''));
            $level    = trim((string)($r['level'] ?? ''));
            $key      = 'L:' . $kategori . '|' . $level;
            $legacy_meta[$key] = [$kategori, $level];
            $best[(int)$r['user_id']][$key] = (float)$r['best'];
        }
        ksort($legacy_meta);
        foreach ($legacy_meta as $key => [$kategori, $level]) {
            $label = 'Riwayat lama';
            if ($kategori !== '') $label .= ' - ' . $kategori;
            if ($level !== '')    $label .= ' (' . ucfirst($level) . ')';
            $komponen_kuis[$key] = [
                'label'         => $label,
                'sesi_ids'      => [],
                'tanggal_awal'  => null,
                'tanggal_akhir' => null,
                'legacy'        => true,
            ];
        }
    }
}

$n_tugas = count($tugas);
$n_kuis  = count($komponen_kuis);

// ============================================================
// HITUNG NILAI PER SISWA
// ============================================================
foreach ($siswa as &$s) {
    $uid = (int)$s['id'];

    // --- Nilai tugas: rata-rata tugas yang sudah dinilai ---
    $sumT = 0.0; $dinilai = 0; $belum = 0; $menunggu = 0;
    foreach ($tugas as $t) {
        $tid = (int)$t['id'];
        $row = $peng[$uid][$tid] ?? null;
        if ($row === null) {
            $belum++;
            continue;
        }
        if ($row['nilai'] === null) {
            $menunggu++;   // sudah kumpul, belum dinilai: tidak dihitung dan tidak jadi 0
            continue;
        }
        $dinilai++;
        $sumT += (float)$row['nilai'];
    }
    $denT = $dinilai + ($kosong_nol ? $belum : 0);
    $tugas_rata = ($n_tugas > 0 && $denT > 0) ? round($sumT / $denT, 2) : null;

    // --- Nilai kuis: rata-rata skor terbaik per KOMPONEN kuis ---
    // Sesi hasil deploy ulang dengan kategori+level+materi sama sudah digabung,
    // jadi siswa yang sudah tuntas tidak terkena 0 hanya karena tidak ikut sesi baru.
    $sumK = 0.0; $diisi = 0;
    foreach (array_keys($komponen_kuis) as $key) {
        if (isset($best[$uid][$key])) {
            $diisi++;
            $sumK += $best[$uid][$key];
        }
    }
    $denK = $kosong_nol ? $n_kuis : $diisi;
    $kuis_rata = ($n_kuis > 0 && $denK > 0) ? round($sumK / $denK, 2) : null;

    // --- Nilai akhir ---
    $final = null;
    $punya_kuis  = ($n_kuis > 0);
    $punya_tugas = ($n_tugas > 0);
    if ($punya_kuis && $punya_tugas) {
        if ($kuis_rata !== null && $tugas_rata !== null) {
            $final = round(($kuis_rata * $bobot_kuis + $tugas_rata * $bobot_tugas) / 100, 2);
        }
    } elseif ($punya_kuis) {
        $final = $kuis_rata;
    } elseif ($punya_tugas) {
        $final = $tugas_rata;
    }

    $s['tugas_rata']   = $tugas_rata;
    $s['tugas_n']      = $dinilai;
    $s['tugas_belum']  = $belum;
    $s['tugas_menunggu'] = $menunggu;
    $s['kuis_rata']    = $kuis_rata;
    $s['kuis_n']       = $diisi;
    $s['final']        = $final;
}
unset($s);

// ============================================================
// STATISTIK KELAS
// ============================================================
$rata_dari = function (string $field) use ($siswa): ?float {
    $vals = [];
    foreach ($siswa as $s) {
        if ($s[$field] !== null) $vals[] = (float)$s[$field];
    }
    return $vals ? round(array_sum($vals) / count($vals), 2) : null;
};

$total_siswa       = count($siswa);
$rata_kuis_kelas   = $rata_dari('kuis_rata');
$rata_tugas_kelas  = $rata_dari('tugas_rata');
$rata_akhir_kelas  = $rata_dari('final');
$di_bawah_kkm      = 0;
$siswa_lengkap     = 0;
foreach ($siswa as $s) {
    if ($s['final'] !== null) {
        $siswa_lengkap++;
        if ($s['final'] < KKM) $di_bawah_kkm++;
    }
}

// ============================================================
// EKSPOR CSV
// ============================================================
if (($_GET['export'] ?? '') === 'csv' && $kelas !== '') {
    $namaFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $kelas);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nilai_akhir_' . $namaFile . '_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");   // BOM agar Excel membaca UTF-8

    fputcsv($out, [
        'No', 'Nama', 'Username', 'Kelas',
        'Nilai Kuis (bobot ' . $bobot_kuis . '%)',
        'Nilai Tugas (bobot ' . $bobot_tugas . '%)',
        'Nilai Akhir', 'Status',
        'Kuis Selesai', 'Total Kuis',
        'Tugas Dinilai', 'Total Tugas', 'Tugas Belum Dikumpulkan',
    ]);

    $no = 1;
    foreach ($siswa as $s) {
        [$status, ] = status_akhir($s['final']);
        fputcsv($out, [
            $no++,
            csv_aman((string)($s['nama_asli'] ?: $s['username'])),
            csv_aman((string)$s['username']),
            csv_aman($kelas),
            $s['kuis_rata'] ?? '',
            $s['tugas_rata'] ?? '',
            $s['final'] ?? '',
            $status,
            $s['kuis_n'], $n_kuis,
            $s['tugas_n'], $n_tugas, $s['tugas_belum'],
        ]);
    }
    fclose($out);
    exit();
}

// ============================================================
// TAMPILAN
// ============================================================
$qs = function (array $extra = []) use ($kelas, $bobot_kuis, $kosong_nol) {
    $q = array_merge([
        'kelas'      => $kelas,
        'bobot_kuis' => $bobot_kuis,
        'kosong_nol' => $kosong_nol ? '1' : '0',
    ], $extra);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return http_build_query($q);
};

$topbar_page = 'Rekap Nilai Akhir';
$html_lang   = 'id';
$page_title  = 'Rekap Nilai Akhir';
$body_class  = 'bg-light';
$extra_head  = '<link rel="icon" type="image/x-icon" href="assets/favicon.ico" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet" />
    <style>
        .matriks-wrap { max-height: 72vh; overflow: auto; }
        .matriks th, .matriks td { white-space: nowrap; vertical-align: middle; }
        .matriks thead th { position: sticky; top: 0; z-index: 3; background: #f8f9fa; }
        .matriks .col-nama { position: sticky; left: 0; z-index: 2; background: #fff; min-width: 210px; max-width: 260px; }
        .matriks thead .col-nama { z-index: 4; background: #f8f9fa; }
        .matriks tfoot td { background: #f8f9fa; font-size: 13px; }
        .matriks td.col-akhir { font-weight: 700; }
    </style>';

include __DIR__ . '/includes/head.php';
?>

<div class="sj-shell flex-grow-1">

    <?php include __DIR__ . '/includes/sidebar.php'; ?>

    <main class="sj-main bg-light pb-5">

        <?php include __DIR__ . '/includes/topbar.php'; ?>

        <div class="container-fluid px-4 pt-4 pb-5">

            <!-- HEADER -->
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="fw-bold m-0 text-dark"><i class="bi bi-calculator text-primary"></i> Rekap Nilai Akhir</h4>
                    <div class="text-muted small mt-1">Gabungan nilai kuis dan nilai tugas per kelas. Sesi kuis yang di-deploy ulang dengan kategori/level/materi sama otomatis digabung dan dipakai nilai terbaik.</div>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <a href="management_tugas.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Manage Tugas</a>
                    <a href="rekap_nilai.php<?= $kelas !== '' ? '?kelas=' . urlencode($kelas) : '' ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-bar-chart"></i> Rekap Kuis</a>
                    <?php if ($kelas !== '' && $siswa): ?>
                    <a href="?<?= $e($qs(['export' => 'csv'])) ?>" class="btn btn-success btn-sm"><i class="bi bi-file-earmark-excel"></i> Ekspor CSV</a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($daftar_kelas)): ?>
                <div class="card border-0 shadow-sm"><div class="card-body text-center text-muted py-5">
                    Belum ada siswa aktif yang memiliki kelas.
                </div></div>
            <?php else: ?>

            <!-- PILIH KELAS -->
            <div class="mb-3">
                <?php foreach ($daftar_kelas as $k): ?>
                    <a href="?<?= $e($qs(['kelas' => $k])) ?>"
                       class="btn btn-sm <?= $k === $kelas ? 'btn-dark' : 'btn-outline-dark' ?> me-2 mb-1">
                        📦 <?= $e($k) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <!-- PENGATURAN BOBOT -->
            <form method="get" class="card border-0 shadow-sm mb-3">
                <div class="card-body d-flex flex-wrap align-items-end gap-3 py-3">
                    <input type="hidden" name="kelas" value="<?= $e($kelas) ?>">
                    <div>
                        <label for="bobot_kuis" class="form-label small fw-semibold text-muted mb-1">Bobot Kuis (%)</label>
                        <input type="number" class="form-control form-control-sm" id="bobot_kuis" name="bobot_kuis"
                               min="0" max="100" step="5" value="<?= (int)$bobot_kuis ?>" style="width: 100px;">
                    </div>
                    <div class="small text-muted pb-1">
                        Bobot Tugas: <strong class="text-dark"><?= (int)$bobot_tugas ?>%</strong>
                        <span class="d-block">Kuis <?= (int)$bobot_kuis ?>% + Tugas <?= (int)$bobot_tugas ?>% = 100%</span>
                    </div>
                    <div class="form-check pb-1 ms-md-3">
                        <input type="hidden" name="kosong_nol" value="0">
                        <input class="form-check-input" type="checkbox" name="kosong_nol" value="1" id="kosong_nol" <?= $kosong_nol ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="kosong_nol">
                            Kuis / tugas yang belum dikerjakan dihitung 0
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-sliders"></i> Terapkan</button>
                    <div class="ms-md-auto d-flex gap-1 flex-wrap">
                        <?php foreach ([30, 40, 50, 60, 70] as $preset): ?>
                            <a href="?<?= $e($qs(['bobot_kuis' => $preset])) ?>"
                               class="btn btn-sm <?= $bobot_kuis === $preset ? 'btn-outline-primary active' : 'btn-outline-secondary' ?>"><?= $preset ?>/<?= 100 - $preset ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </form>

            <?php if (!$siswa): ?>
                <div class="alert alert-warning">Tidak ada siswa aktif di kelas <strong><?= $e($kelas) ?></strong>.</div>
            <?php elseif ($n_kuis === 0 && $n_tugas === 0): ?>
                <div class="alert alert-warning">Belum ada kuis maupun tugas yang di-deploy ke kelas <strong><?= $e($kelas) ?></strong>.</div>
            <?php else: ?>

            <!-- KOMPONEN PENILAIAN -->
            <div class="small text-muted mb-3">
                <details>
                    <summary class="fw-semibold text-dark" style="cursor:pointer;">Komponen penilaian yang dihitung (<?= (int)$n_kuis ?> kuis, <?= (int)$n_tugas ?> tugas)</summary>
                    <div class="mt-2 row g-3">
                        <div class="col-md-6">
                            <div class="fw-semibold text-dark mb-1">Komponen Kuis</div>
                            <?php if ($n_kuis === 0): ?>
                                <em>Belum ada kuis untuk kelas ini.</em>
                            <?php else: ?>
                                <ol class="mb-0 ps-3">
                                    <?php foreach ($komponen_kuis as $info): ?>
                                        <?php $jml_sesi = count($info['sesi_ids']); ?>
                                        <li>
                                            <?= $e($info['label']) ?>
                                            <?php if (!$info['legacy'] && $jml_sesi > 1): ?>
                                                <span class="badge bg-info text-dark ms-1" title="Sesi dianggap satu komponen kuis; dipakai nilai terbaik"><?= (int)$jml_sesi ?> sesi digabung</span>
                                            <?php endif; ?>
                                            <?php if (!empty($info['tanggal_awal'])): ?>
                                                <?php $tgl_awal = date('d M Y', strtotime($info['tanggal_awal'])); ?>
                                                <?php $tgl_akhir = !empty($info['tanggal_akhir']) ? date('d M Y', strtotime($info['tanggal_akhir'])) : ''; ?>
                                                <span class="text-muted">— <?= $e($tgl_awal) ?><?= ($tgl_akhir !== '' && $tgl_akhir !== $tgl_awal) ? ' s/d ' . $e($tgl_akhir) : '' ?></span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <div class="fw-semibold text-dark mb-1">Tugas</div>
                            <?php if ($n_tugas === 0): ?>
                                <em>Belum ada tugas untuk kelas ini.</em>
                            <?php else: ?>
                                <ol class="mb-0 ps-3">
                                    <?php foreach ($tugas as $t): ?>
                                        <li>
                                            <?= $e($t['judul']) ?>
                                            <?php if (!empty($t['deadline'])): ?>
                                                <span class="text-muted">— <?= $e(date('d M Y', strtotime($t['deadline']))) ?></span>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            <?php endif; ?>
                        </div>
                    </div>
                </details>
            </div>

            <!-- STATISTIK -->
            <div class="row g-3 mb-3">
                <div class="col-6 col-md-4 col-xl">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Siswa Aktif</small>
                        <h4 class="fw-bold m-0"><?= (int)$total_siswa ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Rata-rata Kuis (<?= (int)$bobot_kuis ?>%)</small>
                        <h4 class="fw-bold m-0 <?= ($rata_kuis_kelas !== null && $rata_kuis_kelas < KKM) ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($rata_kuis_kelas)) ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Rata-rata Tugas (<?= (int)$bobot_tugas ?>%)</small>
                        <h4 class="fw-bold m-0 <?= ($rata_tugas_kelas !== null && $rata_tugas_kelas < KKM) ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($rata_tugas_kelas)) ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Rata-rata Nilai Akhir</small>
                        <h4 class="fw-bold m-0 <?= ($rata_akhir_kelas !== null && $rata_akhir_kelas < KKM) ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($rata_akhir_kelas)) ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Di bawah KKM (<?= KKM ?>)</small>
                        <h4 class="fw-bold m-0 <?= $di_bawah_kkm > 0 ? 'text-danger' : 'text-secondary' ?>"><?= (int)$di_bawah_kkm ?> <small class="text-muted fs-6">siswa</small></h4>
                    </div></div>
                </div>
            </div>

            <!-- MATRIKS -->
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-body p-0">
                    <div class="matriks-wrap">
                        <table class="table table-hover align-middle mb-0 matriks">
                            <thead>
                                <tr>
                                    <th class="col-nama">Siswa</th>
                                    <th class="text-center">Nilai Kuis<br><small class="text-muted fw-normal">bobot <?= (int)$bobot_kuis ?>%</small></th>
                                    <th class="text-center">Nilai Tugas<br><small class="text-muted fw-normal">bobot <?= (int)$bobot_tugas ?>%</small></th>
                                    <th class="text-center">Nilai Akhir</th>
                                    <th class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($siswa as $s): [$st_label, $st_warna] = status_akhir($s['final']); ?>
                                <tr>
                                    <td class="col-nama">
                                        <a href="rapor_siswa.php?id=<?= (int)$s['id'] ?>" class="text-decoration-none fw-semibold text-dark">
                                            <?= $e($s['nama_asli'] ?: $s['username']) ?>
                                        </a>
                                        <?php if (!empty($s['nama_asli'])): ?>
                                            <div class="small text-muted"><?= $e($s['username']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($s['kuis_rata'] === null): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <span class="fw-semibold <?= $s['kuis_rata'] < KKM ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($s['kuis_rata'])) ?></span>
                                        <?php endif; ?>
                                        <div class="small text-muted">
                                            <?= (int)$s['kuis_n'] ?>/<?= (int)$n_kuis ?> kuis
                                            <?php if ($s['kuis_n'] < $n_kuis): ?>
                                                <span class="badge bg-danger ms-1"><?= (int)($n_kuis - $s['kuis_n']) ?> belum</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($s['tugas_rata'] === null): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <span class="fw-semibold <?= $s['tugas_rata'] < KKM ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($s['tugas_rata'])) ?></span>
                                        <?php endif; ?>
                                        <div class="small text-muted">
                                            <?= (int)$s['tugas_n'] ?>/<?= (int)$n_tugas ?> dinilai
                                            <?php if ($s['tugas_belum'] > 0): ?>
                                                <span class="badge bg-danger ms-1"><?= (int)$s['tugas_belum'] ?> belum</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-center col-akhir <?= ($s['final'] !== null && $s['final'] < KKM) ? 'text-danger' : '' ?>">
                                        <?php if ($s['final'] === null): ?>
                                            <span class="text-muted">—</span>
                                        <?php else: ?>
                                            <span class="fs-5 <?= $s['final'] < KKM ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($s['final'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-<?= $st_warna ?>"><?= $e($st_label) ?></span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td class="col-nama fw-semibold" style="background:#f8f9fa;">Rata-rata kelas</td>
                                    <td class="text-center fw-semibold <?= ($rata_kuis_kelas !== null && $rata_kuis_kelas < KKM) ? 'text-danger' : '' ?>"><?= $e(fmt_nilai($rata_kuis_kelas)) ?></td>
                                    <td class="text-center fw-semibold <?= ($rata_tugas_kelas !== null && $rata_tugas_kelas < KKM) ? 'text-danger' : '' ?>"><?= $e(fmt_nilai($rata_tugas_kelas)) ?></td>
                                    <td class="text-center fw-semibold <?= ($rata_akhir_kelas !== null && $rata_akhir_kelas < KKM) ? 'text-danger' : '' ?>"><?= $e(fmt_nilai($rata_akhir_kelas)) ?></td>
                                    <td class="text-center text-muted"><?= (int)$siswa_lengkap ?>/<?= (int)$total_siswa ?> punya nilai</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <p class="text-muted small mt-3 mb-0">
                <i class="bi bi-info-circle"></i>
                <strong>Nilai Kuis</strong> = rata-rata nilai terbaik tiap komponen kuis.
                Sesi dengan kategori, level, dan materi yang sama dianggap satu komponen kuis; jika kuis di-deploy ulang
                (mis. PTS/remedial), nilai terbaik lintas sesi yang dipakai dan siswa yang sudah tuntas tidak dihitung 0
                hanya karena tidak mengerjakan sesi baru.
                <strong>Nilai Tugas</strong> = rata-rata nilai tugas yang sudah dinilai.
                <?= $kosong_nol
                    ? 'Kuis / tugas yang belum dikerjakan dihitung 0; tugas yang sudah dikumpulkan tetapi belum dinilai tidak dihitung.'
                    : 'Kuis / tugas yang belum dikerjakan tidak dihitung.' ?>
                <strong>Nilai Akhir</strong> = (Nilai Kuis × <?= (int)$bobot_kuis ?>%) + (Nilai Tugas × <?= (int)$bobot_tugas ?>%).
                Jika kelas hanya punya salah satu komponen (kuis saja atau tugas saja), nilai akhir diambil dari komponen yang ada.
                Siswa tanpa komponen lengkap ditandai <span class="badge bg-secondary">Belum lengkap</span>.
                KKM = <?= KKM ?>. Hanya siswa berstatus aktif yang ditampilkan.
            </p>

            <?php endif; ?>
            <?php endif; ?>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
