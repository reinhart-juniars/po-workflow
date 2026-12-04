<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Export Rekap Barang Masuk (revisi Des 2026 poin 4), sesuai filter yang sedang dibuka. */
class IncomingGoodsRecapExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping
{
    /** @param  Collection<int, array<string, mixed>>  $rows */
    public function __construct(protected Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['Tanggal', 'Bahan', 'Kategori', 'Jumlah', 'Satuan', 'Harga Satuan', 'Nilai', 'Supplier', 'Sumber', 'Kondisi'];
    }

    /** @param  array<string, mixed>  $row */
    public function map($row): array
    {
        return [
            $row['tanggal'],
            $row['bahan'],
            $row['kategori'],
            $row['jumlah'],
            $row['satuan'],
            $row['harga_satuan'],
            $row['nilai'],
            $row['supplier'],
            $row['sumber'],
            $row['kondisi'],
        ];
    }
}
