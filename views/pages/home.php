<?php
/**
 * Halaman Beranda (Home)
 * - Jika tamu ($me === null): menampilkan landing page ajakan masuk/daftar.
 * - Jika sudah login: menampilkan sapaan, 3 kampanye donasi paling mendesak
 *   (rasio dana terkumpul terendah), dan 3 hewan siap adopsi.
 */
?>
<?php if (!$me): ?>
  <!-- Tampilan Landing Page untuk Tamu -->
  <section class="text-center py-16 max-w-2xl mx-auto">
    <h1 class="text-3xl md:text-5xl font-bold mb-4">Bantu mereka menemukan kehidupan yang lebih baik</h1>
    <p class="text-slate-600 text-lg mb-8">
      Donasi dan adopsi hewan terlantar lewat shelter yang sudah diverifikasi. Masuk atau daftar untuk mulai.
    </p>
    <div class="flex gap-3 justify-center">
      <a href="?p=login" class="btn btn-p">Masuk</a>
      <a href="?p=register" class="btn btn-o">Daftar</a>
    </div>
  </section>
<?php else: ?>
  <!-- Tampilan Beranda untuk Pengguna Login -->
  <h1 class="text-2xl font-bold">Halo, <?= e(explode(' ', $me['nama_lengkap'])[0]) ?></h1>
  <p class="text-slate-500">Mereka yang paling membutuhkan bantuan saat ini.</p>

  <!-- 3 Kampanye Donasi Paling Mendesak -->
  <h2 class="t">Donasi yang mendesak</h2>
  <div class="gridc">
    <?php
      $kampanyeMendesak = q("SELECT * FROM (" . KAMP . " WHERE k.status_tayang='active') x ORDER BY terkumpul/target_dana ASC LIMIT 3")->fetchAll();
      foreach ($kampanyeMendesak as $k) {
        kartuKampanye($k);
      }
      if (!$kampanyeMendesak) {
        echo '<p class="text-slate-500">Belum ada kampanye.</p>';
      }
    ?>
  </div>

  <!-- 3 Hewan Siap Adopsi -->
  <h2 class="t">Hewan yang butuh rumah</h2>
  <div class="gridc">
    <?php
      $hewanTersedia = q(HWN . " WHERE h.status_tayang='active' AND h.status_adopsi='tersedia' ORDER BY h.hewan_id ASC LIMIT 3")->fetchAll();
      foreach ($hewanTersedia as $h) {
        kartuHewan($h);
      }
      if (!$hewanTersedia) {
        echo '<p class="text-slate-500">Belum ada hewan.</p>';
      }
    ?>
  </div>
<?php endif; ?>
