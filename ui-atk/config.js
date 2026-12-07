// Pengaturan UI. Tidak ada rahasia di sini: klien atk-web adalah klien publik (PKCE).
// Ubah apiBase bila API Sail berjalan di port lain (mis. http://localhost:8000/api/v1).
window.APP_CONFIG = {
  apiBase: 'http://localhost/api/v1',
  keycloak: 'http://localhost:8080',
  realm: 'atk',
  clientId: 'atk-web',
};
