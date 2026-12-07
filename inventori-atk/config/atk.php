<?php

return [
    // Kebijakan persetujuan permintaan ATK:
    //   wajib    - permintaan harus disetujui pejabat berwenang (scope atk:setujui, mis. Kepala Purchasing)
    //   otomatis - permintaan langsung berstatus disetujui saat diajukan
    'persetujuan_permintaan' => env('ATK_PERSETUJUAN_PERMINTAAN', 'wajib'),

    // Satuan barang yang diterima sistem.
    'satuan' => ['pcs', 'rim', 'box', 'pak', 'lusin', 'botol', 'set', 'buah', 'roll', 'unit'],
];
