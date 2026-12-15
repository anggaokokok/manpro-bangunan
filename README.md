# ManPro — Aplikasi Manajemen Proyek Kontraktor

**Panduan pengguna lengkap ada di [docs/panduan-penggunaan.md](docs/panduan-penggunaan.md)** — alur bisnis per menu, walkthrough data demo ±25 menit, dan troubleshooting kode pesan.

ManPro adalah aplikasi manajemen proyek kontraktor berbasis **Laravel modular monolith + Filament**, dengan **PWA lapangan** untuk pencatatan offline dan **PostgreSQL + Redis + MinIO (S3)** sebagai infrastruktur data dan berkas. Rantai bisnisnya utuh: Kontrak → RAB → Jadwal → Pengadaan → Gudang → Laporan lapangan → Opname → Mutu → Termin → Kas → Laporan. ManPro **bukan** SaaS publik, bukan HR umum, dan bukan sistem akuntansi umum — ekspor jurnalnya hanya menghasilkan CSV untuk diimpor ke sistem akuntansi perusahaan.

## Fitur per grup menu

- **Platform & Sistem** — `Companies`, `Branches`, `Users`, `Roles`, `Approval Requests`, `Approval Chain Configs`, `Approval Delegations`, `Audit Logs`, `Document Number Templates`, `Project Periods`, `Notification Logs`.
- **Master Data** — `Clients`, `Suppliers`, `Subcontractors`, `Workers`, `Equipment`, `Units`, `Material Categories`, `Materials`, `Work Item Categories`, `Work Items`.
- **Proyek & Kontrak** — `Projects`, `Contracts`, `Contract Amendments`, `Tenders`, `Tender Bids`, `Tender Clarifications`.
- **Engineering — RAB, Jadwal & Gambar** — `Rab Revisions`, `Rab Items`, `Schedule Tasks`, `Schedule Milestones`, `Schedule Task Dependencies`, `Schedule Task Rab Allocations`, `Schedule Curve Points`, `Shop Drawing`, `Spesifikasi Teknis`.
- **Dokumen & Korespondensi** — `Bukti Lampiran`, `Register Dokumen`, `Document Transmittals`, `Project Correspondences`.
- **Pengadaan & Gudang** — `Purchase Requests`, `Material Approvals`, `Purchase Orders`, `Stock Movements`, `Goods Receipts`, `Stock Opnames`.
- **Lapangan & Progres** — `Daily Reports`, `Progress Entries`, `Opname Periods`, `Konflik Sinkronisasi`, plus halaman tangkap PWA offline di `/field/capture`.
- **Mutu, K3 & SDM** — `Quality Plans`, `Quality Inspections`, `Lab Tests`, `Non Conformances`, `Safety Inspections`, `Incidents`, `Toolbox Meetings`, `Attendances`, `Payroll Entries`.
- **Keuangan** — `Payables`, `Financial Transactions`, `Invoices` (hutang, buku kas append-only, dan termin dari opname Approved).
- **Laporan & Analisis** — Dashboard direksi di `/admin`, `Budget vs Aktual`, `Kurva-S`, dan `Laporan Owner` (halaman web terpisah dari PDF resmi yang dapat diunduh), plus ekspor Excel/PDF dan jurnal CSV.

## Prasyarat

- **PHP ^8.2** dengan ekstensi yang praktis diperlukan: `pdo_pgsql`, `redis` (phpredis), `bcmath`, `zip`, `mbstring`, `xml`, `curl`, `fileinfo`. Redaksi ini disengaja "praktis diperlukan" — verifikasi nyata di mesin Anda dengan `composer check-platform-reqs`.
- **Composer** (mengikuti `composer.lock`).
- **Docker + Docker Compose** untuk PostgreSQL, Redis, dan MinIO lokal.
- **Node.js LTS terkini untuk Vite 7** (20.19+ / 22.12+) bila akan menjalankan `npm install` / `npm run build`.
- **Git**.

## Quickstart

Clone baru, urut dari atas:

