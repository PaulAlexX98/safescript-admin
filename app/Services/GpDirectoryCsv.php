<?php

namespace App\Services;

use App\Models\GpContact;
use InvalidArgumentException;

class GpDirectoryCsv
{
    private const HEADERS = ['GP surgery address', 'GP email'];

    // Protect spreadsheet cells while allowing an exported address to be imported again.
    private const FORMULA_PREFIX = "/^'*(?:[\\t\\r\\n]|\\s*[=+@-])/u";

    public function import($stream, ?int $assignedBy): array
    {
        $headers = fgetcsv($stream, escape: '');
        $headers = array_map(
            fn ($header) => strtolower(trim(preg_replace('/^\\xEF\\xBB\\xBF/', '', (string) $header))),
            $headers ?: [],
        );
        $addressColumn = array_search('gp surgery address', $headers, true);
        $emailColumn = array_search('gp email', $headers, true);

        if ($addressColumn === false || $emailColumn === false) {
            throw new InvalidArgumentException('The CSV must contain GP surgery address and GP email columns.');
        }

        $counts = ['added' => 0, 'duplicates' => 0, 'conflicts' => 0, 'invalid' => 0];

        while (($row = fgetcsv($stream, escape: '')) !== false) {
            if ($row === [null]) {
                continue;
            }

            $address = $this->decodeCell($row[$addressColumn] ?? '');
            $email = strtolower($this->decodeCell($row[$emailColumn] ?? ''));
            if (count($row) !== count($headers) || strlen($address) > 65535
                || ! mb_check_encoding($address, 'UTF-8') || str_contains($address, "\0")
                || strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || ($normalized = GpContact::normalizeAddress($address)) === '') {
                $counts['invalid']++;

                continue;
            }

            $contact = GpContact::query()->createOrFirst(
                ['address_hash' => GpContact::hashAddress($address)],
                [
                    'gp_address' => $address,
                    'normalized_address' => $normalized,
                    'email' => $email,
                    'assigned_by' => $assignedBy,
                ],
            );

            if ($contact->wasRecentlyCreated) {
                $counts['added']++;
            } elseif (strcasecmp($contact->email, $email) === 0) {
                $counts['duplicates']++;
            } else {
                $counts['conflicts']++;
            }
        }

        return $counts;
    }

    public function export($stream): void
    {
        fputcsv($stream, self::HEADERS, escape: '');

        foreach (GpContact::query()->select('id', 'gp_address', 'email')->lazyById() as $contact) {
            $row = array_map(
                fn (string $cell): string => preg_match(self::FORMULA_PREFIX, $cell) ? "'".$cell : $cell,
                [$contact->gp_address, $contact->email],
            );

            fputcsv($stream, $row, escape: '');
        }
    }

    private function decodeCell(string $cell): string
    {
        if (str_starts_with($cell, "'") && preg_match(self::FORMULA_PREFIX, $cell)) {
            $cell = substr($cell, 1);
        }

        return trim($cell);
    }
}
