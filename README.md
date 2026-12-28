# PO-workflow

Aplikasi internal W3S Catering: purchase order → SPK → pengiriman → penjualan aktual,
ditambah inventory, kas/pengeluaran, dan laporan keuangan. Laravel 12 / PHP 8.2 / MySQL,
satu antarmuka **3S ONE** (Business Control System): bilah aplikasi di atas (Owner, Admin,
Accounting, Inventory, Menu, Sales, Marketing, Production, Delivery) dan menu aplikasi di sidebar,
didefinisikan sekali di `App\Support\Navigation` dan dirender oleh layout Blade (`layouts.shell`)
maupun dua panel Filament: `/inventory` (inventory, pembelian, produksi, pengaturan) dan `/menu`
(resep, menu utama & sub menu, HPP & OHC). Cangkang panel dibagi lewat `ConfiguresShellPanel`. Satu login (`/login`), satu
sesi, satu tampilan (`resources/css/shell.css` dipakai keduanya); path lama `/admin` diarahkan ke
`/inventory`.

Tampilan aplikasi Blade meniru tabel panel Filament: filter dalam popover ikon dengan chip
"Filter aktif" (`<x-table-toolbar>`), aksi baris berupa ikon (`<x-row-action>`), dan animasi geser
antar menu. Acuan, angka, dan penyimpangan yang disengaja ada di [`docs/DESIGN.md`](docs/DESIGN.md).

## Modul Inventory Terpadu

Menyatukan Master Menu Revamp (resep & HPP, dulu SQLite lokal) ke dalam po-workflow dan
menggantikan HPP residual opname dengan pemakaian bahan riil dari resep × produksi.

| Phase | Isi | Di panel |
|---|---|---|
| 1 | Item inventaris bertingkat (bucket → bahan), Master Supplier (kontak, rekening, termin bayar, bahan yang dipasok, riwayat pembelian; pembelian/form kebutuhan/hutang menyimpan `supplier_id` + salinan `supplier_name`, termin mengisi jatuh tempo kredit yang kosong), pembelian, opname, saldo awal, laporan mutasi, import/export Excel | Inventory |
| 2 | Resep & sub-resep, Analisa HPP, aturan konversi satuan per bahan + pendeteksi pasangan yang belum diatur, Bahan Belum Cocok (pencocokan nama), Pencocokan Menu (master produk Admin App ↔ resep, berbasis porsi terjual 90 hari; satu resep boleh dipakai beberapa varian harga, tautan di `products.recipe_id`; export/import Excel sebagai lembar kerja staf: terima_usulan / resep_id / tanpa_resep per baris, baris kosong tidak diubah), import/export resep | Inventory |
| 3 | SPK Produksi dari slot SPK/PO, Form Kebutuhan bertahap per meja (Dibuat oleh produksi → Diajukan → Disetujui/Ditolak oleh gudang, dengan notifikasi lonceng → Penerimaan barang: diterima/ditolak/harga beli → Diperiksa: kartu stok + Pembelian Bahan Baku + kas/hutang otomatis → Tutup SPK), kartu stok per bahan, lembar kerja, plating, PDF, Perbandingan HPP resep vs opname | Produksi |
| 4 | Izin modul (spatie permission) per peran, Pengaturan modul, cangkang & menu 3S terpadu (satu sumber untuk Blade dan Filament), validasi & pembersihan pasca migrasi, runbook cutover & UAT | Sistem |
| B | Notifikasi perubahan harga bahan & harga jual menu (lonceng di semua aplikasi), notifikasi profit menu keseluruhan keluar dari batas atas/bawah (Pengaturan Inventory; `profit:check` harian), laporan Menu Tidak Diproduksi (rentang bawaan di Pengaturan, export Excel), Katalog Foto Menu berbasis SKU di aplikasi **Marketing** (peran `marketing`; centang menu yang tampil di website, SKU diketik manual karena menjadi nama menu di website; foto dikompres otomatis ke JPG 1600 px) | Inventory / Admin / Marketing |
| C | Website www.w3scatering.com dibangun dari 3S ONE: kategori website per menu (halaman ikut tanda 3S), **Pratinjau Website** (menu persis seperti yang akan terbit, ditandai Baru / Ganti nama / Pindah kategori / Foto baru / Akan hilang), terbit hanya dari pratinjau lewat **snapshot** (`website_publishes.snapshot`; API `/api/website/menu` ber-token menyajikan terbitan terakhir), **peringatan menu website** di aplikasi Marketing (kotak kuning + saran perbaikan, lonceng saat tanda 3S/aktif menu website berubah), Deploy Hook Cloudflare Pages + skrip build `w3s-landing/tools/sync-menu.mjs`, pemetaan 190 menu website lama lewat Excel (`website:mapping-export` / `website:mapping-import --dry-run`) | Marketing / Website |
| MM | Paritas Master Menu Revamp: **Breakdown Bahan** per PO (Admin › Detail PO) dan per SPK Produksi (menu → bahan mentah, rekap per bahan dicocokkan dengan Kartu Stok → Perlu Beli; `MaterialBreakdownService`), daftar Resep & Menu dengan Harga Jual/Profit %/Margin % + filter *Profit di bawah target* + export Daftar Menu, harga manual per baris resep, export riwayat harga bahan, Plating *Komponen per Menu* + Excel 2 sheet, Excel Breakdown & Lembar Kerja, halaman **Pekerjaan Menu** (template per menu + import/export Excel, membaca berkas Master Menu), migrasi dokumen produksi tanpa Pra SPK | Inventory / Admin |

