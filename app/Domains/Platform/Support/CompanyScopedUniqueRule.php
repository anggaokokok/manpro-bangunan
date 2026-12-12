<?php

namespace App\Domains\Platform\Support;

use App\Domains\Master\Models\User;
use Closure;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/**
 * Helper rule unique komposit company_id + kolom (Paket D).
 *
 * Dipakai sebagai modifyRuleUsing pada ->unique(...) Filament di
 * resource master yang constraint DB-nya unique(['company_id', kolom])
 * (diverifikasi per migrasi: clients/suppliers/subcontractors/workers/
 * equipment/materials/work_items pada code, units pada symbol,
 * material_categories/work_item_categories pada name, branches pada
 * code). Sekali jalan dan mengembalikan Unique rule, sehingga
 * penolakan duplikat se-company menjadi validation error form, bukan
 * QueryException HTTP 500. ignoreRecord ditangani pemanggil Filament
 * (->unique(..., ignoreRecord: true)).
 *
 * Nilai company efektif mengikuti pola scope resource: nilai field
 * company_id pada form (Get) didahulukan — aktor platform memilih
 * company lewat form, aktor terikat memakai field yang disabled +
 * default company-nya — lalu fallback company aktor terikat dan
 * terakhir company record yang sedang diedit.
 */
final class CompanyScopedUniqueRule
{
    public static function usingCompanyScope(): Closure
    {
        return static function (Unique $rule, Get $get, mixed $record = null): Unique {
            $companyId = $get('company_id');

            if ($companyId === null || $companyId === '') {
                $actor = auth()->user();

                if ($actor instanceof User && $actor->company_id !== null) {
                    $companyId = $actor->company_id;
                } elseif ($record instanceof Model) {
                    $recordCompanyId = $record->getAttribute('company_id');
                    $companyId = $recordCompanyId !== null ? (int) $recordCompanyId : null;
                }
            }

            if ($companyId !== null && $companyId !== '') {
                $rule->where('company_id', (int) $companyId);
            }

            return $rule;
        };
    }
}
