<?php

namespace App\Fiscal\Providers;

/**
 * El resultado de «Probar conexión»: si respondio, que se le dice a la persona y algun detalle
 * util (el ambiente que respondio, el nombre del software).
 */
final class ProviderTestResult
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly bool $ok,
        public readonly string $message,
        public readonly array $details = [],
    ) {}
}