## Revisi pasca presentasi Inventory (Okt 2026)

- **Aplikasi Menu** (`/menu`, peran baru `menu`): Menu Utama & Sub Menu, Pencocokan Menu, Pekerjaan
  Menu, Konversi Satuan, Bahan Belum Cocok, Perbandingan HPP, Menu Tidak Diproduksi. Admin dan inventory
  hanya **membaca** resep (`recipe.manage` dicabut; server: `access:sync --reset`).
  Tautan lama `/inventory/<resep...>` dialihkan 301.
- **Supervisor Gudang digabung ke Inventory** (12 Okt): peran `inventory` kini juga menyetujui / menolak
  Form Kebutuhan; `access:sync` memindahkan pemegang peran lama otomatis.
- **HPP & OHC menu ikut resep** bila hitungan resepnya bersih (`ProductRecipeCostSync`,
  `products.cost_source`); field terkunci. Resep belum lengkap tetap manual
  dengan alasan di form. `menu:sync-product-costs` dijadwalkan 06:15.
- **Master Menu ikut tim menu** (9 Nov 2026): menu dibuat dan diatur di aplikasi Menu › Master Menu
  (`MasterMenuResource`). Menu Utama yang dibuat/disimpan tanpa menu otomatis dibuatkan satu (`MasterMenuSync`,
  `products.origin = menu`; nama & status aktifnya ikut resep), dan admin diberi lonceng untuk mengisi harga.
  Admin App › **Harga Menu** hanya mengisi Harga Non Lapak (tanpa tambah menu / impor Excel). Harga Menu dan
  pilihan menu di PO **hanya berisi menu jual Menu Utama** (`Product::scopeOrderable`: origin `menu`, resep utama
  aktif) — satu menu per Menu Utama, bernama resepnya; sisa V2, varian 10K/12K, dan HARGA UP tidak bisa dipesan.
  Rapikan data lama sekali jalan dengan `menu:sync-from-recipes` (menu V2 tertaut yang paling sering dipesan
  diganti nama jadi nama resep, varian lain dinonaktifkan, menu V2 bernama sama ditautkan, sisanya dibuat baru).
  Menu tanpa resep yang 90 hari tidak dipakai dinonaktifkan `menu:deactivate-unused` (05:45).
- **Breakdown SPK Produksi bertingkat**: menu → sub menu → bahan, buka-tutup berpanah
  (`RecipeCostService::tree`, `partials/recipe-tree`).
- **Purchasing — Tagihan Pembelian**: gudang tidak lagi memilih akun kas. Periksa Form Kebutuhan
  (atau Belanja Lepas di Inventory › Pembelian) membuat pembelian bertipe `bill` + satu tagihan draft
  dengan hutangnya (Neraca seimbang sebelum dibayar). Gudang melampirkan foto nota (disk privat) lalu
  mengajukan; Accounting › Tagihan Pembelian membayar (kas keluar kategori Pembayaran Hutang), menjadikan
  hutang supplier, atau mengembalikan. Hutang tagihan hanya dibayar dari sana (`Payable::settleableByCredit`).
  Izin baru `purchase.pay`. Lihat `PurchaseBillService`.
