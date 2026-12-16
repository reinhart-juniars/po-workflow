<?php

namespace App\Exports;

/**
 * Export halaman Tarik Resep. Sheet pertama memakai kolom yang sama dengan
 * export SPK PRA di Master Menu Revamp (No, Order, QTY, Satuan, Pelaksana) dan
 * jumlah dalam satuan takaran resep, karena gudang menempelkannya ke berkas
 * Excel sendiri; sheet kedua rekap bahan & stok seperti breakdown SPK; sheet
 * ketiga harga jual menu (revisi user, Des 2026), terpisah supaya kolom sheet
 * pertama tetap lurus saat ditempel.
 */
class RecipePullExport extends MaterialBreakdownExport
{
    /**
     * @param  array<string, mixed>  $breakdown
     * @param  list<array<string, mixed>>  $salePrices  baris RecipePull::getSalePriceRows()
     */
    public function __construct(
        array $breakdown,
        protected array $salePrices = [],
    ) {
        parent::__construct($breakdown);
    }

    public function sheets(): array
    {
        return [
            new MaterialBreakdownSheet('Tarik Resep', $this->orderRows()),
            new MaterialBreakdownSheet('Rekap Bahan', $this->recapRows()),
            new MaterialBreakdownSheet('Harga Jual', $this->salePriceRows()),
        ];
    }

    /**
     * Sama dengan tabel Harga jual menu di halaman: Nilai Jual = jumlah x Harga
     * Lapak (Non Lapak bila lapak kosong). Angka dibiarkan angka supaya bisa
     * dijumlah di Excel; harga kosong jadi sel kosong.
     *
     * @return list<list<mixed>>
     */
    protected function salePriceRows(): array
    {
        $rows = [['Menu Jual', 'Resep', 'Jumlah', 'Satuan', 'Harga Lapak', 'Harga Non Lapak', 'Nilai Jual', 'Keterangan']];

        foreach ($this->salePrices as $row) {
            $note = null;
            if ($row['product'] === null) {
                $note = $row['sub'] ? 'Sub-menu, tidak dijual sendiri' : 'Belum tertaut ke menu jual';
                if ($row['target'] !== null) {
                    $note .= ' · harga jual target resep '.number_format((float) $row['target'], 0, ',', '.');
                }
            }

            $rows[] = [
                $row['product'] ?? '-', $row['menu'], $row['qty'], $row['unit'],
                $row['lapak'], $row['non_lapak'], $row['value'], $note,
            ];
        }

        $values = array_filter(array_column($this->salePrices, 'value'), fn ($v) => $v !== null);
        if ($values !== []) {
            $rows[] = ['Total', '', '', '', '', '', round(array_sum($values), 2), ''];
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    protected function orderRows(): array
    {
        $rows = [['', 'No', 'Order', 'QTY', 'Satuan', 'Pelaksana']];

        foreach ($this->breakdown['menus'] as $index => $menu) {
            $rows[] = ['', $index + 1, 'siapkan komponen '.$menu['label'], $menu['qty'], $menu['unit'], ''];
            array_push($rows, ...$this->branchRows($menu['tree'], 0));

            foreach ($menu['issues'] as $issue) {
                $rows[] = ['', '', 'catatan: '.$issue];
            }

            // Harus berisi satu sel: baris [] dibuang Laravel Excel.
            $rows[] = [''];
        }

        foreach ($this->breakdown['missing'] as $menu) {
            $rows[] = ['', '', 'BELUM ADA RESEP: '.$menu['label'].' ('.$menu['qty'].' '.$menu['unit'].')'];
        }

        return $rows;
    }

    /**
     * Baris satu tingkat resep, dikelompokkan per bagian (urutan kemunculan).
     * Bahan di dalam sub-menu diberi indentasi di bawah baris sub-menunya.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<list<mixed>>
     */
    protected function branchRows(array $nodes, int $depth): array
    {
        $rows = [];
        $indent = str_repeat('    ', $depth);

        foreach (collect($nodes)->groupBy(fn ($node) => (string) ($node['section'] ?? '')) as $section => $group) {
            if ((string) $section !== '') {
                $rows[] = ['', '', $indent.$section];
            }

            foreach ($group as $node) {
                $rows[] = ['', '', $indent.$node['name'], $node['qty'], $node['unit']];
                array_push($rows, ...$this->branchRows($node['children'], $depth + 1));
            }
        }

        return $rows;
    }
}
