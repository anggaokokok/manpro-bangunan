# Design Doc — Aplikasi Manajemen Proyek Kontraktor

| Atribut | Keterangan |
|---|---|
| Status | Disetujui user — blueprint terkunci |
| Tanggal | 12 Desember 2026 |
| Amandemen terakhir | 12 Desember 2026 — jawaban builder check: foto before hanya pada entry pertama & material kritis pada master material (§14.1) |
| Versi dokumen | 1.1 |
| Bahasa dokumen | Indonesia |
| Pembaca utama | Builder / implementor dan reviewer |
| Sifat dokumen | Spesifikasi desain tingkat sistem, bukan DDL dan bukan kode aplikasi |
| Cara memakai dokumen | Dokumen ini cukup untuk mulai menyusun rencana implementasi (`writing-plans`) tanpa bertanya balik ke user, kecuali bila ditemukan kontradiksi internal pada dokumen ini |

> **Jangkar utama dokumen ini:** semua progres, biaya, bukti, dan pembayaran pada akhirnya menempel pada `RabItem` dalam satu `RabRevision` tertentu di dalam satu `Project`. Bila ragu terhadap suatu keputusan implementasi, uji keputusan itu terhadap kalimat ini.

---

## Daftar Isi

1. Intent & Why
2. Goals, Non-Goals, dan Anti-Goals
3. Constraints
4. Approaches yang Dipertimbangkan dan Keputusan
5. Keputusan Fondasi Anti-Rombak (8)
6. Peta 13 Domain
7. Bukti RAB/BOQ dan Gate Pembuktian
8. Model Data Tingkat Tinggi
9. Tujuh Alur End-to-End
10. Teknologi yang Dipilih
11. Struktur Folder per Domain
12. Urutan Garap 8 Tahap Internal
13. Risiko dan Mitigasi
14. Keputusan User yang Sudah Disetujui (8 Butir)
15. Bagian yang Terserah Builder
16. Langkah Setelah Dokumen Ini
17. Kriteria "Selesai" pada Tingkat Sistem

---

## 1. Intent & Why

### 1.1 Kondisi sekarang

- Pekerjaan pengelolaan proyek kontraktor saat ini dilakukan secara manual dan tersebar: spreadsheet, dokumen Word/Excel, foto di ponsel, pesan singkat, dan arsip fisik.
- Akibatnya, informasi yang seharusnya satu pintu menjadi terfragmentasi:
  - RAB/BOQ tidak terhubung langsung dengan progres di lapangan.
  - Kuantitas opname tidak otomatis tertaut ke bukti foto dan berita acara.
  - Pembelian material, penerimaan gudang, dan pemakaian di lapangan sulit ditelusuri sebagai satu rantai.
  - Termin dan retensi rawan terbit tanpa bukti opname yang lengkap.
  - Perubahan lingkup (VO) berisiko menimpa RAB lama sehingga jejak audit hilang.
  - Laporan ke owner/direksi membutuhkan rekonsiliasi manual antar-file.
- Tidak ada satu sumber kebenaran untuk menjawab pertanyaan sederhana: "item pekerjaan ini sudah berapa persen, buktinya apa, sudah dibayar berapa, dan siapa yang menyetujui?"

### 1.2 Keinginan user

- User menginginkan **satu aplikasi penuh** untuk kontraktor: dari tender sampai serah terima akhir dan pelepasan retensi, dalam satu sistem yang saling terhubung.
- Pengerjaan aplikasi **boleh lama**. Kecepatan rilis bukan prioritas.
- Yang terpenting: aplikasi **tidak dirombak total di tengah jalan**. Keputusan fondasi harus dikunci sejak blueprint sehingga perubahan di kemudian hari bersifat penambahan terstruktur, bukan pembongkaran.
- Aplikasi harus dapat dipakai oleh kantor dan lapangan, termasuk saat sinyal buruk.
- Aplikasi harus siap dipakai satu perusahaan terlebih dahulu, tetapi sejak awal disiapkan untuk struktur multi-cabang/multi-perusahaan.

### 1.3 Hasil yang diharapkan

- Satu aplikasi web/PWA yang menjadi sistem operasional proyek kontraktor.
- Rantai bukti yang utuh dan dapat diaudit: `Kontrak → RAB terversi → Jadwal → Pengadaan → Gudang → Laporan Harian → Opname → Mutu/Lab → Termin → Kas → Laporan Owner`.
- Perubahan lingkup pekerjaan (VO) tercatat sebagai revisi baru, bukan penimpaan data lama.
- Setiap approval penting (RAB, shop drawing, opname, termin) melewati workflow yang terdefinisi dan tercatat siapa-kapan-apa.

---

## 2. Goals, Non-Goals, dan Anti-Goals

### 2.1 Goals

1. Menyediakan satu sistem penuh untuk siklus hidup proyek kontraktor Indonesia, dari tender sampai tutup proyek.
2. Menjadi sumber kebenaran tunggal untuk progres, biaya, bukti, dan pembayaran per `RabItem` berversi.
3. Menegakkan gate pembuktian: progres tidak dapat disetujui tanpa backup kuantitas dan foto; termin tidak dapat dibayar tanpa opname dan berkas lengkap.
4. Menangani VO dengan aman melalui `RabRevision` baru tanpa menghapus histori.
5. Mendukung kerja lapangan offline-first melalui PWA, lalu tersinkron ke server.
6. Menyediakan audit trail yang dapat ditunjukkan ke owner, auditor, dan manajemen internal.
7. Menyediakan laporan direksi, laporan proyek, laporan owner, kurva-S, dan deviasi jadwal/biaya yang diturunkan dari data operasional — bukan input manual kedua.
8. Menyiapkan fondasi data multi-perusahaan/multi-cabang sejak hari pertama, walau pemakaian awal hanya satu perusahaan.

### 2.2 Non-Goals

Non-goals adalah hal yang **sengaja tidak termasuk** scope aplikasi ini.

1. Bukan aplikasi HR penuh: tidak ada rekrutmen, penilaian kinerja, pengelolaan karier, BPJS, pajak penghasilan karyawan selain pencatatan upah proyek, atau portal karyawan umum. Domain SDM lapangan dibatasi tegas pada absensi dan upah proyek (lihat §6h).
2. Bukan sistem akuntansi umum pengganti software akuntansi perusahaan. Aplikasi menyediakan jurnal/transaksi proyek dan ekspor/impor CSV ke akuntansi, tetapi bukan general ledger korporat penuh.
3. Bukan aplikasi SaaS publik multi-tenant dengan billing, paket harga, atau self-registration publik pada fase awal. `company_id`/`branch_id` disiapkan sebagai fondasi data, bukan sebagai produk SaaS.
4. Bukan aplikasi mobile native terpisah. Lapangan memakai PWA.
5. Bukan sistem ERP manufaktur/retail umum. Istilah dan workflow dibuat spesifik untuk proyek konstruksi/kontraktor.
6. Bukan alat kolaborasi dokumen real-time ala word processor. Dokumen dikelola sebagai arsip terstruktur berversi, bukan co-editing.
7. Tidak menargetkan integrasi wajib real-time dengan instansi pemerintah, perbankan, atau owner pada fase awal. Integrasi dilakukan modular dan dapat ditambah (lihat §6l).

### 2.3 Anti-Goals

Anti-goals adalah kondisi yang **menandai kegagalan** aplikasi, sekalipun fitur terlihat lengkap.

