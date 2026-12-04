{{--
  Jumlah Masuk Stok untuk pembelian yang diinput accounting (PurchaseStockSync).
  Hanya tampil bila item terpilih adalah bahan Kartu Stok: <option> item
  membawa data-stock="1" dan data-unit. Field disembunyikan + dinonaktifkan
  untuk item lain, atau bila select item-nya sendiri sedang dinonaktifkan
  (mis. kategori Pengeluaran bukan Pembelian Stok).

  @param string $name   nama input
  @param string $id     id input
  @param string $select id <select> item
  @param mixed  $value  nilai awal
--}}
<div id="{{ $id }}-wrapper" class="{{ $class ?? '' }}">
  <label class="form-label" for="{{ $id }}">Jumlah Masuk Stok <span data-stock-unit class="text-slate-500"></span></label>
  <input type="number" name="{{ $name }}" id="{{ $id }}" min="0" step="any" value="{{ $value }}"
         class="form-control" placeholder="mis. 5000">
  <p class="mt-1 text-xs text-slate-500">Bahan ini dihitung per jumlah di Kartu Stok. Isi dalam satuan bahan; harga per satuan = total ÷ jumlah.</p>
</div>
<script>
  (function () {
    const wrapper = document.getElementById(@json($id.'-wrapper'));
    const input = document.getElementById(@json($id));
    const select = document.getElementById(@json($select));
    if (!wrapper || !input || !select) return;
    const unit = wrapper.querySelector('[data-stock-unit]');

    const sync = () => {
      const option = select.options[select.selectedIndex];
      const isStock = !select.disabled && !!option && option.dataset.stock === '1';
      wrapper.classList.toggle('hidden', !isStock);
      input.disabled = !isStock;
      input.required = isStock;
      unit.textContent = isStock && option.dataset.unit ? '(' + option.dataset.unit + ')' : '';
    };

    // Perubahan kategori di form Pengeluaran ikut menyalakan/mematikan select item.
    document.addEventListener('change', sync);
    // Skrip form Pengeluaran berjalan sesudah partial ini; samakan lagi setelah halaman siap.
    document.addEventListener('DOMContentLoaded', sync);
    sync();
  })();
</script>