- **Biaya Marketing di luar Laba Rugi**: mode kategori `wealth_reduction` ("Mengurangi Kekayaan"),
  di-port dari kode server; berlaku sejak `wealth_reduction.accounting_start` (bawaan 1 Okt 2026),
  tampil sebagai pengurang Kekayaan di Neraca. Satu scope `CashOut::inProfitAndLoss()` untuk semua
  laporan.
- **Admin = mini CRM**: sidebar Customer / Pesanan / Menu & Harga / Laporan; daftar customer dengan order
  terakhir, omzet 90 hari, status (baru / aktif / lama tidak order / belum pernah); profil customer
  (`CustomerInsightService`). Tombol **Export Excel** (v3.2.10) mengunduh daftar sesuai tab & pencarian
  aktif untuk follow up marketing: telepon, link WhatsApp, status, order terakhir, total PO & omzet
  (`CustomersExport`). Owner Dashboard: pie chart kategori diganti batang berurutan.
- **Satu bahasa visual** untuk Blade, kedua panel, dan halaman masuk (portal korporat, tanpa data contoh);
  angka & penyimpangan di [`docs/DESIGN.md`](docs/DESIGN.md).

## Revisi user 31 Okt 2026

- **Pengaturan Inventory** dilipat per seksi (klik judul untuk membuka). Tanggal berlaku kategori
  "Mengurangi Kekayaan" (mis. Biaya Marketing) pindah ke **Accounting › Kategori Pengeluaran**;
  `SettingRegistry` menandai pemilik tiap pengaturan lewat kunci `app`.
- **Pemeriksa barang masuk**: master Inventory › **Pelaksana & Pemeriksa** (satu orang bisa pelaksana
  dapur, pemeriksa, atau keduanya). Periksa Form Kebutuhan wajib memilih nama pemeriksa
  (`requisitions.inspector_name`); akun yang mencatat tetap `checked_by`. PDF menulis
  "Pak X · dicatat Y".
- **Cetak Form Kebutuhan** mendatar (A4 landscape, kolom tidak terpotong) dan hanya bahan yang
  dicentang; bawaannya bahan yang masih perlu dibeli.
- **Resep (aplikasi Menu)**: Rincian Bahan dan Analisa HPP dikelompokkan per Kelompok/komponen seperti
  Master Menu Revamp (subtotal per kelompok; tiap baris: jumlah, harga satuan, total, sumber, masalah).
  Pilihan satuan baris hanya satuan yang bisa dihitung ke satuan harga bahan / hasil sub-menu
  (registri + Konversi Satuan), lengkap dengan bacaannya ("ikat — 1 ikat = 100 gram"); satuan lama
  yang tidak terhitung tetap tampil bertanda.
- **Opname Bahan lewat Excel (v3.2.12)**: Export = lembar cetak A4 (ID, kategori, bahan, satuan, saldo kartu
  stok, Hitung Fisik kosong, Selisih berupa rumus) sesuai tanggal & filter; Import (`IngredientStockCountImport`)
  membaca ID + Hitung Fisik + tanggal lalu menampilkan pratinjau (saldo, selisih, nilai, total Hilang/Temuan);
  kartu stok baru berubah saat pratinjau disimpan, Batal membuangnya. Satu baris bermasalah (bukan angka,
  negatif, ID dobel/bukan bahan stok) membatalkan seluruh berkas sebelum pratinjau.
- **Satuan panjang & Master Satuan (v3.2.11)**: `cm` dan `meter` bawaan, terkonversi otomatis (1 m = 100 cm).
  Inventory › Master Satuan (`custom_units`, izin `inventory.view` / `inventory.manage`) untuk satuan hitung
  tambahan yang diketik gudang (roll, karung, ...); muncul di semua pilihan satuan lewat `UnitCatalog`,
  tanpa konversi otomatis (atur per bahan di Konversi Satuan). Satuan yang sudah dipakai dikunci namanya
  dan tidak bisa dihapus, cukup dinonaktifkan.

## Revisi Des 2026 (v3.2.13)

- **Pembelian & opname langsung terlihat di stok bahan**: Item Inventaris punya kolom **Stok** (jumlah) dan
  **Nilai Stok** bahan dibaca dari saldo Kartu Stok (pembelian inventory lewat Tagihan Pembelian / Form
  Kebutuhan, pemakaian SPK, Opname Bahan); bucket tetap rumus opname rupiah + pembelian. Pembagian peran:
  **accounting hanya rupiah** (Pengeluaran › Pembelian Stok tetap nominal, qty 1), **jumlah barang dari tim
  inventory**. Untuk pembelian yang dicatat accounting, inventory boleh mengisi **Jumlah Masuk Stok**
  (opsional, `inventory_purchases.stock_qty`) di Pembelian Bahan Baku; jumlah itu masuk Kartu Stok lewat
  `PurchaseStockSync` dan dipertahankan saat accounting mengubah rupiahnya.
