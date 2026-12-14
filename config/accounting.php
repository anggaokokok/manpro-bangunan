<?php

/*
 * Peta akun jurnal ekspor CSV (Task 6 Tahap 8): kategori kas
 * Tahap 7 -> akun debit/credit teks pada baris impor umum.
 * Kode default di bawah adalah teks konfigurasi pilihan
 * builder, bukan kunci blueprint dan bukan nomor akun
 * perusahaan mana pun; operator dapat me-remap lewat config
 * deployment tanpa rombak kode. Kategori di luar peta (atau
 * entri tanpa debit/credit terisi) membuat ekspor gagal
 * fail-closed sebelum baris pertama apa pun ditulis.
 */

return ['journal_account_map' => [
    'termin_receipt' => ['debit' => '1101', 'credit' => '4101'],
    'payable_payment' => ['debit' => '2101', 'credit' => '1101'],
    'payroll_payment' => ['debit' => '6101', 'credit' => '1101'],
    'retention_release' => ['debit' => '2102', 'credit' => '1101'],
    'direct_cost' => ['debit' => '5101', 'credit' => '1101'],
    'overhead' => ['debit' => '5201', 'credit' => '1101'],
    'other_income' => ['debit' => '1101', 'credit' => '4901'],
    'other_expense' => ['debit' => '5901', 'credit' => '1101'],
]];
