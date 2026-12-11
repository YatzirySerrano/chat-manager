<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Where a request landed in «ATENCION A SOLICITUDES»: its tab and row under
 * its key (also in column X of the sheet).
 *
 * @property int $id
 * @property string $row_key
 * @property int|null $conversation_id
 * @property string $sheet_title
 * @property int $row_number 1-based, as the sheet shows it
 * @property string $values_hash
 * @property array<string, string>|null $notes V.DESEM and OBSERVACIONES as last written
 * @property Carbon|null $synced_at
 */
class SynologySheetRow extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'notes' => 'array',
            'synced_at' => 'datetime',
        ];
    }
}
