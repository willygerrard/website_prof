<?php
// rekap_tugas_kelas.php - Rekap nilai tugas per KELAS (matriks siswa x tugas), khusus admin/guru
require_once 'session.php';
require 'koneksi.php';

// ============================================================
// AUTH: hanya admin
// ============================================================
checkLogin();
checkRole(['admin']);

const KKM = 75;
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

/** Nilai ringkas: 85,00 -> 85 ; 70,50 -> 70,5 */
function fmt_nilai(float $n): string {
    return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
}

/** Cegah CSV injection: sel teks yang diawali = + - @ dibuat jadi teks biasa di Excel. */
function csv_aman($v) {
    if (!is_string($v)) return $v;
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
}

// ============================================================
// PILIH KELAS & OPSI
// ============================================================
$daftar_kelas = $pdo->query(
    "SELECT DISTINCT kelas FROM tugas_kelas WHERE kelas IS NOT NULL AND kelas <> '' ORDER BY kelas ASC"
)->fetchAll(PDO::FETCH_COLUMN);

$kelas = trim((string)($_GET['kelas'] ?? ''));
if (!in_array($kelas, $daftar_kelas, true)) {
    $kelas = $daftar_kelas[0] ?? '';
}
// Opsi: tugas yang belum dikumpulkan dihitung 0 dalam rata-rata?
$belum_nol = (($_GET['belum_nol'] ?? '') === '1');

// ============================================================
// AMBIL DATA (tiga query untuk satu kelas, tanpa query per siswa)
// ============================================================
$tugas = [];   // daftar tugas untuk kelas ini
$siswa = [];   // siswa aktif di kelas ini
$sub   = [];   // $sub[user_id][tugas_id] = baris pengumpulan