1. **Gagal bila menjadi aplikasi setengah jadi.** Aplikasi yang hanya mengelola sebagian rantai (misalnya hanya RAB dan laporan harian, tetapi opname/termin masih manual di luar sistem) mengkhianati intent "satu aplikasi penuh".
2. **Gagal bila rusak saat VO masuk.** Bila VO memaksa penimpaan RAB lama, hilangnya histori progres, atau perubahan makna angka historis, fondasi dianggap gagal.
3. **Gagal bila tidak bisa diaudit.** Bila suatu angka progres/biaya/pembayaran tidak dapat ditelusuri ke dokumen bukti, pelaku, waktu, dan persetujuannya, aplikasi gagal memenuhi tujuan utamanya.
4. **Gagal bila gate dapat dilewati diam-diam.** Progres yang ter-approve tanpa foto during/after — atau, pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision`, tanpa foto before — atau termin yang terbayar tanpa opname approved, berarti gate hanya dekoratif.
5. **Gagal bila bergantung pada satu orang/venue.** Pengetahuan operasional tidak boleh hanya hidup di spreadsheet pribadi atau ingatan satu staf.
6. **Gagal bila rombak total diperlukan.** Bila menambah cabang, jenis bukti baru, atau mata uang baru memaksa perubahan skema destruktif, blueprint dianggap gagal.

---

## 3. Constraints

### 3.1 Konteks proyek Indonesia

- Proyek berjalan dengan dokumen kontrak, RAB/BOQ, adendum/VO, opname, berita acara, termin, retensi, faktur pajak, dan laporan owner dengan istilah serta kebiasaan Indonesia.
- Perlu dukungan mata uang rupiah (IDR) sebagai mata uang utama, tetapi model data harus multi mata uang sejak awal.
- Dokumen pendukung formatnya beragam: PDF, gambar/PNG/JPEG, spreadsheet, dan hasil pindaian surat.
- Musim hujan, cuaca lapangan, dan kendala lapangan adalah data operasional yang sah dan harus tercatat, bukan catatan pinggir.

### 3.2 Kantor dan lapangan dengan sinyal buruk

- Kantor menjadi pusat pengelolaan kontrak, RAB, pengadaan, keuangan, dan persetujuan.
- Lapangan bekerja dengan konektivitas tidak stabil: laporan harian, progres, foto, absensi, dan inspeksi harus dapat diinput offline di PWA lalu tersinkron ke server.
- Sinkronisasi tidak boleh menggandakan data dan tidak boleh menimpa persetujuan yang sudah terjadi di server.
- Perangkat lapangan diasumsikan ponsel Android/browser modern, bukan workstation.

### 3.3 Volume dokumen dan foto besar

- Foto before/during/after, pindaian surat, shop drawing, sertifikat material, dan hasil lab akan menumpuk sepanjang proyek.
- File tidak disimpan sebagai blob di database. File disimpan terpusat pada S3-compatible object storage (lihat §5 poin 8 dan §10).
- Foto perlu kompresi dan thumbnail agar dapat dimuat di lapangan/kantor yang lambat, tanpa kehilangan file asli.

### 3.4 Satu perusahaan dulu, siap multi-cabang

- Pemakaian awal: satu perusahaan.
- Meski demikian, setiap data operasional membawa jejak perusahaan dan cabang (`company_id`/`branch_id`) sejak model data pertama dibuat.
- Langkah ini dilakukan sekarang karena menambahkannya belakangan pada seluruh tabel adalah rombak besar yang ingin dihindari.
- Ini **bukan** berarti produk SaaS: tidak ada billing tenant, tidak ada pendaftaran publik, dan tidak ada isolasi tenant sebagai fitur produk pada fase awal.

### 3.5 Lama pengerjaan dapat diterima

- Jadwal yang panjang dapat diterima user selama blueprint tidak berubah di tengah jalan.
- Urutan garap di §12 adalah pengurutan internal pengerjaan dan pengujian. Urutan itu **bukan** rencana rilis bertahap ke pengguna.

---

## 4. Approaches yang Dipertimbangkan dan Keputusan

### 4.1 Pendekatan 1 — DITOLAK: Phased MVP (v1/v2 dirilis separuh)

**Usulan:** rilis v1 (misalnya hanya master data, kontrak, RAB, laporan harian), lalu v2 (pengadaan, opname, keuangan), lalu seterusnya.

**Keputusan: DITOLAK.**

Alasan penolakan:

- Keputusan user eksplisit: satu aplikasi penuh, bukan aplikasi setengah jadi yang dirilis separuh.
- Rantai kontraktor saling mengunci. MVP yang memisahkan RAB dari opname/termin sejak awal justru menciptakan utang desain pada titik paling sensitif: penomoran, versi RAB, bukti, dan status approval.
- Proyek nyata tidak menunggu versi; bila sistem separuh, pekerjaan separuh lainnya tetap manual dan celah audit tercipta.
- "Boleh lama" berarti waktu tersedia untuk menggarap penuh dengan benar, sehingga alasan kecepatan MVP tidak berlaku.

Catatan: penolakan ini adalah penolakan terhadap **rilis** bertahap. Urutan pengerjaan internal tetap bertahap (§12) demi pengujian, tetapi tidak ada rilis pengguna setengah jadi.

### 4.2 Pendekatan 2 — DITOLAK: Microservice

**Usulan:** pecah sistem menjadi banyak service terpisah (misalnya service kontrak, service keuangan, service dokumen) yang berkomunikasi melalui API/jaringan.

**Keputusan: DITOLAK.**

Alasan penolakan:

- Operasi kontraktor adalah transaksi yang terkait kuat: satu opname menyentuh RAB, jadwal, mutu, keuangan, dan dokumen sekaligus. Konsistensi lintas-batas menjadi jauh lebih mahal pada microservice.
- Biaya operasional bertambah: banyak deployment, observability, versioning API, dan kegagalan jaringan antar-service.
- Skala tim dan skala transaksi proyek tidak membenarkan kompleksitas itu pada fase awal.
- Di masa depan, modul yang paling mandiri (misalnya notifikasi WA/email) tetap dapat diekstrak tanpa membongkar monolith, karena komunikasi antar-modul sejak awal melalui service/event (§11).

### 4.3 Pendekatan 3 — DIPILIH: Modular Monolith Laravel Penuh

**Keputusan: DIPILIH.**

- Satu aplikasi Laravel monolith yang dibagi tegas per domain (§6, §11).
- Back-office memakai Filament; lapangan memakai PWA; basis data PostgreSQL; antrean/cache Redis; file pada S3-compatible storage (§10).
- Blueprint penuh dikunci dalam dokumen ini sebelum kode ditulis.
- Urutan garap 8 tahap (§12) bersifat internal: fondasi dan domain dibangun serta diuji berurutan, tetapi hasil akhirnya satu aplikasi penuh, bukan versi rilis separuh.
- Komunikasi antar-domain melalui service layer dan event, bukan query silang bebas antar-model domain lain (§11).

---

## 5. Keputusan Fondasi Anti-Rombak (8)

Kedelapan keputusan berikut bersifat mengikat. Mengubah salah satunya setelah implementasi dimulai dianggap perubahan blueprint dan harus dilakukan tertulis (§13).

### 5.1 Modular per domain sejak awal

- Kode dan tanggung jawab dipecah per domain kontraktor (§6).
- Setiap domain memiliki model, service, policy, dan test sendiri (§11).
- Domain tidak boleh saling mengutak-atik tabel domain lain secara bebas; akses silang melalui service/event domain pemilik data.

### 5.2 Jejak perusahaan dan cabang sejak model data

- Entitas operasional membawa `company_id` dan, bila relevan, `branch_id` sejak skema pertama dibuat.
- Ini adalah fondasi data multi-cabang, **bukan** SaaS billing: tidak ada langganan, kuota tenant, atau registrasi publik.
- Penomoran dokumen, RBAC, dan laporan dirancang sadar-`company_id` sejak awal (lihat §5.6).

#### Semantik `branch_id` null: baca lenient, putus strict (keputusan final review Tahap 1)

Objek dengan `branch_id = null` adalah objek **level-company**, bukan objek tanpa cabang yang bebas diputuskan siapa pun. Keputusan sadar (ruling Important-1, dikodifikasi dari perilaku existing fondasi Tahap 1 — *visibility lenient, decision strict* — bukan inkonsistensi tak disengaja):

| Objek | Aktor | Baca (sesuai permission) | Putus / approve (keputusan final) |
|---|---|---|---|
| `branch_id = null` (level-company) | Platform (`company_id = null`) | Ya | Ya |
| `branch_id = null` (level-company) | Se-company, `branch_id = null` (level-company) | Ya | Ya |
| `branch_id = null` (level-company) | Se-company, terikat cabang | Ya | **Tidak** |
| `branch_id = null` (level-company) | Company lain | Tidak | Tidak |
| `branch_id = X` (branch-spesifik) | Platform (`company_id = null`) | Ya | Ya |
| `branch_id = X` (branch-spesifik) | Se-company, `branch_id = null` | Ya | Ya |
| `branch_id = X` (branch-spesifik) | Se-company, `branch_id = X` | Ya | Ya |
| `branch_id = X` (branch-spesifik) | Se-company, `branch_id = Y` | Tidak | Tidak |
| `branch_id = X` (branch-spesifik) | Company lain | Tidak | Tidak |

- Isolasi company selalu berlaku penuh pada kedua dimensi (baca dan putus); permission tetap wajib selain scope.
- Jalur keputusan approval menilai scope putus secara strict (mis. `ChecksCompanyBranch::withinScope` di ApprovalService) sebelum keputusan final diterapkan ke subjeknya, sedangkan visibilitas daftar/detail memakai predikat baca yang lenient untuk objek level-company.

### 5.3 RBAC dan approval workflow yang dapat dikonfigurasi

- Otorisasi berbasis peran (RBAC) dengan cakupan proyek: pengguna hanya bertindak pada proyek/cabang yang menjadi tanggung jawabnya.
- Approval workflow dapat dikonfigurasi per jenis dokumen/perusahaan melalui `ApprovalRequest` dan `ApprovalStep` (§8).
- Gate wajib yang dikunci blueprint:
  - RAB (`RabRevision`) harus approved sebelum dipakai sebagai dasar kerja.
  - Item berflag `requires_shop_drawing` tidak bisa tercatat resmi sebelum shop drawing terkait `Approved`; gate diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval (§6c, §14.1).
  - Opname (entitas pengelompokan opname per periode atas kumpulan `ProgressEntry`, §14.1) harus approved sebelum menjadi dasar termin.
  - Foto progres: during + after wajib pada setiap `ProgressEntry`; before wajib hanya pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision` (§7.2).
  - Setiap baris MRQ/PR atau PO yang memuat material master berflag kritis (`is_critical`, §6a) wajib `MaterialApproval` berstatus `Approved` sebelum PO terbit; material master non-kritis tidak digate (§6d).
  - Termin (`Invoice`) harus melalui approval sebelum dapat berstatus terbayar/Paid.
