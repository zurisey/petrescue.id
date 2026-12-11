<?php
/**
 * Halaman Panel Admin
 * Khusus akun dengan role 'admin':
 * - 4 kartu metrik interaktif yang membuka detail:
 *   1. Pengguna (daftar seluruh akun & hapus akun user)
 *   2. Shelter aktif (daftar mitra terverifikasi)
 *   3. Aktivitas dana terkumpul (chart per tanggal & shelter + hover detail donatur)
 *   4. Hewan teradopsi (hewan, pengadopsi, & shelter asal)
 * - Verifikasi pengajuan shelter baru, moderasi konten, dan takedown konten tayang
 */

// Mengambil data untuk 4 panel detail admin
$daftarPengguna = q("SELECT user_id,nama_lengkap,email,no_hp,role,created_at FROM users ORDER BY user_id DESC")->fetchAll();

$daftarShelterAktif = q(
  "SELECT s.*,u.nama_lengkap,u.email,u.no_hp,
          (SELECT COUNT(*) FROM hewan h WHERE h.shelter_id=s.shelter_id) total_hewan,
          (SELECT COUNT(*) FROM kampanye_donasi k WHERE k.shelter_id=s.shelter_id) total_kampanye
   FROM shelters s
   JOIN users u USING(user_id)
   WHERE s.status_verifikasi='approved'
   ORDER BY s.shelter_id DESC"
)->fetchAll();

$aktivitasDonasi = q(
  "SELECT t.donasi_id,t.nominal,t.metode,t.tgl_donasi,DATE(t.tgl_donasi) tanggal,
          u.nama_lengkap donatur,u.email donatur_email,
          k.judul kampanye,s.nama_shelter shelter_penerima
   FROM transaksi_donasi t
   JOIN users u USING(user_id)
   JOIN kampanye_donasi k USING(kampanye_id)
   JOIN shelters s USING(shelter_id)
   WHERE t.status_bayar='success'
   ORDER BY t.tgl_donasi ASC"
)->fetchAll();

$hewanTeradopsi = q(
  "SELECT h.hewan_id,h.nama_hewan,h.spesies_ras,
          s.nama_shelter,
          a.nama_lengkap pengadopsi,a.email email_pengadopsi,a.no_hp hp_pengadopsi,
          (SELECT tgl_pengajuan FROM pengajuan_adopsi p
           WHERE p.hewan_id=h.hewan_id AND p.status_pengajuan='disetujui'
           ORDER BY adopsi_id DESC LIMIT 1) tgl_disetujui
   FROM hewan h
   JOIN shelters s USING(shelter_id)
   LEFT JOIN users a ON a.user_id=h.adopter_id
   WHERE h.status_adopsi='diadopsi'
   ORDER BY h.hewan_id DESC"
)->fetchAll();

$totalDana = array_sum(array_column($aktivitasDonasi, 'nominal'));

$statistik = [
  ['pengguna', 'Pengguna',        count($daftarPengguna),        'users'],
  ['shelter',  'Shelter aktif',   count($daftarShelterAktif),    'store'],
  ['dana',     'Dana terkumpul',  rp($totalDana),                'bar-chart-3'],
  ['adopsi',   'Hewan teradopsi', count($hewanTeradopsi),        'heart-handshake'],
];
$tabAktif = $_GET['tab'] ?? 'pengguna';
if (!in_array($tabAktif, ['pengguna', 'shelter', 'dana', 'adopsi'])) {
  $tabAktif = 'pengguna';
}
?>
<h1 class="text-2xl font-bold mb-3">Panel admin</h1>

