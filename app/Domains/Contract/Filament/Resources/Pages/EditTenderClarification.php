<?php

namespace App\Domains\Contract\Filament\Resources\Pages;

use App\Domains\Contract\Filament\Resources\TenderClarificationResource;
use App\Domains\Contract\Services\TenderService;
use App\Domains\Master\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditTenderClarification extends EditRecord
{
    protected static string $resource = TenderClarificationResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * Satu-satunya pengubah klarifikasi dari UI: halaman edit adalah
     * halaman jawaban — handleRecordUpdate memanggil
     * TenderService::answerClarification, bukan tulis model langsung.
     * Field pertanyaan/tender tampil disabled pada edit.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            abort(403);
        }

        $answer = $data['answer'] ?? null;

        if ($answer === null || trim((string) $answer) === '') {
            throw ValidationException::withMessages([
                'answer' => ['Jawaban klarifikasi wajib diisi.'],
            ]);
        }

        try {
            return app(TenderService::class)->answerClarification(
                (int) $record->getKey(),
                (string) $answer,
                $actor,
            );
        } catch (DomainException $e) {
            throw TenderClarificationResource::mapDomainExceptionToValidation($e);
        }
    }
}
