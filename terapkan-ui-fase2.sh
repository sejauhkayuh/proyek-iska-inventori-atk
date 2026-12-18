#!/usr/bin/env bash
# UI Fase 2: tab Pembelian, Penerimaan, dan Retur di ui-atk, plus satu endpoint kecil di backend
# (daftar supplier aktif untuk formulir pesanan, karena Petugas Gudang tidak punya scope atk:supplier).
# Jalankan dari ~/proyek-iska:  bash terapkan-ui-fase2.sh
# Aman dijalankan ulang. Cadangan: ui-atk/app.js.sebelum-fase2, ui-atk/style.css.sebelum-fase2.
set -euo pipefail

UI=ui-atk
BE=inventori-atk
[ -f "$UI/app.js" ] || { echo "Tidak menemukan $UI/app.js. Jalankan dari ~/proyek-iska."; exit 1; }
[ -f "$BE/artisan" ] || { echo "Tidak menemukan $BE/artisan. Jalankan dari ~/proyek-iska."; exit 1; }
[ -f "$BE/app/Http/Controllers/Api/PembelianController.php" ] || { echo "Backend Fase 2 belum diterapkan. Jalankan dulu terapkan-fase2.sh di $BE."; exit 1; }
command -v python3 >/dev/null || { echo "python3 diperlukan."; exit 1; }

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