<!-- 4 Kartu Metrik Interaktif (Klik untuk membuka detail di bawahnya) -->
<div class="grid grid-cols-2 md:grid-cols-4 gap-3">
  <?php foreach ($statistik as $s): $aktif = $tabAktif === $s[0]; ?>
    <button type="button"
            data-admin-tab="<?= $s[0] ?>"
            class="box text-left transition hover:border-primary cursor-pointer <?= $aktif ? 'ring-2 ring-primary border-primary' : '' ?>">
      <div class="flex items-center justify-between gap-2 mb-1">
        <b class="text-lg sm:text-xl block truncate"><?= $s[2] ?></b>
        <i data-lucide="<?= $s[3] ?>" class="w-5 h-5 text-primary shrink-0"></i>
      </div>
      <span class="text-sm text-slate-500 block"><?= $s[1] ?></span>
      <span class="text-xs text-primary font-semibold mt-1 block">Lihat detail</span>
    </button>
  <?php endforeach; ?>
</div>

<!-- Wadah Detail dari 4 Kartu Statistik -->
<section class="mt-5 box">

  <!-- 1. PANEL PENGGUNA -->
  <div data-admin-panel="pengguna" class="<?= $tabAktif === 'pengguna' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar seluruh pengguna</h2>
        <p class="text-sm text-slate-500">Kelola akun pengguna terdaftar atau hapus akun yang bermasalah.</p>
      </div>
      <span class="bdg"><?= count($daftarPengguna) ?> akun</span>
    </div>

    <?php if (!$daftarPengguna): ?>
      <p class="text-slate-500">Belum ada pengguna.</p>
    <?php else: ?>
      <!-- Tampilan Kartu untuk Handphone -->
      <div class="space-y-3 md:hidden">
        <?php foreach ($daftarPengguna as $u): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <b class="block truncate"><?= e($u['nama_lengkap']) ?></b>
                <p class="text-sm text-slate-500 truncate"><?= e($u['email']) ?></p>
                <p class="text-xs text-slate-400 mt-0.5">
                  <?= $u['no_hp'] ? e($u['no_hp']) . ' &middot; ' : '' ?>Daftar <?= e($u['created_at']) ?>
                </p>
              </div>
              <span class="bdg shrink-0"><?= e(lbl($u['role'])) ?></span>
            </div>
            <?php if ((int)$u['user_id'] !== (int)$me['user_id']): ?>
              <div class="mt-2 pt-2 border-t border-slate-100 flex justify-end">
                <?= F('hapus_user', 'data-confirm="Hapus akun ' . e($u['nama_lengkap']) . '? Semua data terkait juga akan terhapus."') ?>
                  <input type="hidden" name="id" value="<?= $u['user_id'] ?>">
                  <button class="btn btn-d sm">Hapus akun</button>
                </form>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Tampilan Tabel untuk Desktop -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Nama</th>
            <th class="p-2">Email</th>
            <th class="p-2">No HP</th>
            <th class="p-2">Peran</th>
            <th class="p-2">Terdaftar</th>
            <th class="p-2 text-right">Aksi</th>
          </tr>
          <?php foreach ($daftarPengguna as $u): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2 font-semibold"><?= e($u['nama_lengkap']) ?></td>
              <td class="p-2 text-slate-600"><?= e($u['email']) ?></td>
              <td class="p-2 text-slate-600"><?= e($u['no_hp'] ?: '-') ?></td>
              <td class="p-2"><span class="bdg"><?= e(lbl($u['role'])) ?></span></td>
              <td class="p-2 text-slate-500"><?= e($u['created_at']) ?></td>
              <td class="p-2 text-right">
                <?php if ((int)$u['user_id'] === (int)$me['user_id']): ?>
                  <span class="text-xs text-slate-400">Akun aktif</span>
                <?php else: ?>
                  <?= F('hapus_user', 'data-confirm="Hapus akun ' . e($u['nama_lengkap']) . '? Semua data terkait juga akan terhapus."') ?>
                    <input type="hidden" name="id" value="<?= $u['user_id'] ?>">
                    <button class="btn btn-d sm">Hapus</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- 2. PANEL SHELTER AKTIF -->
  <div data-admin-panel="shelter" class="<?= $tabAktif === 'shelter' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar shelter aktif</h2>
        <p class="text-sm text-slate-500">Mitra penampungan yang telah diverifikasi dan aktif mengelola adopsi/donasi.</p>
      </div>
      <span class="bdg"><?= count($daftarShelterAktif) ?> shelter</span>
    </div>

    <?php if (!$daftarShelterAktif): ?>
      <p class="text-slate-500">Belum ada shelter aktif.</p>
    <?php else: ?>
      <div class="grid gap-3 md:grid-cols-2">
        <?php foreach ($daftarShelterAktif as $s): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div>
                <b class="text-base"><?= e($s['nama_shelter']) ?></b>
                <p class="text-sm text-slate-500">Pengelola: <?= e($s['nama_lengkap']) ?> (<?= e($s['email']) ?>)</p>
              </div>
              <?= badge($s['status_verifikasi']) ?>
            </div>
            <p class="text-sm text-slate-600 mt-1"><?= e($s['alamat']) ?></p>
            <div class="flex flex-wrap items-center justify-between gap-2 mt-2 pt-2 border-t border-slate-100 text-xs">
              <span class="text-slate-500">
                <?= (int)$s['total_hewan'] ?> hewan &middot; <?= (int)$s['total_kampanye'] ?> kampanye
              </span>
              <a class="text-primary font-semibold" target="_blank" href="<?= e($s['dokumen_bukti']) ?>">
                Lihat dokumen legalitas
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- 3. PANEL AKTIVITAS DANA TERKUMPUL (CHART + RINCIAN PER TANGGAL) -->
  <div data-admin-panel="dana" class="<?= $tabAktif === 'dana' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Aktivitas dana terkumpul per tanggal</h2>
        <p class="text-sm text-slate-500">
          Arahkan kursor (hover) pada grafik untuk melihat shelter penerima dan akun donatur.
        </p>
      </div>
      <span class="bdg"><?= rp($totalDana) ?></span>
    </div>

    <?php if (!$aktivitasDonasi): ?>
      <p class="text-slate-500">Belum ada transaksi donasi yang berhasil.</p>
    <?php else: ?>
      <!-- Grafik Batang Interaktif per Tanggal & Shelter -->
      <div class="relative w-full h-64 sm:h-72 mb-5">
        <canvas id="donationChart"></canvas>
      </div>
      <script type="application/json" id="donationChartData"><?= json_encode($aktivitasDonasi, JSON_UNESCAPED_UNICODE) ?></script>

      <!-- Rincian Transaksi (Responsif untuk HP & Desktop) -->
      <h3 class="font-bold text-sm text-slate-600 mb-2">Rincian transaksi berhasil</h3>
      <div class="space-y-2 md:hidden">
        <?php foreach (array_reverse($aktivitasDonasi) as $d): ?>
          <div class="item mb-0">
            <div class="flex justify-between gap-2">
              <b><?= rp($d['nominal']) ?></b>
              <span class="bdg"><?= e($d['metode']) ?></span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
              Donatur: <b><?= e($d['donatur']) ?></b> (<?= e($d['donatur_email']) ?>)
            </p>
            <p class="text-sm text-slate-500">
              Penerima: <b><?= e($d['shelter_penerima']) ?></b> &middot; <?= e($d['kampanye']) ?>
            </p>
            <p class="text-xs text-slate-400 mt-1"><?= e($d['tgl_donasi']) ?></p>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Tanggal</th>
            <th class="p-2">Akun Donatur</th>
            <th class="p-2">Shelter Penerima</th>
            <th class="p-2">Kampanye</th>
            <th class="p-2">Metode</th>
            <th class="p-2 text-right">Nominal</th>
          </tr>
          <?php foreach (array_reverse($aktivitasDonasi) as $d): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2 text-slate-500"><?= e($d['tgl_donasi']) ?></td>
              <td class="p-2">
                <b><?= e($d['donatur']) ?></b><br>
                <span class="text-xs text-slate-400"><?= e($d['donatur_email']) ?></span>
              </td>
              <td class="p-2 font-semibold"><?= e($d['shelter_penerima']) ?></td>
              <td class="p-2 text-slate-600"><?= e($d['kampanye']) ?></td>
              <td class="p-2"><span class="bdg"><?= e($d['metode']) ?></span></td>
              <td class="p-2 text-right font-bold text-primary"><?= rp($d['nominal']) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- 4. PANEL HEWAN TERADOPSI -->
  <div data-admin-panel="adopsi" class="<?= $tabAktif === 'adopsi' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar hewan yang sudah teradopsi</h2>
        <p class="text-sm text-slate-500">Menampilkan hewan, pengguna pengadopsi, dan shelter pembuka adopsi.</p>
      </div>
      <span class="bdg"><?= count($hewanTeradopsi) ?> hewan</span>
    </div>

    <?php if (!$hewanTeradopsi): ?>
      <p class="text-slate-500">Belum ada hewan yang teradopsi.</p>
    <?php else: ?>
      <!-- Tampilan Kartu untuk Handphone -->
      <div class="space-y-3 md:hidden">
        <?php foreach ($hewanTeradopsi as $h): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div>
                <b><?= e($h['nama_hewan']) ?></b>
                <p class="text-xs text-slate-500"><?= e($h['spesies_ras']) ?></p>
              </div>
              <span class="bdg bg-primary text-white">Diadopsi</span>
            </div>
            <p class="text-sm text-slate-600 mt-2">
              Pengadopsi: <b><?= e($h['pengadopsi'] ?: 'Tidak diketahui') ?></b>
              <?= $h['email_pengadopsi'] ? ' (' . e($h['email_pengadopsi']) . ')' : '' ?>
            </p>
            <p class="text-sm text-slate-500">
              Shelter asal: <b><?= e($h['nama_shelter']) ?></b>
            </p>
            <?php if ($h['tgl_disetujui']): ?>
              <p class="text-xs text-slate-400 mt-1">Disetujui: <?= e($h['tgl_disetujui']) ?></p>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Tampilan Tabel untuk Desktop -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Hewan</th>
            <th class="p-2">Pengguna Pengadopsi</th>
            <th class="p-2">Shelter Pembuka Adopsi</th>
            <th class="p-2">Tanggal Disetujui</th>
          </tr>
          <?php foreach ($hewanTeradopsi as $h): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2">
                <b><?= e($h['nama_hewan']) ?></b><br>
                <span class="text-xs text-slate-500"><?= e($h['spesies_ras']) ?></span>
              </td>
              <td class="p-2">
                <b><?= e($h['pengadopsi'] ?: 'Tidak diketahui') ?></b><br>
                <span class="text-xs text-slate-400">
                  <?= e($h['email_pengadopsi'] ?: '-') ?><?= $h['hp_pengadopsi'] ? ' &middot; ' . e($h['hp_pengadopsi']) : '' ?>
                </span>
              </td>
              <td class="p-2 font-semibold"><?= e($h['nama_shelter']) ?></td>
              <td class="p-2 text-slate-500"><?= e($h['tgl_disetujui'] ?: '-') ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

