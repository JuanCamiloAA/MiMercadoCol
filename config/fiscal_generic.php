<?php

/*
 * Conector generico de facturacion electronica (`generic`): el contrato es del sistema, no de un
 * proveedor (anexo B de context/PROMPT_FACTURACION_ELECTRONICA.md, esquema 1). Un integrador lo
 * implementa en un servicio intermedio para conectar un proveedor que no tiene conector propio.
 *
 * Verificado: 2026-12-11 (contrato propio; cambia solo con una version nueva del esquema).
 *
 * - Enviar: POST {base_url}/documents. Encabezados `Idempotency-Key: {uuid}-{revision}`,
 *   `X-Timestamp: {segundos unix}` y `X-Signature: sha256={hex(hmac_sha256("{ts}.{cuerpo}", secret))}`.
 *   Responde 200, 201 o 202 con `{status, prefix, number, cufe, qr, id, validated_at, messages}`.
 *   Un 4xx (menos 408 y 429) es rechazo; 408, 429, 5xx o la falta de respuesta, error reintentable.
 * - Consultar: GET {base_url}/documents/{uuid}, con la misma firma sobre un cuerpo vacio. 404 = no
 *   lo tiene (se reenvia con el mismo numero).
 * - Archivos (con `provides_files`): GET {base_url}/documents/{uuid}/pdf y /xml.
 * - Avisos: POST a la URL del webhook de la cuenta con `{uuid, status}` y la misma firma. Solo son
 *   una pista: el sistema consulta antes de creerles.
 */
return [
    'schema' => 1,

    // Cuanto puede diferir `X-Timestamp` del reloj del servidor en un aviso (segundos).
    'signature_tolerance' => 300,

    'timeouts' => [
        'connect' => 10,
        'response' => 20,
    ],
];