```bash
git clone https://github.com/anggaokokok/manpro-bangunan.git
cd manpro-bangunan

docker compose up -d          # PostgreSQL 5433, Redis 6379, MinIO 9000/9001
cp .env.example .env
composer install
npm install
npm run build                 # opsional untuk panel admin; wajib untuk halaman publik berbasis Vite
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

> Bila `.env` dan `vendor/` **sudah ada** (clone lama / mesin yang sama),
> lewati langkah `cp .env.example .env` dan `composer install` yang sudah
> pernah dijalankan — lanjutkan dari `key:generate` (bila kunci masih kosong),
> `migrate --seed`, `storage:link`, lalu `serve`. Pastikan `APP_URL` di `.env`
> sama dengan port `artisan serve` Anda (bawaan 8000).

### URL akses

| Layanan | Alamat |
|---|---|
| Halaman publik | `/` (port `php artisan serve`, bawaan 8000) |
| Panel back-office | `/admin` — login di `/admin/login` |
| PWA tangkap lapangan | `/field/capture` (login panel dulu; bisa dipasang di layar utama HP) |
| MinIO Console | `http://localhost:9001` |
| MinIO API (S3) | `http://localhost:9000` |

## Sesi demo (opsional, lokal saja)

Untuk melihat aplikasi dengan data contoh tanpa mengisi manual:

```bash
php artisan db:seed --class=DemoDataSeeder
```

Seeder ini **menolak berjalan di environment production**, idempoten (aman
dijalankan ulang), dan membuat company `DEMO` berisi tiga proyek aktif
(`DEMO-001` tepat rencana, `DEMO-002` tertinggal, `DEMO-003` baru mulai)
plus satu proyek `Closed` (`DEMO-004`). Password akun demo mengikuti
`DEMO_SEEDER_PASSWORD` di `.env` (fallback `FOUNDATION_ADMIN_PASSWORD`, lalu
`password` untuk dev lokal).

| Email | Peran |
|---|---|
| `direksi@manpro.local` | Direksi |
| `pm@manpro.local` | Project Manager |
| `site@manpro.local` | Pelaksanaan/Site |
| `qc@manpro.local` | Quality Control |
| `hse@manpro.local` | K3 |
| `logistik@manpro.local` | Logistik/Gudang |
| `keuangan@manpro.local` | Keuangan |
| `sdm@manpro.local` | SDM Lapangan |
| `engineering@manpro.local` | Engineering |

