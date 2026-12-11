<?php
/**
 * Halaman Riwayat Pengguna
 * Menampilkan 2 tab:
 * - donasi: riwayat transaksi donasi beserta tautan lanjut bayar jika masih pending
 * - adopsi: riwayat pengajuan adopsi dan keputusan shelter
 */
$tab = $_GET['tab'] ?? 'donasi';
?>
<h1 class="text-2xl font-bold mb-3">Riwayat</h1>

<!-- Navigasi Tab Donasi / Adopsi -->
<div class="flex gap-2 mb-4">
  <a class="btn sm <?= $tab === 'donasi' ? 'btn-p' : 'btn-o' ?>" href="?p=riwayat&tab=donasi">Donasi</a>
  <a class="btn sm <?= $tab === 'adopsi' ? 'btn-p' : 'btn-o' ?>" href="?p=riwayat&tab=adopsi">Adopsi</a>
</div>

<?php if ($tab === 'donasi'): ?>
  <?php
    $riwayatDonasi = q("SELECT t.*,k.judul FROM transaksi_donasi t JOIN kampanye_donasi k USING(kampanye_id) WHERE user_id=? ORDER BY donasi_id DESC", [$me['user_id']])->fetchAll();
    if (!$riwayatDonasi):
  ?>
    <p class="text-slate-500">Belum ada donasi. <a class="text-primary font-semibold" href="?p=katalog">Pilih kampanye</a>.</p>
  <?php else: ?>
    <?php foreach ($riwayatDonasi as $t): ?>
      <div class="item">
        <div class="flex justify-between gap-2">
          <b><?= e($t['judul']) ?></b>
          <?= badge($t['status_bayar']) ?>
        </div>
        <p class="text-sm text-slate-500">
          <?= rp($t['nominal']) ?> &middot; <?= e($t['metode']) ?> &middot; <?= e($t['tgl_donasi']) ?>
        </p>
        <?php if ($t['status_bayar'] === 'pending'): ?>
          <a class="text-primary font-semibold text-sm" href="?p=bayar&id=<?= $t['donasi_id'] ?>">Selesaikan pembayaran</a>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

<?php else: ?>
  <?php
    $riwayatAdopsi = q("SELECT p.*,h.nama_hewan,s.nama_shelter FROM pengajuan_adopsi p JOIN hewan h USING(hewan_id) JOIN shelters s USING(shelter_id) WHERE p.user_id=? ORDER BY adopsi_id DESC", [$me['user_id']])->fetchAll();
    if (!$riwayatAdopsi):
  ?>
    <p class="text-slate-500">Belum ada pengajuan adopsi. <a class="text-primary font-semibold" href="?p=katalog">Lihat hewan</a>.</p>
  <?php else: ?>
    <?php foreach ($riwayatAdopsi as $p): ?>
      <div class="item">
        <div class="flex justify-between gap-2">
          <b><?= e($p['nama_hewan']) ?></b>
          <?= badge($p['status_pengajuan']) ?>
        </div>
        <p class="text-sm text-slate-500">
          Shelter <?= e($p['nama_shelter']) ?> &middot; diajukan <?= e($p['tgl_pengajuan']) ?>
        </p>
        <?php if ($p['status_pengajuan'] === 'disetujui'): ?>
          <p class="font-semibold text-primary-hover mt-1">
            Hewan telah kamu adopsi. Jaga baik-baik ya, dia sekarang bagian dari keluargamu.
          </p>
        <?php elseif ($p['status_pengajuan'] === 'menunggu_shelter'): ?>
          <p class="text-sm text-slate-500 mt-1">Menunggu keputusan shelter.</p>
        <?php elseif ($p['status_pengajuan'] === 'ditolak'): ?>
          <p class="text-sm text-slate-500 mt-1">Pengajuan belum dapat diterima. Anda bisa mencari hewan lain di katalog.</p>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>