- Approval bersifat append-only secara histori: langkah yang sudah diambil tidak dihapus/ditulis ulang; koreksi dilakukan dengan pengajuan baru.

### 5.4 Audit log append-only sebelum–sesudah

- Setiap perubahan data penting dicatat sebagai `AuditLog` dengan nilai sebelum dan sesudah (before/after), pelaku, waktu, dan konteks entitas.
- Audit log bersifat append-only: tidak ada update dan tidak ada hapus pada jalur aplikasi normal.
- Audit mencakup pembuatan, perubahan, approval, penolakan, impor data, sinkronisasi PWA, dan tindakan sensitif lain.
- Audit log adalah bukti, bukan sekadar log teknis untuk debugging.

### 5.5 DocumentAttachment polymorphic yang terstruktur

- Semua file yang melekat pada entitas apa pun dikelola melalui satu mekanisme `DocumentAttachment` yang polymorphic.
- Setiap lampiran membawa metadata terstruktur, bukan sekadar nama file:
  - jenis dokumen (misalnya foto before/during/after, BA, shop drawing, sertifikat, hasil lab, surat jalan, faktur);
  - nomor revisi dokumen;
  - status: `Draft`, `Submitted`, `Approved`, `Rejected`, `Superseded`;
  - penerbit (issuer), penyetuju (approver), dan tanggal-tanggal terkait;
  - kolom `supersedes` yang menunjuk lampiran/revisi yang digantikan.
- File fisik disimpan di object storage (§10); database hanya menyimpan metadata dan kunci file.
- Status lampiran menjadi bagian dari gate: foto progres memenuhi syarat gate bila menempel pada `ProgressEntry` yang bersangkutan dan berstatus `Submitted`/`Approved` (`Draft`/`Rejected`/`Superseded` tidak memenuhi), dan approval opname menandainya `Approved` (§7.2); bukti lain hanya memenuhi gate bila berstatus sesuai syarat jenisnya di §7.

### 5.6 Penomoran dokumen otomatis dan periode terkunci

- Penomoran dokumen dibuat otomatis per: perusahaan/cabang × proyek × jenis dokumen × tahun.
- Contoh pola konseptual (format default pilihan builder dan dapat diganti sebagai konfigurasi tanpa rombak skema, §14.1): nomor urut unik, tidak terpakai ulang, tetap terbit walau dokumen dibatalkan.
- Periode proyek (bulan opname/keuangan) yang sudah ditutup dikunci: tidak ada entri/progres baru yang masuk ke periode tertutup; koreksi dilakukan pada periode berikutnya dengan jejak audit.

### 5.7 Multi mata uang, soft-delete/arsip, dan proyek tutup read-only

- Model data multi mata uang: setiap transaksi bernilai uang menyimpan mata uangnya dan snapshot kurs yang berlaku pada transaksi itu, dengan IDR sebagai mata uang utama/default (§14.1).
- Data operasional memakai soft-delete/arsip, bukan hapus fisik, agar histori dan relasi bukti tetap dapat ditelusuri.
- Proyek yang berstatus tutup menjadi read-only: tidak ada perubahan operasional; kebutuhan membuka kembali proyek adalah keputusan formal tercatat, bukan sekadar mengganti status secara informal oleh pengguna biasa.

### 5.8 Backup terjadwal yang teruji restore dan file terpusat

- Backup terjadwal dan terenkripsi untuk basis data **dan** file dilakukan secara rutin.
- Backup wajib **teruji restore** secara berkala; backup yang belum pernah di-restore dianggap belum terbukti.
- File disimpan terpusat pada S3-compatible object storage (MinIO untuk lokal/on-prem atau layanan cloud S3-compatible).
- Backup file mengikuti/menyertakan isi object storage sesuai strategi operasional yang dipilih builder, dengan catatan keputusan di §15.

---

## 6. Peta 13 Domain

Berikut adalah peta lengkap aplikasi. Nomor domain memakai huruf agar mudah dirujuk dari bagian lain dokumen ini.

### 6a. Master & Organisasi

Mengelola data induk yang dipakai semua domain lain:

- Perusahaan (`Company`) dan cabang (`Branch`).
- Pengguna dan peran (`User`/`Role`) sebagai dasar RBAC (§5.3). Seed peran awal generik (Direksi, PM, pelaksanaan/site, QC, logistik/gudang, keuangan, SDM lapangan, K3) disediakan sebagai titik awal dan dapat di-remap admin karena approval bersifat configurable (§14.1).
- Klien (`Client`), pemasok (`Supplier`), subkontraktor (`Subcontractor`), pekerja (`Worker`), dan peralatan (`Equipment`) sebagai master; catatan operasionalnya hidup di domain masing-masing.
- Master material (`Material`): nama material, satuan, kategori, dan flag `is_critical` (kritis/non-kritis). Penciptaan master material wajib mengisi klasifikasi kritis/non-kritis secara eksplisit — tidak ada default diam-diam — dan flag ditandai/diperbarui oleh peran Engineering (§6c, §7.1).
- Item pekerjaan master (Master di luar proyek): nama pekerjaan, satuan, dan acuan AHSP (Analisa Harga Satuan Pekerjaan) sebagai templat.

Batas domain ini: master tidak menyimpan transaksi. Transaksi selalu menempel pada proyek dan, bila relevan, pada `RabItem`.

### 6b. Kontrak & Proyek

Mengelola asal-usul proyek sampai hak dan kewajiban kontraktualnya:

- Tender: peserta tender, penawaran, klarifikasi, dan penetapan pemenang.
- Kontrak: nilai kontrak, jaminan (bond) termasuk tanggal kadaluarsa, retensi beserta jadwal pelepasannya dan checklist syarat pelepasan (diisi per kontrak saat kontrak dibuat; mendukung lepas sekali di FHO maupun bertahap, mis. sebagian di PHO, §14.1), dan syarat termin.
- Adendum dan VO terversi: perubahan kontrak/VO dicatat sebagai versi baru yang terhubung ke kontrak induk, bukan penimpaan (§7).
- Proyek (`Project`) sebagai wadah operasional satu kontrak pekerjaan.

### 6c. Engineering (Perencanaan)

Mengelola rencana teknis yang menjadi dasar pelaksanaan:

- `RabRevision` terversi dan `RabItem` di dalamnya, dengan per atribut: volume, satuan, harga satuan, nominal, bobot %, referensi AHSP, spesifikasi, dan flag wajib:
  - `requires_shop_drawing`
  - `requires_lab_test`
  - `requires_qc_inspection`
- Shop drawing: dokumen berversi dengan status; status `Approved` berfungsi sebagai gate bagi pekerjaan yang memakai flag `requires_shop_drawing` — gate diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval, dan item berflag tersebut tidak bisa tercatat resmi sebelum shop drawing terkait `Approved` (§14.1).
- Jadwal proyek:
  - task dan milestone (`ScheduleTask`/`Milestone`);
  - bar chart;
  - kurva-S rencana yang diturunkan dari bobot % `RabItem` melalui alokasi bobot `ScheduleTask`↔`RabItem`, disimpan sebagai snapshot per revisi agar VO tidak menulis ulang baseline lama (§14.1);
  - jaringan CPM (Critical Path Method) dengan lintasan kritis.

Catatan CPM: algoritma lintasan kritis dihitung dari relasi antar-task; detail representasi jaringan diserahkan ke builder selama hasil kurva-S dan lintasan kritis tetap dapat diaudit (§15).

### 6d. Pengadaan & Gudang

Mengelola kebutuhan material/jasa subkontraktor sampai menjadi stok:

- Permintaan: material request / purchase request (MRQ/PR) per baris material master.
- Pesanan: purchase order (PO) material dan PO subkontraktor.
- Persetujuan material (`MaterialApproval`/submittal): untuk setiap baris MRQ/PR atau PO yang memuat material master berflag kritis (`is_critical` pada master material, §6a), `MaterialApproval` berstatus `Approved` wajib ada sebelum PO terbit; material master non-kritis tidak digate. Flag kritis ditandai/diperbarui oleh peran Engineering, dan penciptaan master material wajib mengisi klasifikasi kritis/non-kritis secara eksplisit tanpa default diam-diam (§6a).
- Penerimaan barang (`GoodsReceipt`) yang merujuk surat jalan sebagai bukti penerimaan.
- Pergerakan stok (`StockMovement`) dan opname gudang berkala; valuasi stok keluar memakai rata-rata tertimbang dari penerimaan (§14.1).
- Hutang kepada supplier dan subkontraktor yang timbul dari PO/penerimaan, sebagai dasar pembayaran pada domain keuangan.

### 6e. Pelaksanaan (Lapangan)

Mengelola fakta pekerjaan di lapangan:

- Laporan harian (`DailyReport`) sebagai wadah satu hari kerja per proyek.
- `ProgressEntry` per `RabItem`: volume periode dan volume kumulatif, `measured_by` dan `verified_by`.
- Foto per progres: foto during dan after wajib pada setiap `ProgressEntry`; foto before wajib hanya pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision` (§7.2).
- Tenaga kerja harian (`ManpowerEntry`) dan pemakaian peralatan (`EquipmentEntry`) per laporan harian.
- Catatan kendala, cuaca, dan instruksi lapangan.

### 6f. Mutu & Lab

Mengelola penjaminan mutu yang dapat menghalangi approval/termin:

- Rencana mutu (`QualityPlan`) per proyek/item.
- Inspeksi/RFI dengan checklist dan berita acara hasil inspeksi.
- Uji lab yang sifatnya **kondisional** — hanya untuk `RabItem` dengan flag `requires_lab_test`:
  - beton: kuat tekan;
  - tanah: compaction/CBR;
  - aspal;
  - agregat.
- Kesesuaian tidak tercapai dicatat sebagai `NonConformance`/NCR dengan tindak lanjut.
- Sertifikat material: SNI dan test certificate dari pabrikan/supplier.

Prinsip domain ini: mutu bukan laporan tambahan. Hasil inspeksi/lab/NCR adalah input gate pada §7.

### 6g. K3/HSE

Mengelola keselamatan kerja:

- Inspeksi keselamatan (`SafetyInspection`).
- Insiden (`Incident`) dan tindak lanjutnya.
- Toolbox meeting.
- Pengecekan APD (alat pelindung diri).
- Status penyelesaian tindak lanjut yang terhubung ke inspeksi/insiden.

### 6h. SDM Lapangan — Batas Tegas

Domain ini **sengaja sempit**. Isinya hanya:

- Absensi pekerja lapangan (`Attendance`).
- Entri upah proyek (`PayrollEntry`) untuk pekerjaan/proyek bersangkutan, dengan nilai manual per entri tanpa perhitungan BPJS/pajak (§14.1).

Domain ini **bukan** HR penuh. Secara eksplisit di luar scope:

- rekrutmen dan seleksi;
- BPJS dan administrasi kepesertaan;
- pajak penghasilan karyawan;
- kontrak kerja, promosi, penilaian kinerja, pelatihan karier;
- portal karyawan umum.

Bila kebutuhan di atas muncul, itu kebutuhan sistem lain/aplikasi lain, bukan perluasan domain ini.

### 6i. Keuangan Proyek

Mengelola uang proyek dan keterkaitannya dengan bukti:

- Invoice/termin per opname yang **approved**, termasuk potongan retensi dan pelepasan retensi bila syarat terpenuhi. Pembayaran termin parsial boleh dicatat; status `Paid` tercapai saat kumulatif tertagih ≥ nilai invoice (§14.1).
- Informasi faktur pajak yang melekat pada invoice terkait.
- Transaksi kas per proyek (`FinancialTransaction`) yang terikat, bila relevan, ke `RabItem`, PO, atau invoice.
- Hutang dagang/AP dan piutang/AR proyek.
- Budget vs actual per `RabItem`; biaya tidak langsung proyek.
- Periode keuangan yang dapat ditutup dan dikunci (§5.6).

Prinsip domain ini: kas tidak pernah berdiri sendiri. Setiap transaksi menjelaskan dari bukti apa ia lahir (opname, PO/penerimaan, atau pos biaya tidak langsung yang alasannya tercatat).

### 6j. Dokumen & Korespondensi

Mengelola arsip resmi proyek (DMS):

- Dokumen terstruktur berversi dengan status (§5.5) melalui `DocumentAttachment`.
- Transmittal (tanda terima/pengiriman dokumen).
- Surat masuk dan surat keluar.
- Register dokumen: daftar terkendali atas dokumen yang diterbitkan, diterima, dan statusnya.

### 6k. Laporan & Dashboard

Turunan baca (read model) dari data operasional, bukan input baru:

- Dashboard direksi dan dashboard proyek.
- Laporan kepada owner.
- Kurva-S rencana vs actual.
- Deviasi jadwal dan deviasi biaya (schedule/cost variance).
- Ekspor Excel dan PDF untuk laporan resmi.

Bobot kurva-S dan deviasi diturunkan dari bobot % dan progres `RabItem` terversion, bukan angka ketik manual yang terpisah.

### 6l. Notifikasi & Integrasi

Mengelola penyampaian informasi dan jembatan ke sistem luar:

- Notifikasi email.
- Gateway WhatsApp yang bersifat modular dan dapat diganti-ganti (swappable) untuk:
  - pengingat/pengejaran SLA approval;
  - peringatan kadaluarsa jaminan (bond).
- Impor/ekspor jurnal dan CSV untuk akuntansi.
- `NotificationLog`: catatan setiap notifikasi yang dikirim, kepada siapa, lewat kanal apa, dan hasilnya.

Gateway WA dipilih sebagai modul terpisah agar vendor/provider dapat diganti tanpa mengubah workflow approval.

### 6m. Platform

Mengelola fondasi aplikasi itu sendiri:

- Pengaturan perusahaan/cabang dan periode.
- Audit log dan penelusurannya (§5.4).
- Backup dan restore (§5.8).
- Pengaktifan/nonaktif pengguna.
- Format dan penanganan mata uang.

---

## 7. Bukti RAB/BOQ dan Gate Pembuktian

Bagian ini adalah jantung blueprint. Tanpa bagian ini, aplikasi hanya akan menjadi CRUD proyek biasa.

### 7.1 Taksonomi bukti

Bukti bukan satu jenis lampiran umum. Setiap bukti terikat pada konteks transaksinya:

| Jenis bukti (konseptual) | Terikat ke |
|---|---|
| Backup kuantitas opname (perhitungan volume) | `RabItem` melalui `ProgressEntry` |
| Foto before | `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision` saja (lihat §7.2) |
| Foto during | `ProgressEntry` (setiap entri) |
| Foto after | `ProgressEntry` (setiap entri) |
| Berita acara opname tertanda | `ProgressEntry`/opname periode |
| Hasil inspeksi/RFI dan checklist | `RabItem`/`ProgressEntry` terkait |
| Hasil uji lab | `RabItem` yang berflag `requires_lab_test` |
| Surat jalan dan bukti penerimaan | `GoodsReceipt`/`PurchaseOrder` |
| Submittal/`MaterialApproval` | Baris MRQ/PR atau PO yang memuat material master berflag kritis (`is_critical`, §6a) — wajib `Approved` sebelum PO terbit; material master non-kritis tidak digate |
| Sertifikat material (SNI/test cert) | Material master/`PurchaseOrder` terkait |
| Opname approved, BA tertanda, checklist berkas termin | `Invoice` (termin) |
| Shop drawing approved | `RabItem` berflag `requires_shop_drawing` |

Secara teknis semua bukti di atas disimpan melalui mekanisme `DocumentAttachment` (§5.5) dengan jenis dan status yang jelas, lalu diikat ke entitas pemiliknya. Uji builder: tidak boleh ada bukti operasional yang hanya berupa file lepas tanpa pemilik dan jenis.

### 7.2 Gate progres/opname

Sebuah `ProgressEntry` (dan opname periodenya — lihat model internalnya di §14.1) **tidak dapat berstatus Approved** kecuali:

1. Ada backup kuantitas opname yang terikat ke `RabItem` berversi yang benar.
2. Ada foto during **dan** foto after yang memenuhi syarat statusnya (berlaku pada setiap `ProgressEntry`).
3. Bila `ProgressEntry` ini adalah entry pertama untuk pasangan `RabItem` + `RabRevision` yang bersangkutan, ada foto before yang memenuhi syarat statusnya; pada entry berikutnya untuk pasangan yang sama, foto before **tidak** wajib — yang wajib hanya during + after sesuai butir 2.
4. Bila `RabItem` berflag `requires_shop_drawing`, shop drawing terkait sudah `Approved` — gate ini diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval (§14.1).
5. Bila `RabItem` berflag `requires_lab_test` dan/atau `requires_qc_inspection`, hasil lab/inspeksi yang disyaratkan sudah ada dan tidak berstatus gagal/NCR terbuka yang memblokir.

Aturan foto before ditegaskan sebagai berikut:

- Foto before **wajib hanya** pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision`. Entry berikutnya untuk pasangan `RabItem` + `RabRevision` yang sama hanya wajib foto during + after.
- Penentuan "entry pertama" memakai prinsip: entry non-rejected pertama (status Submitted ke atas, yaitu `Submitted`/`Approved`) untuk pasangan `RabItem` + `RabRevision` tersebut. Bila entry itu kemudian `Rejected`/`Superseded`, kewajiban before berpindah ke entry pengganti non-rejected berikutnya. Detail implementasi selebihnya adalah wewenang builder.
- Karena pasangan dihitung per `RabRevision`, `RabRevision` baru (mis. hasil VO, §7.4) mempunyai entry pertama baru yang kembali wajib foto before.