</section>

<div class="two mt-2">
  <!-- Kolom Kiri: Verifikasi Pengajuan Shelter -->
  <div>
    <h2 class="t">Pengajuan shelter</h2>
    <?php
      $pengajuanShelter = q("SELECT s.*,u.nama_lengkap FROM shelters s JOIN users u USING(user_id) WHERE status_verifikasi='pending'")->fetchAll();
      if (!$pengajuanShelter):
    ?>
      <p class="text-slate-500">Tidak ada pengajuan.</p>
    <?php else: ?>
      <?php foreach ($pengajuanShelter as $s): ?>
        <div class="item">
          <b><?= e($s['nama_shelter']) ?></b> oleh <?= e($s['nama_lengkap']) ?>
          <p class="text-sm text-slate-500"><?= e($s['alamat']) ?></p>
          <a class="text-sm text-primary font-semibold" target="_blank" href="<?= e($s['dokumen_bukti']) ?>">
            Lihat dokumen legalitas
          </a>
          <?= F('shelter_putusan') ?>
            <input type="hidden" name="id" value="<?= $s['shelter_id'] ?>">
            <input class="inp my-2" name="alasan" placeholder="Alasan jika ditolak">
            <div class="flex flex-wrap gap-2">
              <button name="hasil" value="setuju" class="btn btn-p sm">Setujui</button>
              <button name="hasil" value="tolak" class="btn btn-d sm">Tolak</button>
            </div>
          </form>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Kolom Kanan: Moderasi Konten Hewan & Kampanye -->
  <div>
    <h2 class="t">Moderasi konten</h2>
    <?php
      $jumlahAntrean = 0;
      $antreanModerasi = [
        'hewan'    => "SELECT hewan_id id,nama_hewan judul,deskripsi_kondisi d,nama_shelter FROM hewan JOIN shelters USING(shelter_id) WHERE status_tayang='pending_admin'",
        'kampanye' => "SELECT kampanye_id id,judul,deskripsi d,nama_shelter FROM kampanye_donasi JOIN shelters USING(shelter_id) WHERE status_tayang='pending_admin'",
      ];
      foreach ($antreanModerasi as $j => $sql):
        foreach (q($sql) as $c):
          $jumlahAntrean++;
    ?>
      <div class="item">
        <span class="bdg"><?= lbl($j) ?></span>
        <b><?= e($c['judul']) ?></b>
        <span class="text-sm text-slate-500"><?= e($c['nama_shelter']) ?></span>
        <p class="text-sm"><?= e($c['d']) ?></p>
        <?= F('konten_putusan') ?>
          <input type="hidden" name="id" value="<?= $c['id'] ?>">
          <input type="hidden" name="jenis" value="<?= $j ?>">
          <div class="flex flex-wrap gap-2 mt-2">
            <button name="hasil" value="setuju" class="btn btn-p sm">Tayangkan</button>
            <button name="hasil" value="tolak" class="btn btn-d sm">Tolak</button>
          </div>
        </form>
      </div>
    <?php
        endforeach;
      endforeach;
      if (!$jumlahAntrean) {
        echo '<p class="text-slate-500">Antrean kosong.</p>';
      }
    ?>
  </div>
