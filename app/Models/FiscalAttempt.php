<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La bitacora de un documento: cada envio, relectura, aviso, descarga, correo o correccion. El
 * `payload` va saneado y recortado: nada de llaves, firmas ni certificados.
 */
class FiscalAttempt extends Model
{
    public const ACTION_SEND = 'send';

    public const ACTION_FETCH = 'fetch';

    public const ACTION_WEBHOOK = 'webhook';

    public const ACTION_DOWNLOAD = 'download';

    public const ACTION_EMAIL = 'email';

    public const ACTION_REBUILD = 'rebuild';

    public const ACTION_LABELS = [
        self::ACTION_SEND => 'Envío',
        self::ACTION_FETCH => 'Consulta del estado',
        self::ACTION_WEBHOOK => 'Aviso del proveedor',
        self::ACTION_DOWNLOAD => 'Descarga de archivos',
        self::ACTION_EMAIL => 'Correo al adquirente',
        self::ACTION_REBUILD => 'Corrección',
    ];

    public const OUTCOME_ACCEPTED = 'accepted';

    public const OUTCOME_REJECTED = 'rejected';

    public const OUTCOME_PROCESSING = 'processing';

    public const OUTCOME_ERROR = 'error';

    public const OUTCOME_LABELS = [
        self::OUTCOME_ACCEPTED => 'Bien',
        self::OUTCOME_REJECTED => 'Rechazado',
        self::OUTCOME_PROCESSING => 'En proceso',
        self::OUTCOME_ERROR => 'Falla',
    ];

    protected $fillable = ['fiscal_document_id', 'action', 'outcome', 'http_status', 'message', 'payload', 'user_id', 'duration_ms'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'http_status' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(FiscalDocument::class, 'fiscal_document_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