- **Sub-menu sebagai stok** (Produksi › **Batch Sub-Menu**, `SubMenuStockService`): sub-menu yang dikelola
  sebagai stok punya item Kartu Stok di bawah bucket "Sub-Menu Jadi". Batch memotong bahan mentah dan menambah
  stok sub-menu dengan nilai sama (gerakan `batch`, bukan pemakaian). Form Kebutuhan memotong stok sub-menu
  dulu (`SubMenuStockPlan`, dikurangi jatah form SPK lain yang belum ditutup) dan hanya mengurai kekurangannya;
  baris sub-menu tidak bisa dibeli. Breakdown/Tarik Resep/SPK PRA tetap mengurai penuh.
- **Rekap Barang Masuk** (Inventory › Pembelian): barang masuk per tanggal (bawaan hari ini) dari Tagihan
  Pembelian, Form Kebutuhan, dan Pengeluaran; filter, pengelompokan, Export Excel.
- **Monitoring Piutang**: centang beberapa PO lalu **Lunasi Terpilih** dengan satu akun kas & tanggal (semua
  atau tidak sama sekali; tiap PO tetap tercatat di audit log).
- **Harga beli terakhir (v3.2.14)**: penerimaan barang di Form Kebutuhan kini hanya Diterima + **Harga Beli**
  (kolom Ditolak/Alasan/Perlakuan dihapus; Diterima < Beli tidak lagi wajib beralasan, perlakuannya ikut
  `requisition.reject_default_treatment`), dengan keterangan harga beli terakhir di bawah inputnya. Harga beli
  terakhir per bahan (`LastPurchasePriceService`: Form Kebutuhan, Tagihan Pembelian, Jumlah Masuk Stok) tampil
  di kolom **Harga Beli Terakhir** Item Inventaris; riwayat per pembelian ada di Rekap Barang Masuk.
- **Filter Status Hitungan (v3.2.15)**: daftar Menu Utama & Sub Menu bisa disaring Lengkap / Belum Lengkap /
  Angka Excel / Resep Berputar (`RecipeResource::recipeIdsWithStatus`), dan badge statusnya menampilkan alasan
  (maks. 5 masalah) saat disorot -- penyebab tersering: sub-menu ditakar dengan satuan yang tidak sepadan
  dengan satuan hasilnya (baris itu dihitung nol).
- **Tutup buku November 2026 (v3.2.16)**: Laporan Final & Analisa HPP November memakai angka final yang sudah
  diterima klien (sama dengan V2, `FinalReportOverride` -- hanya untuk rentang satu bulan penuh), dan
  `TutupBukuNovember2026Seeder` mencatat opname nilai 30 Nov (Bahan Baku 95.437.403 + Packaging 35.359.467)
  supaya Bahan Baku Lama Desember = Sisa Stok final 130.796.870. Neraca: bahan per item di kategori yang sudah
  punya opname nilai tidak lagi ditambahkan "saldo awal + pembelian" (dulu Persediaan Nov membengkak ±108 jt).
  Hitung fisik opname bahan 11 Des (tim inventory, `database/data/opname_bahan_2026_12_11.php`) diposting ke
  Kartu Stok oleh `OpnameBahan20261211Seeder`. Keduanya dijalankan migrasi `2026_12_14_100001` saat deploy
  (dilewati di database tanpa bahan klien; idempoten).
- **Nilai Stok Akhir Bulan (v3.2.17)**: Persediaan = komponen bahan yang ada. Halaman Inventory > Nilai Stok
  Akhir Bulan (`StockValuation`, `StockValuationService`) menghitung saldo Kartu Stok tiap bahan x harga master
  (`effectiveUnitPrice`) per kategori, lalu tim inventory **mengunci** bulan itu (hanya sesudah akhir bulan):
  nilai per bahan disimpan sebagai stock opname tanggal akhir bulan dan menggantikan nilai Bahan Baku/Packaging
  lain di bulan itu. Laba Rugi & Neraca membacanya lewat jalur stock opname yang sudah ada, jadi bulan yang
  dikunci tidak berubah walau harga master diubah. Neraca kini menghitung per kategori hanya nilai pada tanggal
  opname terakhir kategori itu (bahan yang habis / angka manual bulan lalu tidak terbawa). Menu lama jadi
  **Riwayat Nilai Stok** (riwayat + isian Inventaris).
