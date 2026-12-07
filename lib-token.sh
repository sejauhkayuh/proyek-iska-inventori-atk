#!/usr/bin/env bash
# Fungsi bantu: meminta access token untuk klien atk-skrip (client credentials).
# Dipakai oleh data-awal.sh dan demo-kilat.sh. Secret dibaca dari variabel lingkungan KC_SKRIP_SECRET.
KC=${KC:-http://localhost:8080}

ambil_token() {
  curl -s "$KC/realms/atk/protocol/openid-connect/token" \
    -d grant_type=client_credentials -d client_id=atk-skrip \
    -d client_secret="${KC_SKRIP_SECRET:-rahasia-skrip-ganti-di-produksi}" \
    | python3 -c "import sys, json; print(json.load(sys.stdin)['access_token'])"
}
