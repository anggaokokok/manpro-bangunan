<?php

namespace App\Domains\Field\Http\Controllers;

use App\Domains\Field\Services\FieldSyncService;
use App\Domains\Master\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoint sinkronisasi offline server (Task 6 Tahap 5):
 * POST /field-sync/batch dalam grup web existing (sesi +
 * SetCompanyContext), auth lewat Filament Authenticate
 * (ruling K5 — route login polos tidak ada). Controller
 * hanya mengotorisasi kedua permission create lapangan dan
 * membaca `items` (termasuk file bersarang multipart);
 * seluruh semantik per item ada di FieldSyncService.
 *
 * Respons selalu 200 JSON {results: [...]} — kegagalan per
 * item adalah status item, bukan kegagalan HTTP. Satu-satunya
 * penolakan HTTP: aktor kurang permission (403 sebelum
 * pemrosesan batch) dan payload tanpa `items` larik yang
 * valid secara struktural (422 field, tanpa konflik).
 */
class FieldSyncController extends Controller
{
    public function __construct(
        private readonly FieldSyncService $fieldSyncService,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User
            || ! $actor->can('field.progress-entries.create')
            || ! $actor->can('field.daily-reports.create')) {
            abort(403);
        }

        $items = $request->all()['items'] ?? null;

        if (! is_array($items)) {
            return response()->json([
                'message' => 'Field items wajib berupa daftar item sinkronisasi.',
                'errors' => [
                    'items' => ['Field items wajib berupa daftar item sinkronisasi.'],
                ],
            ], 422);
        }

        $results = $this->fieldSyncService->syncBatch($items, $actor);

        return response()->json(['results' => $results]);
    }
}
