<?php

namespace App\Jobs;

use App\Services\Fiscal\FiscalDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Envia (o relee) un documento electronico. Se despacha despues de confirmar la venta, en la cola
 * `fiscal`. No reintenta por su cuenta: los reintentos y sus esperas los lleva el documento
 * (`FiscalDispatcher::BACKOFF_MINUTES`) y el barrido de `fiscal:dispatch`.
 */
class SendFiscalDocument implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'fiscal';

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $documentId) {}

    public function handle(FiscalDispatcher $dispatcher): void
    {
        $dispatcher->process($this->documentId);
    }
}