</div>

<!-- Tabel Takedown Konten Tayang -->
<h2 class="t">Konten tayang (takedown)</h2>
<div class="overflow-x-auto box p-2">
  <table class="w-full text-left text-sm">
    <tr class="text-slate-500">
      <th class="p-2">Jenis</th>
      <th class="p-2">Judul</th>
      <th class="p-2">Shelter</th>
      <th class="p-2"></th>
    </tr>
    <?php
      $kontenTayang = [
        'hewan'    => "SELECT hewan_id id,nama_hewan judul,nama_shelter FROM hewan JOIN shelters USING(shelter_id) WHERE status_tayang='active'",
        'kampanye' => "SELECT kampanye_id id,judul,nama_shelter FROM kampanye_donasi JOIN shelters USING(shelter_id) WHERE status_tayang IN('active','closed')",
      ];
      foreach ($kontenTayang as $j => $sql):
        foreach (q($sql) as $c):
    ?>
      <tr class="border-t">
        <td class="p-2"><?= lbl($j) ?></td>
        <td class="p-2"><?= e($c['judul']) ?></td>
        <td class="p-2"><?= e($c['nama_shelter']) ?></td>
        <td class="p-2 text-right">
          <?= F('takedown', 'data-confirm="Hapus konten ini?"') ?>
            <input type="hidden" name="id" value="<?= $c['id'] ?>">
            <input type="hidden" name="jenis" value="<?= $j ?>">
            <button class="btn btn-d sm">Hapus</button>
          </form>
        </td>
      </tr>
    <?php
        endforeach;
      endforeach;
    ?>
  </table>
</div>

<!-- Chart.js CDN untuk grafik aktivitas donasi admin -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