cat >"$TMP/views.js" <<'FASE2_JS'
  // ---------- Fase 2: pembelian, penerimaan, retur ----------
  const rupiah = (n) => `Rp ${angka(n)}`;
  const STATUS_PO = ['draf', 'dipesan', 'diterima_sebagian', 'selesai', 'dibatalkan'];
  const namaStatus = (s) => String(s).replace(/_/g, ' ');
  const badgePo = (s) => `<span class="lencana ${esc(s)}">${esc(namaStatus(s))}</span>`;
  const ringkasBarang = (items) => (items || []).map((i) => `${esc(i.kode_barang)} ×${angka(i.jumlah)}`).join(', ');

  /** Dialog lebar berisi HTML kustom. Tombol #tutup atau #batal di dalamnya menutup dialog. */
  function dialogLebar(html) {
    const d = $('#dlg');
    d.classList.add('lebar');
    d.addEventListener('close', () => d.classList.remove('lebar'), { once: true });
    d.innerHTML = html;
    const tutup = $('#tutup', d) || $('#batal', d);
    if (tutup) tutup.onclick = () => d.close();
    d.showModal();
    return d;
  }

  async function vPembelian(el) {
    const kelola = adaScope('atk:kelola');
    const awal = new URLSearchParams(location.hash.split('?')[1] || '');
    el.innerHTML = `
      <h2>Pembelian</h2>
      <div id="info"></div>
      <div class="kartu"><form id="f" class="baris">
        <label>Status<select name="status"><option value="">Semua</option>${STATUS_PO.map((s) => `<option value="${s}"${awal.get('status') === s ? ' selected' : ''}>${esc(namaStatus(s))}</option>`).join('')}</select></label>
        <button type="submit">Terapkan</button>
        ${kelola ? '<button type="button" id="buat" class="sekunder">+ Buat pesanan</button>' : ''}
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    const info = (h) => { $('#info', el).innerHTML = h; };
    let data = [];

    const tombol = (a, n, label, kelas = '') => `<button class="kecil ${kelas}" data-a="${a}" data-n="${esc(n)}">${label}</button>`;
    const aksi = (p) => {
      const t = [tombol('detail', p.nomor, 'Detail', 'sekunder')];
      if (kelola) {
        if (p.status === 'draf') t.push(tombol('pesan', p.nomor, 'Pesan'), tombol('batalkan', p.nomor, 'Batalkan', 'bahaya'));
        if (p.status === 'dipesan') t.push(tombol('terima', p.nomor, 'Terima barang'), tombol('batalkan', p.nomor, 'Batalkan', 'bahaya'));
        if (p.status === 'diterima_sebagian') t.push(tombol('terima', p.nomor, 'Terima barang'), tombol('retur', p.nomor, 'Retur', 'bahaya'));
        if (p.status === 'selesai') t.push(tombol('retur', p.nomor, 'Retur', 'bahaya'));
      }
      return t.join(' ');
    };

    const muat = async () => {
      const t = $('#tabel', el);
      try {
        data = (await api(`/pembelian${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Nomor', f: (p) => `<strong>${esc(p.nomor)}</strong>` },
          { l: 'Dibuat', f: (p) => `${tgl(p.dibuat_pada)}<br><span class="muted">${esc(p.dibuat_oleh)}</span>` },
          { l: 'Supplier', f: (p) => esc(p.supplier?.nama || '—') },
          { l: 'Barang (diterima/dipesan)', f: (p) => (p.items || []).map((i) => `${esc(i.kode_barang)} ${angka(i.jumlah_diterima)}/${angka(i.jumlah_dipesan)}`).join(', ') },
          { l: 'Total', cls: 'angka', f: (p) => rupiah(p.total) },
          { l: 'Status', f: (p) => badgePo(p.status) },
          { l: '', f: aksi },
        ], data, 'Belum ada pesanan pembelian pada filter ini.');
        $$('[data-a]', t).forEach((b) => { b.onclick = () => tindakan(b.dataset.a, b.dataset.n); });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };

    const kerjakan = async (nomor, jalur, sukses) => {
      try {
        const r = (await api(`/pembelian/${encodeURIComponent(nomor)}/${jalur}`, { method: 'POST', body: {} })).data;
        info(pesan('sukses', sukses(r)));
      } catch (e) { info(htmlGalat(e)); }
      muat();
    };

    const detail = async (nomor) => {
      const p = data.find((x) => x.nomor === nomor);
      if (!p) return;
      let trm = [];
      let rtr = [];
      try {
        [trm, rtr] = (await Promise.all([api(`/penerimaan?pesanan=${encodeURIComponent(nomor)}`), api(`/retur?pesanan=${encodeURIComponent(nomor)}`)])).map((r) => r.data);
      } catch (e) { info(htmlGalat(e)); return; }
      dialogLebar(`<h3>Detail ${esc(p.nomor)}</h3>
        <dl><dt>Status</dt><dd>${badgePo(p.status)}</dd><dt>Supplier</dt><dd>${esc(p.supplier?.nama || '—')}</dd>
          <dt>Dibuat</dt><dd>${esc(p.dibuat_oleh)} · ${tgl(p.dibuat_pada)}</dd>
          ${p.dipesan_oleh ? `<dt>Dipesan</dt><dd>${esc(p.dipesan_oleh)} · ${tgl(p.dipesan_pada)}</dd>` : ''}
          ${p.dibatalkan_oleh ? `<dt>Dibatalkan</dt><dd>${esc(p.dibatalkan_oleh)}</dd>` : ''}
          <dt>Catatan</dt><dd>${esc(p.catatan || '—')}</dd></dl>
        ${tabelHtml([
    { l: 'Barang', f: (i) => `${esc(i.kode_barang)}<br><span class="muted">${esc(i.nama)}</span>` },
    { l: 'Dipesan', cls: 'angka', f: (i) => angka(i.jumlah_dipesan) },
    { l: 'Diterima', cls: 'angka', f: (i) => angka(i.jumlah_diterima) },
    { l: 'Diretur', cls: 'angka', f: (i) => angka(i.jumlah_diretur) },
    { l: 'Harga satuan', cls: 'angka', f: (i) => rupiah(i.harga_satuan) },
    { l: 'Subtotal', cls: 'angka', f: (i) => rupiah(i.subtotal) },
  ], p.items || [])}
        <p><strong>Total: ${rupiah(p.total)}</strong></p>
        <h3>Penerimaan</h3>${tabelHtml([
    { l: 'Nomor', f: (t) => `<strong>${esc(t.nomor)}</strong>` }, { l: 'Waktu', f: (t) => tgl(t.diterima_pada) },
    { l: 'Surat jalan', f: (t) => esc(t.no_surat_jalan || '—') }, { l: 'Barang', f: (t) => ringkasBarang(t.items) }, { l: 'Oleh', f: (t) => esc(t.diterima_oleh) },
  ], trm, 'Belum ada penerimaan.')}
        <h3 style="margin-top:16px">Retur ke supplier</h3>${tabelHtml([
    { l: 'Nomor', f: (r) => `<strong>${esc(r.nomor)}</strong>` }, { l: 'Waktu', f: (r) => tgl(r.dibuat_pada) },
    { l: 'Barang', f: (r) => ringkasBarang(r.items) }, { l: 'Alasan', f: (r) => esc(r.alasan) }, { l: 'Oleh', f: (r) => esc(r.dibuat_oleh) },
  ], rtr, 'Belum ada retur.')}
        <div class="aksi-dialog"><button class="sekunder" id="tutup">Tutup</button></div>`);
    };

    const buat = async () => {
      let supplier;
      let barang;
      try {
        [supplier, barang] = (await Promise.all([api('/supplier-aktif'), api('/barang')])).map((r) => r.data);
      } catch (e) { info(htmlGalat(e)); return; }
      if (!supplier.length) { info(pesan('info', 'Belum ada supplier aktif', 'Minta Admin Purchasing menambahkan supplier di menu Supplier terlebih dahulu.')); return; }
      if (!barang.length) { info(pesan('info', 'Belum ada barang di katalog', 'Tambahkan barang di menu Barang & Stok terlebih dahulu.')); return; }

      const baris = () => `
        <div class="baris item">
          <label style="flex:1;min-width:220px">Barang<select name="kode_barang">${barang.map((b) => `<option value="${esc(b.kode)}">${esc(b.kode)} — ${esc(b.nama)}</option>`).join('')}</select></label>
          <label>Jumlah<input type="number" name="jumlah" min="1" value="1" required></label>
          <label>Harga satuan (Rp)<input type="number" name="harga_satuan" min="0" value="0"></label>
          <button type="button" class="kecil bahaya hapus">Hapus</button>
        </div>`;
      const d = dialogLebar(`<h3>Buat pesanan pembelian</h3><div id="fdInfo"></div>
        <form id="fd" class="form-kolom">
          <label>Supplier<select name="supplier_id" required>${supplier.map((s) => `<option value="${s.id}">${esc(s.kode)} — ${esc(s.nama)}</option>`).join('')}</select></label>
          <label>Catatan (opsional)<input name="catatan" maxlength="255"></label>
          <h3>Barang yang dipesan</h3>
          <div id="daftarItem">${baris()}</div>
          <p><button type="button" class="sekunder" id="tambahItem">+ Tambah barang</button></p>
          <p class="muted">Pesanan disimpan sebagai draf. Tekan Pesan di daftar untuk mengirimnya ke supplier.</p>
          <div class="aksi-dialog"><button type="button" class="sekunder" id="batal">Batal</button><button type="submit">Simpan draf</button></div>
        </form>`);
      const daftar = $('#daftarItem', d);
      $('#tambahItem', d).onclick = () => daftar.insertAdjacentHTML('beforeend', baris());
      daftar.addEventListener('click', (ev) => {
        if (ev.target.classList.contains('hapus') && $$('.item', daftar).length > 1) ev.target.closest('.item').remove();
      });
      $('#fd', d).onsubmit = async (ev) => {
        ev.preventDefault();
        const f = ev.target;
        const items = $$('.item', daftar).map((r) => ({
          kode_barang: $('[name=kode_barang]', r).value,
          jumlah: Number($('[name=jumlah]', r).value),
          harga_satuan: Number($('[name=harga_satuan]', r).value || 0),
        }));
        if (new Set(items.map((i) => i.kode_barang)).size !== items.length) {
          $('#fdInfo', d).innerHTML = pesan('galat', 'Barang yang sama dipilih lebih dari sekali', 'Gabungkan jumlahnya dalam satu baris.');
          return;
        }
        const kirim = $('button[type=submit]', f);
        kirim.disabled = true;
        try {
          const r = (await api('/pembelian', { method: 'POST', body: { supplier_id: Number(f.elements.supplier_id.value), catatan: f.elements.catatan.value || null, items } })).data;
          d.close();
          info(pesan('sukses', `Pesanan ${r.nomor} dibuat sebagai draf`, 'Tekan Pesan untuk mengirimnya ke supplier.'));
          muat();
        } catch (e) { $('#fdInfo', d).innerHTML = htmlGalat(e); kirim.disabled = false; }
      };
    };

    /** Dialog isian jumlah per barang (dipakai untuk penerimaan dan retur). */
    const formJumlah = ({ judul, petunjuk, baris, kolomMaks, bawah, labelKirim, jalur, awalPenuh, sukses }) => {
      const d = dialogLebar(`<h3>${esc(judul)}</h3><div id="fdInfo"></div>
        <p class="muted">${esc(petunjuk)}</p>
        <form id="fd" class="form-kolom">
          <div class="gulir"><table><thead><tr><th>Barang</th><th class="angka">${esc(kolomMaks)}</th><th class="angka">Jumlah</th></tr></thead><tbody>
            ${baris.map((b) => `<tr><td>${esc(b.kode)}<br><span class="muted">${esc(b.nama)}</span></td><td class="angka">${angka(b.maks)}</td>
              <td class="angka"><input type="number" name="jml" data-kode="${esc(b.kode)}" min="0" max="${b.maks}" value="${awalPenuh ? b.maks : 0}"></td></tr>`).join('')}
          </tbody></table></div>
          ${bawah}
          <div class="aksi-dialog"><button type="button" class="sekunder" id="batal">Batal</button><button type="submit">${esc(labelKirim)}</button></div>
        </form>`);
      $('#fd', d).onsubmit = async (ev) => {
        ev.preventDefault();
        const f = ev.target;
        const items = $$('[name=jml]', d).map((x) => ({ kode_barang: x.dataset.kode, jumlah: Number(x.value || 0) })).filter((i) => i.jumlah > 0);
        if (!items.length) { $('#fdInfo', d).innerHTML = pesan('galat', 'Belum ada jumlah yang diisi', 'Isi jumlah minimal satu barang.'); return; }
        const kirim = $('button[type=submit]', f);
        kirim.disabled = true;
        try {
          const body = { items };
          ['no_surat_jalan', 'catatan', 'alasan'].forEach((k) => { if (f.elements[k] && f.elements[k].value !== '') body[k] = f.elements[k].value; });
          const r = (await api(jalur, { method: 'POST', body })).data;
          d.close();
          info(sukses(r));
          muat();
        } catch (e) { $('#fdInfo', d).innerHTML = htmlGalat(e); kirim.disabled = false; }
      };
    };

    const terima = (p) => formJumlah({
      judul: `Terima barang — ${p.nomor}`,
      petunjuk: `Supplier: ${p.supplier?.nama || '—'}. Isi jumlah yang benar-benar datang; biarkan 0 untuk barang yang belum datang. Stok bertambah otomatis dan tercatat di Buku Transaksi.`,
      kolomMaks: 'Sisa pesanan',
      baris: (p.items || []).map((i) => ({ kode: i.kode_barang, nama: i.nama, maks: i.jumlah_dipesan - i.jumlah_diterima })).filter((b) => b.maks > 0),
      awalPenuh: true,
      bawah: '<label>No. surat jalan (opsional)<input name="no_surat_jalan" maxlength="60"></label><label>Catatan (opsional)<input name="catatan" maxlength="255"></label>',
      labelKirim: 'Terima barang',
      jalur: `/pembelian/${encodeURIComponent(p.nomor)}/penerimaan`,
      sukses: (r) => pesan('sukses', `Penerimaan ${r.nomor} dicatat`, `Stok bertambah dan tercatat di Buku Transaksi. <a href="#/penerimaan">Lihat penerimaan</a>`),
    });

    const retur = (p) => formJumlah({
      judul: `Retur ke supplier — ${p.nomor}`,
      petunjuk: 'Isi jumlah barang yang dikembalikan. Stok berkurang otomatis; retur ditolak bila barang sudah terpakai (stok tidak cukup).',
      kolomMaks: 'Dapat diretur',
      baris: (p.items || []).map((i) => ({ kode: i.kode_barang, nama: i.nama, maks: i.jumlah_diterima - i.jumlah_diretur })).filter((b) => b.maks > 0),
      awalPenuh: false,
      bawah: '<label>Alasan retur<input name="alasan" required maxlength="255" placeholder="Mis. barang rusak atau salah kirim"></label>',
      labelKirim: 'Kirim retur',
      jalur: `/pembelian/${encodeURIComponent(p.nomor)}/retur`,
      sukses: (r) => pesan('sukses', `Retur ${r.nomor} dicatat`, 'Stok berkurang dan tercatat di Buku Transaksi. <a href="#/retur">Lihat retur</a>'),
    });

    const tindakan = (a, nomor) => {
      const p = data.find((x) => x.nomor === nomor);
      if (!p) return undefined;
      if (a === 'detail') return detail(nomor);
      if (a === 'terima') {
        if (!(p.items || []).some((i) => i.jumlah_dipesan - i.jumlah_diterima > 0)) { info(pesan('info', 'Semua barang sudah diterima')); return undefined; }
        return terima(p);
      }
      if (a === 'retur') {
        if (!(p.items || []).some((i) => i.jumlah_diterima - i.jumlah_diretur > 0)) { info(pesan('info', 'Tidak ada barang yang dapat diretur')); return undefined; }
        return retur(p);
      }
      if (a === 'pesan') {
        if (!confirm(`Kirim pesanan ${nomor} ke supplier? Setelah dipesan, isi pesanan tidak dapat diubah.`)) return undefined;
        return kerjakan(nomor, 'pemesanan', (r) => `Pesanan ${r.nomor} dipesan ke ${r.supplier?.nama || 'supplier'}.`);
      }
      if (a === 'batalkan') {
        if (!confirm(`Batalkan pesanan ${nomor}?`)) return undefined;
        return kerjakan(nomor, 'pembatalan', (r) => `Pesanan ${r.nomor} dibatalkan.`);
      }
      return undefined;
    };

    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    if (kelola) $('#buat', el).onclick = buat;
    muat();
  }

  async function vPenerimaan(el) {
    el.innerHTML = `
      <h2>Penerimaan Barang</h2>
      <div class="kartu"><form id="f" class="baris">
        <label>Nomor pesanan<input name="pesanan" placeholder="mis. PO-0001"></label>
        <button type="submit">Terapkan</button>
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    const muat = async () => {
      const t = $('#tabel', el);
      try {
        const rows = (await api(`/penerimaan${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Nomor', f: (r) => `<strong>${esc(r.nomor)}</strong>` },
          { l: 'Waktu', f: (r) => tgl(r.diterima_pada) },
          { l: 'Pesanan', f: (r) => esc(r.pesanan || '—') },
          { l: 'Surat jalan', f: (r) => esc(r.no_surat_jalan || '—') },
          { l: 'Barang', f: (r) => ringkasBarang(r.items) },
          { l: 'Diterima oleh', f: (r) => esc(r.diterima_oleh) },
        ], rows, 'Belum ada penerimaan barang.');
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };
    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    muat();
  }

  async function vRetur(el) {
    el.innerHTML = `
      <h2>Retur ke Supplier</h2>
      <div class="kartu"><form id="f" class="baris">
        <label>Nomor pesanan<input name="pesanan" placeholder="mis. PO-0001"></label>
        <button type="submit">Terapkan</button>
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    const muat = async () => {
      const t = $('#tabel', el);
      try {
        const rows = (await api(`/retur${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Nomor', f: (r) => `<strong>${esc(r.nomor)}</strong>` },
          { l: 'Waktu', f: (r) => tgl(r.dibuat_pada) },
          { l: 'Pesanan', f: (r) => esc(r.pesanan || '—') },
          { l: 'Barang', f: (r) => ringkasBarang(r.items) },
          { l: 'Alasan', f: (r) => esc(r.alasan) },
          { l: 'Dibuat oleh', f: (r) => esc(r.dibuat_oleh) },
        ], rows, 'Belum ada retur ke supplier.');
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };
    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    muat();
  }

