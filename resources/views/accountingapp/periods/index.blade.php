@extends('layouts.accountingapp', ['title' => 'Monitoring Piutang'])

@section('content')
  @php
    $viewMode = $viewMode ?? 'outstanding';
    $isPaidView = $viewMode === 'paid';
    $isShowingAllOutstanding = ! $isPaidView
        && blank($dateFrom)
        && blank($dateTo)
        && blank($urgency ?? null)
        && blank($customerSearch ?? null)
        && blank($poNumberSearch ?? null);
  @endphp

  <h1 class="page-title mb-6">Monitoring Piutang</h1>

  {{-- Tab nav --}}
  <div class="mb-4 flex flex-wrap gap-2">
    <a href="{{ route('accountingapp.periods.index') }}"
       class="chip {{ ! $isPaidView ? 'bg-brand-500 text-white' : 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50' }}">
      Outstanding
    </a>
    <a href="{{ route('accountingapp.periods.index', ['view' => 'paid']) }}"
       class="chip {{ $isPaidView ? 'bg-brand-500 text-white' : 'bg-white text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50' }}">
      Sudah Dilunasi
    </a>
  </div>

  @if (! $isPaidView)
  <div class="mb-3 notice-soft-amber">
    Piutang jatuh tempo hari ini / lewat jatuh tempo: <strong>{{ number_format($dueReceivablesCount ?? 0) }}</strong> |
    7 hari ke depan: <strong>{{ number_format($dueSoonReceivablesCount ?? 0) }}</strong>
  </div>
  @endif

  @include('partials.report-export-actions', [
    'excelUrl' => route('accountingapp.periods.export.excel', request()->query()),
    'pdfUrl' => route('accountingapp.periods.export.pdf', request()->query()),
    'caption' => $isPaidView
        ? 'Export daftar piutang yang sudah dilunasi mengikuti filter yang aktif.'
        : 'Export monitoring piutang mengikuti filter jatuh tempo yang sedang aktif.',
  ])

  @if ($isPaidView)
    {{-- ====== PAID VIEW ====== --}}
    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 mb-6">
      <div class="stat-card">
        <div class="stat-label">Jumlah PO Lunas</div>
        <div class="stat-value text-emerald-600">{{ number_format($countPaid ?? 0, 0, ',', '.') }}</div>
      </div>
      <div class="stat-card">
        <div class="stat-label">Total Nominal Pelunasan</div>
        <div class="stat-value text-emerald-700">Rp {{ number_format((float) ($totalPaid ?? 0), 0, ',', '.') }}</div>
      </div>
    </div>

    <div class="table-card">
      <x-table-toolbar title="Daftar Piutang Sudah Dilunasi" :action="route('accountingapp.periods.index')" :keep="['view']"
        :filters="[
          ['type' => 'date-range', 'label' => 'Tanggal Bayar', 'from' => 'date_from', 'to' => 'date_to',
           'value' => [$dateFrom, $dateTo]],
          ['type' => 'select', 'name' => 'cash_account_id', 'label' => 'Akun Kas', 'placeholder' => 'Semua akun',
           'options' => $cashAccounts->mapWithKeys(fn ($a) => [$a->id => $a->name.' ('.($a->type === 'bank' ? 'Bank' : 'Tunai').')']), 'value' => $cashAccountId ?? null],
          ['type' => 'text', 'name' => 'customer', 'label' => 'Customer', 'placeholder' => 'Cari nama customer',
           'value' => $customerSearch ?? null],
        ]" />

      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-gray-50">
            <tr>
              <th class="text-left px-4 py-2">Tgl Pembayaran</th>
              <th class="text-left px-4 py-2">No. PO</th>
              <th class="text-left px-4 py-2">Nama Customer</th>
              <th class="text-left px-4 py-2">Akun Kas</th>
              <th class="text-right px-4 py-2">Nominal</th>
            </tr>
          </thead>
          <tbody>
            @forelse($periods as $po)
              <tr class="border-t">
                <td class="px-4 py-2">
                  {{ optional($po->cash_received_at)->format('d-m-Y') ?? '-' }}
                  <div class="mt-1 text-xs text-gray-500">
                    {{ optional($po->cash_received_at)->format('H:i') }}
                  </div>
                </td>
                <td class="px-4 py-2">
                  {{ $po->po_number }}
                  @if (! empty($po->items_summary))
                    <div class="mt-1 text-xs text-gray-500">{{ $po->items_summary }}</div>
                  @endif
                </td>
                <td class="px-4 py-2">{{ $po->customer->name ?? '-' }}</td>
                <td class="px-4 py-2">
                  @if ($po->cashAccount)
                    {{ $po->cashAccount->name }}
                    <span class="text-xs text-gray-500">({{ $po->cashAccount->type === 'bank' ? 'Bank' : 'Tunai' }})</span>
                  @else
                    -
                  @endif
                </td>
                <td class="px-4 py-2 text-right">Rp {{ number_format((float) $po->total_amount, 0, ',', '.') }}</td>
              </tr>
            @empty
              <tr>
                <td colspan="5" class="px-4 py-6 text-center text-gray-500">
                  Belum ada piutang yang dilunasi pada periode ini.
                </td>
              </tr>
            @endforelse
          </tbody>
          @if (($countPaid ?? 0) > 0)
            <tfoot class="bg-slate-50">
              <tr>
                <td colspan="4" class="px-4 py-2 text-right font-semibold">Total</td>
                <td class="px-4 py-2 text-right font-semibold">Rp {{ number_format((float) ($totalPaid ?? 0), 0, ',', '.') }}</td>
              </tr>
            </tfoot>
          @endif
        </table>
      </div>

      <div class="p-4">
        {{ $periods->links() }}
      </div>
    </div>


  @else
    {{-- ====== OUTSTANDING VIEW ====== --}}

  <div class="grid grid-cols-1 gap-3 md:grid-cols-4 mb-6">
    <div class="stat-card">
      <div class="stat-label">Lewat Jatuh Tempo</div>
      <div class="stat-value text-red-600">{{ number_format($overdueReceivablesCount ?? 0, 0, ',', '.') }}</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Jatuh Tempo Hari Ini</div>
      <div class="stat-value text-amber-600">{{ number_format($dueTodayReceivablesCount ?? 0, 0, ',', '.') }}</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">7 Hari Ke Depan</div>
      <div class="stat-value {{ ($dueSoonReceivablesCount ?? 0) > 0 ? 'text-amber-600' : 'text-slate-900' }}">{{ number_format($dueSoonReceivablesCount ?? 0, 0, ',', '.') }}</div>
    </div>
    <div class="stat-card">
      <div class="stat-label">Tanpa Jatuh Tempo</div>
      <div class="stat-value text-slate-700">{{ number_format($openReceivablesWithoutDueDateCount ?? 0, 0, ',', '.') }}</div>
    </div>
  </div>

  <div class="table-card">
    <x-table-toolbar title="Daftar Monitoring Piutang" :action="route('accountingapp.periods.index')"
      :shortcuts="[
        'Lewat jatuh tempo' => route('accountingapp.periods.index', ['urgency' => 'overdue']),
        'Jatuh tempo hari ini' => route('accountingapp.periods.index', ['urgency' => 'today']),
        '7 hari lagi' => route('accountingapp.periods.index', ['urgency' => 'next_7_days']),
        'Tanpa jatuh tempo' => route('accountingapp.periods.index', ['urgency' => 'no_due_date']),
      ]"
      :filters="[
        ['type' => 'date-range', 'label' => 'Jatuh Tempo', 'from' => 'date_from', 'to' => 'date_to',
         'value' => [$dateFrom, $dateTo]],
        ['type' => 'select', 'name' => 'urgency', 'label' => 'Status Jatuh Tempo', 'placeholder' => 'Semua',
         'options' => ['overdue' => 'Lewat Jatuh Tempo', 'today' => 'Hari Ini', 'next_7_days' => '7 Hari Lagi', 'no_due_date' => 'Tanpa Jatuh Tempo'],
         'value' => $urgency ?? null],
        ['type' => 'text', 'name' => 'customer', 'label' => 'Customer', 'placeholder' => 'Cari nama customer',
         'value' => $customerSearch ?? null],
        ['type' => 'text', 'name' => 'po_number', 'label' => 'No. PO', 'placeholder' => 'Cari no PO',
         'value' => $poNumberSearch ?? null],
      ]" />

    @if (($legacyReceivablesCount ?? 0) > 0)
      <div class="mx-5 mt-5 notice-soft-amber">
        Terdeteksi <strong>{{ number_format($legacyReceivablesCount, 0, ',', '.') }}</strong> piutang dari data lama.
        Baris dengan badge <span class="badge-soft-slate">Legacy</span> tetap dihitung outstanding selama belum ada penerimaan kas.
      </div>
    @endif

    {{-- Lunasi beberapa piutang sekaligus (revisi Des 2026): centang PO, pilih
         akun kas & tanggal sekali. Centang di tabel memakai atribut form= supaya
         form per baris tetap berdiri sendiri. --}}
    <form method="POST" action="{{ route('accountingapp.periods.complete-bulk') }}" id="bulk-settle-form"
          class="mx-5 mt-5 flex flex-wrap items-end gap-3 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3"
          onsubmit="return confirm('Lunasi ' + (this.dataset.count || 0) + ' piutang terpilih (' + (this.dataset.total || 'Rp 0') + ')?')">
      @csrf
      @foreach (['customer', 'po_number', 'urgency', 'date_from', 'date_to'] as $keep)
        @if (filled(request($keep)))
          <input type="hidden" name="{{ $keep }}" value="{{ request($keep) }}">
        @endif
      @endforeach
      <div class="min-w-[12rem]">
        <div class="text-xs font-medium text-slate-500">Terpilih</div>
        <div class="text-sm font-semibold text-slate-900"><span data-bulk-count>0</span> PO · <span data-bulk-total>Rp 0</span></div>
      </div>
      <div>
        <label class="form-label" for="bulk-settle-date">Tanggal pelunasan</label>
        <input type="date" name="cash_received_at" id="bulk-settle-date" class="form-control"
               value="{{ old('cash_received_at', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
      </div>
      <div>
        <label class="form-label" for="bulk-settle-account">Akun Kas</label>
        <select name="cash_account_id" id="bulk-settle-account" class="form-control" required>
          <option value="">Pilih Akun Kas</option>
          @foreach($cashAccounts as $cashAccount)
            <option value="{{ $cashAccount->id }}" @selected(old('cash_account_id') == $cashAccount->id)>
              {{ $cashAccount->name }} ({{ $cashAccount->type === 'bank' ? 'Bank' : 'Tunai' }})
            </option>
          @endforeach
        </select>
      </div>
      <button type="submit" class="btn-success" data-bulk-submit disabled>Lunasi Terpilih</button>
      <p class="basis-full text-xs text-slate-500">
        Customer membayar beberapa PO sekaligus? Cari nama customer, centang PO-nya (atau centang judul kolom untuk semua di halaman ini), lalu lunasi sekali klik.
      </p>
      @error('po_ids')
        <p class="basis-full text-sm text-red-600">{{ $message }}</p>
      @enderror
    </form>

    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-gray-50">
          <tr>
            <th class="w-10 px-4 py-2">
              <input type="checkbox" data-bulk-all aria-label="Pilih semua piutang di halaman ini">
            </th>
            <th class="text-left px-4 py-2">Tanggal PO</th>
            <th class="text-left px-4 py-2">Nama Customer</th>
            <th class="text-left px-4 py-2">Pesanan</th>
            <th class="text-right px-4 py-2">Total Nilai</th>
            <th class="text-left px-4 py-2">Jatuh Tempo</th>
            <th class="text-left px-4 py-2">Sisa Hari</th>
            <th class="text-left px-4 py-2">Aksi</th>
          </tr>
        </thead>
        <tbody>
          @forelse($periods as $po)
            @php
              $days = $po->days_remaining;
              $isOverdue = is_numeric($days) && $days < 0;
            @endphp
            <tr class="border-t">
              <td class="px-4 py-2">
                <input type="checkbox" name="po_ids[]" value="{{ $po->id }}" form="bulk-settle-form"
                       data-bulk-item data-amount="{{ (float) $po->total_amount }}"
                       aria-label="Pilih {{ $po->po_number }}">
              </td>
              <td class="px-4 py-2">
                {{ optional($po->created_at)->format('d-m-Y') ?? '-' }}
                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-gray-500">
                  <span>{{ $po->po_number }}</span>
                  @if ($po->is_legacy_receivable ?? false)
                    <span class="badge-soft-slate">Legacy</span>
                  @endif
                </div>
              </td>
              <td class="px-4 py-2">{{ $po->customer->name ?? '-' }}</td>
              <td class="px-4 py-2">{{ $po->items_summary ?: '-' }}</td>
              <td class="px-4 py-2 text-right">Rp {{ number_format((float) $po->total_amount, 0, ',', '.') }}</td>
              <td class="px-4 py-2">
                {{ $po->due_date ? $po->due_date->format('d-m-Y') : '-' }}
              </td>
              <td class="px-4 py-2">
                @if (is_null($days))
                  -
                @elseif ($days < 0)
                  <span class="text-red-600 font-medium">Telat {{ abs((int) $days) }} hari</span>
                @elseif ($days === 0)
                  <span class="text-amber-600 font-medium">Jatuh tempo hari ini</span>
                @else
                  <span class="{{ $days <= 3 ? 'text-amber-600' : 'text-gray-700' }}">{{ (int) $days }} hari lagi</span>
                @endif
              </td>
              <td class="px-4 py-2">
                <form method="POST" action="{{ route('accountingapp.periods.complete', $po->id) }}"
                      onsubmit="return confirm('Konfirmasi pembayaran piutang ini?')">
                  @csrf
                  <div class="flex flex-col gap-2">
                    <input type="date" name="cash_received_at" class="form-control"
                           value="{{ now()->toDateString() }}"
                           max="{{ now()->toDateString() }}"
                           required
                           title="Tanggal pelunasan piutang">
                    <select name="cash_account_id" class="form-control" required>
                      <option value="">Pilih Akun Kas</option>
                      @foreach($cashAccounts as $cashAccount)
                        <option value="{{ $cashAccount->id }}">
                          {{ $cashAccount->name }} ({{ $cashAccount->type === 'bank' ? 'Bank' : 'Tunai' }})
                        </option>
                      @endforeach
                    </select>
                    <button type="submit" class="btn-success">
                      Konfirmasi Pembayaran
                    </button>
                  </div>
                </form>
              </td>
            </tr>
          @empty
            <tr>
              <td colspan="8" class="px-4 py-6 text-center text-gray-500">
                @if (!empty($customerSearch) || !empty($poNumberSearch))
                  Tidak ada piutang outstanding yang cocok dengan filter pencarian.
                @else
                  Belum ada piutang outstanding.
                @endif
              </td>
            </tr>
          @endforelse
        </tbody>
      </table>
    </div>

    <div class="p-4">
      {{ $periods->links() }}
    </div>
  </div>

  <script>
    (function () {
      const form = document.getElementById('bulk-settle-form');
      if (!form) return;
      const items = Array.from(document.querySelectorAll('[data-bulk-item]'));
      const all = document.querySelector('[data-bulk-all]');
      const count = form.querySelector('[data-bulk-count]');
      const total = form.querySelector('[data-bulk-total]');
      const submit = form.querySelector('[data-bulk-submit]');
      const rupiah = (v) => 'Rp ' + new Intl.NumberFormat('id-ID').format(Math.round(v));

      const sync = () => {
        const chosen = items.filter((item) => item.checked);
        const sum = chosen.reduce((acc, item) => acc + Number(item.dataset.amount || 0), 0);
        count.textContent = chosen.length;
        total.textContent = rupiah(sum);
        form.dataset.count = chosen.length;
        form.dataset.total = rupiah(sum);
        submit.disabled = chosen.length === 0;
        if (all) {
          all.checked = chosen.length > 0 && chosen.length === items.length;
          all.indeterminate = chosen.length > 0 && chosen.length < items.length;
        }
      };

      items.forEach((item) => item.addEventListener('change', sync));
      all?.addEventListener('change', () => {
        items.forEach((item) => { item.checked = all.checked; });
        sync();
      });
      sync();
    })();
  </script>

  @endif
@endsection


