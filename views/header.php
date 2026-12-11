<?php
/**
 * Layout Header - PetRescue.id
 * Memuat metadata HTML, stylesheet terpisah, Tailwind CSS CDN,
 * konfigurasi tema, header navigasi atas, dan notifikasi flash message.
 */
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>PetRescue.id - Sistem Donasi &amp; Adopsi</title>

  <!-- Stylesheet komponen kustom (dimuat sebelum Tailwind agar utility class tetap prioritas) -->
  <link rel="stylesheet" href="assets/css/style.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">

  <!-- Tailwind CSS CDN & konfigurasi tema kustom -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="assets/js/tailwind.config.js"></script>

  <!-- Lucide Icons CDN untuk ikon SVG ringan -->
  <script src="https://unpkg.com/lucide@0.454.0"></script>
</head>
<body class="bg-background text-slate-800 antialiased flex flex-col min-h-screen">

  <!-- Bilah navigasi atas (Sticky Header) -->
  <header class="bg-white/90 backdrop-blur border-b border-slate-200 sticky top-0 z-40">
    <div class="max-w-5xl mx-auto px-4 h-14 flex items-center justify-between">
      <a href="?p=home" class="text-xl font-bold text-primary flex items-center gap-2">
        <i data-lucide="paw-print"></i>PetRescue<span class="text-accent">.id</span>
      </a>
    </div>
  </header>

  <!-- Kotak notifikasi flash (sukses / error dari aksi POST sebelumnya) -->
  <?php if ($f): ?>
    <div class="max-w-5xl mx-auto px-4 mt-4 w-full">
      <div class="p-3 rounded-pet font-semibold <?= $f[1] === 'err' ? 'bg-red-50 text-red-700' : 'bg-primary-light text-primary-hover' ?>" role="status">
        <?= e($f[0]) ?>
      </div>
    </div>
  <?php endif; ?>

  <!-- Kontainer utama konten halaman -->
  <main class="flex-1 w-full max-w-5xl mx-auto px-4 pt-5 <?= $me ? 'pb-28' : 'pb-10' ?>">
