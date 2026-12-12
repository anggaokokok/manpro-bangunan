<?php

namespace Tests\Fixtures;

use App\Domains\Platform\Audit\Support\HasAuditLog;
use Illuminate\Database\Eloquent\Model;

class AuditableSecretStub extends Model
{
    use HasAuditLog;

    protected $table = 'auditable_secret_stubs';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'secret',
    ];

    /**
     * Atribut kredensial yang tidak boleh masuk payload audit.
     *
     * @var list<string>
     */
    protected $hidden = [
        'secret',
    ];
}
