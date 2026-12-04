<?php

return [
    'quota_exhausted' => 'Kuota layanan yang tersedia untuk organisasi Anda sudah habis.',
    'quota_unavailable' => 'Kuota layanan sementara tidak dapat diperiksa. Coba lagi dengan ID request yang sama.',
    'auth_required' => 'Silakan login kembali untuk melanjutkan.',
    'invalid_context' => 'Organisasi atau konteks layanan yang dipilih tidak valid.',
    'quota_forbidden' => 'Anda tidak memiliki izin menggunakan layanan ini.',
    'request_id_required' => 'Kirim satu UUID request_id atau Idempotency-Key dan gunakan ID yang sama saat mencoba kembali.',
    'request_conflict' => 'ID request ini sudah dipakai dengan input atau konteks yang berbeda.',
    'request_pending' => 'Permintaan ini masih diproses atau hasilnya sedang diperiksa. Jangan kirim ulang dengan ID request baru.',
    'request_finished' => 'Permintaan ini berakhir tanpa hasil tersimpan. Gunakan ID request baru untuk percobaan baru.',
];
