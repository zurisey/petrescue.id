<?php
/**
 * Halaman Katalog
 * Menyediakan pencarian kata kunci (LIKE) untuk menyaring daftar
 * kampanye donasi (active/closed) dan daftar hewan adopsi (active).
 */
$kw = trim($_GET['q'] ?? '');
$kk = "%$kw%";
?>
<h1 class="text-2xl font-bold mb-3">Katalog</h1>

<!-- Form Pencarian Katalog -->
<form method="get" class="flex gap-2 mb-2">
  <input type="hidden" name="p" value="katalog">
  <input class="inp" name="q" value="<?= e($kw) ?>" placeholder="Cari nama hewan, ras, judul kampanye, atau shelter">
  <button class="btn btn-p">Cari</button>
</form>

<!-- Daftar Kampanye Donasi -->
<?php $daftarKampanye = q(KAMP . " WHERE k.status_tayang IN('active','closed') AND (k.judul LIKE ? OR s.nama_shelter LIKE ?) ORDER BY k.status_tayang,k.kampanye_id DESC", [$kk, $kk])->fetchAll(); ?>
<h2 class="t">Kampanye donasi</h2>
<div class="gridc">
  <?php
    foreach ($daftarKampanye as $k) {
      kartuKampanye($k);
    }
    if (!$daftarKampanye) {
      echo '<p class="text-slate-500">Tidak ada kampanye yang cocok.</p>';
    }
  ?>
</div>

<!-- Daftar Hewan Adopsi -->
<?php $daftarHewan = q(HWN . " WHERE h.status_tayang='active' AND (h.nama_hewan LIKE ? OR h.spesies_ras LIKE ? OR s.nama_shelter LIKE ?) ORDER BY h.status_adopsi='diadopsi',h.hewan_id DESC", [$kk, $kk, $kk])->fetchAll(); ?>
<h2 class="t">Hewan untuk diadopsi</h2>
<div class="gridc">
  <?php
    foreach ($daftarHewan as $h) {
      kartuHewan($h);
    }
    if (!$daftarHewan) {
      echo '<p class="text-slate-500">Tidak ada hewan yang cocok.</p>';
    }
  ?>
</div>