if ($kelas !== '') {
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

    if ($tugas && $siswa) {
        $st = $pdo->prepare("
            SELECT pt.id, pt.user_id, pt.tugas_id, pt.nilai, pt.uploaded_at
            FROM pengumpulan_tugas pt
            JOIN tugas_kelas tk ON tk.tugas_id = pt.tugas_id AND tk.kelas = ?
            JOIN users u ON u.id = pt.user_id AND u.kelas = ?
            ORDER BY pt.uploaded_at ASC, pt.id ASC
        ");
        $st->execute([$kelas, $kelas]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sub[(int)$r['user_id']][(int)$r['tugas_id']] = $r;   // yang terbaru menimpa
        }
    }
}

// ============================================================
// HITUNG: per siswa & per tugas
// ============================================================
$n_tugas = count($tugas);
$kolom = [];   // statistik per tugas
foreach ($tugas as $t) {
    $kolom[(int)$t['id']] = ['kumpul' => 0, 'dinilai' => 0, 'sum' => 0.0];
}

foreach ($siswa as &$s) {
    $sum = 0.0; $n = 0; $kumpul = 0; $belum = 0; $menunggu = 0;
    foreach ($tugas as $t) {
        $tid = (int)$t['id'];
        $r = $sub[(int)$s['id']][$tid] ?? null;
        if ($r === null) {
            $belum++;
            if ($belum_nol) { $n++; }                 // dihitung 0
            continue;
        }
        $kumpul++;
        $kolom[$tid]['kumpul']++;
        if ($r['nilai'] === null) {
            $menunggu++;                               // sudah kumpul, belum dinilai: tidak masuk rata-rata
        } else {
            $sum += (float)$r['nilai'];
            $n++;
            $kolom[$tid]['dinilai']++;
            $kolom[$tid]['sum'] += (float)$r['nilai'];
        }
    }
    $s['rata']     = $n > 0 ? round($sum / $n, 2) : null;
    $s['kumpul']   = $kumpul;
    $s['belum']    = $belum;
    $s['menunggu'] = $menunggu;
}
unset($s);

$total_siswa = count($siswa);
$rata_list   = array_values(array_filter(array_column($siswa, 'rata'), fn($v) => $v !== null));
$rata_kelas  = $rata_list ? round(array_sum($rata_list) / count($rata_list), 2) : null;
$di_bawah_kkm = count(array_filter($rata_list, fn($v) => $v < KKM));
$sel_belum    = array_sum(array_column($siswa, 'belum'));

function status_telat(?array $r, array $t): bool {
    return $r !== null && !empty($t['deadline']) && !empty($r['uploaded_at'])
        && strtotime($r['uploaded_at']) > strtotime($t['deadline']);
}

// ============================================================
// EKSPOR CSV
// ============================================================
if (($_GET['export'] ?? '') === 'csv' && $kelas !== '') {
    $namaFile = preg_replace('/[^A-Za-z0-9_-]/', '_', $kelas);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rekap_tugas_' . $namaFile . '.csv"');

    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF");   // BOM agar Excel membaca UTF-8

    $head = ['No', 'Nama', 'Username'];
    foreach ($tugas as $t) { $head[] = csv_aman((string)$t['judul']); }
    array_push($head, 'Rata-rata' . ($belum_nol ? ' (belum kumpul = 0)' : ''), 'Dikumpulkan', 'Belum Dikumpulkan');
    fputcsv($out, $head);

    $no = 1;
    foreach ($siswa as $s) {
        $row = [$no++, csv_aman((string)($s['nama_asli'] ?: $s['username'])), csv_aman((string)$s['username'])];
        foreach ($tugas as $t) {
            $r = $sub[(int)$s['id']][(int)$t['id']] ?? null;
            if ($r === null)              $row[] = 'Belum';
            elseif ($r['nilai'] === null) $row[] = 'Belum dinilai';
            else                          $row[] = (float)$r['nilai'];
        }
        array_push($row, $s['rata'] ?? '', $s['kumpul'], $s['belum']);   // angka murni (bukan "1/3": Excel mengubahnya jadi tanggal)
        fputcsv($out, $row);
    }
    fclose($out);
    exit();
}

// ============================================================
// TAMPILAN
// ============================================================
$qs = function (array $extra = []) use ($kelas, $belum_nol) {
    $q = array_merge(['kelas' => $kelas], $belum_nol ? ['belum_nol' => '1'] : [], $extra);
    $q = array_filter($q, fn($v) => $v !== '' && $v !== null);
    return http_build_query($q);
};

$topbar_page = 'Rekap Tugas per Kelas';

$html_lang  = 'id';
$page_title = 'Rekap Tugas per Kelas';
$body_class = 'bg-light';
$extra_head = '<link rel="icon" type="image/x-icon" href="assets/favicon.ico" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet" />
    <style>
        .matriks-wrap { max-height: 72vh; overflow: auto; }
        .matriks th, .matriks td { white-space: nowrap; vertical-align: middle; }
        .matriks thead th { position: sticky; top: 0; z-index: 3; background: #f8f9fa; }
        .matriks .col-nama { position: sticky; left: 0; z-index: 2; background: #fff; min-width: 210px; max-width: 260px; }
        .matriks thead .col-nama { z-index: 4; background: #f8f9fa; }
        .matriks tfoot td { background: #f8f9fa; font-size: 13px; }
        .matriks .th-tugas { display: block; max-width: 150px; overflow: hidden; text-overflow: ellipsis; }
        .matriks td.sel-belum { background: #fff5f5; }
        .matriks td.col-rata { font-weight: 700; }
    </style>';

include __DIR__ . '/includes/head.php';
?>

<!-- Bungkus dengan shell untuk sidebar -->
<div class="sj-shell flex-grow-1">

    <?php include __DIR__ . '/includes/sidebar.php'; ?>

    <main class="sj-main bg-light pb-5">

        <?php include __DIR__ . '/includes/topbar.php'; ?>

        <div class="container-fluid px-4 pt-4 pb-5">

            <!-- HEADER -->
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                <div>
                    <h4 class="fw-bold m-0 text-dark"><i class="bi bi-table text-primary"></i> Rekap Tugas per Kelas</h4>
                    <div class="text-muted small mt-1">Nilai semua tugas satu kelas dalam satu tabel. Klik nama siswa untuk melihat rapornya, klik judul tugas untuk menilai.</div>
                </div>
                <div class="d-flex gap-2">
                    <a href="management_tugas.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Manage Tugas</a>
                    <a href="rekap_nilai_akhir.php<?= $kelas !== '' ? '?kelas=' . urlencode($kelas) : '' ?>" class="btn btn-outline-primary btn-sm"><i class="bi bi-calculator"></i> Nilai Akhir</a>
                    <?php if ($kelas !== '' && $siswa && $tugas): ?>
                    <a href="?<?= $e($qs(['export' => 'csv'])) ?>" class="btn btn-success btn-sm"><i class="bi bi-file-earmark-excel"></i> Ekspor CSV</a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($daftar_kelas)): ?>
                <div class="card border-0 shadow-sm"><div class="card-body text-center text-muted py-5">
                    Belum ada tugas yang di-deploy ke kelas mana pun.
                </div></div>
            <?php else: ?>

            <!-- PILIH KELAS -->
            <div class="mb-3">
                <?php foreach ($daftar_kelas as $k): ?>
                    <a href="?<?= $e(http_build_query(array_filter(['kelas' => $k, 'belum_nol' => $belum_nol ? '1' : '']))) ?>"
                       class="btn btn-sm <?= $k === $kelas ? 'btn-dark' : 'btn-outline-dark' ?> me-2 mb-1">
                        📦 <?= $e($k) ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <!-- STATISTIK -->
            <div class="row g-3 mb-3">
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Siswa Aktif</small>
                        <h4 class="fw-bold m-0"><?= $total_siswa ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Jumlah Tugas</small>
                        <h4 class="fw-bold m-0"><?= $n_tugas ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Rata-rata Kelas</small>
                        <h4 class="fw-bold m-0 <?= ($rata_kelas !== null && $rata_kelas < KKM) ? 'text-danger' : 'text-success' ?>"><?= $rata_kelas !== null ? $e(fmt_nilai($rata_kelas)) : '—' ?></h4>
                    </div></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <small class="text-muted d-block">Rata-rata di bawah KKM (<?= KKM ?>)</small>
                        <h4 class="fw-bold m-0 <?= $di_bawah_kkm > 0 ? 'text-danger' : 'text-secondary' ?>"><?= $di_bawah_kkm ?> <small class="text-muted fs-6">siswa</small></h4>
                    </div></div>
                </div>
            </div>

            <!-- OPSI HITUNG -->
            <div class="d-flex align-items-center flex-wrap gap-2 mb-3 small">
                <span class="text-muted">Cara hitung rata-rata:</span>
                <a href="?<?= $e(http_build_query(['kelas' => $kelas])) ?>"
                   class="btn btn-sm <?= !$belum_nol ? 'btn-primary' : 'btn-outline-primary' ?>">Hanya tugas yang sudah dinilai</a>
                <a href="?<?= $e(http_build_query(['kelas' => $kelas, 'belum_nol' => '1'])) ?>"
                   class="btn btn-sm <?= $belum_nol ? 'btn-primary' : 'btn-outline-primary' ?>">Belum mengumpul dihitung 0</a>
            </div>

            <?php if (!$tugas): ?>
                <div class="alert alert-warning">Belum ada tugas untuk kelas <strong><?= $e($kelas) ?></strong>.</div>
            <?php elseif (!$siswa): ?>
                <div class="alert alert-warning">Tidak ada siswa aktif di kelas <strong><?= $e($kelas) ?></strong>.</div>
            <?php else: ?>

            <!-- MATRIKS -->
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-body p-0">
                    <div class="matriks-wrap">
                        <table class="table table-hover align-middle mb-0 matriks">
                            <thead>
                                <tr>
                                    <th class="col-nama">Siswa</th>
                                    <?php foreach ($tugas as $t): ?>
                                    <th class="text-center">
                                        <a href="rekap_nilai_tugas.php?id=<?= (int)$t['id'] ?>" class="text-decoration-none text-dark th-tugas" title="<?= $e($t['judul']) ?>">
                                            <?= $e($t['judul']) ?>
                                        </a>
                                        <?php if (!empty($t['deadline'])): ?>
                                            <small class="text-muted fw-normal"><?= $e(date('d M', strtotime($t['deadline']))) ?></small>
                                        <?php endif; ?>
                                    </th>
                                    <?php endforeach; ?>
                                    <th class="text-center">Rata-rata</th>
                                    <th class="text-center">Dikumpulkan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($siswa as $s): ?>
                                <tr>
                                    <td class="col-nama">
                                        <a href="rapor_siswa.php?id=<?= (int)$s['id'] ?>" class="text-decoration-none fw-semibold text-dark">
                                            <?= $e($s['nama_asli'] ?: $s['username']) ?>
                                        </a>
                                        <?php if (!empty($s['nama_asli'])): ?>
                                            <div class="small text-muted"><?= $e($s['username']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach ($tugas as $t):
                                        $r = $sub[(int)$s['id']][(int)$t['id']] ?? null;
                                    ?>
                                    <td class="text-center <?= $r === null ? 'sel-belum' : '' ?>">
                                        <?php if ($r === null): ?>
                                            <span class="text-danger" title="Belum mengumpul">—</span>
                                        <?php elseif ($r['nilai'] === null): ?>
                                            <span class="badge bg-secondary" title="Sudah mengumpul, belum dinilai">menunggu</span>
                                        <?php else: $nv = (float)$r['nilai']; ?>
                                            <span class="fw-bold <?= $nv < KKM ? 'text-danger' : 'text-success' ?>"><?= $e(fmt_nilai($nv)) ?></span>
                                        <?php endif; ?>
                                        <?php if (status_telat($r, $t)): ?>
                                            <i class="bi bi-clock-history text-danger ms-1" title="Dikumpulkan terlambat"></i>
                                        <?php endif; ?>
                                    </td>
                                    <?php endforeach; ?>
                                    <td class="text-center col-rata <?= ($s['rata'] !== null && $s['rata'] < KKM) ? 'text-danger' : '' ?>">
                                        <?= $s['rata'] !== null ? $e(fmt_nilai((float)$s['rata'])) : '—' ?>
                                    </td>
                                    <td class="text-center small">
                                        <?= (int)$s['kumpul'] ?>/<?= $n_tugas ?>
                                        <?php if ($s['belum'] > 0): ?>
                                            <span class="badge bg-danger ms-1"><?= (int)$s['belum'] ?> belum</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td class="col-nama fw-semibold" style="background:#f8f9fa;">Rata-rata tugas</td>
                                    <?php foreach ($tugas as $t):
                                        $kc = $kolom[(int)$t['id']];
                                        $kr = $kc['dinilai'] > 0 ? $kc['sum'] / $kc['dinilai'] : null;
                                    ?>
                                    <td class="text-center">
                                        <div class="fw-semibold <?= ($kr !== null && $kr < KKM) ? 'text-danger' : '' ?>"><?= $kr !== null ? $e(fmt_nilai($kr)) : '—' ?></div>
                                        <div class="text-muted"><?= (int)$kc['kumpul'] ?>/<?= $total_siswa ?> kumpul</div>
                                    </td>
                                    <?php endforeach; ?>
                                    <td colspan="2"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <p class="text-muted small mt-3 mb-0">
                <i class="bi bi-info-circle"></i>
                <span class="text-success fw-semibold">Hijau</span> = nilai ≥ KKM (<?= KKM ?>),
                <span class="text-danger fw-semibold">merah</span> = di bawah KKM,
                <span class="badge bg-secondary">menunggu</span> = sudah mengumpul tapi belum dinilai,
                <span class="text-danger">—</span> = belum mengumpul,
                <i class="bi bi-clock-history text-danger"></i> = terlambat.
                Rata-rata siswa:
                <?= $belum_nol
                    ? 'tugas yang belum dikumpulkan dihitung 0; tugas yang sudah dikumpulkan tapi belum dinilai tidak dihitung.'
                    : 'hanya dari tugas yang sudah dinilai (belum mengumpul tidak dihitung).' ?>
                Hanya siswa berstatus aktif yang ditampilkan.
            </p>

            <?php endif; ?>
            <?php endif; ?>

        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
