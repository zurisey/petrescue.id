<?php
/**
 * Layout Footer - PetRescue.id
 * Menutup elemen <main>, menampilkan navigasi bawah (untuk user login)
 * atau footer hak cipta (untuk tamu), serta memuat skrip JavaScript utama.
 */
?>
  </main>

  <?php if ($me): ?>
    <?php
      // Daftar 4 menu utama pada navigasi bawah
      $nav = [
        'home'    => ['home', 'Beranda'],
        'katalog' => ['layout-grid', 'Katalog'],
        'riwayat' => ['history', 'Riwayat'],
        'profil'  => ['user', 'Profil'],
      ];
      // Pemetaan sub-halaman ke menu induknya agar status aktif tetap akurat
      $grp = [
        'bayar'          => 'katalog',
        'donasi'         => 'katalog',
        'sukses'         => 'katalog',
        'adopsi'         => 'katalog',
        'shelter'        => 'profil',
        'admin'          => 'profil',
        'profil_edit'    => 'profil',
        'profil_shelter' => 'profil',
      ];
      $cur = $grp[$page] ?? $page;
    ?>
    <!-- Navigasi bawah khusus pengguna yang sudah login -->
    <nav class="fixed bottom-0 inset-x-0 z-50 bg-white border-t border-slate-200" style="padding-bottom:env(safe-area-inset-bottom)">
      <div class="max-w-xl mx-auto grid grid-cols-4">
        <?php foreach ($nav as $k => $n): ?>
          <a href="?p=<?= $k ?>"
             class="flex flex-col items-center gap-0.5 py-2 text-xs font-semibold <?= $cur === $k ? 'text-primary' : 'text-slate-500' ?>"
             <?= $cur === $k ? 'aria-current="page"' : '' ?>>
            <i data-lucide="<?= $n[0] ?>" class="w-6 h-6"></i><?= $n[1] ?>
          </a>
        <?php endforeach; ?>
      </div>
    </nav>
  <?php else: ?>
    <!-- Footer sederhana untuk halaman tamu (belum login) -->
    <footer class="text-center text-slate-500 text-sm py-6">
      &copy; <?= date('Y') ?> PetRescue.id. Dibuat untuk Proyek Akhir Sistem Basis Data.
    </footer>
  <?php endif; ?>

  <!-- Skrip interaksi sisi klien (ikon Lucide, pintasan nominal, konfirmasi hapus) -->
  <script src="assets/js/app.js"></script>
</body>
</html>