Status foto yang memenuhi gate: foto harus menempel pada `ProgressEntry` yang bersangkutan dan berstatus `Submitted` atau `Approved` — foto berstatus `Draft`, `Rejected`, atau `Superseded` tidak memenuhi gate. Approval opname menandai foto-foto yang disyaratkan (during/after pada setiap entry, before pada entry pertama) sebagai `Approved`.

### 7.3 Gate termin

Sebuah `Invoice`/termin **tidak dapat berstatus Paid** kecuali:

1. Termin tersebut lahir dari opname yang sudah `Approved` (§7.2).
2. Ada berita acara (BA) opname/termin yang tertanda.
3. Checklist berkas termin terpenuhi (dokumen-dokumen syarat sesuai ketentuan kontrak proyek bersangkutan).
4. Ketentuan retensi pada kontrak diterapkan: potongan retensi pada termin berjalan, pelepasan hanya bila syarat pelepasan kontrak terpenuhi — dapat lepas sekali di FHO atau bertahap sesuai jadwal per kontrak (§9 alur 7, §14.1).

Pembayaran termin parsial boleh dicatat; status `Paid` tercapai saat kumulatif tertagih ≥ nilai invoice (§14.1).

### 7.4 VO selalu revisi baru

- VO (perubahan lingkup) menghasilkan `RabRevision` baru. Revisi lama tidak pernah ditimpa atau dihapus nilainya.
- Progres yang sudah terjadi tetap berada pada revisi di mana ia dicatat (revisi lama), sehingga histori tidak berubah makna.
- Pekerjaan yang lahir dari VO dicatat pada `RabRevision` baru dan mengalir melalui gate yang sama: backup kuantitas, foto (termasuk foto before pada entry pertama per `RabItem` dalam revisi baru itu, §7.2), dan mutunya.
- Kontrak terkait diperbarui melalui adendum terversi (§6b), sejalan dengan revisi RAB.

Konsekuensi praktis: laporan "progres proyek" pada satu waktu adalah gabungan progres lintas revisi yang berlaku, tetapi setiap angka tetap dapat ditelusuri ke revisi asalnya.

---

## 8. Model Data Tingkat Tinggi

Bagian ini mendeskripsikan entitas dan relasi kunci untuk keperluan desain. Bagian ini **bukan DDL**: nama kolom persis, tipe data, indeks, dan strategi migrasi diserahkan ke builder (§15) selama relasi dan makna berikut dipertahankan.

### 8.1 Entitas backbone

Entitas yang menandai tulang punggung sistem:

- ★ **`Project`** — satu proyek satu kontrak pekerjaan. Atribut konsep: `company`, `branch`, `client`, `contract`, `status`, periode proyek, project manager, dan mata uang proyek. Tanda ★ menandakan entitas yang menjadi akar hampir semua data operasional.

### 8.2 Entitas kontrak dan perencanaan

- `Contract` + `Amendment` (adendum): nilai kontrak, jaminan dan kadaluarsanya, retensi, syarat termin; adendum terversi.
- `RabRevision` + `RabItem`: revisi RAB dan item-itemnya (volume, satuan, harga, bobot %, AHSP, spesifikasi, flag gate).
- `ScheduleTask` / `Milestone`: jadwal, relasi antar-task untuk CPM, tanggal rencana, dan bobot penurun kurva-S. Relasi `ScheduleTask`↔`RabItem` dimodelkan via alokasi bobot, dan kurva rencana disimpan sebagai snapshot per revisi (§14.1).

### 8.3 Entitas pengadaan dan gudang

- `PurchaseRequest` (PR/MRQ), `PurchaseOrder` (material dan subkon), `MaterialApproval` (submittal), `GoodsReceipt`, `StockMovement`, termasuk opname gudang. `MaterialApproval` digate oleh flag `is_critical` pada master material (§6a, §6d): baris MRQ/PR atau PO bermaterial master berflag kritis wajib `MaterialApproval` `Approved` sebelum PO terbit; material master non-kritis tidak digate, dan valuasi stok keluar memakai rata-rata tertimbang dari penerimaan (§14.1).

### 8.4 Entitas pelaksanaan

- `DailyReport`, `ProgressEntry`, `ManpowerEntry`, `EquipmentEntry`.

### 8.5 Entitas mutu, keselamatan, dan SDM lapangan

- `QualityInspection`, `LabTest`, `NonConformance` (NCR), `Safety` (inspeksi/insiden K3), `Attendance`, `PayrollEntry`.

### 8.6 Entitas keuangan

- `FinancialTransaction` (kas proyek), `Invoice` (termin, retensi, informasi faktur pajak), dan turunan AP/AR.

### 8.7 Entitas platform dan tata kelola

- `ApprovalRequest` / `ApprovalStep`: pengajuan dan langkah-langkah approval yang dapat dikonfigurasi.
- `DocumentAttachment`: lampiran polymorphic terstruktur (§5.5).
- `NotificationLog`: catatan notifikasi (§6l).
- `AuditLog`: jejak perubahan append-only (§5.4).
- Entitas master (§6a): `Company`, `Branch`, `User`/`Role`, `Client`, `Supplier`, `Subcontractor`, `Worker`, `Equipment`, `Material` (master material, dengan flag `is_critical` yang wajib diisi eksplisit saat penciptaan dan ditandai/diperbarui peran Engineering), master item pekerjaan/satuan/AHSP, serta data pendukung platform (periode, penomoran, pengaturan mata uang).

### 8.8 Relasi kunci

- Satu `Project` memiliki banyak: kontrak/adendum terkait, revisi RAB, task jadwal, PR/PO, laporan harian, inspeksi, transaksi keuangan, invoice, dan dokumen.
- Semua progres dan biaya operasional **menempel pada `RabItem` berversi** bila transaksinya adalah pekerjaan/material untuk item tertentu. Kas untuk biaya tidak langsung adalah pengecualian yang alasannya dicatat, bukan pengecualian tak terjelaskan.
- `Contract` adalah induk kontraktual `Project`; satu proyek dikerjakan dalam satu kerangka kontrak (dengan adendum-amandemennya).
- `ApprovalRequest` dapat menempel pada banyak jenis subjek (RAB, shop drawing, opname, termin, baris PO yang memuat material master berflag kritis, dan lain-lain) melalui pola polymorphic yang setara dengan `DocumentAttachment`.
- `AuditLog` menempel pada entitas yang berubah tanpa mengubah perilaku entitas itu sendiri.

### 8.9 Yang sengaja tidak ditetapkan di sini

Tipe SQL persis, nama indeks, urutan kolom, dan pemenggalan tabel adalah keputusan builder. Yang tidak boleh berubah adalah: relasi kunci di atas, status-status gate, append-only audit, dan penempelan progres/biaya ke `RabItem` berversi.

---

## 9. Tujuh Alur End-to-End

Setiap alur berikut harus dapat dijalankan ujung-ke-ujung di aplikasi final. Nama status memakai istilah domain, bukan status teknis generik.

### 9.1 Alur 1 — Tender sampai kontrak

1. Proyek/tender dibuat; peserta tender dicatat.
2. Penawaran masuk dan diklarifikasi.
3. Pemenang ditetapkan.
4. Kontrak dibuat dari penawaran pemenang: nilai, jaminan beserta kadaluarsanya, retensi, syarat termin.
5. Proyek operasional lahir dari kontrak tersebut.

### 9.2 Alur 2 — Perencanaan disetujui sebelum kerja

