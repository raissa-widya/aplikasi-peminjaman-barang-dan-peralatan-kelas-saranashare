/* Mengganti penyimpanan localStorage dengan API */
(function () {
  const peran = document.currentScript.dataset.role || ''; // kosong = halaman login
  const keLogin = () => location.replace('login.html' + (peran ? '?need=' + peran : ''));
  let cache = { kategori: [], barang: [], anggota: [], transaksi: [] };
  const KUNCI = { kategori: 'id', barang: 'kode', anggota: 'nim' };

  function api(method, params, body) {
    const x = new XMLHttpRequest();
    x.open(method, 'api.php?' + new URLSearchParams(params), false); // sinkron, mengikuti alur frontend
    if (body) x.setRequestHeader('Content-Type', 'application/json');
    try { x.send(body ? JSON.stringify(body) : null); if (x.status === 401 && peran) keLogin(); try { return JSON.parse(x.responseText); }
      catch (e) { return { ok: false, msg: 'Respons server tidak valid (HTTP ' + x.status + '): ' + x.responseText.replace(/<[^>]+>/g, ' ').trim().slice(0, 150) }; } }
    catch (e) { return { ok: false, msg: 'Server tidak bisa dihubungi. Buka lewat http://localhost/..., bukan klik dua kali file.' }; }
  }
  function muat() {
    const r = api('GET', { r: 'semua' });
    if (r.ok) cache = r.data; else SS.toast(r.msg, 'error');
  }
  function kirim(method, params, body) {
    const r = api(method, params, body);
    muat();
    return { ok: r.ok, msg: r.msg, trx: r.data };
  }

  SS.list = n => JSON.parse(JSON.stringify(cache[n] || []));
  SS.save = (n, arr) => {
    const k = KUNCI[n];
    if (!k) return; // transaksi hanya diubah lewat fungsi di bawah
    const lama = new Map(cache[n].map(o => [o[k], o]));
    const tugas = [];
    arr.forEach(o => {
      const a = lama.get(o[k]);
      lama.delete(o[k]);
      // ganti nama kategori sudah otomatis di database
      if (n === 'barang' && a && !cache.kategori.some(c => c.nama === o.kategori)) return;
      if (!a) tugas.push(['POST', { r: n }, o]);
      else if (JSON.stringify(a) !== JSON.stringify(o)) tugas.push(['PUT', { r: n, id: o[k] }, o]);
    });
    lama.forEach((o, id) => tugas.push(['DELETE', { r: n, id }]));
    tugas.forEach(t => { const r = api(...t); if (!r.ok) SS.toast(r.msg, 'error'); });
    muat();
  };

  const aksi = (id, a, body) => kirim('POST', { r: 'transaksi', id, aksi: a }, body || {});
  SS.buatTransaksi = o => kirim('POST', { r: 'transaksi' }, o);
  SS.editTransaksi = (id, o) => kirim('PUT', { r: 'transaksi', id }, o);
  SS.hapusPengajuan = (id, nim) => kirim('DELETE', { r: 'transaksi', id, nim });
  SS.setujui = id => aksi(id, 'setujui');
  SS.tolak = (id, alasan) => aksi(id, 'tolak', { alasan });
  SS.batalkan = id => aksi(id, 'batalkan');
  SS.mintaKembali = (id, nim) => aksi(id, 'minta-kembali', { nim });
  SS.kembalikan = (id, kondisiAkhir, catatan) => aksi(id, 'kembalikan', { kondisiAkhir, catatan });
  let sesi = api('GET', { r: 'sesi' }).data;
  SS.session = () => sesi;
  SS.currentUser = () => sesi && sesi.role === 'peminjam' ? { nim: sesi.nim, nama: sesi.nama } : { nim: '', nama: '' };
  SS.clearSession = () => { api('POST', { r: 'logout' }, {}); sesi = null; };
  SS.logout = () => { SS.clearSession(); location.href = 'login.html'; };

  const segarkan = () => { muat(); if (window.renderAll) renderAll(); };
  if (peran) {
    if (!sesi || sesi.role !== peran) return keLogin();
    window.addEventListener('focus', segarkan);
    muat();
    return;
  }

  /* ---------- halaman login ---------- */
  const el = id => document.getElementById(id);
  const masuk = body => {
    const r = api('POST', { r: 'login' }, body);
    if (!r.ok) return showMsg(r.msg);
    location.href = r.data.role === 'petugas' ? 'petugas.html' : 'peminjam.html';
  };
  window.submitPetugas = e => {
    e.preventDefault();
    masuk({ role: 'petugas', username: el('p-user').value.trim(), password: el('p-pass').value });
  };
  window.submitPeminjam = e => {
    e.preventDefault();
    masuk({ role: 'peminjam', nim: el('m-nim').value.trim(), password: el('m-pass').value });
  };
  window.submitDaftar = e => {
    e.preventDefault();
    const [nim, nama, kelas, hp] = ['nim', 'nama', 'kelas', 'hp'].map(k => el('d-' + k).value.trim());
    const password = el('d-pass').value, ulang = el('d-pass2').value;
    if (password !== ulang) return showMsg('Konfirmasi password tidak sama.');
    const r = api('POST', { r: 'daftar' }, { nim, nama, kelas, hp, password });
    if (!r.ok) return showMsg(r.msg);
    el('form-daftar').reset();
    setMode('peminjam');
    el('m-nim').value = nim;
    showMsg('Pendaftaran berhasil. Silakan masuk.', 'ok');
  };
  const setModeAsli = window.setMode;
  window.setMode = m => {
    setModeAsli(m === 'daftar-petugas' ? 'petugas' : m);
    const dp = m === 'daftar-petugas';
    el('form-daftar-petugas').classList.toggle('hidden', !dp);
    if (dp) { el('form-petugas').classList.add('hidden'); el('role-tabs').classList.add('hidden'); el('dp-user').focus(); }
  };
  window.submitDaftarPetugas = e => {
    e.preventDefault();
    const [username, nama, kode] = ['user', 'nama', 'kode'].map(k => el('dp-' + k).value.trim());
    const password = el('dp-pass').value;
    if (password !== el('dp-pass2').value) return showMsg('Konfirmasi password tidak sama.');
    const r = api('POST', { r: 'daftar-petugas' }, { username, nama, kode, password });
    if (!r.ok) return showMsg(r.msg);
    el('form-daftar-petugas').reset();
    setMode('petugas');
    el('p-user').value = username;
    showMsg('Akun petugas berhasil dibuat. Silakan masuk.', 'ok');
  };
  el('already').classList.toggle('hidden', !sesi);
  if (sesi) {
    el('already-nama').textContent = sesi.nama;
    el('already-go').href = sesi.role === 'petugas' ? 'petugas.html' : 'peminjam.html';
  }
})();
