<?php

namespace App\Http\Requests\Fiscal\Concerns;

use App\Fiscal\Providers\FiscalProviderRegistry;
use App\Fiscal\Providers\GenericApiProvider;
use Illuminate\Validation\Validator;

/**
 * Las llaves de una cuenta salen del conector (`fields()`): la pantalla y la validacion se arman
 * con lo mismo. Un si/no se guarda como «1»/«0»; un selector, solo con una de sus opciones.
 */
trait ReadsProviderFields
{
    /**
     * @return list<array<string, mixed>>
     */
    protected function providerFields(string $provider): array
    {
        $registry = app(FiscalProviderRegistry::class);

        return $registry->exists($provider) ? $registry->for($provider)->fields() : [];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected function checkFields(Validator $validator, string $provider, array $input, bool $requireSecrets): void
    {
        foreach ($this->providerFields($provider) as $field) {
            $value = $input[$field['key']] ?? null;
            $text = is_bool($value) ? ($value ? '1' : '0') : trim((string) ($value ?? ''));

            if (! empty($field['options']) && $text !== '' && ! array_key_exists($text, $field['options'])) {
                $validator->errors()->add('fields.'.$field['key'], "Elige una opción válida para «{$field['label']}».");
            }

            if ($field['required'] && empty($field['boolean']) && $text === '' && (! $field['secret'] || $requireSecrets)) {
                $validator->errors()->add('fields.'.$field['key'], "Falta «{$field['label']}».");
            }
        }

        // El conector generico no habla con la red interna.
        if ($provider === GenericApiProvider::PROVIDER && trim((string) ($input['base_url'] ?? '')) !== '') {
            $problem = GenericApiProvider::urlProblem(trim((string) $input['base_url']));

            if ($problem !== null) {
                $validator->errors()->add('fields.base_url', $problem);
            }
        }
    }

    /**
     * Las llaves partidas en publicas y secretas. Lo que el conector no declara no se guarda; una
     * secreta vacia conserva la que habia.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $currentSecrets
     * @return array{public: array<string, string>, secret: array<string, string>}
     */
    protected function splitFields(string $provider, array $input, array $currentSecrets = []): array
    {
        $public = [];
        $secret = [];

        foreach ($this->providerFields($provider) as $field) {
            $raw = $input[$field['key']] ?? null;

            if (! empty($field['boolean'])) {
                $public[$field['key']] = filter_var($raw, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';

                continue;
            }

            $value = trim((string) ($raw ?? ''));

            if ($field['secret']) {
                if ($value !== '') {
                    $secret[$field['key']] = $value;
                } elseif (isset($currentSecrets[$field['key']])) {
                    $secret[$field['key']] = (string) $currentSecrets[$field['key']];
                }

                continue;
            }

            if ($value !== '') {
                $public[$field['key']] = $value;
            }
        }

        return ['public' => $public, 'secret' => $secret];
    }
}