1. `RabRevision` awal disusun dari kontrak dan master AHSP/satuan.
2. Jadwal disusun: task, milestone, relasi CPM, kurva-S rencana dari bobot % (relasi `ScheduleTask`↔`RabItem` via alokasi bobot; kurva rencana disimpan sebagai snapshot per revisi, §14.1).
3. Shop drawing yang diperlukan diajukan dan melalui approval.
4. RAB berstatus `Approved` menjadi syarat pekerjaan terkait boleh mulai dicatat progresnya; untuk item berflag `requires_shop_drawing`, shop drawing terkait harus `Approved` sebelum item tersebut bisa tercatat resmi — gate diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval (§14.1).

Titik kunci: tidak ada pekerjaan yang "resmi" sebelum perencanaannya disetujui.

### 9.3 Alur 3 — Pengadaan sampai gudang

1. Kebutuhan material/jasa diajukan sebagai PR/MRQ per baris material master.
2. Untuk setiap baris yang memuat material master berflag kritis (`is_critical` pada master material, ditandai/diperbarui peran Engineering, §6a), `MaterialApproval`/submittal wajib `Approved` sebelum PO terbit; baris bermaterial master non-kritis tidak digate. Klasifikasi kritis/non-kritis pada master material wajib diisi eksplisit saat penciptaan master — tidak ada default diam-diam — sehingga material belum terdaftar/berklasifikasi tidak dapat lolos tanpa keputusan.
3. PO material/subkon diterbitkan (setelah gate langkah 2 terpenuhi bila barisnya berflag kritis).
4. Material diterima dengan `GoodsReceipt` berdasar surat jalan.
5. Penerimaan menjadi `StockMovement` masuk; pemakaian dan opname gudang tercatat sebagai pergerakan stok.

### 9.4 Alur 4 — Pelaksanaan sampai opname

1. Laporan harian dibuat per hari per proyek.
2. `ProgressEntry` per `RabItem` diisi: volume periode/kumulatif, diukur oleh (`measured_by`) dan diverifikasi oleh (`verified_by`), foto during/after (dan foto before hanya pada entry pertama per `RabItem` dalam satu `RabRevision`, §7.2).
3. Manpower, peralatan, kendala, cuaca, dan instruksi dicatat pada hari yang sama.
4. Pada akhir periode, progres periode dirangkum menjadi opname dan diajukan melalui approval (model internal: entitas pengelompokan opname per periode sebagai subjek approval atas kumpulan `ProgressEntry`, §14.1).
5. Opname `Approved` menjadi dasar termin dan kurva-S actual.

Data lapangan boleh masuk offline melalui PWA dan tersinkron (§10); status approval hanya terjadi di server. Entri offline memakai UUID klien stabil; bila periode sudah terkunci/sudah tersupersede saat sinkron, entri masuk antrean konflik untuk koreksi manual dan tidak pernah menimpa data server (§14.1).

### 9.5 Alur 5 — Mutu sebagai gate termin

1. Inspeksi/RFI dan, bila berflag, uji lab dilakukan untuk item terkait.
2. Hasil gagal dicatat sebagai NCR dengan tindak lanjut; NCR yang memblokir mencegah opname item terkait menjadi `Approved`.
3. Opname approved yang lolos alur 4 diteruskan menjadi dasar invoice.
4. Termin hanya dapat menjadi `Paid` setelah gate §7.3 terpenuhi (BA tertanda + checklist berkas, retensi diterapkan).

### 9.6 Alur 6 — VO di tengah jalan

1. Perubahan lingkup/pekerjaan disepakati dan dituangkan dalam adendum.
2. Dibuat `RabRevision` baru berisi item hasil VO (dan penyesuaian lain yang disepakati).
3. Progres lama tetap pada revisi lama; progres baru pada revisi baru.
4. Pengadaan, pelaksanaan, opname, dan termin untuk item VO mengalir melalui alur 3–5 yang sama dengan buktinya masing-masing.

Tidak ada langkah "edit RAB lama".

### 9.7 Alur 7 — PHO sampai tutup proyek

1. Pekerjaan selesai secara fisik; PHO (serah terima sementara) dicatat.
2. Proyek memasuki masa pemeliharaan dengan sisa retensi masih ditahan sesuai jadwal kontrak.
3. FHO (serah terima akhir) dicatat setelah masa pemeliharaan dan syaratnya terpenuhi.
4. Retensi dilepas sesuai ketentuan kontrak — lepas sekali di FHO atau bertahap (mis. sebagian di PHO) sesuai persen dan checklist per kontrak (§14.1).
5. Dokumen as-built dikumpulkan sebagai dokumen terstruktur berversi.
6. Proyek ditutup dan menjadi **read-only** (§5.7).

---

## 10. Teknologi yang Dipilih

| Lapisan | Pilihan | Alasan ringkas |
|---|---|---|
| Aplikasi utama | Laravel modular monolith | Satu tim, satu deployment, transaksi terkait kuat, ekosistem matang |
| Back-office | Filament | Kantor mengelola kontrak, master, approval, keuangan secara cepat dan konsisten |
| Aplikasi lapangan | PWA | Satu kode web, dapat diakses ponsel, mendukung kamera dan antrean offline |
| Basis data | PostgreSQL | Relasional kuat, mendukung transaksi dan integritas yang dibutuhkan gate |
| Antrean/cache | Redis | Memproses sinkronisasi, notifikasi, pembuatan thumbnail, dan tugas latar |
| Penyimpanan file | S3-compatible (MinIO lokal / cloud S3-compatible) | File besar terpusat di luar database, mudah di-backup dan diskalakan |
| Sinkronisasi lapangan | Offline queue pada PWA, sinkron ke server | Lapangan sinyal buruk tetap dapat mencatat (§3.2) |

### 10.1 Trade-off yang disadari

- **Monolith vs. kemandirian deploy per fitur:** monolith mengorbankan deploy parsial demi konsistensi transaksi. Ini diterima karena transaksi kontraktor memang terkait kuat (§4.2).
- **Filament vs. antarmuka kustom penuh:** Filament mempercepat back-office, tetapi tampilan sangat kustom di masa depan mungkin perlu lapisan presentasi tambahan. Diterima untuk kecepatan dan konsistensi.
- **PWA vs. aplikasi native:** PWA membatasi sebagian kemampuan perangkat dibanding native, tetapi jauh lebih murah dirawat dan cukup untuk kamera, antrean offline, dan formulir lapangan.
- **MinIO sendiri vs. cloud S3:** MinIO memberi kendali penuh di lokal, cloud memberi kemudahan operasional. Keduanya S3-compatible sehingga aplikasi tidak terkunci pada satu penyedia.
- **CPM di aplikasi sendiri vs. library penuh:** perhitungan lintasan kritis tetap harus dapat dijelaskan dan diuji; builder boleh memakai library kecil (§15) asal tidak menyerahkan makna jadwal ke kotak hitam.

### 10.2 Prinsip integrasi

- Antar-modul berkomunikasi melalui service/event domain pemilik (§11).
- Notifikasi WA/email adalah modul yang dapat diganti (§6l), bukan tersebar panggil vendor di seluruh kode.
- Impor/ekspor akuntansi memakai format file (CSV/dst.) dan catatan `NotificationLog`/audit, bukan koneksi langsung wajib ke satu merek software akuntansi.

---

## 11. Struktur Folder per Domain

Struktur berikut adalah struktur tingkat atas yang diharapkan. Nama folder persis dapat menyesuaikan konvensi Laravel/Filament, selama pemisahan per domain dipertahankan.

```text
app/Domains/
  Master/         # 6a company, branch, user/role, client, supplier, subkon, worker, equipment, material (flag is_critical), item/AHSP
  Contract/       # 6b tender, kontrak, adendum/VO
  Engineering/    # 6c RabRevision/RabItem, shop drawing, jadwal/CPM/kurva-S
  Procurement/    # 6d PR/PO, MaterialApproval, GoodsReceipt, StockMovement, hutang
  Field/          # 6e DailyReport, ProgressEntry, Manpower, Equipment
  Quality/        # 6f inspeksi/RFI, LabTest, NCR, sertifikat
  HSE/            # 6g inspeksi keselamatan, insiden, toolbox, APD
  FieldHR/        # 6h HANYA Attendance + PayrollEntry upah proyek
  Finance/        # 6i Invoice/termin, retensi, FinancialTransaction, AP/AR
  Documents/      # 6j DMS, transmittal, surat, register, DocumentAttachment
  Reports/        # 6k dashboard, laporan owner, kurva-S actual, ekspor
  Platform/       # 6m pengaturan, periode, audit, backup, mata uang
  Notifications/  # 6l email, WA gateway modular, impor/ekspor, NotificationLog
```

### 11.1 Isi per domain

Setiap domain minimal memiliki, sesuai kebutuhan domainnya:

