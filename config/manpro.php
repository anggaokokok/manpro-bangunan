<?php

return [
    // Ambang SLA approval (jam) sejak submitted_at ApprovalRequest.
    // Tidak ada kolom due_at/SLA existing — umur pengajuan dihitung
    // dari submitted_at terhadap ambang eksplisit ini (Task 5 Tahap 8).
    'approval_sla_hours' => (int) env('APPROVAL_SLA_HOURS', 48),

    // Peta opsional role_name => nomor telepon WhatsApp untuk
    // pengingat SLA. Default kosong = scan tidak mengirim WA untuk
    // SLA. Diisi operator lewat config publish/memori deployment;
    // test mengisinya runtime lewat config([...]). Jaminan tidak
    // mempunyai peta telepon karena penerima WA-nya tidak terdefinisi
    // dari data existing (dinyatakan jujur, bukan dikarang).
    'whatsapp_sla_phones' => [],
];
