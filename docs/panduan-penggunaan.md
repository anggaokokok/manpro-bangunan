# Panduan Penggunaan ManPro

> **Untuk siapa:** pengguna lapangan dan kantor yang memakai ManPro sehari-hari —
> tim pengadaan, pelaksana/site, quality control, K3, SDM, keuangan, dan direksi.
> Panduan ini ditulis dengan bahasa sehari-hari; istilah teknis hanya dipakai
> bila memang tertulis persis seperti itu di layar (kode ditampilkan apa adanya
> di dalam tanda petik).
>
> **Versi aplikasi:** dokumen ini mengikuti `master` saat dokumen ditulis
> (15 Desember 2026). Teks menu dan kode pesan selalu dikutip apa adanya dari
> aplikasi; penjelasan di kalimat boleh berbahasa bebas.
>
> **Kembali ke:** [README](../README.md) · Mulai cepat instalasi ada di README.

## Daftar isi

1. [Pendahuluan](#1-pendahuluan)
2. [Peta menu](#2-peta-menu-10-grup)
3. [Fondasi proyek: Draft → Active → Closed](#3-fondasi-proyek-draft--active--closed)
4. [Alur 1 — Tender → Kontrak](#4-alur-1--tender--kontrak)
5. [Alur 2 — Perencanaan (RAB, jadwal, kurva, gambar)](#5-alur-2--perencanaan)
6. [Alur 3 — Pengadaan → Gudang](#6-alur-3--pengadaan--gudang)
7. [Alur 4 — Lapangan → Opname (termasuk PWA offline)](#7-alur-4--lapangan--opname)
8. [Alur 5 — Mutu, K3, dan SDM](#8-alur-5--mutu-k3-dan-sdm)
9. [Persetujuan (approval)](#9-persetujuan-approval)
10. [Alur 6 — Perubahan Kontrak (VO)](#10-alur-6--perubahan-kontrak-vo)
11. [Alur 7 — Termin dan keuangan](#11-alur-7--termin-dan-keuangan)
12. [Alur 8 — Penutupan proyek (PHO/FHO)](#12-alur-8--penutupan-proyek-phofho)
13. [Dokumen dan audit](#13-dokumen-dan-audit)
14. [Laporan dan ekspor](#14-laporan-dan-ekspor)
15. [Walkthrough data demo (±25 menit)](#15-walkthrough-data-demo--25-menit)
16. [Troubleshooting: arti kode pesan dan tindakan Anda](#16-troubleshooting)

---

## 1. Pendahuluan

**ManPro** adalah aplikasi manajemen proyek kontraktor: tender dan kontrak,
rencana anggaran biaya (RAB), jadwal dan kurva-S, pengadaan dan gudang,
laporan lapangan dan opname progres, mutu/K3/SDM, termin (invoice) dan kas,
sampai laporan owner dan penutupan proyek.

Ada **dua jalur masuk**:

| Jalur | Alamat | Untuk siapa |
|---|---|---|
| Panel back-office | `/admin` (halaman login `/admin/login`) | Kantor: direksi, PM, dan semua staf yang bekerja dari menu per grup di Bab 2 |
| PWA lapangan | `/field/capture` | Petugas lapangan di HP: mencatat laporan harian **tanpa sinyal**, lalu mengirimnya saat ada sinyal |

Halaman PWA **tidak punya login sendiri**: buka `/field/capture` dan Anda akan
diarahkan ke login panel bila belum masuk. Setelah login panel sekali, halaman
tangkap bisa dipasang di layar utama HP ("tambah ke layar utama" dari browser)
dan dipakai berulang kali secara offline.

### Sembilan peran kanonis

Setiap pengguna memiliki satu peran utama:

1. **Direksi** — pimpinan; melihat dashboard dan menyetujui/menolak pengajuan.
2. **Project Manager** — pemilik proyek; luas di menu proyek, kontrak, jadwal, dan laporan.
3. **Pelaksanaan/Site** — pelaksana lapangan; laporan harian, progres, opname, absensi.
4. **Quality Control** — mutu; inspeksi, uji lab, dan NCR.
5. **K3** — keselamatan; inspeksi keselamatan, insiden, toolbox meeting.
6. **Logistik/Gudang** — pengadaan dan stok: permintaan pembelian, PO, penerimaan, opname gudang.
7. **Keuangan** — kas, invoice/termin, pembayaran hutang dan upah, ekspor.
8. **SDM Lapangan** — absensi dan payroll/upah pekerja.
9. **Engineering** — RAB, jadwal, kurva, dan gambar teknis.

### Fakta jujur soal izin (RBAC) — baca ini dulu

Izin di ManPro dikelola per **peran** dan per **pengguna**, dan ada fakta
penting yang sering mengejutkan pengguna baru:

- Perintah bawaan `php artisan migrate --seed` hanya membuat peran **Direksi**
  dengan **seluruh katalog izin**, plus satu akun admin fondasi (Bab 15).
- Sembilan peran lain setelah seed polos hanya membawa **satu izin**:
  `approvals.requests.approve` (bisa menyetujui/menolak pengajuan yang
  dialamatkan ke perannya, bila rantai persetujuannya memang berisi peran itu).
- Artinya: pengguna baru non-Direksi **tidak otomatis bisa membuka menu**
  Filament. Admin/adiministrator memetakan izin per peran (menu
  `Permissions` pada resource `Roles` di grup **Platform & Sistem**), atau
  memberi izin langsung per pengguna.
- **Akun demo** (`db:seed --class=DemoDataSeeder`, lihat Bab 15) sudah dibekali
  **izin langsung per pengguna** sesuai domainnya — itulah sebabnya akun demo
  bisa langsung membuka menu sesuai bidangnya tanpa menunggu pemetaan peran.
  Peran kanonisnya tetap sama; yang ditambah adalah izin langsungnya.

### Scope company dan branch (pemisahan data)

Data selalu milik satu **company** (perusahaan) dan boleh terikat satu
**branch** (cabang):

- Pengguna **platform** (tanpa company) melihat semua company.
- Pengguna terikat company hanya melihat data **company-nya sendiri**.
- Pengguna terikat cabang hanya melihat data cabangnya, ditambah data level
  company (branch kosong).
- Menulis data (aksi simpan, submit, setujui) selalu diperiksa ketat terhadap
  scope ini: Anda tidak bisa menyimpan data milik company/cabang lain.

---

## 2. Peta menu (10 grup)

Menu panel tersusun dalam 10 grup persis berikut. Teks menu di bawah dikutip
**apa adanya dari layar** — yang berlabel khusus dituliskan apa adanya, sisanya
label bawaan turunan nama resource (mis. `Projects`, `Contracts`, `Invoices`).

### 1. Platform & Sistem

`Companies` · `Branches` · `Users` · `Roles` · `Approval Requests` ·
`Approval Chain Configs` · `Approval Delegations` · `Audit Logs` ·
`Document Number Templates` · `Project Periods` · `Notification Logs`

Isi administrasi: perusahaan/cabang/pengguna/peran, inbox persetujuan beserta
konfigurasi rantainya dan delegasinya, jejak audit, template penomoran
dokumen, periode proyek (buka/tutup), dan log notifikasi.

### 2. Master Data

`Clients` · `Suppliers` · `Subcontractors` · `Workers` · `Equipment` ·
`Units` · `Material Categories` · `Materials` · `Work Item Categories` ·
`Work Items`

Data induk yang dipakai semua alur: pemberi kerja, pemasok, subkontraktor,
pekerja, peralatan, satuan (`Units`), kategori dan item material, kategori dan
item pekerjaan (template AHSP/`Work Items`).

### 3. Proyek & Kontrak

`Projects` · `Contracts` · `Contract Amendments` · `Tenders` · `Tender Bids` ·
`Tender Clarifications`

Lokasi proyek dan kontraknya, perubahan kontrak, serta seluruh proses tender.

### 4. Engineering — RAB, Jadwal & Gambar

`Rab Revisions` · `Rab Items` · `Schedule Tasks` · `Schedule Milestones` ·
`Schedule Task Dependencies` · `Schedule Task Rab Allocations` ·
`Schedule Curve Points` · `Shop Drawing` · `Spesifikasi Teknis`

Perencanaan: revisi RAB dan itemnya, jadwal beserta milestone, dependensi dan
alokasi bobot ke task, titik kurva-S rencana, gambar kerja (`Shop Drawing`),
dan spesifikasi teknis.

### 5. Dokumen & Korespondensi

`Bukti Lampiran` · `Register Dokumen` · `Document Transmittals` ·
`Project Correspondences`

Empat menu ini sama-sama menampilkan berkas (`DocumentAttachment`), tetapi
**tujuannya berbeda** (Bab 13): `Bukti Lampiran` untuk mengelola berkas per
subjek, `Register Dokumen` untuk melihat register berkas per proyek.

### 6. Pengadaan & Gudang

`Purchase Requests` · `Material Approvals` · `Purchase Orders` ·
`Stock Movements` · `Goods Receipts` · `Stock Opnames`

Rantai belanja sampai stok: permintaan pembelian, submittal/approval material,
PO, mutasi stok, penerimaan, dan opname **gudang**.

### 7. Lapangan & Progres

`Daily Reports` · `Progress Entries` · `Opname Periods` · `Konflik Sinkronisasi`

Catatan lapangan dari panel, kelompok opname progres, dan antrean konflik dari
sinkronisasi PWA.

### 8. Mutu, K3 & SDM

`Quality Plans` · `Quality Inspections` · `Lab Tests` · `Non Conformances` ·
`Safety Inspections` · `Incidents` · `Toolbox Meetings` · `Attendances` ·
`Payroll Entries`

Rencana mutu, inspeksi dan uji lab, NCR, keselamatan kerja, absensi, dan upah.

### 9. Keuangan

`Payables` · `Financial Transactions` · `Invoices`

Hutang supplier dan subkontraktor (lahir otomatis dari penerimaan/sertifikasi,
**bukan** dibuat manual), buku kas proyek, dan invoice/termin.

### 10. Laporan & Analisis

`Budget vs Aktual` · `Kurva-S` · `Laporan Owner`

Tiga halaman baca (tidak menulis data) berisi perbandingan anggaran-aktual,
kurva deviasi rencana vs aktual, dan laporan formal untuk owner — lihat Bab 14.
Dashboard direksi di `/admin` bukan menu grup; ia adalah halaman muka panel.

---

## 3. Fondasi proyek: Draft → Active → Closed

Semua alur lain hidup di dalam sebuah proyek, jadi fondasi statusnya dibaca
dulu. Status proyek hanya **tiga**: `Draft`, `Active`, `Closed`.

- **Membuat proyek:** menu `Projects` → buat. Proyek baru berstatus `Draft`.
- **Mengaktifkan:** tombol **`Aktifkan`** pada proyek Draft → `Active`.
  Transisi ini hanya sah dari Draft; proyek yang sudah bukan Draft tidak bisa
  "diaktifkan" ulang (pesan `PROJECT_STATUS_INVALID_TRANSITION`).
- **Menutup:** tombol **`Tutup`**.
  - Proyek `Draft` bisa ditutup langsung secara sederhana.
  - Proyek `Active` **tidak bisa ditutup begitu saja**: tombol yang sama
    menegakkan prasyarat final yang persis sama dengan penutupan resmi
    Bab 12 (FHO tercatat, berita acara FHO lolos gate, tidak ada NCR Open,
    as-built terunggah, sisa retensi tepat `0.00`). Tombol generik ini
    **bukan jalan pintas**.
- **Setelah `Closed`:** proyek menjadi **read-only**. Hampir semua penulisan
  baru (laporan, progres, kas, lampiran, dsb.) ditolak dengan kode
  `PROJECT_CLOSED`. Bacaan historis (laporan, kurva, dashboard histori) tetap
  bisa dibuka.

---

## 4. Alur 1 — Tender → Kontrak

1. **Membuat tender:** `Tenders` → buat dengan status `Open`, isi klien,
   estimasi, mata uang, dan batas penyerahan (`submission_deadline`).
2. **Peserta & penawaran:** peserta tender dicatat di dalam form tender;
   penawaran masuk melalui `Tender Bids`. Tiap bid memiliki peserta, nominal,
   mata uang, dan waktu penyerahan.
3. **Klarifikasi:** pertanyaan/jawaban tercatat di `Tender Clarifications`.
   Statusnya `Open`, lalu `Answered` setelah dijawab dan diberi tanggal
   klarifikasi (`clarified_at`). Bid yang sudah masuk tidak mengubah tender
   yang sudah `Awarded`/`Cancelled`.
4. **Award:** tombol **`Award Pemenang`** memilih satu bid pemenang. Seketika:
   - tender yang sama berubah menjadi `Awarded` dan bid pemenang ditandai
     (`is_winner`);
   - aplikasi **melahirkan `Project` baru berstatus `Draft`** dan
     **`Contract` berstatus `Active`** yang tertaut ke tender dan bid pemenang
     (nilai kontrak, retensi, jadwal pelepasan retensi, syarat termin diambil
     dari form award).
5. **Lengkapi kontrak:** di `Contracts` lengkapi nomor kontrak, nilai,
   **jaminan beserta tanggal kadaluarsanya**, persentase retensi, dan jadwal
   pelepasan retensi (mis. tahap `PHO` dan `FHO` beserta persennya).
   - Kontrak yang dibuat **manual** (bukan dari award) mulai dari `Draft`;
     aktifkan lewat aksi aktivasi kontrak (`Draft` → `Active`).
   - Kontrak hasil award langsung `Active`. Nilai kontrak berjalan
     (`current value`) = nilai asal **ditambah** semua amendment berstatus
     `Approved` (Bab 10); nilai asal tidak pernah ditulis ulang.
6. **Aktifkan proyeknya:** proyek hasil award masih `Draft` — aktifkan dengan
   **`Aktifkan`** (Bab 3) sebelum pekerjaan/progres dicatat sebagai proyek aktif.

---

## 5. Alur 2 — Perencanaan

### Material dan item pekerjaan

- Di `Materials`, material dapat ditandai **`is_critical`** secara eksplisit
  (kolom "kritikal"). Material kritis nantinya wajib melewati persetujuan
  submittal sebelum bisa dipesan pada PO (Bab 6).
- `Work Items` adalah template pekerjaan beserta satuan dan kategorinya.

### RAB: revisi dan item berbobot

1. Buat `Rab Revisions` baru (mulai dari `Draft`; nomor revisi per proyek).
2. Isi `Rab Items` di dalam revisi: kode, nama, **volume**, **satuan** dan
   **harga satuan**, serta **bobot (%)**. Bobot seluruh item pada satu revisi
   harus berjumlah **100%**; sistem menghitung ulang bobot dari nilai
   (volume × harga satuan) terhadap total revisi.
3. Tiga bendera pada item menentukan gate berikutnya:
   - `requires_shop_drawing` — item wajib shop drawing sebelum progresnya disetujui.
   - `requires_lab_test` — item wajib uji lab untuk progres terkait.
   - `requires_qc_inspection` — item wajib inspeksi mutu.
4. Penjadwalan (di revisi yang sama): `Schedule Tasks` (tanggal rencana,
   durasi, status `Planned`), `Schedule Milestones`, `Schedule Task Dependencies`
   (hubungan antar-task, mis. finish-to-start), dan
   `Schedule Task Rab Allocations` (alokasi porsi bobot item ke task).
5. **Hasilkan kurva rencana:** dari revisi, jalankan pembuatan kurva agar
   snapshot titik rencana tersimpan ke `Schedule Curve Points`. Snapshot ini
   yang nanti dibandingkan dengan aktual di halaman `Kurva-S` (Bab 14).
   Alokasi tidak lengkap atau total bobot bukan 100% membuat pembuatan kurva
   ditolak.
6. **Shop Drawing** (menu `Shop Drawing`, daftar khusus berkas bertipe
   `shop_drawing`): untuk item berflag, unggah gambar kerja lalu ajukan
   persetujuan (`submitForApproval`). Hanya berkas berstatus `Submitted`/
   `Approved` yang lolos gate progres.

### Status revisi

Alur revisi: `Draft` → `Submitted` → `Approved` atau `Rejected`
(pengajuan dan keputusan lewat rantai approval, Bab 9). Revisi yang sudah
`Approved` **dibekukan** (itemnya tidak bisa diubah lagi). Bila revisi baru
disetujui, revisi `Approved` lama berubah menjadi `Superseded` — pada satu
proyek **tepat satu** revisi `Approved` berjalan yang dipakai seluruh laporan
(budget vs aktual dan kurva-S selalu membaca revisi berjalan itu).

---

## 6. Alur 3 — Pengadaan → Gudang

1. **Permintaan:** `Purchase Requests` → isi baris material/kuantitas/tanggal
   perlu, lalu **submit**: `Draft` → `Submitted`. (Tidak ada hapus permanen;
   arsip memakai pembatalan.)
2. **Material kritis wajib approval dulu:** untuk baris material bertanda
   kritikal, buat submittal di `Material Approvals`, lampirkan sertifikat
   material, lalu ajukan: `Draft` → `Submitted` → `Approved`/`Rejected`
   (rintai approval `material_approval`, Bab 9). PO material kritis tidak
   boleh terbit sebelum approval ini `Approved`
   (diperiksa ulang saat PO diterbitkan).
3. **PO:** `Purchase Orders` → `Draft` → tombol **issue**: `Issued`.
   Penerbitan memeriksa ulang gate material kritis dan menyimpan **snapshot
   kurs** ke mata uang proyek saat itu (angka lama tidak berubah walau kurs
   bergerak). PO dibatalkan lewat cancel, bukan dihapus.
4. **Penerimaan:** `Goods Receipts` → isi baris penerimaan terhadap PO →
   **confirm**: `Draft` → `Confirmed`. Pada saat confirm inilah
   **hutang (`Payables`) lahir otomatis** — hutang tidak pernah dibuat manual
   dari UI. Nilai hutang mengikuti jumlah yang diterima × harga PO.
5. **Stok:** setiap pergerakan tercatat sebagai baris ledger `Stock Movements`
   (`in` masuk, `out` keluar ke item RAB, `adjustment` penyesuaian). Ledger
   bersifat append-only: tidak ada edit/hapus baris.
6. **Opname gudang:** `Stock Opnames` adalah hitung fisik **stok gudang**
   (beda dari opname *progres* di Bab 7): catat hasil hitung per material,
   lalu **finalize** (`Draft` → `Finalized`) bila selisih.
7. **Hutang:** menu `Payables` di grup **Keuangan** (Bab 11): status
   `Open` → `PartiallyPaid` → `Paid` mengikuti pembayaran kas. Sisa hutang
   tampil di dashboard sebagai hutang belum dibayar.

---

## 7. Alur 4 — Lapangan → Opname

Ada dua jalur mencatat pekerjaan yang **bermuara ke data yang sama**.

### Jalur panel (online)

1. `Daily Reports` — laporan harian per proyek/tanggal. Alur status:
   `Draft` → **submit** → `Submitted`; status `Locked` terjadi kondisional
   ketika laporan ikut terkunci oleh finalisasi opname yang Approved.
2. `Progress Entries` — catatan progres per item RAB di dalam laporan harian,
   dengan bukti berkas:
   - `backup_quantity` selalu diminta,
   - `photo_during` dan `photo_after` selalu diminta,
   - `photo_before` **hanya wajib pada entry pertama** untuk satu item pada
     satu revisi berjalan (entry berikutnya tidak perlu before lagi).
   - Berkas hanya lolos gate bila status lampirannya `Submitted`/`Approved`.
   Deliver status entry: `Draft` → `Submitted` → `Approved`.
3. `Opname Periods` — kelompok opname untuk satu periode (mis. bulanan).
   Alurnya: buat kelompok (Draft) → masukkan entry progres → **submit approval**
   → checker menyetujui/menolak (Bab 9):
   - `Approved`: seluruh entry di dalamnya menjadi `Approved`, dan jumlah
     kumulatifnya menjadi progres resmi yang dipakai kurva-S, budget vs aktual,
     dan dasar invoice.
   - `Rejected`: entry di dalamnya **kembali Draft** untuk diperbaiki dan
     diajukan ulang.
   - Finalisasi bersifat utuh: **satu entry gagal = seluruh finalisasi gagal**,
     tidak ada entry yang terlanjur Approved sebagian.

### Jalur PWA lapangan (`/field/capture`, offline-first)

1. Buka halaman tangkap (setelah login panel). Hanya proyek aktif dan hanya
   **item dari revisi Approved berjalan** yang ditawarkan.
2. Isi laporan seperti biasa — termasuk foto langsung dari kamera — lalu tekan
   **Simpan di HP (offline)**. Laporan masuk antrean IndexedDB di HP, **bukan**
   langsung ke server.
3. Saat ada sinyal, tekan **Kirim ke kantor** (atau otomatis begitu browser
   mendeteksi online). Server memeriksa tiap item:
   - berhasil → laporan tersimpan resmi, item antrean dihapus dari HP;
   - konflik (mis. periode sudah ditutup, volume melebihi, tidak berhak)
     dilewati ke antrean keputusan manusia dan **tidak menimpa data server**:
     item tampil di menu `Konflik Sinkronisasi` (status `Open`) untuk
     diperiksa/dirapikan petugas, dan salinannya tetap di HP.
4. Antrean hanya terlihat oleh pemilik yang sama yang menangkapnya
   (item pengguna lain di HP yang sama tertahan tersembunyi, tidak dihapus,
   tidak ikut terkirim oleh sesi sekarang).

---

## 8. Alur 5 — Mutu, K3, dan SDM

### Mutu (gate progres)

1. `Quality Plans` — rencana mutu per proyek/item.
2. `Quality Inspections` — minta inspeksi (`Draft`), lalu pemeriksa QC mencatat
   hasil lewat **Recorded** dengan hasil `Accepted`/`Rejected`/`Conditional`.
   Inspeksi yang sudah Recorded tidak bisa diubah lagi.
3. `Lab Tests` — uji laboratorium untuk item berflag `requires_lab_test`:
   `Draft` → dicatat hasilnya (`Pass`/`Fail`) → `Recorded`.
4. `Non Conformances` (NCR) — temuan ketidaksesuaian yang dicatat manual QC:
   `Open` → tindakan koreksi → **Close** menjadi `Closed`.
   **NCR berstatus `Open` memblokir approval opname tanpa syarat** — artinya
   selama masih ada NCR terbuka pada proyek, opname periode itu tidak bisa
   disetujui; selesaikan/tutup dulu NCR-nya.

### K3 (singkat)

`Safety Inspections` (temuan + tindak lanjut), `Incidents` (kejadian, tipe dan
tingkat keparahan), dan `Toolbox Meetings` (briefing keselamatan harian).
Tidak ada gate otomatis dari ketiganya ke opname/progres.

### SDM (singkat)

`Attendances` mencatat kehadiran pekerja/subkontraktor per proyek-tanggal.
`Payroll Entries` adalah kewajiban upah per periode (`Open`); pembayarannya
terjadi di Keuangan (Bab 11) sampai statusnya `Paid`.

---

## 9. Persetujuan (approval)

ManPro memakai rantai persetujuan yang **terkonfigurasi per company/cabang
dan per jenis subjek** (`invoice`, `rab_revision`, `opname_period`,
`material_approval`, `document_attachment`, dsb.). Siapa pun yang mengajukan
(**maker**) tidak boleh menyetujui pengajuannya sendiri (**checker**):

- Percobaan menyetujui milik sendiri ditolak dengan kode
  `SELF_APPROVAL_FORBIDDEN` — termasuk bila dilakukan **atas nama delegator**
  lewat delegasi (Bab di bawah), bila delegatornya adalah pengaju aslinya.
- Mengajukan **kedua kali** saat masih ada pengajuan `Pending` untuk subjek
  yang sama ditolak `APPROVAL_ALREADY_PENDING` (tepat satu pending per subjek).

### Di mana bekerja dengan approval

- **Inbox:** menu `Approval Requests` di grup **Platform & Sistem**.
  Pengajuan Anda tampil di sana. Tombol keputusan persisnya (terverifikasi dari
  kode) adalah **`Approve`** (hijau) dan **`Reject`** (merah, wajib mengisi
  alasan penolakan). Keputusan hanya bisa diambil bila Anda memegang peran
  pada langkah rantai **yang sedang berjalan** — atau memegang delegasi aktif
  untuk peran itu — dan Anda bukan pengajunya.
- **Konfigurasi rantai:** menu `Approval Chain Configs` (butuh izin
  `approvals.config.manage`). Mengubah konfigurasi hanya memengaruhi
  pengajuan **berikutnya**; pengajuan yang sedang berjalan memakai snapshot
  rantai saat diajukan dan tidak berubah.
- **Delegasi:** menu `Approval Delegations` — pemilik peran mendelegasikan
  kewenangannya ke orang lain untuk jendela waktu tertentu. Keputusan lewat
  delegasi tercatat sebagai "atas nama" delegator, tetapi aturan
  maker≠checker tetap berlaku terhadap pengaju asli.

### Pengingat SLA (notifikasi)

Pengajuan yang terlalu lama menunggu (ambang jam diatur konfigurasi
`manpro.approval_sla_hours`, bawaan contoh 48 jam) dan jaminan yang mau
kedaluwarsa dapat dipindai oleh perintah:

```bash
php artisan manpro:scan-notifications
# dengan tanggal acuan eksplisit (umumnya untuk uji/admin):
php artisan manpro:scan-notifications --as-of=2026-05-01
```

Perintah ini **tidak terjadwal otomatis di repo** — operator menjadwalkannya
sendiri (mis. cron) bila diinginkan. Hasil kirim tercatat di
`Notification Logs`; kegagalan satu kanal (mis. gateway WhatsApp) tidak
mengubah data bisnis apa pun.

---

## 10. Alur 6 — Perubahan Kontrak (VO)

Perubahan nilai/pekerjaan kontrak terjadi lewat **amendment**, bukan dengan
mengedit kontrak lama:

1. Menu `Contract Amendments` hanya punya permukaan **view** dan **create**
   (tanpa edit/hapus generik — menghapus amendment akan meninggalkan revisi
   salinannya yatim).
2. Buat amendment dari kontrak: isi alasan, tanggal efektif, dan
   `change_amount` (boleh negatif untuk pengurangan). Amendment berstatus
   awal `Draft`.
3. **Submit** amendment: ini mengajukan **revisi RAB baru** ke rantai approval
   (pembuat tidak menyetujui sendiri, Bab 9).
   - `Approved`: nilai kontrak berjalan langsung bertambah/berkurang sebesar
     `change_amount`, dan revisi RAB **baru** yang menyalin revisi berjalan
     menjadi revisi yang berlaku.
   - `Rejected`: revisi baru ditolak bersama amendment-nya; revisi lama tetap berjalan.
4. Untuk item pekerjaan baru pada revisi amendment, approval revisi barunya
   akan **mensupersede** revisi lama (Bab 5). Karena itu **jangan edit revisi
   lama** — selalu buat revisi/amendment baru.
5. Konsekuensi lapangan: pada revisi baru, entry progres **pertama** untuk
   item yang sama kembali mewajibkan `photo_before` (Bab 7).

---

## 11. Alur 7 — Termin dan keuangan

### Invoice (termin) dari opname

1. Dari menu `Invoices`, buat termin dari **satu `OpnamePeriod` berstatus
   `Approved`** (periode pemicu). Sistem menghitung gross dari volume Approved
   kumulatif sampai akhir periode pemicu dikurangi termin mengikat sebelumnya,
   lalu memotong retensi sesuai snapshot kontrak.
2. Lengkapi berkas gate pada halaman detail invoice: **`Lampirkan BA termin`**
   (berita acara opname bertanda tangan, tipe `signed_minutes`) dan
   **`Lampirkan berkas invoice`** (tipe `invoice_document`). Keduanya harus
   lolos gate (status `Submitted`/`Approved`) sebelum termin bisa `Paid`.
3. **Ajukan persetujuan termin** → checker (Direksi pada rantai bawaan demo)
   menekan **`Approve`** di inbox: invoice menjadi `Approved` — **belum `Paid`**.
   Penolakan mengembalikan invoice ke `Rejected` dengan alasan.
4. **Penerimaan kas:** tombol **`Terima pembayaran termin`** mencatat penerimaan
   (tanggal, nominal, mata uang, referensi). Penerimaan **parsial** membuat
   invoice tetap `Approved` dengan sisa piutang berkurang. Invoice hanya
   berubah menjadi **`Paid`** bila **kumulatif diterima ≥ net DAN berkas gate
   lengkap** — pesan keamanannya: melunasi nominal saja tidak cukup tanpa berkas.
5. Pembayaran berlebih ditolak (`FINANCE_ALLOCATION_EXCEEDS_REMAINING`).

### Hutang dan upah

- `Payables` (grup Keuangan) dibayar dari buku kas: pembayaran parsial mengubah
  status `Open` → `PartiallyPaid`; lunas menjadi `Paid`. Membayar melebihi sisa
  hutang/program ditolak.
- `Payroll Entries` dibayar dengan cara yang sama (`Open` →
  `PartiallyPaid` → `Paid`).
- Setiap pembayaran melahirkan baris kas `payable_payment`/`payroll_payment`
  di `Financial Transactions` yang tertaut ke hutang/upah asalnya.

### Retensi

- Retensi tertahan adalah akumulasi `retention_amount` invoice
  `Approved`/`Paid`.
- Pelepasannya **terplafon**: tidak boleh melebihi sisa tertahan, dan per
  tahap (mis. `PHO`, `FHO`) tidak boleh melebihi persen tahap pada jadwal
  kontrak dikali nilai kontrak berjalan. Melepas retensi juga mensyaratkan
  catatan serah terima tahap itu sudah tercatat (Bab 12).
- Sisa retensi adalah satu syarat penutupan proyek (harus tepat `0.00`).

### Kas manual

`Financial Transactions` adalah ledger kas proyek (append-only, tanpa
edit/hapus). Jalur kas manual hanya menerima empat kategori:
**`direct_cost`**, **`overhead`** (level proyek, tanpa item RAB),
**`other_income`**, **`other_expense`**. Kategori sistem lain
(`termin_receipt`, `payable_payment`, `payroll_payment`,
`retention_release`) hanya lahir dari jalurnya masing-masing di atas.

---

## 12. Alur 8 — Penutupan proyek (PHO/FHO)

Penutupan proyek aktif berjalan bertahap lewat aksi pada proyek
(butuh proyek `Active`):

1. **`Catat PHO`** — catat serah terima sementara beserta tanggal dan berkas
   berita acaranya (BA harus lolos gate: berstatus `Submitted`/`Approved`).
   Setelah PHO tercatat, retensi tahap `PHO` dapat dilepas sesuai plafon
   jadwal kontrak (Bab 11).
2. **Masa pemeliharaan** — pekerjaan perbaikan atas catatan PHO berjalan;
   tidak ada status proyek khusus untuk masa ini (proyek tetap `Active`).
3. **`Catat FHO`** — serah terima final beserta BA-nya. Syarat tambahan yang
   diperiksa: PHO sudah tercatat, tanggal FHO tidak sebelum PHO, dan tidak
   ada NCR `Open` pada proyek.
4. **Lepas sisa retensi** — lepas tahap `FHO` sampai sisa tertahan tepat
   `0.00` (terplafon sisa + cap tahap).
5. **`Unggah as-built`** — unggah gambar akhir proyek beserta judul berkasnya.
6. **`Tutup final`** — menutup proyek menjadi `Closed` setelah semua
   prasyarat di atas terpenuhi (urutan gerbangnya: FHO tercatat →
   BA FHO lolos gate → NCR Open = 0 → as-built ada → sisa retensi `0.00`).
   Kode kegagalan awalannya `HANDOVER_*` (Bab 16).

Ingat dari Bab 3: tombol generik **`Tutup`** menegakkan prasyarat yang sama
untuk proyek `Active` — bukan jalan pintas. Setelah `Closed`, proyek
read-only (`PROJECT_CLOSED`).

---

## 13. Dokumen dan audit

### Lampiran bukti (`DocumentAttachment`)

Satu entitas bukti dipakai semua modul (foto sebelum/saat/sesudah, backup
volume, shop drawing, sertifikat material, surat jalan, hasil lab, berkas
termin, spesifikasi teknis, dll.). Menu panelnya yang berbeda-beda:

- **`Bukti Lampiran`** — mengelola berkas per subjek (semua tipe).
- **`Register Dokumen`** — register baca per proyek (hanya baca; mutasi tetap
  lewat pemilik berkasnya).
- **`Shop Drawing`** dan **`Spesifikasi Teknis`** — daftar khusus per tipe
  berkas (Bab 5).

Status berkas: `Draft` → `Submitted`/`Approved`/`Rejected` → `Superseded`
(tergantikan revisi berkas baru). **Hanya `Submitted` dan `Approved` yang
lolos gate** (gate progres, gate termin Paid, gate serah-terima, dsb.).

### Korespondensi dan transmital

- `Document Transmittals`: pengiriman dokumen antar pihak —
  `Draft` → `Sent` → `Received` (barisnya adalah lampiran yang dikirim).
- `Project Correspondences`: surat masuk/keluar proyek —
  `Registered` → `Archived`.
- `Project Periods`: periode akuntansi proyek per bulan. Periode **wajib**
  ada dan berstatus `Open` agar posting pada tanggal itu diterima; yang
  sudah `Locked`/`Closed` menolak posting di bulannya (Bab 16).

### Jejak audit

`Audit Logs` mencatat siapa mengubah data apa dan kapan. Log bersifat
**append-only** (dilindungi trigger basis data): baris audit tidak bisa
diubah/dihapus dari aplikasi — dipakai untuk menelusuri kejadian, bukan
untuk dibetulkan.

---

## 14. Laporan dan ekspor

Semua halaman di bab ini **read-only**: tidak menulis data, tidak memakai
izin tulis resource pemiliknya, dan selalu tunduk scope baca aktor.

- **Dashboard** (`/admin`): kartu ringkasan (proyek aktif, nilai kontrak, kas
  masuk bulan acuan, piutang termin Approved belum diterima, hutang belum
  dibayar, approval pending) dan kartu proyek perlu perhatian terurut deviasi
  jadwal terburuk. Angka per mata uang **tidak pernah dijumlah lintas mata
  uang**.
- **`Budget vs Aktual`:** anggaran vs komponen aktual per item revisi Approved
  berjalan (material terpakai, sertifikasi subkon, upah terikat item, kas
  langsung) ditambah overhead level proyek.
- **`Kurva-S`:** rencana = snapshot titik kurva revisi berjalan; aktual =
  kumulatif progres `Approved` per tanggal akhir opname; deviasi jadwal =
  aktual − rencana, deviasi biaya dari budget vs aktual.
- **`Laporan Owner`:** progres/deviasi, totals budget-actual, daftar termin
  `Approved`/`Paid` beserta diterima dan retensi tertahan/dilepas/sisa.
  Tombol **`Unduh PDF`** menghasilkan **PDF resmi** — berkas itu dirender dari
  Blade PDF terpisah (`owner-report-pdf`) dan **berbeda dari tampilan halaman
  webnya**: perubahan poles halaman web tidak mengubah PDF resmi.
- **Ekspor Excel/PDF:** dari halaman pemiliknya (mis. tombol ekspor pada
  `Budget vs Aktual`, `Kurva-S`, register kas, dan halaman terkait), digerbang
  izin **`reports.exports.create`**. Ekspor hanya membaca register turunan —
  tidak menulis data dan tidak mengubah status apa pun.
- **Ekspor jurnal CSV akuntansi:** memetakan kategori kas ke akun
  debit/kredit dari `config/accounting.php`. Bila ada kategori tanpa peta akun
  (atau entri tak lengkap), ekspor **gagal fail-closed** dengan kode
  `ACCOUNTING_ACCOUNT_MAPPING_MISSING` sebelum baris pertama ditulis.
  Ekspor **tidak menandai apa pun sebagai posted** — file CSV-nya yang
  diimpor ke sistem akuntansi perusahaan di luar ManPro.

---

## 15. Walkthrough data demo ±25 menit

Data demo dibuat sekali dengan:

```bash
php artisan db:seed --class=DemoDataSeeder
```

Seeder ini **menolak berjalan di production**, dan idempoten (aman dijalankan
ulang). Isinya: company `DEMO`, tiga proyek `Active`
(`DEMO-001` tepat rencana, `DEMO-002` tertinggal, `DEMO-003` baru mulai),
satu proyek `Closed` (`DEMO-004`), sembilan akun demo di bawah, serta rantai
contoh di semua modul. Password akun demo mengikuti
`DEMO_SEEDER_PASSWORD` (fallback `FOUNDATION_ADMIN_PASSWORD`, lalu
`password` — nilai bawaan `.env.example` adalah `password`, khusus dev lokal).

### Kredensial

| Email | Peran | Catatan |
|---|---|---|
| `direksi@manpro.local` | Direksi | checker untuk seluruh rantai demo |
| `pm@manpro.local` | Project Manager | pengaju revisi Draft #2 DEMO-002 |
| `site@manpro.local` | Pelaksanaan/Site | maker invoice demo |
| `qc@manpro.local` | Quality Control | pemilik NCR/inspeksi demo |
| `hse@manpro.local` | K3 | inspeksi keselamatan/insiden demo |
| `logistik@manpro.local` | Logistik/Gudang | rantai pengadaan demo |
| `keuangan@manpro.local` | Keuangan | kas manual demo |
| `sdm@manpro.local` | SDM Lapangan | absensi & payroll demo |
| `engineering@manpro.local` | Engineering | RAB/jadwal/gambar demo |

Terpisah dari itu ada **akun admin fondasi** `admin@manpro.local`
(password dari `FOUNDATION_ADMIN_PASSWORD`), dibuat oleh
`DatabaseSeeder`/`FoundationAdminSeeder` — akun platform untuk administrasi
awal, **bukan** bagian dari data demo, dan demo seeder tidak membuatnya.

### Urutan latihan

1. **Login `direksi@` → Dashboard.** Baris pertama "proyek perlu perhatian"
   adalah `DEMO-002` dengan badge **Tertinggal 20%**; piutang dan hutang IDR
   terisi; approval pending ≥ 1.
2. **Kurva-S DEMO-001 vs DEMO-002.** DEMO-001: rencana 30% = aktual 30%
   (deviasi `0%`). DEMO-002: rencana 28% vs aktual 8% → deviasi `-20%`,
   badge `Tertinggal 20%`.
3. **Laporan Owner DEMO-001.** Termin diterima Rp2.375.000.000
   (termin pertama `Paid` penuh), retensi tertahan Rp187.500.000,
   dilepas Rp0.
4. **`Approval Requests`:** coba sebagai **`pm@`** menyetujui pengajuan
   **RabRevision #2 DEMO-002** miliknya sendiri → ditolak
   `SELF_APPROVAL_FORBIDDEN`. Lalu setujui pengajuan itu sebagai
   direksi (tombol **`Approve`**).
5. **Keuangan → `Invoices` DEMO-001 termin ke-2** (status `Approved`):
   buka, **`Lampirkan BA termin`** + **`Lampirkan berkas invoice`**, lalu
   **`Terima pembayaran termin`** sebesar net penuh (Rp1.187.500.000) →
   status berubah **`Paid`**. Sebaliknya, invoice dari opname **Draft**
   DEMO-003 tidak bisa dibuat: form hanya menawarkan opname `Approved`, dan
   service menolak pemicu non-Approved (`INVOICE_OPNAME_NOT_APPROVED`).
6. **Login `qc@` → `Non Conformances`:** NCR `DEMO-NCR-001` DEMO-002 masih
   `Open` (inilah yang memblokir approval opname baru untuk proyek itu).
7. **Login `logistik@` → grup `Pengadaan & Gudang` DEMO-001:** telusuri rantai
   `Purchase Requests` → `Purchase Orders` → `Goods Receipts` →
   `Stock Movements` → `Payables` (grup **Keuangan**, `Open`).
   *Catatan jujur:* data pengadaan demo ini adalah **data contoh hasil
   factory**, bukan urutan ideal — di dalamnya PO sudah `Issued` padahal
   `Material Approval`-nya masih `Submitted`. Urutan ideal di lapangan adalah
   approval material kritis `Approved` **sebelum** PO diterbitkan (Bab 6).
8. **Login `site@` → `/field/capture`:** dropdown proyek hanya proyek aktif
   (**DEMO-004 yang Closed tidak muncul**). Di panel, menu
   `Konflik Sinkronisasi` menampilkan satu konflik `Open` contoh dengan alasan
   `PERIOD_CLOSED` dari seed.
9. **Jejak:** `Notification Logs` (grup Platform & Sistem) berisi log
   berstatus terkirim; `Audit Logs` merekam pembuatan data demo.
10. **DEMO-004:** buka proyek `Closed` itu — tombol edit tidak tersedia, dan
    penyimpanan lewat jalur mana pun ditolak `PROJECT_CLOSED`.
    *Catatan jujur:* DEMO-004 dibuat langsung `Closed` oleh seeder
    (factory-based) — ia **bukan** bukti pemakaian tombol
    `Catat PHO`/`Catat FHO`/`Tutup final`. Buktikan tombol-tombol itu pada
    proyek latihan Anda sendiri (Bab 12).

---

## 16. Troubleshooting

Kode pesan dipertahankan persis seperti di layar; tindakan ditulis awam.

| Kode | Arti sederhana | Tindakan Anda |
|---|---|---|
| `PROJECT_CLOSED` | Proyek sudah `Closed`, jadi tidak menerima penulisan baru apa pun — hanya boleh dibaca. | Kerjakan penulisan pada proyek yang masih `Draft`/`Active`. Data historis proyek Closed tetap bisa dilihat/diekspor. |
| `EXCHANGE_RATE_NOT_FOUND` | Ada komponen ber-mata-uang asing (mis. movement EUR) tetapi kursnya ke mata uang proyek untuk tanggal komponen itu tidak ada, jadi angka tidak boleh dikarang. | Minta admin melengkapi kurs (`Exchange Rates` tidak ada di menu panel; kurs dikelola lewat data referensi) untuk pasangan mata uang dan tanggal terkait, lalu muat ulang halaman. Jangan akali dengan mengubah mata uang data. |
| `APPROVAL_ALREADY_PENDING` | Subjek yang sama sudah punya pengajuan `Pending`; pengajuan kedua ditolak. | Tunggu keputusan checker pada pengajuan yang ada, atau hubungi checker. Setelah diputus, baru ajukan ulang bila perlu. |
| `ACCOUNTING_ACCOUNT_MAPPING_MISSING` | Ekspor jurnal CSV berhenti karena ada kategori kas yang belum punya peta akun debit/kredit di `config/accounting.php`. | Minta operator/akuntan melengkapi peta akun untuk kategori terkait, lalu ekspor ulang. Tidak ada baris CSV parsial yang terlanjur ditulis. |
| `PERIOD_CLOSED` | Bulan/tanggal tujuan posting berada di periode proyek yang sudah ditutup (locked). | Posting pada tanggal di periode yang masih `Open`, atau minta admin membuka kembali periode bila memang kebijakan perusahaan mengizinkan. |
| `PERIOD_NOT_DEFINED` | Belum ada baris periode sama sekali untuk proyek pada bulan tanggal itu. | Minta admin membuat/membuka `Project Periods` untuk bulan terkait, lalu ulangi. |
| `INVOICE_NOT_PAYABLE` | Penerimaan kas ditolak karena invoice belum berstatus `Approved` (masih Draft/Submitted/Rejected) atau sudah `Paid`/`Cancelled`. | Pastikan rantai termin selesai dulu (submit → checker `Approve`), dan jangan catat penerimaan kedua atas invoice yang sudah `Paid`. Parsial yang sah membuat invoice tetap `Approved`, bukan Paid. |
| `HANDOVER_FHO_REQUIRED` | Penutupan final ditolak: FHO belum dicatat. | Catat **`Catat FHO`** pada proyek, lalu ulangi penutupan. |
| `HANDOVER_MINUTES_REQUIRED` | Berita acara FHO belum ada atau belum lolos gate (status lampiran bukan Submitted/Approved). | Unggah BA FHO bertipe `signed_minutes` dan pastikan berstatus lolos gate, lalu ulangi. |
| `HANDOVER_OPEN_NCR` | Masih ada NCR berstatus `Open` pada proyek. | QC menutup NCR terkait (tindakan koreksi + close), lalu ulangi. |
| `HANDOVER_AS_BUILT_REQUIRED` | Gambar as-built belum terunggah. | Pakai **`Unggah as-built`** pada proyek, lalu ulangi. |
| `HANDOVER_RETENTION_OUTSTANDING` | Sisa retensi tertahan belum tepat `0.00` (masih ada yang belum dilepas, atau pelepasan melebihi plafon). | Lepas retensi tahap terkait sesuai jadwal kontrak sampai sisanya nol, lalu ulangi. |
| `SELF_APPROVAL_FORBIDDEN` | Pengaju mencoba menyetujui pengajuannya sendiri (termasuk lewat delegasi atas nama pengaju). | Serahkan keputusan ke checker lain yang memegang peran pada langkah berjalan. |

---

*Dokumen ini mengikuti master saat ditulis. Bila teks menu di layar Anda
berbeda dari kutipan di dokumen ini, teks di layar yang berlaku — laporkan
perbedaannya agar dokumen diperbarui.*
