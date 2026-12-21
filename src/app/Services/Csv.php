<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Services;

/**
 * Writes CSV text that is safe to open in a spreadsheet.
 */
class Csv
{
    /**
     * @param  list<string>  $header
     * @param  iterable<list<mixed>>  $rows
     */
    public static function write(array $header, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $header, escape: '');
        foreach ($rows as $row) {
            // A cell that starts with = + - @ could run as a formula in a spreadsheet.
            fputcsv($out, array_map(fn ($cell) => preg_match('/^[=+\-@\t\r]/', (string) $cell) ? "'".$cell : $cell, $row), escape: '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
