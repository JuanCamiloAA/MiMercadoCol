<?php

namespace App\Console\Commands;

use App\Services\Fiscal\FiscalDispatcher;
use Illuminate\Console\Command;

/**
 * Cada minuto: los documentos electronicos que la cola no alcanzo. Envia lo pendiente vencido,
 * relee lo que esta en proceso, recupera lo tomado por un trabajo que murio y baja los archivos
 * que no llegaron. Con tope por corrida.
 */
class FiscalDispatchCommand extends Command
{
    protected $signature = 'fiscal:dispatch {--limit=100 : Cuantos documentos revisa por corrida}';

    protected $description = 'Envía y relee los documentos electrónicos pendientes';

    public function handle(FiscalDispatcher $dispatcher): int
    {
        $stats = $dispatcher->sweep(max(1, (int) $this->option('limit')));

        $this->info("Enviados: {$stats['sent']} · Releídos: {$stats['fetched']} · Recuperados: {$stats['recovered']} · Archivos: {$stats['files']}");

        return self::SUCCESS;
    }
}