- model dan relasinya;
- service yang memegang aturan bisnis domain;
- policy otorisasi (RBAC per proyek/peran);
- test unit/feature domainnya;
- migrasi dan factory bila builder memutuskan menerapkan di fase itu — dengan catatan fondasi §5 tidak boleh ditunda.

### 11.2 Aturan komunikasi antar-modul

- Domain A tidak melakukan query silang bebas ke tabel domain B.
- Kebutuhan lintas domain dipenuhi melalui service publik domain pemilik atau event domain.
- Contoh yang benar secara konseptual: domain Finance meminta status opname approved dari service domain Field/Engineering, bukan menggali tabel progres secara langsung.
- Contoh yang salah: policy/gate termin membaca tabel internal domain lain seolah miliknya sendiri.

---

## 12. Urutan Garap 8 Tahap Internal

Urutan ini adalah urutan **pengerjaan dan pengujian internal**, bukan rencana rilis (§4.1). Setiap tahap memiliki kriteria selesai satu baris. Tahap berikutnya tidak boleh menggantikan kriteria tahap sebelumnya, dan fondasi pada tahap 1 tidak boleh "nanti saja".

### Tahap 1 — Fondasi & master

- Isi: kerangka modular monolith, `company_id`/`branch_id`, RBAC, approval engine (`ApprovalRequest`/`Step`), `AuditLog` append-only, `DocumentAttachment` terstruktur, penomoran dokumen, periode proyek, dan master dasar (§6a, §6m).
- **Kriteria selesai (1 baris):** approval engine, audit sebelum–sesudah, attachment berversi, penomoran, dan RBAC terbukti end-to-end pada data contoh termasuk kasus ditolak dan kasus tanpa hak akses.

### Tahap 2 — Kontrak, RAB, dan jadwal

- Isi: tender sampai kontrak (§6b), `RabRevision`/`RabItem` berversi dengan flag gate, jadwal task/milestone, kurva-S rencana dari bobot %.
- **Kriteria selesai (1 baris):** kurva-S rencana dan lintasan kritis terhitung benar dari data contoh RAB/jadwal multi-item.

### Tahap 3 — Dokumen & engineering/DMS

- Isi: DMS terstruktur (§6j), register/transmittal/surat, shop drawing berversi sebagai gate (§6c).
- **Kriteria selesai (1 baris):** dokumen dapat diterbitkan, disubmit, di-approve/ditolak, dan disupersede dengan histori revisi yang utuh.

### Tahap 4 — Pengadaan & gudang

- Isi: PR/MRQ, `MaterialApproval` sebagai gate PO untuk baris bermaterial master berflag kritis (§6a, §6d), PO, `GoodsReceipt` + surat jalan, `StockMovement` + opname gudang (§6d).
- **Kriteria selesai (1 baris):** satu rantai PR → submittal → PO → penerimaan → stok masuk terbukti tanpa jalan pintas yang melewati gate submittal untuk material master berflag kritis, dan material master non-kritis terbukti tidak digate.

### Tahap 5 — PWA lapangan sampai opname approved

- Isi: PWA offline queue + kamera, laporan harian, `ProgressEntry`, foto during/after pada setiap entry dan foto before hanya pada entry pertama per `RabItem` dalam satu `RabRevision`, manpower/equipment, sinkronisasi, opname periode sampai `Approved` (§6e, §7.2).
- **Kriteria selesai (1 baris):** laporan lapangan dibuat offline, tersinkron tanpa dobel, dan opname tanpa foto during/after — atau entry pertama tanpa foto before — tidak dapat di-approve.

### Tahap 6 — Mutu/lab, K3, dan SDM lapangan

- Isi: QualityPlan, inspeksi/RFI, `LabTest` kondisional per flag, NCR, sertifikat (§6f); K3 (§6g); `Attendance` + `PayrollEntry` (§6h).
- **Kriteria selesai (1 baris):** item berflag lab/QC dengan hasil/NCR yang memblokir terbukti tidak dapat melewati gate opname/termin.

### Tahap 7 — Keuangan proyek

- Isi: invoice/termin dari opname approved, retensi potong/lepas, faktur pajak info, `FinancialTransaction` terikat, AP/AR, budget vs actual per `RabItem`, biaya tidak langsung, tutup periode (§6i).
- **Kriteria selesai (1 baris):** termin yang terbayar selalu tertelusur ke opname approved, dan total budget–actual per `RabItem` cocok dengan kas yang tercatat padanya.

### Tahap 8 — Laporan, notifikasi, dan hardening

- Isi: dashboard direksi/proyek, laporan owner, kurva-S rencana vs actual, deviasi jadwal/biaya, ekspor Excel/PDF (§6k); email + WA modular untuk SLA approval dan kadaluarsa jaminan (§6l); hardening keamanan dan backup/restore (§5.8, §13).
- **Kriteria selesai (1 baris):** ketujuh alur §9 lulus sebagai uji end-to-end dan restore dari backup terbukti mengembalikan data dan file yang dapat dipakai.

---

## 13. Risiko dan Mitigasi

| Risiko | Dampak bila terjadi | Mitigasi yang dikunci blueprint |
|---|---|---|
| Scope creep | Blueprint berubah diam-diam, fondasi rusak, rombak di tengah | Blueprint ini terkunci; perubahan apa pun tertulis dan merevisi dokumen ini, termasuk alasan dan dampaknya; non-goals §2.2 adalah pagar scope |
| Migrasi data dari Excel/manual | Data awal RAB/master kacau masuk sistem dan merusak semua turunan | Template impor tervalidasi per jenis data, laporan baris gagal yang dapat diperbaiki, hasil impor teraudit, dan impor tidak melewati aturan validasi yang sama dengan input manual |
| Adopsi lapangan rendah | Lapangan kembali ke kertas/pesan; data sistem basi | PWA minimal yang fokus: kamera, formulir singkat, antrean offline yang jelas status sinkronnya; fitur lapangan tidak dibuat menyerupai back-office |
| Performa file/dokumen | Kantor dan lapangan lambat, foto gagal tampil/unggah | Object storage terpusat, kompresi foto, thumbnail, dan unggahan tidak memblokir pencatatan offline; file asli tetap disimpan |
| Keamanan dan kebocoran data proyek | Data kontrak/keuangan terekspos, approval dipalsukan | RBAC per proyek/peran (§5.3), HTTPS untuk seluruh akses, backup terenkripsi, dan audit atas tindakan sensitif |
| VO di tengah proyek | Histori RAB/progres rusak, termin salah dasar | VO selalu `RabRevision` baru tanpa menimpa lama (§7.4) |
| Sinyal buruk lapangan | Laporan hilang atau dobel saat sinkron | Offline queue PWA dengan identitas entri yang stabil (UUID klien stabil) dan sinkronisasi idempotent (§10); entri untuk periode yang sudah terkunci/tersupersede saat sinkron masuk antrean konflik untuk koreksi manual dan tidak pernah menimpa data server, approval hanya di server (§14.1); status sinkron terlihat oleh pengguna |
| Backup tidak pernah teruji | Saat bencana, restore gagal | Uji restore berkala adalah kriteria selesai tahap 8 dan bagian operasional platform (§5.8) |

---

## 14. Keputusan User yang Sudah Disetujui (8 Butir)

Delapan butir berikut adalah keputusan user yang menjadi dasar dokumen ini. Butir-butir ini diringkas dari persetujuan yang diberikan pada percakapan perancangan; bila ada dugaan perbedaan dengan catatan pribadi user, dokumen tertulis inilah yang dipakai builder sebagai acuan bersama sampai direvisi tertulis.

