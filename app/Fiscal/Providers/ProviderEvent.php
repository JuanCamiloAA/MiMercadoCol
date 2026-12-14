<?php

namespace App\Fiscal\Providers;

/**
 * Un aviso del proveedor con la firma ya verificada: a que documento se refiere y que dice. Nunca
 * se le cree sin `fetch()`: el aviso solo es una pista.
 */
final class ProviderEvent
{
    public function __construct(
        public readonly ?string $uuid,
        public readonly ?string $providerDocumentId = null,
        public readonly ?string $status = null,
        public readonly bool $ignorable = false,
    ) {}
}