Terpisah dari data demo, `migrate --seed` membuat **admin fondasi**
`admin@manpro.local` (dari `FOUNDATION_ADMIN_EMAIL`/`FOUNDATION_ADMIN_PASSWORD`
di `.env`) — akun platform tingkat aplikasi, bukan bagian dari data demo.
Alur latihan ±25 menit memakai kredensial ini ada di
[panduan penggunaan](docs/panduan-penggunaan.md#15-walkthrough-data-demo--25-menit).

## Proses tambahan

```bash
# Antrean memakai koneksi database secara bawaan (.env: QUEUE_CONNECTION=database)
php artisan queue:work        # atau: php artisan queue:listen

# Pindai notifikasi SLA approval & kedaluwarsa jaminan — MANUAL (tidak terjadwal di repo)
php artisan manpro:scan-notifications
php artisan manpro:scan-notifications --as-of=2026-05-01   # opsional: tanggal acuan

# Backup terenkripsi harian 02:00 SUDAH terjadwal di routes/console.php;
# scheduler-nya dijalankan operator lewat salah satu:
php artisan schedule:work     # proses panjang, atau
# cron sistem: * * * * * cd /path/ke/manpro && php artisan schedule:run
```

Backup dan uji restore:

```bash
php artisan platform:backup
php artisan platform:restore-test {backupKey}   # backupKey dari hasil platform:backup
```

## Menjalankan test

```bash
php artisan test
# mesin dengan memori terbatas:
php -d memory_limit=1G vendor/bin/phpunit
```

## Struktur direktori (ringkas)

```
app/Domains/          Domain bisnis modular: Contract, Documents, Engineering,
                      Field, FieldHR, Finance, HSE, Master, Notifications,
                      Platform (approval/audit/numbering/periods/currency),
                      Procurement, Quality, Reports
app/Providers/        Panel Filament (AdminPanelProvider) & service provider domain
config/               Konfigurasi aplikasi (termasuk accounting.php peta jurnal)
database/             migrations, factories, seeders (termasuk DemoDataSeeder)
resources/views/      Blade panel, widget dashboard, laporan, dan field/capture (PWA)
public/               sw.js + manifest.webmanifest + ikon PWA
routes/               web/console (scheduler backup) dan routing lain
tests/                Unit + Feature (per domain, termasuk end-to-end Tahap 1–8)
docker-compose.yml    PostgreSQL 16, Redis 7, MinIO + minio-init (bucket manpro & backups)
```

## Troubleshooting

| Gejala | Penyebab umum | Tindakan |
|---|---|---|
| `docker compose up` gagal: nama container bentrok (`manpro-postgres`, `manpro-redis`, `manpro-minio`, `manpro-minio-init`) | Container lama (one-shot/`minio-init` atau proyek lain bernama sama) masih ada | `docker rm -f manpro-postgres manpro-redis manpro-minio manpro-minio-init` untuk container lama **yang memang tidak terpakai**, lalu `docker compose up -d` lagi. **Jangan** `docker compose down -v` — itu menghapus volume data. |
| Port bentrok (5433/6379/9000/9001/8000) | Service lain di mesin Anda memakai port yang sama | Bebaskan portnya, atau ubah mapping di `docker-compose.yml` **dan** samakan di `.env` (`DB_PORT`, `REDIS_PORT`, `S3_ENDPOINT`, `APP_URL`). |
| Link/redirect aneh setelah login atau URL tanpa port salah | `APP_URL` tidak sama dengan alamat `artisan serve` Anda | Samakan `APP_URL` dengan port serve, mis. `APP_URL=http://localhost:8000` untuk serve bawaan. |
| Error class/package tidak ditemukan setelah pull kode baru | `vendor/` tidak sinkron dengan `composer.lock` | `composer install`, lalu `php artisan package:discover` bila perlu. |
| Seeder admin fondasi berhenti soal env kosong | `FOUNDATION_ADMIN_EMAIL`/`FOUNDATION_ADMIN_PASSWORD` belum terisi | Isi keduanya di `.env` (nilai contoh dev ada di `.env.example`) sebelum `migrate --seed`. |
| Bucket S3 `manpro`/`backups` tidak ada | `minio-init` belum/berhasil membuat bucket | Jalankan `docker compose up minio-init` dan cek log-nya; service ini membuat bucket `manpro` dan `backups` pada MinIO lokal. |

Kode pesan domain (mis. `PROJECT_CLOSED`, `EXCHANGE_RATE_NOT_FOUND`,
`APPROVAL_ALREADY_PENDING`) dijelaskan untuk pengguna awam di
[panduan penggunaan](docs/panduan-penggunaan.md#16-troubleshooting).

## Keamanan

- Kredensial demo dan kredensial `docker-compose.yml`/`.env.example`
  (`manpro`/`minioadmin`/password contoh) **khusus dev lokal** — ganti dengan
  kredensial kuat di luar mesin pengembangan dan jangan dipakai di production.
- `.env` **tidak pernah ter-commit** (sudah masuk `.gitignore`).
- `BACKUP_ENCRYPTION_KEY` adalah **rahasia operasional**: simpan hanya di
  secret manager/vault operator, jangan commit, dan jangan bagikan.
  Kehilangan kunci ini membuat backup terenkripsi tidak dapat dipulihkan.
- Gateway WhatsApp di `.env.example` berisi placeholder host `.invalid` dan
  token contoh — bukan kredensial sungguhan; isi dari env deployment operator.

## Lisensi

Belum ada file `LICENSE` pada repo ini, jadi belum ada lisensi tertulis yang
menyatakan syarat penggunaan perangkat lunak ini. Sampai pemilik repo
menyatakan lisensi secara tertulis, anggap seluruh isi repo ini adalah milik
pemilik proyek dan tidak untuk disebarluaskan di luar izin tertulis tersebut.