- **Hapus Item Inventaris (v3.2.19)**: item yang masih dipakai (resep termasuk yang nonaktif, Kartu Stok, Form
  Kebutuhan, batch sub-menu, transaksi) ditolak di model (`InventoryItem::deletionBlockers`), karena foreign key
  resep `nullOnDelete` memutus tautan tanpa pesan. Nonaktifkan saja. Penghapusan yang lolos tercatat di Audit Log.
- **Audit harga menu**: Master Menu punya filter rentang harga (Harga Lapak / Non Lapak / HPP) dan "Harga lapak
  di bawah HPP"; daftar resep punya rentang Harga Jual Target.

## Barang Sisa, Barang Hilang & Susut Bahan (revisi Owner, v3.1)

- **Barang Sisa** (aplikasi Sales › Barang Sisa): retur Sales Actual yang disubmit tidak lagi otomatis
  dibawa ke draft customer yang sama. Retur masuk stok Barang Sisa (dihitung dari data, tanpa tabel
  saldo: `qty_return` − Penjualan Barang Sisa − `leftover_disposals`; `LeftoverStockService`) dan boleh
  dijual ke customer mana pun ("Penjualan Barang Sisa", dari halaman Barang Sisa atau panel di edit
  Sales Actual) atau dibuang dengan alasan. Porsi yang ternyata tidak jadi dibuat dicatat **Batal**
  (`leftover_disposals.kind = cancel`): stoknya berkurang, tapi tidak dihitung waste/Barang Sisa Dibuang.
  Di halaman Barang Sisa, customer pembeli diketik dari Master Customer (nama saja); tujuannya draft
  Sales Actual customer itu yang bertanggal hari ini, atau draft baru tanpa DO bila belum ada (v3.2.5:
  draft tanggal lain tidak dipakai lagi). Barang Sisa tidak bisa dijual lewat Sales Actual bertanggal sebelum
  sisanya ada. Draft V2 (sebelum 1 Nov 2026) dinonaktifkan dengan `sales-actual:nonaktifkan-draft-v2`
  (status `archived`, label Nonaktif: tidak bisa diedit/disubmit, tidak masuk laporan); penjualan yang
  terlanjur salah tempat dipindah dengan `sales-actual:pindah-barang-sisa` (keduanya uji-jalan tanpa `--execute`).
  **Cara bayar** dipilih di form Jual: *Ikuti PO customer* (PO customer pembeli di DO-nya,
  `sales_actual_items.purchase_order_id`; tanpa DO hanya untuk customer asal retur) atau *Tunai* ke akun
  kas pilihan (`sales_actual_items.cash_account_id`, tanpa PO, jadi tanpa ongkir) untuk customer yang hari
  itu tidak punya DO. PO lama customer sengaja tidak dipakai supaya ongkirnya tidak tertagih dua kali.
  Piutang hanya lewat PO, karena piutang dicatat per PO.
- Nilainya **HPP menu** (snapshot bahan baku di item). Retur yang belum terjual per akhir periode adalah
  persediaan: baris *Barang Sisa - Persediaan Akhir* di Neraca, *Barang Sisa Awal/Akhir* di blok HPP Laba
  Rugi (awal menambah, akhir mengurangi Bahan Baku Terpakai). Hanya retur sejak pengaturan
  `leftover.accounting_start` (bawaan 1 Okt 2026) supaya laporan bulan yang sudah dilaporkan tidak bergeser.
- **Rincian Barang Sisa per komponen** (adendum Owner, Okt 2026): sebagian porsi retur dipecah user menjadi
  komponen yang **diketik bebas** (nasi, telur, …) dengan nilai HPP yang juga diketik, acuannya HPP porsi
  (`leftover_breakdowns` + `leftover_components`). Total nilai tidak boleh melebihi HPP porsi yang dirinci;
  selisihnya waste pada tanggal rincian. Tiap komponen dijual sesuai yang diambil (Penjualan Barang Sisa dengan
  `leftover_component_id`, tanpa `product_id`, harga diisi Sales) atau di-waste; rincian bisa diubah/dibatalkan
  selama belum ada komponen yang terpakai. Persediaan = porsi utuh × HPP menu + sisa komponen × nilai/satuan.
