<?php

namespace App\Domains\Documents\Filament\Resources\Pages;

use App\Domains\Documents\Filament\Resources\DocumentAttachmentResource;
use App\Domains\Documents\Models\DocumentAttachment;
use App\Domains\Documents\Services\DocumentAttachmentService;
use App\Domains\Master\Models\User;
use App\Domains\Platform\Support\CompanyContext;
use App\Domains\Platform\Support\MissingCompanyContextException;
use DomainException;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CreateDocumentAttachment extends CreateRecord
{
    protected static string $resource = DocumentAttachmentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $actor = auth()->user();

        if ($actor instanceof User) {
            $data = DocumentAttachmentResource::forceScopeForBoundActor($data, $actor);
        }

        return $data;
    }

    /**
     * Satu-satunya pembuat baris lampiran dari UI: file disimpan lewat
     * DocumentAttachmentService::storeFile lalu attach() dipanggil;
     * nilai form tidak pernah diisi langsung ke model.
     *
     * Komponen FileUpload Filament telah menyimpan upload ke disk s3
     * sebelum handleRecordCreation pada jalur Livewire normal, sehingga
     * state yang diterima dapat berupa path string temp di disk s3.
     * Path mentah itu TIDAK pernah terpersist sebagai file_path: isi
     * file temp disalin streaming dari disk ke file temp lokal,
     * dibungkus menjadi UploadedFile sementara, lalu ditulis ulang
     * lewat DocumentAttachmentService::storeFile() sebagai satu-satunya
     * pembuat kunci kanonis
     * documents/{company}/{YYYY}/{MM}/{uuid}.{ext}. Cleanup temp
     * dibedakan pada dua titik kegagalan:
     *
     * - Gagal SEBELUM kunci kanonis lahir (streaming temp lokal atau
     *   storeFile() di dalam resolveFilePath melempar): temp s3
     *   dibiarkan ada, sehingga pengguna dapat mencoba lagi dari
     *   state form yang sama tanpa mengunggah ulang.
     * - Gagal SESUDAH kunci kanonis lahir (attach()/alokasi nomor,
     *   maupun pengisian metadata saveQuietly dalam cakupan try yang
     *   sama): temp s3 TIDAK lagi dapat dipakai untuk retry — catch
     *   menghapus baris hasil attach() bila sudah terlahir (dalam
     *   konteks company yang sama), lalu kunci kanonis dan temp s3,
     *   sebelum exception diteruskan; pengguna mengunggah ulang.
     *   Kegagalan tidak menyisakan objek yatim, baris lampiran, atau
     *   pasangan file+baris yang tidak konsisten.
     *
     * Pada sukses penuh (termasuk metadata) temp s3 dibersihkan dan
     * tepat kunci kanonis yang tertinggal. Bila state masih
     * UploadedFile (jalur mentah), file yang sama langsung melewati
     * storeFile(). Pengunggah selalu aktor terautentikasi, bukan
     * nilai form.
     *
     * Nama asli klien dibaca dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names') pada field file) dan
     * itulah yang terpersist sebagai original_name; basename path
     * temp hanya fallback terakhir jalur non-Filament/legacy.
     *
     * Aktor platform (company_id null) memilih company pada form; aktor
     * terikat memakai company/branch-nya yang dipaksakan mutate. attach
     * selalu dijalankan dalam konteks hasil resolusi itu (runWith), yang
     * untuk aktor terikat identik dengan CompanyContext middleware panel.
     *
     * Guard proyek target (final review Tahap 3): sebelum kunci
     * kanonis lahir, project_id form yang terisi divalidasi dengan
     * DocumentAttachmentService::assertProjectTargetUsable() yang sama
     * dengan backstop di attach() — proyek Closed/tak ditemukan/
     * terarsip/lintas-company menjadi validation error field
     * `project_id`, bukan file terlanjur tersimpan atau nomor
     * terbakar. Penolakan bisnis di titik ini juga membersihkan temp
     * s3 upload (pola finally CreateShopDrawing), sehingga tidak ada
     * objek yatim yang tertinggal di disk.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $actorId = (int) $actor->getAuthIdentifier();
        $companyId = $actor->company_id !== null
            ? (int) $actor->company_id
            : (isset($data['company_id']) ? (int) $data['company_id'] : 0);

        if ($companyId <= 0) {
            throw new MissingCompanyContextException;
        }

        $service = app(DocumentAttachmentService::class);

        $targetProjectId = isset($data['project_id']) && trim((string) $data['project_id']) !== ''
            ? (int) $data['project_id']
            : null;

        // SEBELUM resolveFilePath(): penolakan target proyek tidak
        // boleh menyimpan file kanonis atau membakar nomor.
        $this->assertTargetProjectUsable($data, $service, $companyId, $targetProjectId);

        [$filePath, $originalName, $mimeType, $fileSize, $storedTempPath] = $this->resolveFilePath($data, $service, $companyId);

        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        $projectCode = isset($data['project_code']) && trim((string) $data['project_code']) !== ''
            ? (string) $data['project_code']
            : null;

        $attach = fn (): DocumentAttachment => $service->attach(
            (string) $data['attachable_type'],
            (int) $data['attachable_id'],
            (string) $data['type'],
            $filePath,
            $actorId,
            isset($data['issuer']) ? (string) $data['issuer'] : null,
            $projectCode,
            $branchId,
            $targetProjectId,
        );

        // Metadata tampilan dari upload adalah bagian dari pembuatan yang
        // sama: diisi saveQuietly agar tidak menjadi baris audit updated
        // kedua (prinsip satu baris per perubahan bisnis). Pengisiannya
        // berada di dalam cakupan try cleanup yang sama dengan attach():
        // kegagalan di titik mana pun sesudah kunci kanonis lahir
        // membersihkan baris (bila sudah terlahir), kunci kanonis, dan
        // temp s3, lalu exception diteruskan.
        $metadata = array_filter([
            'title' => $data['title'] ?? null,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $record = null;

        try {
            $record = app(CompanyContext::class)->runWith($companyId, $branchId, $actorId, $attach);

            if ($metadata !== []) {
                $record->forceFill($metadata);
                $record->saveQuietly();
            }
        } catch (\Throwable $e) {
            // Kompensasi kegagalan sesudah kunci kanonis lahir: bila
            // baris attach() sudah terlahir (mis. saveQuietly metadata
            // gagal), hapus barisnya lebih dulu dalam CompanyContext
            // yang sama agar tidak ada baris menggantung yang
            // file_path-nya menunjuk objek yang ikut dibersihkan di
            // bawah. DocumentAttachment tidak memakai SoftDeletes,
            // jadi delete() adalah penghapusan fisik; penanda
            // suppressNextAuditLog() menekan baris audit 'deleted'
            // generik kedua untuk pembuatan yang gagal total ini
            // (satu baris per perubahan bisnis tetap).
            if ($record !== null) {
                app(CompanyContext::class)->runWith(
                    $companyId,
                    $branchId,
                    $actorId,
                    function () use ($record): void {
                        $record->suppressNextAuditLog();
                        $record->delete();
                    },
                );
            }

            Storage::disk('s3')->delete($filePath);

            if ($storedTempPath !== null) {
                Storage::disk('s3')->delete($storedTempPath);
            }

            // Backstop race: proyek target yang berubah menjadi Closed
            // di antara guard sebelum storeFile dan attach() ditolak
            // guard attach() sebagai DomainException PROJECT_CLOSED;
            // petakan ke error field form (kunci state `data.` —
            // state path form CreateRecord — agar tampil pada field
            // project_id, bukan 500) sesudah kompensasi di atas.
            // ValidationException `project_id` dari guard attach()
            // diterjemahkan ke kunci state yang sama.
            if ($e instanceof DomainException && $e->getMessage() === 'PROJECT_CLOSED') {
                throw ValidationException::withMessages([
                    'data.project_id' => ['Proyek Closed tidak dapat menerima lampiran baru.'],
                ]);
            }

            if ($e instanceof ValidationException && isset($e->errors()['project_id'][0])) {
                throw ValidationException::withMessages([
                    'data.project_id' => [$e->errors()['project_id'][0]],
                ]);
            }

            throw $e;
        }

        // Sukses penuh (termasuk metadata): tepat kunci kanonis yang
        // tertinggal; temp s3 dibersihkan sekarang, bukan sebelum attach.
        if ($storedTempPath !== null) {
            Storage::disk('s3')->delete($storedTempPath);
        }

        return $record;
    }

    /**
     * Validasi proyek target form sebelum file disimpan.
     *
     * Memakai guard service yang sama dengan backstop attach():
     * referensi tak valid (tidak ditemukan/terarsip/lintas-company)
     * berbentuk ValidationException field `project_id` dari service,
     * sedangkan PROJECT_CLOSED (DomainException) dibuat di sini;
     * keduanya diterjemahkan ke kunci state form `data.project_id`
     * (state path CreateRecord) agar error tampil pada field.
     * Kedua penolakan membersihkan temp s3 upload agar disk tidak
     * menyisakan objek yatim.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException Bila proyek target tidak dapat menerima lampiran baru
     * @throws DomainException Bila service menolak dengan kode selain PROJECT_CLOSED
     */
    private function assertTargetProjectUsable(array $data, DocumentAttachmentService $service, int $companyId, ?int $targetProjectId): void
    {
        if ($targetProjectId === null) {
            return;
        }

        try {
            $service->assertProjectTargetUsable($targetProjectId, $companyId);
        } catch (DomainException $e) {
            $this->deleteStoredTempUpload($data);

            if ($e->getMessage() === 'PROJECT_CLOSED') {
                throw ValidationException::withMessages([
                    'data.project_id' => ['Proyek Closed tidak dapat menerima lampiran baru.'],
                ]);
            }

            throw $e;
        } catch (ValidationException $e) {
            $this->deleteStoredTempUpload($data);

            throw ValidationException::withMessages([
                'data.project_id' => [$e->errors()['project_id'][0] ?? 'Proyek target tidak valid untuk company ini.'],
            ]);
        }
    }

    /**
     * Hapus objek temp s3 dari state FileUpload bila berbentuk path
     * string (jalur Livewire normal); UploadedFile mentah belum
     * menulis apa pun ke disk sehingga tidak ada yang dibersihkan.
     *
     * @param  array<string, mixed>  $data
     */
    private function deleteStoredTempUpload(array $data): void
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        // Cleanup kompensasi kegagalan guard proyek: hanya path
        // temp Livewire yang dihapus; path di luar prefix tidak
        // disentuh dan tidak menutupi error field asal (penolakan
        // keras path asing terjadi di resolver utama).
        if (is_string($rawFile) && $rawFile !== '' && $this->isLivewireTempPath($rawFile)) {
            Storage::disk('s3')->delete($rawFile);
        }
    }

    /**
     * Normalisasi state FileUpload menjadi kunci s3 + metadata file.
     * Mengembalikan [kunci kanonis, nama asli, mime, ukuran, path temp
     * s3|null]; temp s3 TIDAK dihapus di sini — pemanggil membersihkannya
     * sesudah attach() sukses atau pada kegagalan sesudah kunci kanonis
     * lahir.
     *
     * @param  array<string, mixed>  $data
     * @return array{string, ?string, ?string, ?int, ?string}
     */
    private function resolveFilePath(array $data, DocumentAttachmentService $service, int $companyId): array
    {
        $rawFile = $data['file'] ?? null;

        if (is_array($rawFile)) {
            $rawFile = array_values($rawFile)[0] ?? null;
        }

        if ($rawFile instanceof UploadedFile) {
            return [
                $service->storeFile($rawFile, $companyId),
                $this->clientOriginalName($data, $rawFile->getClientOriginalName()),
                $rawFile->getMimeType(),
                $rawFile->getSize() !== false ? (int) $rawFile->getSize() : null,
                null,
            ];
        }

        if (is_string($rawFile) && $rawFile !== '') {
            [$key, $mimeType, $fileSize, $storedTempPath] = $this->moveStoredUploadThroughStoreFile($rawFile, $service, $companyId);

            return [
                $key,
                $this->clientOriginalName($data, basename($rawFile)),
                $mimeType,
                $fileSize,
                $storedTempPath,
            ];
        }

        throw ValidationException::withMessages([
            'file' => ['File bukti wajib diunggah.'],
        ]);
    }

    /**
     * Nama file client asli dari $data['file_names'] (diisi Filament
     * lewat ->storeFileNamesIn('file_names'); field single-file
     * terdehidrasi sebagai string). Fallback berurutan bila kosong:
     * nama jalur UploadedFile mentah, terakhir basename path temp
     * (hanya jalur non-Filament/legacy).
     *
     * @param  array<string, mixed>  $data
     */
    private function clientOriginalName(array $data, ?string $fallback): ?string
    {
        $stored = $data['file_names'] ?? null;

        if (is_array($stored)) {
            $stored = array_values($stored)[0] ?? null;
        }

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        return $fallback;
    }

    /**
     * Lewatkan file temp hasil simpanan FileUpload di disk s3 melewati
     * storeFile kanonis: isi disalin streaming dari disk ke file lokal
     * sementara sebagai UploadedFile, disimpan lewat storeFile(), lalu
     * file temp lokal dihapus. File temp s3 sengaja TIDAK dihapus di
     * sini: path-nya dikembalikan agar pemanggil menghapusnya hanya
     * sesudah pembuatan penuh sukses (atau membersihkannya bersama
     * kunci kanonis pada kegagalan). Nilai yang dikembalikan (dan
     * terpersist sebagai file_path) selalu kunci keluaran storeFile.
     *
     * @return array{string, ?string, ?int, string}
     */
    private function moveStoredUploadThroughStoreFile(string $rawPath, DocumentAttachmentService $service, int $companyId): array
    {
        $disk = Storage::disk('s3');
        $this->assertLivewireTempPath($rawPath, 'file');
        $stream = $disk->readStream($rawPath);

        if ($stream === false) {
            throw ValidationException::withMessages([
                'file' => ['File bukti wajib diunggah.'],
            ]);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'manpro-attachment-');

        if ($tempPath === false) {
            fclose($stream);

            throw ValidationException::withMessages([
                'file' => ['File bukti wajib diunggah.'],
            ]);
        }

        try {
            $target = fopen($tempPath, 'wb');

            if ($target === false) {
                throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
            }

            try {
                if (stream_copy_to_stream($stream, $target) === false) {
                    throw new DomainException('ATTACHMENT_FILE_STORE_FAILED');
                }
            } finally {
                fclose($target);
            }

            $uploaded = new UploadedFile($tempPath, basename($rawPath), null, 0, true);
            $key = $service->storeFile($uploaded, $companyId);
            $mimeType = $uploaded->getMimeType() ?: null;
            $fileSize = $uploaded->getSize() !== false ? (int) $uploaded->getSize() : null;
        } finally {
            fclose($stream);

            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }

        return [$key, $mimeType, $fileSize, $rawPath];
    }

    /**
     * Guard prefix temp Livewire (Task 10): path dari state
     * FileUpload hanya boleh menunjuk objek temp (di bawah
     * prefix temp Livewire atau nama polos temp Filament di
     * root disk); path bersarang di luar prefix ditolak tanpa
     * dibaca lewat readStream maupun dihapus lewat delete.
     *
     * @throws ValidationException
     */
    private function assertLivewireTempPath(string $path, string $field): void
    {
        if (! $this->isLivewireTempPath($path)) {
            throw ValidationException::withMessages([
                $field => ['File upload harus berupa file temp yang valid.'],
            ]);
        }
    }

    private function isLivewireTempPath(string $path): bool
    {
        $prefix = rtrim((string) (config('livewire.temporary_file_upload.directory', 'livewire-tmp') ?: 'livewire-tmp'), '/').'/';
        // Bentuk sah path temp: di bawah prefix temp Livewire,
        // atau nama file polos hasil simpanan FileUpload Filament
        // di root disk (tanpa direktori — dibuktikan suite
        // existing). Path bersarang lain (mis. kunci kanonis
        // documents/...) selalu ditolak.
        $isBareTempName = $path !== '' && ! str_contains($path, '/') && ! str_contains($path, '\\');

        return str_starts_with($path, $prefix) || $isBareTempName;
    }
}
