/* UI Inventori ATK — PT Ina Nata Boga (manajemen gudang Purchasing/ATK).
 * Login lewat Keycloak (OAuth 2.0 Authorization Code + PKCE). Setiap permintaan ke API membawa
 * "Authorization: Bearer <access token>". UI tidak pernah mengakses database; semua data lewat API.
 * Menu disembunyikan menurut scope di token, tetapi yang menentukan tetap API (401/403). */
(() => {
  'use strict';

  const C = window.APP_CONFIG;
  const OIDC = `${C.keycloak}/realms/${C.realm}/protocol/openid-connect`;
  const REDIRECT = window.location.origin + '/';
  const KUNCI_SESI = 'atk_sesi';
  const app = document.getElementById('app');

  let sesi = null;   // { access, refresh, id }
  let klaim = null;  // isi (payload) access token

  // ---------- util ----------
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const tgl = (iso) => (iso ? new Date(iso).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
  const $ = (sel, el = document) => el.querySelector(sel);
  const $$ = (sel, el = document) => Array.from(el.querySelectorAll(sel));
  const adaScope = (s) => (klaim?.scope || '').split(' ').includes(s);
  const adaSalah = (daftar) => [].concat(daftar).some(adaScope);
  const lihatSemua = () => adaSalah(['atk:kelola', 'atk:setujui', 'atk:laporan']);
  const namaPengguna = () => klaim?.name || klaim?.preferred_username || 'Pengguna';
  const NAMA_PERAN = { super_admin: 'Super Admin', admin_purchasing: 'Admin Purchasing', kepala_purchasing: 'Kepala Purchasing', petugas_gudang: 'Petugas Gudang', karyawan: 'Karyawan', auditor: 'Auditor', petugas: 'Petugas Gudang' };
  const peran = () => {
    const r = [...new Set((klaim?.realm_access?.roles || []).filter((x) => NAMA_PERAN[x]).map((x) => NAMA_PERAN[x]))];
    return r.length ? r.join(', ') : 'Tanpa peran';
  };
  const pesan = (jenis, judul, isi = '') => `<div class="pesan ${jenis}"><strong>${esc(judul)}</strong>${isi}</div>`;
  const angka = (n) => Number(n ?? 0).toLocaleString('id-ID');

  const b64url = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  const acak = (n) => b64url(crypto.getRandomValues(new Uint8Array(n)));
  const tantangan = async (verifier) => b64url(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(verifier)));
  function bacaToken(t) {
    try {
      let p = t.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
      p += '='.repeat((4 - (p.length % 4)) % 4);
      return JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(p), (c) => c.charCodeAt(0))));
    } catch { return null; }
  }

  // ---------- login, logout, sesi ----------
  async function mulaiLogin(alasan) {
    const verifier = acak(48);
    const state = acak(16);
    sessionStorage.setItem('atk_pkce', JSON.stringify({ verifier, state }));
    if (alasan) sessionStorage.setItem('atk_alasan', alasan);
    const q = new URLSearchParams({
      client_id: C.clientId, redirect_uri: REDIRECT, response_type: 'code', scope: 'openid',
      state, code_challenge: await tantangan(verifier), code_challenge_method: 'S256', prompt: 'login',
    });
    location.href = `${OIDC}/auth?${q}`;
  }

  async function tanganiCallback() {
    const p = new URLSearchParams(location.search);
    if (!p.has('code') && !p.has('error')) return null;
    history.replaceState(null, '', REDIRECT + location.hash);
    if (p.has('error')) return `Login gagal: ${p.get('error_description') || p.get('error')}`;

    const simpan = JSON.parse(sessionStorage.getItem('atk_pkce') || 'null');
    sessionStorage.removeItem('atk_pkce');
    if (!simpan || simpan.state !== p.get('state')) return 'Login gagal: parameter state tidak cocok. Silakan masuk lagi.';

    let res, data;
    try {
      res = await fetch(`${OIDC}/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ grant_type: 'authorization_code', client_id: C.clientId, code: p.get('code'), redirect_uri: REDIRECT, code_verifier: simpan.verifier }),
      });
      data = await res.json();
    } catch { return `Login gagal: Keycloak tidak dapat dijangkau di ${C.keycloak}.`; }
    if (!res.ok) return `Login gagal: ${data.error_description || data.error || res.status}`;

    simpanSesi(data);
    sessionStorage.setItem('atk_token_awal', data.access_token); // untuk uji token kedaluwarsa
    return null;
  }

  function simpanSesi(t) {
    sesi = { access: t.access_token, refresh: t.refresh_token, id: t.id_token || sesi?.id };
    klaim = bacaToken(sesi.access);
    sessionStorage.setItem(KUNCI_SESI, JSON.stringify(sesi));
  }
  function muatSesi() {
    try {
      const s = JSON.parse(sessionStorage.getItem(KUNCI_SESI) || 'null');
      if (s?.access) { sesi = s; klaim = bacaToken(s.access); }
    } catch { /* abaikan */ }
  }
  function hapusSesi() { sesi = null; klaim = null; sessionStorage.removeItem(KUNCI_SESI); }

  async function segarkan() {
    if (!sesi?.refresh) return false;
    try {
      const res = await fetch(`${OIDC}/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ grant_type: 'refresh_token', client_id: C.clientId, refresh_token: sesi.refresh }),
      });
      if (!res.ok) return false;
      simpanSesi(await res.json());
      return true;
    } catch { return false; }
  }

  function keluar() {
    const id = sesi?.id;
    hapusSesi();
    sessionStorage.removeItem('atk_token_awal');
    const q = new URLSearchParams({ client_id: C.clientId, post_logout_redirect_uri: REDIRECT });
    if (id) q.set('id_token_hint', id);
    location.href = `${OIDC}/logout?${q}`;
  }

  function sesiBerakhir() {
    hapusSesi();
    sessionStorage.setItem('atk_alasan', 'Sesi Anda berakhir atau token tidak lagi valid. Silakan masuk kembali.');
    tampilLogin();
  }

  // ---------- API ----------
  class GalatApi extends Error {
    constructor(status, masalah, header = {}) { super(masalah?.title || `HTTP ${status}`); this.status = status; this.masalah = masalah; this.header = header; }
  }

  async function api(path, { method = 'GET', body, ulang = true } = {}) {
    if (klaim?.exp && klaim.exp * 1000 < Date.now() + 5000 && !(await segarkan())) { sesiBerakhir(); throw new GalatApi(401, { title: 'Sesi berakhir' }); }
    const h = { Accept: 'application/json' };
    if (body !== undefined) h['Content-Type'] = 'application/json';
    if (sesi?.access) h.Authorization = `Bearer ${sesi.access}`;

    let res;
    try {
      res = await fetch(C.apiBase + path, { method, headers: h, body: body !== undefined ? JSON.stringify(body) : undefined });
    } catch {
      throw new GalatApi(0, { title: 'API tidak dapat dijangkau', detail: `Periksa apakah layanan inventori berjalan di ${C.apiBase}.` });
    }
    if (res.status === 401 && ulang && (await segarkan())) return api(path, { method, body, ulang: false });

    const teks = await res.text();
    let data = null;
    try { data = teks ? JSON.parse(teks) : null; } catch { /* bukan JSON */ }
    if (!res.ok) throw new GalatApi(res.status, data, { retry: res.headers.get('Retry-After'), www: res.headers.get('WWW-Authenticate') });
    return data;
  }

  // Permintaan "mentah" untuk halaman Uji Akses: menampilkan status dan header apa adanya.
  async function mentah(path, { method = 'GET', body, token } = {}) {
    const h = { Accept: 'application/json' };
    if (body !== undefined) h['Content-Type'] = 'application/json';
    if (token) h.Authorization = `Bearer ${token}`;
    try {
      const res = await fetch(C.apiBase + path, { method, headers: h, body: body !== undefined ? JSON.stringify(body) : undefined });
      const teks = await res.text();
      let isi = teks;
      try { isi = JSON.stringify(JSON.parse(teks), null, 2); } catch { /* biarkan */ }
      const hdr = ['content-type', 'www-authenticate', 'retry-after', 'location'].map((k) => (res.headers.get(k) ? `${k}: ${res.headers.get(k)}\n` : '')).join('');
      return `${method} ${path}${token ? '' : '  (tanpa token)'}\nHTTP ${res.status} ${res.statusText}\n${hdr}\n${isi}`;
    } catch { return `${method} ${path}\nAPI tidak dapat dijangkau.`; }
  }

  function htmlGalat(e) {
    if (!(e instanceof GalatApi)) return pesan('galat', 'Terjadi kesalahan', esc(e.message));
    const m = e.masalah || {};
    let judul = m.title || `Galat ${e.status}`;
    let detail = m.detail || '';
    let daftar = '';
    if (e.status === 0) judul = 'API tidak dapat dijangkau';
    if (e.status === 401) { judul = 'Token tidak valid atau sudah kedaluwarsa (401)'; detail = 'Anda akan diarahkan ke halaman masuk.'; setTimeout(() => { if (sesi) sesiBerakhir(); }, 2500); }
    if (e.status === 403) { judul = 'Akses ditolak (403)'; detail = detail || 'Peran Anda tidak memiliki izin untuk operasi ini.'; }
    if (e.status === 409 && m.stok_tersedia !== undefined) detail += ` Stok tersedia: ${m.stok_tersedia}.`;
    if (e.status === 429) detail += e.header.retry ? ` Coba lagi dalam ${e.header.retry} detik.` : '';
    if (e.status === 422 && m.errors) daftar = `<ul>${Object.entries(m.errors).map(([k, v]) => `<li>${esc(k)}: ${esc([].concat(v).join(', '))}</li>`).join('')}</ul>`;
    return pesan('galat', judul, `${esc(detail)}${daftar}`);
  }

  // ---------- util tampilan ----------
  function params(form) {
    const q = new URLSearchParams();
    new FormData(form).forEach((v, k) => { if (v !== '') q.set(k, v); });
    const s = q.toString();
    return s ? `?${s}` : '';
  }

  async function unduh(path, namaBerkas) {
    const res = await fetch(C.apiBase + path, { headers: { Authorization: `Bearer ${sesi.access}`, Accept: 'text/csv' } });
    if (!res.ok) {
      let masalah = null;
      try { masalah = await res.json(); } catch { /* bukan JSON */ }
      throw new GalatApi(res.status, masalah);
    }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url; a.download = namaBerkas; document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  const badge = (s) => `<span class="lencana ${esc(s)}">${esc(s)}</span>`;
  const ringkasItem = (r) => (r.items && r.items.length
    ? r.items.map((i) => `${esc(i.kode_barang)} ×${i.jumlah}`).join(', ')
    : `${esc(r.kode_barang)} ×${r.jumlah}`);

  function tabelHtml(kolom, baris, kosong = 'Belum ada data.') {
    if (!baris.length) return `<p class="kosong">${esc(kosong)}</p>`;
    return `<div class="gulir"><table><thead><tr>${kolom.map((k) => `<th class="${k.cls || ''}">${esc(k.l)}</th>`).join('')}</tr></thead><tbody>
      ${baris.map((r, i) => `<tr>${kolom.map((k) => `<td class="${k.cls || ''}">${k.f(r, i)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
  }

  function dialog(html) {
    const d = $('#dlg');
    d.innerHTML = `${html}<div class="aksi-dialog"><button class="sekunder" id="tutup">Tutup</button></div>`;
    $('#tutup').onclick = () => d.close();
    d.showModal();
  }

  /** Dialog berisi formulir. kirim(data) harus melempar galat bila gagal; galat ditampilkan di dalam dialog. */
  function formDialog({ judul, field, nilai = {}, labelKirim = 'Simpan', kirim, catatan = '' }) {
    const d = $('#dlg');
    const kontrol = (f) => {
      const v = nilai[f.n] ?? f.def ?? '';
      const attr = `name="${f.n}"${f.req ? ' required' : ''}${f.maxlength ? ` maxlength="${f.maxlength}"` : ''}${f.pattern ? ` pattern="${f.pattern}"` : ''}${f.min !== undefined ? ` min="${f.min}"` : ''}`;
      if (f.t === 'select') return `<select ${attr}>${f.opsi.map((o) => `<option value="${esc(o.v)}"${String(o.v) === String(v) ? ' selected' : ''}>${esc(o.l)}</option>`).join('')}</select>`;
      if (f.t === 'textarea') return `<textarea ${attr} rows="3">${esc(v)}</textarea>`;
      return `<input type="${f.t || 'text'}" ${attr} value="${esc(v)}">`;
    };
    d.innerHTML = `<h3>${esc(judul)}</h3><div id="fdInfo"></div>${catatan ? `<p class="muted">${esc(catatan)}</p>` : ''}
      <form id="fd" class="form-kolom">
        ${field.map((f) => (f.t === 'checkbox'
    ? `<label class="baris-centang"><input type="checkbox" name="${f.n}"${nilai[f.n] === true ? ' checked' : ''}> ${esc(f.l)}</label>`
    : `<label>${esc(f.l)}${kontrol(f)}${f.bantuan ? `<small class="muted">${esc(f.bantuan)}</small>` : ''}</label>`)).join('')}
        <div class="aksi-dialog"><button type="button" class="sekunder" id="batal">Batal</button><button type="submit">${esc(labelKirim)}</button></div>
      </form>`;
    $('#batal').onclick = () => d.close();
    $('#fd').onsubmit = async (ev) => {
      ev.preventDefault();
      const data = {};
      for (const f of field) {
        const el = ev.target.elements[f.n];
        if (f.t === 'checkbox') data[f.n] = el.checked;
        else if (f.t === 'number' || f.num) data[f.n] = el.value === '' ? null : Number(el.value);
        else data[f.n] = el.value === '' ? (f.req ? '' : null) : el.value;
      }
      const tombol = $('button[type=submit]', ev.target);
      tombol.disabled = true;
      try { await kirim(data); d.close(); } catch (e) { $('#fdInfo').innerHTML = htmlGalat(e); tombol.disabled = false; }
    };
    d.showModal();
  }

  // ---------- kerangka tampilan ----------
  function tampilLogin() {
    const alasan = sessionStorage.getItem('atk_alasan');
    sessionStorage.removeItem('atk_alasan');
    app.innerHTML = `
      <div class="masuk">
        <h1>Inventori ATK</h1>
        <p>Manajemen gudang Purchasing/ATK<br>PT Ina Nata Boga</p>
        ${alasan ? pesan('info', alasan) : ''}
        <button id="masuk">Masuk dengan Keycloak</button>
        <p class="muted" style="margin-top:20px;font-size:13px">Login memakai OAuth 2.0 (Authorization Code + PKCE).<br>Kata sandi hanya diketik di halaman Keycloak.</p>
      </div>`;
    $('#masuk').onclick = () => mulaiLogin();
  }

  const MENU = [
    { h: '#/dashboard', t: 'Dashboard', s: 'atk:laporan', v: vDashboard },
    { h: '#/ajukan', t: 'Ajukan Permintaan', s: 'atk:ajukan', v: vAjukan },
    { h: '#/permintaan', t: 'Permintaan', s: 'atk:baca', v: vPermintaan },
    { h: '#/barang', t: 'Barang & Stok', s: ['atk:kelola', 'atk:master', 'atk:laporan'], v: vBarang },
    { h: '#/buku', t: 'Buku Transaksi', s: 'atk:laporan', v: vBuku },
    { h: '#/pembelian', t: 'Pembelian', s: 'atk:laporan', v: vPembelian },
    { h: '#/penerimaan', t: 'Penerimaan', s: 'atk:laporan', v: vPenerimaan },
    { h: '#/retur', t: 'Retur', s: 'atk:laporan', v: vRetur },
    { h: '#/laporan', t: 'Laporan', s: 'atk:laporan', v: vLaporan },
    { h: '#/master', t: 'Master Data', s: 'atk:master', v: vMaster },
    { h: '#/supplier', t: 'Supplier', s: 'atk:supplier', v: vSupplier },
    { h: '#/audit', t: 'Audit Log', s: 'atk:audit', v: vAudit },
    { h: '#/uji', t: 'Uji Akses', s: null, v: vUji },
  ];
  const menuAktif = () => MENU.filter((m) => m.s === null || adaSalah(m.s));
  const judulMenu = (m) => (m.h === '#/permintaan' && !lihatSemua() ? 'Permintaan Saya' : m.t);

  async function render() {
    if (!sesi) return tampilLogin();
    const daftar = menuAktif();
    let rute = location.hash.split('?')[0];
    if (!daftar.some((m) => m.h === rute)) rute = daftar[0].h;
    const aktif = daftar.find((m) => m.h === rute);
    const tanpaPeran = !adaSalah(['atk:baca', 'atk:ajukan', 'atk:laporan']);

    app.innerHTML = `
      <header class="atas">
        <div class="merek">Inventori ATK · PT Ina Nata Boga</div>
        <div class="pengguna"><span>${esc(namaPengguna())}</span><span class="lencana">${esc(peran())}</span><button class="kecil sekunder" id="keluar">Keluar</button></div>
      </header>
      <nav class="menu">${daftar.map((m) => `<a href="${m.h}" class="${m.h === rute ? 'aktif' : ''}">${esc(judulMenu(m))}</a>`).join('')}</nav>
      <main id="isi">${tanpaPeran ? pesan('info', 'Akun Anda belum memiliki peran', 'Hubungi Super Admin untuk mendapatkan peran. Sementara itu hanya halaman Uji Akses yang tersedia.') : ''}<div id="konten"><p class="muted">Memuat…</p></div></main>
      <dialog id="dlg"></dialog>`;
    $('#keluar').onclick = keluar;
    try { await aktif.v($('#konten')); } catch (e) { if (sesi) $('#konten').innerHTML = htmlGalat(e); }
  }

  // ---------- dashboard ----------
  async function vDashboard(el) {
    const d = (await api('/dashboard')).data;
    const r = d.ringkasan;
    const bisa = (h) => menuAktif().some((m) => m.h === h.split('?')[0]);
    const kartu = [
      ['Barang aktif', r.jumlah_barang, '', '#/barang'],
      ['Stok menipis', r.barang_menipis, r.barang_menipis ? 'bahaya' : '', '#/laporan'],
      ['Menunggu persetujuan', r.permintaan_diajukan, r.permintaan_diajukan ? 'peringatan' : '', '#/permintaan?status=diajukan'],
      ['Siap diserahkan', r.permintaan_siap_diserahkan, r.permintaan_siap_diserahkan ? 'peringatan' : '', '#/permintaan?status=disetujui'],
      ['Diserahkan bulan ini', r.permintaan_diserahkan_bulan_ini, '', '#/permintaan?status=diserahkan'],
      ['Barang masuk bulan ini', r.barang_masuk_bulan_ini, '', '#/buku'],
      ['Barang keluar bulan ini', r.barang_keluar_bulan_ini, '', '#/buku'],
    ];
    el.innerHTML = `
      <h2>Dashboard</h2>
      <div class="stat-grid">${kartu.map(([l, n, c, h]) => `
        <${bisa(h) ? `a href="${h}"` : 'div'} class="stat ${c}"><span class="stat-angka">${angka(n)}</span><span class="stat-label">${esc(l)}</span></${bisa(h) ? 'a' : 'div'}>`).join('')}</div>
      <div class="kartu"><h3>Barang yang perlu diperhatikan</h3>${tabelHtml([
    { l: 'Kode', f: (b) => `<strong>${esc(b.kode)}</strong>` }, { l: 'Nama', f: (b) => esc(b.nama) }, { l: 'Lokasi', f: (b) => esc(b.lokasi || '—') },
    { l: 'Stok', cls: 'angka', f: (b) => `${angka(b.stok)} ${esc(b.satuan)}` }, { l: 'Minimum', cls: 'angka', f: (b) => angka(b.stok_minimum) },
    { l: 'Status', f: (b) => badge(b.stok <= 0 ? 'habis' : 'menipis') }], d.barang_menipis, 'Semua stok aman.')}</div>
      <div class="kartu"><h3>Permintaan terbaru</h3>${tabelHtml([
    { l: 'Nomor', f: (p) => `<strong>${esc(p.nomor)}</strong>` }, { l: 'Diajukan', f: (p) => tgl(p.dibuat_pada) },
    { l: 'Pemohon', f: (p) => `${esc(p.pemohon)}<br><span class="muted">${esc(p.bagian)}</span>` }, { l: 'Status', f: (p) => badge(p.status) }], d.permintaan_terbaru, 'Belum ada permintaan.')}</div>`;
  }

  // ---------- karyawan: ajukan permintaan (banyak barang) ----------
  async function vAjukan(el) {
    const [barang, departemen] = await Promise.all([api('/barang'), api('/departemen')]);
    const B = barang.data;
    const D = departemen.data;
    if (B.length === 0 || D.length === 0) {
      el.innerHTML = `<h2>Ajukan Permintaan ATK</h2>${pesan('info', B.length === 0 ? 'Belum ada barang di katalog' : 'Belum ada departemen', 'Hubungi petugas gudang atau administrator untuk melengkapi data master.')}`;
      return;
    }
    const barisItem = () => `
      <div class="baris item">
        <label style="flex:1;min-width:260px">Barang<select name="kode_barang">${B.map((b) => `<option value="${esc(b.kode)}">${esc(b.kode)} — ${esc(b.nama)} (stok ${b.stok} ${esc(b.satuan)})</option>`).join('')}</select></label>
        <label>Jumlah<input type="number" name="jumlah" min="1" value="1" required></label>
        <button type="button" class="kecil bahaya hapus">Hapus</button>
      </div>`;
    el.innerHTML = `
      <h2>Ajukan Permintaan ATK</h2>
      <div id="info"></div>
      <div class="kartu"><form id="f">
        <div class="baris">
          <label>Departemen<select name="departemen_id" required>${D.map((x) => `<option value="${x.id}">${esc(x.nama)}</option>`).join('')}</select></label>
          <label style="flex:1;min-width:240px">Catatan (opsional)<input name="catatan" maxlength="500" placeholder="Kebutuhan, keperluan, atau tanggal dibutuhkan"></label>
        </div>
        <h3 style="margin-top:18px">Barang yang diminta</h3>
        <div id="daftarItem">${barisItem()}</div>
        <p><button type="button" class="sekunder" id="tambahItem">+ Tambah barang</button></p>
        <p class="muted">Pemohon: ${esc(namaPengguna())} (diambil dari akun yang login). Permintaan akan diperiksa pejabat berwenang, lalu barang diserahkan oleh gudang.</p>
        <button type="submit">Ajukan permintaan</button>
      </form></div>`;
    const f = $('#f', el);
    const daftar = $('#daftarItem', el);
    $('#tambahItem', el).onclick = () => daftar.insertAdjacentHTML('beforeend', barisItem());
    daftar.addEventListener('click', (ev) => {
      if (ev.target.classList.contains('hapus') && $$('.item', daftar).length > 1) ev.target.closest('.item').remove();
    });
    f.onsubmit = async (ev) => {
      ev.preventDefault();
      const items = $$('.item', daftar).map((r) => ({ kode_barang: $('[name=kode_barang]', r).value, jumlah: Number($('[name=jumlah]', r).value) }));
      if (new Set(items.map((i) => i.kode_barang)).size !== items.length) {
        $('#info', el).innerHTML = pesan('galat', 'Barang yang sama dipilih lebih dari sekali', 'Gabungkan jumlahnya dalam satu baris.');
        return;
      }
      const tombol = $('button[type=submit]', f);
      tombol.disabled = true;
      try {
        const r = (await api('/permintaan', { method: 'POST', body: { departemen_id: Number(f.departemen_id.value), catatan: f.catatan.value || null, items } })).data;
        $('#info', el).innerHTML = pesan('sukses', `Permintaan ${r.nomor} berhasil diajukan`, `Status: ${esc(r.status)}. <a href="#/permintaan">Lihat permintaan saya</a>`);
        daftar.innerHTML = barisItem();
        f.catatan.value = '';
      } catch (e) { $('#info', el).innerHTML = htmlGalat(e); }
      tombol.disabled = false;
    };
  }

  // ---------- daftar permintaan dan tindakan ----------
  async function vPermintaan(el) {
    const semua = lihatSemua();
    const awal = new URLSearchParams(location.hash.split('?')[1] || '');
    const departemen = semua ? (await api('/departemen')).data : [];
    const STATUS = ['diajukan', 'disetujui', 'diserahkan', 'ditolak', 'dibatalkan'];
    el.innerHTML = `
      <h2>${semua ? 'Permintaan' : 'Permintaan Saya'}</h2>
      <div id="info"></div>
      <div class="kartu"><form id="f" class="baris">
        <label>Status<select name="status"><option value="">Semua</option>${STATUS.map((s) => `<option${awal.get('status') === s ? ' selected' : ''}>${s}</option>`).join('')}</select></label>
        <label>Dari tanggal<input type="date" name="dari"></label>
        <label>Sampai tanggal<input type="date" name="sampai"></label>
        ${semua ? `<label>Departemen<select name="departemen_id"><option value="">Semua</option>${departemen.map((d) => `<option value="${d.id}">${esc(d.nama)}</option>`).join('')}</select></label>` : ''}
        <button type="submit">Terapkan</button>
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    const info = (h) => { $('#info', el).innerHTML = h; };

    const aksi = (r) => {
      const t = [`<button class="kecil sekunder" data-a="detail" data-n="${esc(r.nomor)}">Detail</button>`];
      if (adaScope('atk:setujui') && r.status === 'diajukan') {
        t.push(`<button class="kecil" data-a="setujui" data-n="${esc(r.nomor)}">Setujui</button>`, `<button class="kecil bahaya" data-a="tolak" data-n="${esc(r.nomor)}">Tolak</button>`);
      }
      if (adaScope('atk:kelola') && r.status === 'disetujui') t.push(`<button class="kecil" data-a="serahkan" data-n="${esc(r.nomor)}">Serahkan</button>`);
      if (adaScope('atk:ajukan') && !adaScope('atk:kelola') && r.status === 'diajukan') t.push(`<button class="kecil bahaya" data-a="batalkan" data-n="${esc(r.nomor)}">Batalkan</button>`);
      return t.join(' ');
    };

    const muat = async () => {
      const t = $('#tabel', el);
      try {
        const rows = (await api(`/permintaan${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Nomor', f: (r) => `<strong>${esc(r.nomor)}</strong>` },
          { l: 'Diajukan', f: (r) => tgl(r.dibuat_pada) },
          ...(semua ? [{ l: 'Pemohon', f: (r) => `${esc(r.pemohon)}<br><span class="muted">${esc(r.bagian)}</span>` }] : [{ l: 'Departemen', f: (r) => esc(r.bagian) }]),
          { l: 'Barang', f: ringkasItem },
          { l: 'Status', f: (r) => badge(r.status) },
          { l: '', f: aksi },
        ], rows, 'Tidak ada permintaan pada filter ini.');
        $$('[data-a]', t).forEach((b) => { b.onclick = () => tindakan(b.dataset.a, b.dataset.n); });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };

    const kerjakan = async (nomor, jalur, body, sukses) => {
      try {
        const r = (await api(`/permintaan/${encodeURIComponent(nomor)}/${jalur}`, { method: 'POST', body })).data;
        info(pesan('sukses', sukses(r)));
      } catch (e) { info(htmlGalat(e)); }
      muat();
    };

    const detail = async (nomor) => {
      try {
        const r = (await api(`/permintaan/${encodeURIComponent(nomor)}`)).data;
        const jejak = [
          ['Diajukan', `${esc(r.pemohon)} · ${tgl(r.dibuat_pada)}`],
          r.disetujui_oleh ? ['Disetujui', `${esc(r.disetujui_oleh)} · ${tgl(r.disetujui_pada)}`] : null,
          r.ditolak_oleh ? ['Ditolak', `${esc(r.ditolak_oleh)} — ${esc(r.alasan_penolakan)}`] : null,
          r.diserahkan_oleh ? ['Diserahkan', `${esc(r.diserahkan_oleh)} · ${tgl(r.diserahkan_pada)}`] : null,
          r.status === 'dibatalkan' ? ['Dibatalkan', `oleh pemohon · ${tgl(r.diperbarui_pada)}`] : null,
        ].filter(Boolean);
        dialog(`<h3>Detail ${esc(r.nomor)}</h3>
          <dl><dt>Status</dt><dd>${badge(r.status)}</dd><dt>Pemohon</dt><dd>${esc(r.pemohon)}</dd><dt>Departemen</dt><dd>${esc(r.bagian)}</dd><dt>Catatan</dt><dd>${esc(r.catatan || '—')}</dd></dl>
          ${tabelHtml([{ l: 'Kode', f: (i) => esc(i.kode_barang) }, { l: 'Barang', f: (i) => esc(i.nama_barang || '—') }, { l: 'Jumlah', cls: 'angka', f: (i) => `${angka(i.jumlah)} ${esc(i.satuan || '')}` }], r.items || [])}
          <h3 style="margin-top:16px">Riwayat</h3><dl>${jejak.map(([k, v]) => `<dt>${k}</dt><dd>${v}</dd>`).join('')}</dl>`);
      } catch (e) { info(htmlGalat(e)); }
    };

    const tindakan = (a, nomor) => {
      if (a === 'detail') return detail(nomor);
      if (a === 'setujui') {
        return formDialog({ judul: `Setujui permintaan ${nomor}`, labelKirim: 'Setujui', field: [{ n: 'catatan', l: 'Catatan (opsional)', t: 'textarea', maxlength: 255 }],
          kirim: async (d) => { await api(`/permintaan/${encodeURIComponent(nomor)}/persetujuan`, { method: 'POST', body: { catatan: d.catatan } }); info(pesan('sukses', `Permintaan ${nomor} disetujui`, 'Gudang dapat menyerahkan barang.')); muat(); } });
      }
      if (a === 'tolak') {
        return formDialog({ judul: `Tolak permintaan ${nomor}`, labelKirim: 'Tolak', field: [{ n: 'alasan', l: 'Alasan penolakan', t: 'textarea', req: true, maxlength: 255 }],
          kirim: async (d) => { await api(`/permintaan/${encodeURIComponent(nomor)}/penolakan`, { method: 'POST', body: { alasan: d.alasan } }); info(pesan('sukses', `Permintaan ${nomor} ditolak`)); muat(); } });
      }
      if (a === 'serahkan') {
        if (!confirm(`Serahkan barang untuk permintaan ${nomor}? Stok akan berkurang.`)) return undefined;
        return kerjakan(nomor, 'penyerahan', {}, (r) => `Permintaan ${r.nomor} diserahkan. Stok berkurang dan tercatat di Buku Transaksi atas nama ${r.diserahkan_oleh}.`);
      }
      if (a === 'batalkan') {
        if (!confirm(`Batalkan permintaan ${nomor}?`)) return undefined;
        return kerjakan(nomor, 'pembatalan', {}, (r) => `Permintaan ${r.nomor} dibatalkan.`);
      }
      return undefined;
    };

    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    muat();
  }

  // ---------- barang dan stok ----------
  const SATUAN = ['pcs', 'rim', 'box', 'pak', 'lusin', 'botol', 'set', 'buah', 'roll', 'unit'];
  const opsiKosong = (daftar, label = (x) => x.nama) => [{ v: '', l: '— tidak ada —' }, ...daftar.map((x) => ({ v: x.id, l: label(x) }))];

  async function vBarang(el) {
    const kelola = adaScope('atk:kelola');
    const [kat, lok] = await Promise.all([api('/kategori'), api('/lokasi')]);
    const K = kat.data;
    const L = lok.data;
    el.innerHTML = `
      <h2>Barang & Stok</h2>
      <div id="info"></div>
      <div class="kartu"><form id="f" class="baris">
        <label>Cari<input name="q" placeholder="Kode atau nama"></label>
        <label>Kategori<select name="kategori_id"><option value="">Semua</option>${K.map((x) => `<option value="${x.id}">${esc(x.nama)}</option>`).join('')}</select></label>
        <label>Lokasi<select name="lokasi_id"><option value="">Semua</option>${L.map((x) => `<option value="${x.id}">${esc(x.nama)}</option>`).join('')}</select></label>
        ${kelola || adaScope('atk:master') ? '<label class="baris-centang"><input type="checkbox" name="semua" value="1"> Tampilkan nonaktif</label>' : ''}
        <button type="submit">Terapkan</button>
        ${kelola ? '<button type="button" id="tambah" class="sekunder">+ Tambah barang</button>' : ''}
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    const info = (h) => { $('#info', el).innerHTML = h; };
    let data = [];

    const formBarang = (b) => [
      ...(b ? [] : [{ n: 'kode', l: 'Kode (contoh ATK-010)', req: true, pattern: '[A-Z]{3}-[0-9]{3}', maxlength: 7 }]),
      { n: 'nama', l: 'Nama barang', req: true, maxlength: 120 },
      { n: 'satuan', l: 'Satuan', t: 'select', opsi: SATUAN.map((s) => ({ v: s, l: s })) },
      { n: 'stok_minimum', l: 'Stok minimum', t: 'number', min: 0, def: 5, req: true, bantuan: 'Peringatan "menipis" muncul bila stok sama dengan atau di bawah angka ini.' },
      ...(b ? [] : [{ n: 'stok', l: 'Stok awal', t: 'number', min: 0, def: 0, bantuan: 'Dicatat sebagai barang masuk di Buku Transaksi.' }]),
      { n: 'kategori_id', l: 'Kategori', t: 'select', num: true, opsi: opsiKosong(K) },
      { n: 'lokasi_id', l: 'Lokasi penyimpanan', t: 'select', num: true, opsi: opsiKosong(L, (x) => `${x.kode} — ${x.nama}`) },
      { n: 'deskripsi', l: 'Deskripsi', maxlength: 255 },
      ...(b ? [{ n: 'aktif', l: 'Barang aktif (dapat diminta karyawan)', t: 'checkbox' }] : []),
    ];

    const tambah = () => formDialog({
      judul: 'Tambah barang', field: formBarang(null), labelKirim: 'Tambah',
      kirim: async (d) => { const r = (await api('/barang', { method: 'POST', body: d })).data; info(pesan('sukses', `Barang ${r.kode} ditambahkan`)); muat(); },
    });
    const ubah = (b) => formDialog({
      judul: `Ubah ${b.kode}`, field: formBarang(b), labelKirim: 'Simpan',
      nilai: { nama: b.nama, satuan: b.satuan, stok_minimum: b.stok_minimum, kategori_id: b.kategori?.id ?? '', lokasi_id: b.lokasi?.id ?? '', deskripsi: b.deskripsi ?? '', aktif: b.aktif },
      catatan: 'Stok tidak diubah di sini; gunakan tombol Stok.',
      kirim: async (d) => { await api(`/barang/${encodeURIComponent(b.kode)}`, { method: 'PUT', body: d }); info(pesan('sukses', `Barang ${b.kode} diperbarui`)); muat(); },
    });
    const sesuaikan = (b) => formDialog({
      judul: `Sesuaikan stok ${b.kode}`, labelKirim: 'Simpan', catatan: `Stok sekarang ${b.stok} ${b.satuan}. Setiap penyesuaian tercatat di Buku Transaksi dan Audit Log.`,
      field: [
        { n: 'alasan', l: 'Jenis penyesuaian', t: 'select', opsi: [{ v: 'barang_masuk', l: 'Barang masuk (menambah)' }, { v: 'barang_keluar', l: 'Barang keluar (mengurangi)' }, { v: 'koreksi', l: 'Koreksi (+ atau −)' }] },
        { n: 'jumlah', l: 'Jumlah', t: 'number', req: true, bantuan: 'Untuk barang masuk/keluar isi angka positif; arahnya diatur otomatis. Untuk koreksi gunakan tanda + atau −.' },
      ],
      kirim: async (d) => {
        let n = Number(d.jumlah);
        if (d.alasan === 'barang_masuk') n = Math.abs(n);
        if (d.alasan === 'barang_keluar') n = -Math.abs(n);
        const r = (await api(`/barang/${encodeURIComponent(b.kode)}/penyesuaian-stok`, { method: 'POST', body: { perubahan: n, alasan: d.alasan } })).data;
        info(pesan('sukses', `Stok ${r.kode} sekarang ${r.stok}`, `Perubahan ${n > 0 ? '+' : ''}${n} (${esc(d.alasan)}) tercatat.`));
        muat();
      },
    });

    const muat = async () => {
      const t = $('#tabel', el);
      try {
        data = (await api(`/barang${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Kode', f: (b) => `<strong>${esc(b.kode)}</strong>${b.aktif ? '' : ' <span class="lencana dibatalkan">nonaktif</span>'}` },
          { l: 'Nama', f: (b) => `${esc(b.nama)}${b.deskripsi ? `<br><span class="muted">${esc(b.deskripsi)}</span>` : ''}` },
          { l: 'Kategori', f: (b) => esc(b.kategori?.nama || '—') },
          { l: 'Lokasi', f: (b) => esc(b.lokasi?.nama || '—') },
          { l: 'Stok', cls: 'angka', f: (b) => `${angka(b.stok)} ${esc(b.satuan)}` },
          { l: 'Minimum', cls: 'angka', f: (b) => angka(b.stok_minimum) },
          { l: 'Status', f: (b) => badge(b.status_stok) },
          ...(kelola ? [{ l: '', f: (b, i) => `<button class="kecil sekunder" data-a="ubah" data-i="${i}">Ubah</button> <button class="kecil" data-a="stok" data-i="${i}">Stok</button>` }] : []),
        ], data, 'Tidak ada barang pada filter ini.');
        $$('[data-a]', t).forEach((b) => { b.onclick = () => (b.dataset.a === 'ubah' ? ubah(data[Number(b.dataset.i)]) : sesuaikan(data[Number(b.dataset.i)])); });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };

    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    if (kelola) $('#tambah', el).onclick = tambah;
    muat();
  }

  // ---------- buku transaksi ----------
  async function vBuku(el) {
    const barang = (await api('/barang?semua=1').catch(() => api('/barang'))).data;
    el.innerHTML = `
      <h2>Buku Transaksi</h2>
      <div class="kartu"><form id="f" class="baris">
        <label>Dari tanggal<input type="date" name="dari"></label>
        <label>Sampai tanggal<input type="date" name="sampai"></label>
        <label>Barang<select name="kode_barang"><option value="">Semua</option>${barang.map((b) => `<option value="${esc(b.kode)}">${esc(b.kode)}</option>`).join('')}</select></label>
        <label>Alasan<select name="alasan"><option value="">Semua</option><option>barang_masuk</option><option>barang_keluar</option><option>koreksi</option><option>retur_supplier</option></select></label>
        <button type="submit">Terapkan</button>
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    let baris = [];
    const muat = async () => {
      const t = $('#tabel', el);
      try {
        baris = (await api(`/riwayat-stok${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Waktu', f: (r) => tgl(r.waktu) },
          { l: 'Barang', f: (r) => `${esc(r.kode_barang)}<br><span class="muted">${esc(r.nama_barang)}</span>` },
          { l: 'Perubahan', cls: 'angka', f: (r) => `<strong style="color:${r.perubahan < 0 ? 'var(--bad)' : 'var(--ok)'}">${r.perubahan > 0 ? '+' : ''}${r.perubahan}</strong>` },
          { l: 'Alasan', f: (r) => esc(r.alasan) }, { l: 'Stok sesudah', cls: 'angka', f: (r) => angka(r.stok_sesudah) },
          { l: 'Oleh', f: (r) => esc(r.oleh) }, { l: 'Permintaan', f: (r) => esc(r.permintaan_nomor || '—') },
          { l: '', f: (r, i) => `<button class="kecil sekunder" data-i="${i}">Detail</button>` },
        ], baris, 'Belum ada transaksi pada filter ini.');
        $$('[data-i]', t).forEach((b) => {
          b.onclick = () => {
            const r = baris[Number(b.dataset.i)];
            dialog(`<h3>Detail transaksi</h3><dl><dt>Waktu</dt><dd>${tgl(r.waktu)}</dd><dt>Barang</dt><dd>${esc(r.kode_barang)} — ${esc(r.nama_barang)}</dd>
              <dt>Perubahan</dt><dd>${r.perubahan}</dd><dt>Alasan</dt><dd>${esc(r.alasan)}</dd><dt>Stok sesudah</dt><dd>${r.stok_sesudah}</dd>
              <dt>Dilakukan oleh</dt><dd>${esc(r.oleh)}</dd><dt>Aplikasi (klien)</dt><dd>${esc(r.klien || '—')}</dd><dt>Nomor permintaan</dt><dd>${esc(r.permintaan_nomor || '—')}</dd></dl>`);
          };
        });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };
    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    muat();
  }

  // ---------- laporan ----------
  async function vLaporan(el) {
    const [kat, lok, brg] = await Promise.all([api('/kategori'), api('/lokasi'), api('/barang')]);
    const tanggal = '<label>Dari tanggal<input type="date" name="dari"></label><label>Sampai tanggal<input type="date" name="sampai"></label>';
    const LAP = {
      stok: {
        judul: 'Stok Saat Ini', path: '/laporan/stok', berkas: 'laporan-stok.csv',
        filter: `<label>Kategori<select name="kategori_id"><option value="">Semua</option>${kat.data.map((x) => `<option value="${x.id}">${esc(x.nama)}</option>`).join('')}</select></label>
          <label>Lokasi<select name="lokasi_id"><option value="">Semua</option>${lok.data.map((x) => `<option value="${x.id}">${esc(x.nama)}</option>`).join('')}</select></label>
          <label class="baris-centang"><input type="checkbox" name="hanya_menipis" value="1"> Hanya yang menipis</label>`,
        kolom: [{ l: 'Kode', f: (r) => `<strong>${esc(r.kode)}</strong>` }, { l: 'Nama', f: (r) => esc(r.nama) }, { l: 'Kategori', f: (r) => esc(r.kategori || '—') }, { l: 'Lokasi', f: (r) => esc(r.lokasi || '—') },
          { l: 'Stok', cls: 'angka', f: (r) => `${angka(r.stok)} ${esc(r.satuan)}` }, { l: 'Minimum', cls: 'angka', f: (r) => angka(r.stok_minimum) }, { l: 'Status', f: (r) => badge(r.status) }],
      },
      kartu: {
        judul: 'Kartu Stok', path: '/laporan/kartu-stok', berkas: 'kartu-stok.csv',
        filter: `<label>Barang<select name="kode_barang" required>${brg.data.map((b) => `<option value="${esc(b.kode)}">${esc(b.kode)} — ${esc(b.nama)}</option>`).join('')}</select></label>${tanggal}`,
        kolom: [{ l: 'Waktu', f: (r) => tgl(r.waktu) }, { l: 'Alasan', f: (r) => esc(r.alasan) }, { l: 'Masuk', cls: 'angka', f: (r) => angka(r.masuk) }, { l: 'Keluar', cls: 'angka', f: (r) => angka(r.keluar) },
          { l: 'Saldo', cls: 'angka', f: (r) => `<strong>${angka(r.saldo)}</strong>` }, { l: 'Oleh', f: (r) => esc(r.oleh) }, { l: 'Permintaan', f: (r) => esc(r.permintaan_nomor || '—') }],
        meta: (m) => `<p><strong>${esc(m.barang.kode)} — ${esc(m.barang.nama)}</strong> · Saldo awal: <strong>${angka(m.stok_awal)}</strong> · Saldo akhir: <strong>${angka(m.stok_akhir)}</strong> ${esc(m.barang.satuan)}</p>`,
      },
      mutasi: {
        judul: 'Mutasi', path: '/laporan/mutasi', berkas: 'laporan-mutasi.csv', filter: tanggal,
        kolom: [{ l: 'Kode', f: (r) => `<strong>${esc(r.kode)}</strong>` }, { l: 'Nama', f: (r) => esc(r.nama) }, { l: 'Satuan', f: (r) => esc(r.satuan) }, { l: 'Stok awal', cls: 'angka', f: (r) => angka(r.stok_awal) },
          { l: 'Masuk', cls: 'angka', f: (r) => angka(r.masuk) }, { l: 'Keluar', cls: 'angka', f: (r) => angka(r.keluar) }, { l: 'Stok akhir', cls: 'angka', f: (r) => `<strong>${angka(r.stok_akhir)}</strong>` }],
      },
      pemakaian: {
        judul: 'Pemakaian per Departemen', path: '/laporan/pemakaian-departemen', berkas: 'pemakaian-per-departemen.csv', filter: tanggal,
        kolom: [{ l: 'Departemen', f: (r) => `<strong>${esc(r.departemen)}</strong>` }, { l: 'Kode', f: (r) => esc(r.kode_barang) }, { l: 'Barang', f: (r) => esc(r.nama_barang) }, { l: 'Total diserahkan', cls: 'angka', f: (r) => `${angka(r.total)} ${esc(r.satuan)}` }],
      },
    };

    el.innerHTML = `<h2>Laporan</h2><div class="tab-bar">${Object.entries(LAP).map(([k, v]) => `<button class="tab" data-t="${k}">${esc(v.judul)}</button>`).join('')}</div><div id="panel"></div>`;

    const tampil = (kunci) => {
      const L = LAP[kunci];
      $$('.tab', el).forEach((b) => b.classList.toggle('aktif', b.dataset.t === kunci));
      $('#panel', el).innerHTML = `<div class="kartu"><form id="f" class="baris">${L.filter}<button type="submit">Tampilkan</button><button type="button" id="csv" class="sekunder">Unduh CSV</button></form></div><div id="info"></div><div class="kartu" id="hasil"><p class="muted">Pilih filter lalu tekan Tampilkan.</p></div>`;
      const f = $('#f', el);
      const muat = async () => {
        const h = $('#hasil', el);
        h.innerHTML = '<p class="muted">Memuat…</p>';
        try {
          const r = await api(`${L.path}${params(f)}`);
          h.innerHTML = `${L.meta ? L.meta(r.meta) : ''}${tabelHtml(L.kolom, r.data, 'Tidak ada data pada filter ini.')}`;
        } catch (e) { h.innerHTML = htmlGalat(e); }
      };
      f.onsubmit = (ev) => { ev.preventDefault(); muat(); };
      $('#csv', el).onclick = async () => {
        if (!f.reportValidity()) return;
        const q = params(f);
        try { await unduh(`${L.path}${q}${q ? '&' : '?'}format=csv`, L.berkas); } catch (e) { $('#info', el).innerHTML = htmlGalat(e); }
      };
      if (kunci === 'stok' || kunci === 'mutasi' || kunci === 'pemakaian') muat();
    };
    $$('.tab', el).forEach((b) => { b.onclick = () => tampil(b.dataset.t); });
    tampil('stok');
  }

  // ---------- master data (kategori, departemen, lokasi, supplier) ----------
  const MASTER = {
    kategori: { judul: 'Kategori', field: [{ n: 'nama', l: 'Nama', req: true, maxlength: 80 }, { n: 'keterangan', l: 'Keterangan', maxlength: 255 }],
      kolom: [{ l: 'Nama', f: (r) => `<strong>${esc(r.nama)}</strong>` }, { l: 'Keterangan', f: (r) => esc(r.keterangan || '—') }] },
    departemen: { judul: 'Departemen', field: [{ n: 'kode', l: 'Kode (huruf besar, angka, tanda hubung)', req: true, maxlength: 10, pattern: '[A-Z0-9\\-]+' }, { n: 'nama', l: 'Nama', req: true, maxlength: 80 }],
      kolom: [{ l: 'Kode', f: (r) => `<strong>${esc(r.kode)}</strong>` }, { l: 'Nama', f: (r) => esc(r.nama) }] },
    lokasi: { judul: 'Lokasi Penyimpanan', field: [{ n: 'kode', l: 'Kode (huruf besar, angka, tanda hubung)', req: true, maxlength: 20, pattern: '[A-Z0-9\\-]+' }, { n: 'nama', l: 'Nama', req: true, maxlength: 80 }, { n: 'keterangan', l: 'Keterangan', maxlength: 255 }],
      kolom: [{ l: 'Kode', f: (r) => `<strong>${esc(r.kode)}</strong>` }, { l: 'Nama', f: (r) => esc(r.nama) }, { l: 'Keterangan', f: (r) => esc(r.keterangan || '—') }] },
    supplier: { judul: 'Supplier', field: [{ n: 'kode', l: 'Kode (mis. SUP-001)', req: true, maxlength: 20, pattern: '[A-Z0-9\\-]+' }, { n: 'nama', l: 'Nama supplier', req: true, maxlength: 120 }, { n: 'kontak', l: 'Nama kontak', maxlength: 80 },
      { n: 'telepon', l: 'Telepon', maxlength: 30 }, { n: 'email', l: 'Email', t: 'email', maxlength: 120 }, { n: 'alamat', l: 'Alamat', t: 'textarea', maxlength: 500 }, { n: 'aktif', l: 'Supplier aktif', t: 'checkbox', def: true }],
      kolom: [{ l: 'Kode', f: (r) => `<strong>${esc(r.kode)}</strong>` }, { l: 'Nama', f: (r) => esc(r.nama) }, { l: 'Kontak', f: (r) => `${esc(r.kontak || '—')}<br><span class="muted">${esc(r.telepon || '')} ${esc(r.email || '')}</span>` },
        { l: 'Status', f: (r) => badge(r.aktif ? 'aktif' : 'nonaktif') }] },
  };

  async function panelMaster(el, jenis) {
    const M = MASTER[jenis];
    el.innerHTML = `<div id="info"></div><div class="kartu"><p><button id="tambah">+ Tambah ${esc(M.judul.toLowerCase())}</button></p><div id="tabel"></div></div>`;
    const info = (h) => { $('#info', el).innerHTML = h; };
    let data = [];
    const buka = (r) => formDialog({
      judul: `${r ? 'Ubah' : 'Tambah'} ${M.judul.toLowerCase()}`, field: M.field, labelKirim: r ? 'Simpan' : 'Tambah',
      nilai: r || (jenis === 'supplier' ? { aktif: true } : {}),
      kirim: async (d) => {
        if (r) await api(`/${jenis}/${r.id}`, { method: 'PUT', body: d }); else await api(`/${jenis}`, { method: 'POST', body: d });
        info(pesan('sukses', `${M.judul} ${r ? 'diperbarui' : 'ditambahkan'}`));
        muat();
      },
    });
    const muat = async () => {
      const t = $('#tabel', el);
      try {
        data = (await api(`/${jenis}`)).data;
        t.innerHTML = tabelHtml([...M.kolom, { l: '', f: (r, i) => `<button class="kecil sekunder" data-a="ubah" data-i="${i}">Ubah</button> <button class="kecil bahaya" data-a="hapus" data-i="${i}">Hapus</button>` }], data, `Belum ada data ${M.judul.toLowerCase()}.`);
        $$('[data-a]', t).forEach((b) => {
          b.onclick = async () => {
            const r = data[Number(b.dataset.i)];
            if (b.dataset.a === 'ubah') return buka(r);
            if (!confirm(`Hapus ${M.judul.toLowerCase()} "${r.nama}"?`)) return undefined;
            try { await api(`/${jenis}/${r.id}`, { method: 'DELETE' }); info(pesan('sukses', `${M.judul} dihapus`)); } catch (e) { info(htmlGalat(e)); }
            return muat();
          };
        });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };
    $('#tambah', el).onclick = () => buka(null);
    muat();
  }

  async function vMaster(el) {
    const jenis = ['kategori', 'departemen', 'lokasi'];
    el.innerHTML = `<h2>Master Data</h2><div class="tab-bar">${jenis.map((j) => `<button class="tab" data-t="${j}">${esc(MASTER[j].judul)}</button>`).join('')}</div><div id="panel"></div>`;
    const tampil = (j) => { $$('.tab', el).forEach((b) => b.classList.toggle('aktif', b.dataset.t === j)); return panelMaster($('#panel', el), j); };
    $$('.tab', el).forEach((b) => { b.onclick = () => tampil(b.dataset.t); });
    await tampil('kategori');
  }

  async function vSupplier(el) {
    el.innerHTML = '<h2>Supplier</h2><div id="panel"></div>';
    await panelMaster($('#panel', el), 'supplier');
  }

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

  // ---------- audit log ----------
  async function vAudit(el) {
    el.innerHTML = `
      <h2>Audit Log</h2>
      <div class="kartu"><form id="f" class="baris">
        <label>Dari tanggal<input type="date" name="dari"></label><label>Sampai tanggal<input type="date" name="sampai"></label>
        <label>Aksi (awalan)<input name="aksi" placeholder="mis. permintaan atau barang"></label><label>Pelaku<input name="pelaku" placeholder="username"></label>
        <button type="submit">Terapkan</button>
      </form></div>
      <div class="kartu" id="tabel"></div>`;
    let baris = [];
    const muat = async () => {
      const t = $('#tabel', el);
      try {
        baris = (await api(`/audit-log${params($('#f', el))}`)).data;
        t.innerHTML = tabelHtml([
          { l: 'Waktu', f: (a) => tgl(a.waktu) }, { l: 'Pelaku', f: (a) => `<strong>${esc(a.pelaku)}</strong>` }, { l: 'Aksi', f: (a) => esc(a.aksi) },
          { l: 'Objek', f: (a) => `${esc(a.entitas)} ${esc(a.entitas_id || '')}` }, { l: 'Keterangan', f: (a) => esc(a.keterangan || '—') },
          { l: '', f: (a, i) => (a.data ? `<button class="kecil sekunder" data-i="${i}">Rincian</button>` : '') },
        ], baris, 'Tidak ada aktivitas pada filter ini.');
        $$('[data-i]', t).forEach((b) => { b.onclick = () => dialog(`<h3>Rincian aktivitas</h3><pre>${esc(JSON.stringify(baris[Number(b.dataset.i)].data, null, 2))}</pre>`); });
      } catch (e) { t.innerHTML = htmlGalat(e); }
    };
    $('#f', el).onsubmit = (ev) => { ev.preventDefault(); muat(); };
    muat();
  }

  // ---------- uji akses (untuk demo 401/403) ----------
  async function vUji(el) {
    const sisa = klaim?.exp ? Math.max(0, Math.round(klaim.exp - Date.now() / 1000)) : 0;
    el.innerHTML = `
      <h2>Uji Akses</h2>
      <p class="muted">Halaman ini mengirim permintaan langsung ke API untuk memperlihatkan respons 401, 403, dan lainnya. Menu yang disembunyikan tidak cukup; API tetap menolak.</p>
      <div class="kartu"><h3>Identitas dari access token</h3>
        <dl><dt>Username</dt><dd>${esc(klaim?.preferred_username)}</dd><dt>Nama</dt><dd>${esc(klaim?.name)}</dd>
        <dt>Peran</dt><dd>${esc(peran())}</dd><dt>Scope</dt><dd>${esc(klaim?.scope)}</dd><dt>Sisa masa berlaku</dt><dd>${sisa} detik</dd></dl>
        <div class="token"><code>${esc(sesi?.access)}</code></div>
        <p style="margin-bottom:0"><button class="sekunder kecil" id="salin">Salin access token</button> <span class="muted" id="salinInfo"></span></p></div>
      <div class="kartu"><h3>Coba panggil API</h3>
        <div class="baris">
          <button data-u="tanpa">Tanpa token (401)</button>
          <button data-u="rusak">Token dirusak (401)</button>
          <button data-u="awal" class="sekunder">Token awal login (uji kedaluwarsa)</button>
          <button data-u="audit" class="sekunder">Audit log (auditor/penyetuju)</button>
          <button data-u="buku" class="sekunder">Buku transaksi (laporan)</button>
          <button data-u="setujui" class="sekunder">Setujui PRM-0001 (hanya penyetuju)</button>
          <button data-u="serahkan" class="sekunder">Serahkan PRM-0001 (hanya gudang)</button>
          <button data-u="ajukan" class="sekunder">Ajukan permintaan kosong</button>
        </div>
        <pre id="hasil" style="margin-top:16px">Pilih salah satu tombol di atas.</pre></div>`;
    $('#salin', el).onclick = async () => {
      try { await navigator.clipboard.writeText(sesi.access); $('#salinInfo', el).textContent = 'Tersalin.'; } catch { $('#salinInfo', el).textContent = 'Gagal menyalin; salin manual.'; }
    };
    const kasus = {
      tanpa: () => mentah('/barang'),
      rusak: () => mentah('/barang', { token: `${sesi.access.slice(0, -4)}AAAA` }),
      awal: async () => {
        const t = sessionStorage.getItem('atk_token_awal');
        if (!t) return 'Token awal tidak tersedia. Masuk ulang untuk menyimpannya.';
        const sisaAwal = Math.round((bacaToken(t)?.exp || 0) - Date.now() / 1000);
        const r = await mentah('/barang', { token: t });
        return sisaAwal > 0 ? `Token awal masih berlaku ${sisaAwal} detik lagi, jadi diterima. Ulangi setelah lebih dari 5 menit.\n\n${r}` : r;
      },
      audit: () => mentah('/audit-log', { token: sesi.access }),
      buku: () => mentah('/riwayat-stok', { token: sesi.access }),
      setujui: () => mentah('/permintaan/PRM-0001/persetujuan', { method: 'POST', body: {}, token: sesi.access }),
      serahkan: () => mentah('/permintaan/PRM-0001/penyerahan', { method: 'POST', body: {}, token: sesi.access }),
      ajukan: () => mentah('/permintaan', { method: 'POST', body: {}, token: sesi.access }),
    };
    $$('[data-u]', el).forEach((b) => {
      b.onclick = async () => { $('#hasil', el).textContent = 'Memanggil…'; $('#hasil', el).textContent = await kasus[b.dataset.u](); };
    });
  }

  // ---------- mulai ----------
  async function mulai() {
    const galat = await tanganiCallback();
    if (galat) sessionStorage.setItem('atk_alasan', galat);
    if (!sesi) muatSesi();
    window.addEventListener('hashchange', render);
    render();
  }
  mulai();
})();