- **Porsi Tambahan & ganti menu**: customer yang mengganti isi PO setelah dimasak (10+5 jadi 13+2) dicatat di
  Sales Actual: qty actual menu lama dikurangi (retur → Barang Sisa), menu pengganti lewat Porsi Tambahan
  (`is_extra_portion`, harga & cara bayar dari PO baris acuannya). Ubah PO di Admin menyegarkan SPK Produksi
  yang belum ditutup secara otomatis; bila SPK Produksi sudah ditutup, menu/qty PO ditolak dan diarahkan ke
  Sales Actual.
- **Barang Hilang / Barang Temuan**: penyesuaian kartu stok (hitung sisa saat Tutup SPK atau halaman
  **Opname Bahan** di Inventory) bertanda negatif/positif. Tampil sebagai rincian di bawah Bahan Baku
  Terpakai ("termasuk …") — terpisah dari Kerugian Barang Rusak di Pengeluaran, dan tidak mengubah Laba.
- **Susut Bahan** (Inventory › Resep & HPP): per bahan, susut = lebih pakai dari resep + hilang − temuan,
  dibagi kebutuhan resep; indikator hijau/kuning/merah (bawaan < 1% / 1–10% / > 10%, Pengaturan
  Inventory), klik bahan untuk melihat SPK dan menu yang memakainya (`InventoryShrinkageService`).

## Pencarian global

Tombol **Cari dokumen…** di atas sidebar (pintasan <kbd>Ctrl</kbd>/<kbd>Cmd</kbd>+<kbd>K</kbd>)
membuka panel pencarian sebagai overlay; tersedia di layout Blade maupun panel Filament.
Menemukan Purchase Order, Delivery Order, SPK Produksi, pelanggan, menu, dan bahan — termasuk
lewat kolom relasinya (nomor PO ketemu dari nama pelanggannya).

Letaknya **bukan** di bilah atas dan itu disengaja: bilah itu memuat sampai 8 tab aplikasi untuk
superadmin/owner, dan menambahkan apa pun di sana — bahkan tombol ikon 38px — membuat tab terakhir
terpotong. Penempatan ini dijaga tes (`tests/Feature/GlobalSearchTest.php`), bukan sekadar
kesepakatan.

Aturannya: **sebuah hasil hanya muncul bila peran pengguna memang boleh membuka halaman
tujuannya.** Jadi Sales tidak menemukan PO, Admin tidak menemukan DO, dan satu PO yang sama
menautkan Admin ke detail Admin App tetapi Produksi ke halaman progres Production App. Sumber yang
tidak punya tujuan yang boleh dibuka tidak ikut dicari sama sekali. Daftar sumber beserta pagarnya
ada di `App\Services\GlobalSearchService::sources()`; menambah entitas baru berarti menuliskan
pagarnya di sana, dan tes arsitektur di `tests/Feature/Security/GlobalSearchAccessTest.php`
membuat build merah bila ada sumber tanpa pagar.

Tanpa JavaScript tombolnya menjadi tautan biasa ke `/search`, dan halaman itu membawa form GET-nya
sendiri — jadi pencarian tetap bisa dilakukan.

Dokumen:

- `version.txt` — riwayat rilis; **baris terakhirnya** jadi nomor versi yang tampil di halaman masuk (`App\Support\AppVersion`). Rilis baru = tambah satu baris `v.X.Y keterangan`.
- [docs/PANDUAN-3S-ONE.pdf](docs/PANDUAN-3S-ONE.pdf) — **Panduan Pengguna** (bahasa awam, dengan diagram alur). Sumbernya `docs/panduan/panduan-3s-one.html`; bangun ulang dengan `php artisan panduan:pdf`.
- [docs/PANDUAN-INVENTORY-MASTER-MENU.pdf](docs/PANDUAN-INVENTORY-MASTER-MENU.pdf) — **Panduan Inventory untuk pengguna Master Menu Revamp**: peta pindah menu lama ke 3S ONE, langkah per tugas, dan diagram alur (HPP, perjalanan SPK, status Form Kebutuhan, barang datang, Kartu Stok). Sumbernya `docs/panduan/panduan-inventory-master-menu.html`; bangun ulang dengan `php artisan panduan:pdf inventory-master-menu`. Diagramnya bersumber dari `docs/panduan/diagram/alur.html`; setelah disunting, render ulang gambarnya dengan `node scripts/docs/render-diagrams.mjs`.
- [docs/ACCESS.md](docs/ACCESS.md) — izin & matriks peran, cara mengubahnya
- [docs/DEPLOY-DIGITALOCEAN.md](docs/DEPLOY-DIGITALOCEAN.md) — deploy server baru DigitalOcean (3sone.w3scatering.com): latihan & pemetaan Oktober, resmi 1 November
- [docs/WEBSITE-CLOUDFLARE.md](docs/WEBSITE-CLOUDFLARE.md) — memindah website ke Cloudflare Pages dan menyambungkannya ke 3S ONE (token API, Deploy Hook, DNS sesudah cutover)
- [docs/CUTOVER.md](docs/CUTOVER.md) — runbook deploy, migrasi data, rollback
- [docs/UAT.md](docs/UAT.md) — checklist UAT Bagian A bersama Owner

