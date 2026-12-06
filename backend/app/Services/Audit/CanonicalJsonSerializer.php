<?php

declare(strict_types=1);

namespace App\Services\Audit;

/**
 * Serializador JSON canónico y determinista (RN-E03-02.1).
 *Dado que PostgreSQL JSONB no garantiza orden de claves interno, ordena recursivamente
 * todas las llaves asociativas de la A a la Z antes de serializar.
 */
final class CanonicalJsonSerializer
{
    /**
     * @param array<string, mixed> $data
     */
    public function serialize(array $data): string
    {
        $sorted = $this->sortKeysRecursively($data);

        return (string) json_encode(
            $sorted,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function sortKeysRecursively(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortKeysRecursively($value);
            }
        }

        if ($this->isAssociative($data)) {
            ksort($data, SORT_STRING);
        }

        return $data;
    }

    /**
     * @param array<int|string, mixed> $array
     */
    private function isAssociative(array $array): bool
    {
        if ($array === []) {
            return false;
        }

        return ! array_is_list($array);
    }
}
