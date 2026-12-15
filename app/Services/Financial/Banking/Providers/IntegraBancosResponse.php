<?php

namespace App\Services\Financial\Banking\Providers;

use Carbon\CarbonImmutable;

/** Keeps API response codes separate from charge and requested-event states. */
final class IntegraBancosResponse
{
    public static function code(array $payload): ?string
    {
        return self::text($payload['codigo'] ?? null);
    }

    public static function status(array $payload): ?string
    {
        return self::text(data_get($payload, 'dados.status.codigo') ?? data_get($payload, 'data.status.codigo')
            ?? data_get($payload, 'status.codigo') ?? data_get($payload, 'status.code'));
    }

    public static function accepted(array $payload): bool
    {
        return ! self::uncertain($payload)
            && self::httpStatus($payload) < 400
            && in_array($payload['sucesso'] ?? $payload['success'] ?? null, [true, 'true', 1, '1'], true);
    }

    public static function httpStatus(array $payload): int
    {
        return (int) ($payload['_http_status'] ?? 0);
    }

    /** A failed mutation may already have reached the bank; recover by query, not by resending. */
    public static function uncertain(array $payload): bool
    {
        $httpStatus = self::httpStatus($payload);

        return in_array(self::code($payload), ['15', '17', '18', '99'], true)
            || in_array($httpStatus, [408, 429], true)
            || $httpStatus >= 500;
    }

    public static function pending(array $payload): bool
    {
        return self::code($payload) === '4' && self::status($payload) === null;
    }

    public static function authenticationRejected(array $payload): bool
    {
        return ((self::code($payload) === '16' && ($payload['sucesso'] ?? null) === false)
                || (self::status($payload) === '9' && ($payload['evento'] ?? null) === 'GERACAO'))
            && collect($payload['detalhes'] ?? [])->contains(
                fn ($detail): bool => is_array($detail) && ($detail['codigo'] ?? null) === 'invalid_access_token'
            );
    }

    public static function errorDetails(array $payload): ?string
    {
        return collect(['detalhes', 'erros', 'errors'])
            ->flatMap(fn (string $key): array => is_array($payload[$key] ?? null) ? $payload[$key] : [])
            ->map(function (mixed $error): ?string {
                if (is_scalar($error)) {
                    return (string) $error;
                }
                if (! is_array($error)) {
                    return null;
                }
                $field = filled($error['campo'] ?? null) ? $error['campo'].': ' : '';
                $message = $error['erro'] ?? $error['mensagem'] ?? $error['message'] ?? null;

                return is_scalar($message) && filled($message) ? $field.$message : null;
            })->filter()->unique()->implode('; ') ?: null;
    }

    public static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        if (str_ends_with($value, 'Z')) {
            $value = substr($value, 0, -1).'+00:00';
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value, config('app.timezone'));
                if ($date && $date->format($format) === $value) {
                    return $date;
                }
            } catch (\Throwable) {
                // Try the next explicitly supported format; never replace invalid dates with now().
            }
        }

        return null;
    }

    public static function paymentDate(array $payload): mixed
    {
        return data_get($payload, 'dados.data_pagamento') ?? data_get($payload, 'data.data_pagamento') ?? $payload['data_pagamento'] ?? null;
    }

    public static function paidAmount(array $payload): mixed
    {
        return data_get($payload, 'dados.valor_pago') ?? data_get($payload, 'data.valor_pago') ?? $payload['valor_pago'] ?? null;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