## Perintah artisan modul

| Perintah | Fungsi |
|---|---|
| `inventory:audit-master-menu` | Audit rekonsiliasi Master Menu vs po-workflow (Excel) |
| `inventory:migrate-master-menu {--db} {--database} {--dry-run} {--force}` | Pindahkan bahan, harga, resep, mismatch, pelaksana, template, SPK riwayat (idempoten) |
| `inventory:map-recipes-to-products {--dry-run}` | Tautkan produk → resep yang namanya cocok persis (sisanya lewat Pencocokan Menu) |
| `inventory:validate-migration {--fix} {--fail-on=error}` | Laporan validasi pasca migrasi + pembersihan aman |
| `inventory:carry-master-data --from-database= {--database} {--dry-run} {--force}` | Bawa data master (bahan, resep, pemetaan menu, konversi, supplier, pengaturan, akun & peran, riwayat produksi Master Menu) dari database latihan ke database resmi yang baru dimigrasi dari dump v2; ID bahan dipetakan ulang, transaksi latihan ditinggal. Lihat `docs/DEPLOY-DIGITALOCEAN.md` §14 |
| `access:sync {--reset}` | Sinkronkan izin modul ke peran |
| `profit:check` | Periksa profit menu keseluruhan terhadap batas; lonceng bila berubah keadaan (dijadwalkan harian 06:30) |
| `menu:sync-product-costs` | Hitung ulang HPP & OHC produk yang bertaut resep (dijadwalkan harian 06:15; perubahan resep/harga bahan sudah tersinkron otomatis) |
| `menu:deactivate-unused {--dry-run}` | Nonaktifkan menu tanpa resep yang 90 hari tidak dipakai di PO / sales actual dan tidak diubah (dijadwalkan harian 05:45) |
| `menu:sync-from-recipes {--dry-run}` | Jadikan tiap Menu Utama tepat satu menu jual bernama resepnya; sesudahnya Harga Menu & PO = Menu Utama (jalankan sekali setelah deploy, aman diulang) |
| `db:clone-to-staging` | Salin database kerja ke `po_workflow_staging` |
| `po:audit-cash-in {--fix}` | Audit data kas PO lama |

## Pengembangan

Dilayani Laravel Herd di `http://po-workflow.test` (jangan jalankan `php artisan serve`).

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan db:seed      # peran + izin modul ikut tersemai
npm run dev                                      # atau npm run build
php artisan test --compact                       # Pest, SQLite :memory:
vendor/bin/pint --dirty
```

`MASTER_MENU_DB_PATH` di `.env` menunjuk `app.db` Master Menu untuk migrasi/audit; kosongkan
bila tidak ada.

## Keamanan

- Halaman inventory (`/inventory/...`) hanya untuk peran `superadmin`, `owner`, `admin`, `accounting`, `inventory` (staf gudang, dipilih di Master User), `production`;
  setiap resource dijaga policy berbasis izin modul (`tests/Feature/Security/`). Halaman Blade dijaga `ensure.role`.
- Tes arsitektur menolak resource/halaman panel baru yang tidak punya policy/`canAccess`.
- Pencarian global menyaring per jenis dokumen dan gagal tertutup: sumber tanpa tujuan yang boleh
  dibuka tidak dicari. Endpoint saran dibatasi 60 permintaan/menit.
- Rahasia hanya di `.env` (gitignored; di server mode 600 milik user deploy).
