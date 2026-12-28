<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Export generik: data dari App\Services\SheetData (sama dengan sync Google Sheet).
 */
class SheetExport implements FromArray, WithHeadings
{
    public function __construct(
        private readonly array $headers,
        private readonly array $rows,
    ) {}

    public function array(): array
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headers;
    }
}