1. **Satu aplikasi penuh, lama tidak apa-apa.** Bukan MVP separuh dan bukan rilis v1/v2 separuh; blueprint dikunci penuh terlebih dahulu (§4.1).
2. **Arsitektur modular monolith, bukan microservice.** Satu aplikasi Laravel per domain internal (§4.3, §11).
3. **Tender termasuk scope.** Peserta, penawaran, klarifikasi, dan pemenang termasuk sebelum kontrak (§6b, alur 1 §9.1).
4. **Multi-perusahaan/multi-cabang disiapkan sejak awal.** `company_id`/`branch_id` ada sejak model data pertama, walau pemakaian awal satu perusahaan; ini fondasi data, bukan SaaS billing (§5.2).
5. **SDM lapangan hanya absensi + upah proyek.** Bukan HR penuh, bukan BPJS, bukan pajak, bukan rekrutmen (§6h).
6. **Lab bersifat kondisional.** Uji lab hanya berjalan untuk `RabItem` yang berflag `requires_lab_test`; jenis uji mengikuti karakter itemnya (§6f).
7. **VO tidak pernah menimpa RAB lama.** VO menghasilkan `RabRevision` baru; progres lama tetap di revisinya (§7.4).
8. **Gate bukti mengikat.** Progres tidak `Approved` tanpa backup kuantitas + foto during/after (+ foto before hanya pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision`; + lab/QC bila berflag); termin tidak `Paid` tanpa opname approved, BA tertanda, dan checklist berkas (§7.2–§7.3). Audit append-only dan backup teruji restore sama mengikatnya (§5.4, §5.8).

Butir 8 sengaja memuat seluruh rantai bukti dalam satu keputusan karena memisahkannya menjadi persetujuan terpisah berisiko salah satu mata rantai dilonggarkan tanpa sadar.

### 14.1 Keputusan builder-check — Oscar, 2026-12-12

Butir-butir berikut adalah keputusan Oscar/builder dari builder check tanggal 12 Desember 2026 — bukan keputusan user pada §14 di atas. Butir ini terikat oleh batas §15, dan rujukannya tersebar dari §5–§13 dan §17 sebagaimana ditandai.

1. Jadwal pelepasan retensi per kontrak mendukung lepas sekali di FHO maupun bertahap (mis. sebagian di PHO); persen & syarat checklist pelepasan diisi per kontrak saat kontrak dibuat.
2. Format nomor dokumen memakai generator bertemplate per perusahaan/cabang×proyek×jenis×tahun; format default pilihan builder dan dapat diganti sebagai konfigurasi tanpa rombak skema.
3. Skema fisik (nama tabel/kolom/tipe/indeks), representasi CPM, library PDF/Excel/thumbnail, detail UI, vendor WA/email, dan strategi operasional backup adalah wewenang builder dalam batas §15; backup tetap terjadwal, terenkripsi, teruji restore, dan file di S3-compatible bukan blob DB.
4. Gate shop drawing diperiksa saat `ProgressEntry` diajukan dan diperiksa ulang saat approval; item berflag `requires_shop_drawing` tidak bisa tercatat resmi sebelum shop drawing `Approved`.
5. Model opname internal memakai entitas pengelompokan opname per periode sebagai subjek approval atas kumpulan `ProgressEntry`; perilaku ke pengguna tetap sama.
6. Kurva-S: relasi `ScheduleTask`↔`RabItem` dimodelkan via alokasi bobot; kurva rencana disimpan sebagai snapshot per revisi agar VO tidak menulis ulang baseline lama.
7. Konflik sinkronisasi PWA: entri offline memakai UUID klien stabil; bila periode sudah terkunci/sudah tersupersede saat sinkron, entri masuk antrean konflik untuk koreksi manual, tidak pernah menimpa data server; approval hanya di server.
8. Pembayaran termin parsial boleh dicatat; status `Paid` tercapai saat kumulatif tertagih ≥ nilai invoice.
9. Valuasi stok keluar memakai rata-rata tertimbang dari penerimaan.
10. `PayrollEntry` memakai nilai manual per entri, tanpa hitung BPJS/pajak.
11. Kurs multi-mata-uang memakai snapshot pada transaksi.
12. Seed peran awal generik (Direksi, PM, pelaksanaan/site, QC, logistik/gudang, keuangan, SDM lapangan, K3) dapat di-remap admin karena approval configurable; status proyek diturunkan dari alur §9.

---

## 15. Bagian yang Terserah Builder

Bagian berikut adalah kebebasan builder. Kebebasan ini hanya sah selama tidak mengubah keputusan fondasi §5, gate §7, peta domain §6, dan alur §9. Keputusan builder-check Oscar pada §14.1 adalah pelaksanaan wewenang builder pada bagian ini (dan untuk hal yang diatur keduanya, §14.1 yang lebih spesifik yang diikuti).

- Detail skema fisik: nama tabel/kolom persis, tipe data, indeks, dan strategi migrasi.
- Format string penomoran dokumen yang dihasilkan generator §5.6, selama sifat per-perusahaan/proyek/jenis/tahun dan keunikan nomor dipertahankan (format default pilihan builder, dapat diganti sebagai konfigurasi tanpa rombak skema, §14.1).
- Nama class, namespace, dan naming internal lain, selama struktur per domain §11 dipertahankan.
- Library kecil pendukung, misalnya pembangkit PDF/Excel, kompresi/ thumbnail foto, dan perhitungan CPM — selama aturan bisnis tetap milik aplikasi dan dapat diuji.
- Struktur dan cakupan test di luar yang diwajibkan kriteria tahap §12.
- Pilihan vendor/penyedia gateway WhatsApp dan email pada modul §6l, selama antarmuka modularnya swappable.
- Strategi operasional backup (retensi salinan, lokasi, jadwal persis), selama backup DB+file terjadwal, terenkripsi, teruji restore, dan file di S3-compatible bukan blob DB (§14.1).
- Pilihan representasi jaringan CPM, selama lintasan kritis dan kurva-S dapat dihitung dan diaudit dari data yang sama.
- Detail UI: susunan halaman Filament, komponen PWA, dan wording antarmuka, selama status gate dan status sinkron dapat dipahami pengguna lapangan.

### 15.1 Yang bukan terserah builder

- Menghapus gate §7 atau menjadikannya opsional tanpa ubahan blueprint tertulis.
- Menggabungkan/memecah domain §6 dengan cara yang menghilangkan tanggung jawab domain tersebut.
- Menunda `company_id`/`branch_id`, audit, attachment terstruktur, atau penomoran ke "tahap perbaikan nanti".
- Menyimpan file hanya di disk server lokal tanpa object storage terpusat yang direncanakan (§5.8, §10).
- Mengubah VO menjadi edit-in-place atas `RabRevision` lama.

---

## 16. Langkah Setelah Dokumen Ini

Urutan tindak lanjut sesudah dokumen ini disetujui sebagai blueprint tertulis:

1. **Builder check oleh subagent reviewer.** Seorang reviewer yang tidak menulis implementasi memeriksa dokumen ini terhadap kelengkapan keputusan §5, §6, §7, §9, dan §12.
2. **Perbaikan hasil review.** Temuan ambigu/bolong diperbaiki pada dokumen ini, bukan dijawab lisan. Bila temuan menyentuh keputusan user, temuan itu ditandai sebagai pertanyaan yang menjadi milik user (butir 3).
3. **Persetujuan akhir user bila ada pertanyaan 'theirs'.** Pertanyaan yang jawabannya adalah milik user (keputusan bisnis di luar §14–§15) diajukan kepada user dan jawabannya ditulis kembali ke dokumen ini sebelum rencana dibuat. Pertanyaan teknis yang masuk §15 dijawab builder sendiri tanpa mengganggu user.
4. **`writing-plans`.** Setelah reviewer bersih dan pertanyaan milik user tuntas, builder menyusun rencana implementasi tahap per tahap mengikuti §12, dengan test dan kriteria selesai per tahap.

Tidak ada kode aplikasi yang ditulis atas dasar dokumen ini sebelum langkah 1–3 selesai.

---

## 17. Kriteria "Selesai" pada Tingkat Sistem

Aplikasi dianggap memenuhi blueprint ini bila seluruh pernyataan berikut benar secara bersamaan:

1. Ketujuh alur §9 dapat dijalankan ujung-ke-ujung pada data contoh multi-proyek tanpa intervensi di luar aplikasi.
2. Setiap progres `Approved` dapat ditelusuri ke `RabItem` berversi, backup kuantitas, foto during/after (dan foto before pada `ProgressEntry` pertama per `RabItem` dalam satu `RabRevision`), dan hasil lab/QC bila berflag.
3. Setiap termin `Paid` dapat ditelusuri ke opname approved, BA tertanda, checklist berkas, dan penerapan retensi yang benar.
4. VO yang dimasukkan di tengah proyek menghasilkan revisi baru dan tidak mengubah angka/histori revisi sebelumnya.
5. Kurva-S rencana vs actual serta deviasi jadwal/biaya terhitung dari bobot dan progres yang sama dengan opname — tidak ada angka laporan karangan.
6. Pengguna tanpa hak pada proyek/peran yang bersangkutan tidak dapat melihat atau menyetujui data proyek tersebut.
7. Audit log menunjukkan nilai sebelum–sesudah untuk perubahan penting, termasuk approval, penolakan, impor, dan sinkronisasi.
8. Laporan lapangan dapat dibuat offline dan tersinkron tanpa duplikasi.
9. Proyek tutup tidak lagi dapat diubah secara operasional.
10. Restore dari backup menghasilkan aplikasi yang dapat dipakai dan berkas-berkasnya dapat dibuka kembali.

Bila satu saja butir di atas tidak terpenuhi, aplikasi belum selesai menurut blueprint ini — sekalipun seluruh halaman terlihat jadi.

---

*Akhir dokumen. Perubahan terhadap dokumen ini dilakukan tertulis dengan menaikkan nomor versi dan mencatat alasannya; tidak ada perubahan blueprint yang sah melalui kesepakatan lisan atau pesan singkat.*