FASE2_JS

cat >"$TMP/fase2.css" <<'FASE2_CSS'

/* ---- Fase 2: pembelian, penerimaan, retur ---- */
.lencana.draf { background: #eceff3; color: var(--muted); }
.lencana.dipesan { background: #fbefe3; color: var(--orange); }
.lencana.diterima_sebagian { background: #fff4d6; color: var(--warn); }
.lencana.selesai { background: #e3f3ea; color: var(--ok); }
dialog.lebar { max-width: 760px; }
dialog td input[type=number] { min-width: 90px; width: 110px; text-align: right; }
FASE2_CSS

TMP="$TMP" UI="$UI" BE="$BE" python3 - <<'PY'
import os, sys, shutil

tmp, ui, be = os.environ['TMP'], os.environ['UI'], os.environ['BE']

def baca(p):
    return open(p, encoding='utf-8').read()

def tulis(p, s):
    open(p, 'w', encoding='utf-8').write(s)

def ganti_sekali(s, lama, baru, nama):
    if s.count(lama) != 1:
        sys.exit(f"Gagal: potongan '{nama}' ditemukan {s.count(lama)} kali (harus tepat 1). Tidak ada berkas yang diubah untuk berkas ini.")
    return s.replace(lama, baru, 1)

# ---------- 1. app.js ----------
p = f'{ui}/app.js'
s = baca(p)
if 'vPembelian' in s:
    print('lewati (sudah ada): tampilan Fase 2 di app.js')
else:
    views = baca(f'{tmp}/views.js')
    s2 = s
    s2 = ganti_sekali(
        s2,
        "    { h: '#/buku', t: 'Buku Transaksi', s: 'atk:laporan', v: vBuku },\n",
        "    { h: '#/buku', t: 'Buku Transaksi', s: 'atk:laporan', v: vBuku },\n"
        "    { h: '#/pembelian', t: 'Pembelian', s: 'atk:laporan', v: vPembelian },\n"
        "    { h: '#/penerimaan', t: 'Penerimaan', s: 'atk:laporan', v: vPenerimaan },\n"
        "    { h: '#/retur', t: 'Retur', s: 'atk:laporan', v: vRetur },\n",
        'daftar MENU',
    )
    s2 = ganti_sekali(
        s2,
        '<option>barang_masuk</option><option>barang_keluar</option><option>koreksi</option></select></label>',
        '<option>barang_masuk</option><option>barang_keluar</option><option>koreksi</option><option>retur_supplier</option></select></label>',
        'filter alasan Buku Transaksi',
    )
    s2 = ganti_sekali(s2, '  // ---------- audit log ----------\n', views + '  // ---------- audit log ----------\n', 'penanda bagian audit log')
    shutil.copy(p, p + '.sebelum-fase2')
    tulis(p, s2)
    print(f'ubah              : {p} (cadangan: app.js.sebelum-fase2)')

# ---------- 2. style.css ----------
p = f'{ui}/style.css'
s = baca(p)
if 'Fase 2: pembelian' in s:
    print('lewati (sudah ada): gaya Fase 2 di style.css')
else:
    shutil.copy(p, p + '.sebelum-fase2')
    tulis(p, s.rstrip('\n') + '\n' + baca(f'{tmp}/fase2.css'))
    print(f'ubah              : {p} (cadangan: style.css.sebelum-fase2)')

# ---------- 3. backend: GET /supplier-aktif ----------
p = f'{be}/app/Http/Controllers/Api/PembelianController.php'
s = baca(p)
if 'supplierAktif' in s:
    print('lewati (sudah ada): supplierAktif di PembelianController')
else:
    s2 = ganti_sekali(s, 'use App\\Models\\PesananPembelian;\n', 'use App\\Models\\PesananPembelian;\nuse App\\Models\\Supplier;\n', 'use PesananPembelian di controller')
    metode = (
        "\n    /** Supplier aktif untuk pilihan di formulir pesanan (tidak memerlukan scope atk:supplier). */\n"
        "    public function supplierAktif(): JsonResponse\n"
        "    {\n"
        "        return response()->json([\n"
        "            'data' => Supplier::where('aktif', true)->orderBy('nama')->get(['id', 'kode', 'nama']),\n"
        "        ]);\n"
        "    }\n"
    )
    akhir = s2.rstrip().rfind('}')
    if akhir < 0:
        sys.exit('Gagal: akhir kelas PembelianController tidak ditemukan.')
    s2 = s2[:akhir].rstrip('\n') + '\n' + metode + '}\n'
    shutil.copy(p, p + '.sebelum-ui')
    tulis(p, s2)
    print(f'ubah              : {p}')

p = f'{be}/routes/api.php'
s = baca(p)
if '/supplier-aktif' in s:
    print('lewati (sudah ada): route /supplier-aktif')
else:
    jangkar = "        Route::get('/retur/{retur:nomor}', [ReturSupplierController::class, 'show']);\n"
    s2 = ganti_sekali(s, jangkar, jangkar + "        Route::get('/supplier-aktif', [PembelianController::class, 'supplierAktif']);\n", 'route retur di routes/api.php')
    shutil.copy(p, p + '.sebelum-ui')
    tulis(p, s2)
    print(f'ubah              : {p}')

# ---------- 4. test dan dokumen backend (opsional) ----------
p = f'{be}/tests/Feature/PembelianTest.php'
if os.path.exists(p) and 'test_daftar_supplier_aktif' not in baca(p):
    s = baca(p)
    akhir = s.rstrip().rfind('}')
    uji = (
        "\n    public function test_daftar_supplier_aktif_hanya_memuat_supplier_aktif(): void\n"
        "    {\n"
        "        Supplier::create(['kode' => 'SUP-002', 'nama' => 'PT Nonaktif', 'aktif' => true]);\n"
        "        DB::table('supplier')->where('kode', 'SUP-002')->update(['aktif' => false]);\n\n"
        "        $this->getJson('/api/v1/supplier-aktif')\n"
        "            ->assertOk()\n"
        "            ->assertJsonCount(1, 'data')\n"
        "            ->assertJsonPath('data.0.kode', 'SUP-001');\n"
        "    }\n"
    )
    tulis(p, s[:akhir].rstrip('\n') + '\n' + uji + '}\n')
    print(f'ubah              : {p} (+1 test)')

p = f'{be}/docs/fase2-pembelian.md'
if os.path.exists(p):
    s = baca(p)
    baris = "| GET | `/retur`, `/retur/{nomor}` | `atk:laporan` | Daftar dan detail retur. Filter `?pesanan=` |\n"
    if baris in s and '/supplier-aktif' not in s:
        tulis(p, s.replace(baris, baris + "| GET | `/supplier-aktif` | `atk:laporan` | Supplier aktif untuk pilihan di formulir pesanan |\n", 1))
        print(f'ubah              : {p}')
PY

cat <<'SELESAI'

Selesai. Langkah berikutnya:

  cd inventori-atk && ./vendor/bin/sail artisan test && cd ..
  (muat ulang http://localhost:3000 dengan Ctrl+F5, lalu masuk lagi)

Menu baru: Pembelian, Penerimaan, Retur (muncul untuk peran yang punya scope atk:laporan).
Tombol tindakan (Buat pesanan, Pesan, Terima barang, Retur, Batalkan) hanya muncul untuk Petugas Gudang (atk:kelola).
SELESAI
