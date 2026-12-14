<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Pengingat SLA approval</title>
</head>
<body>
    <p>Pengingat SLA approval</p>
    <p>Pengajuan persetujuan berikut telah melewati ambang SLA dan masih menunggu tindakan:</p>
    <ul>
        <li>Nomor pengajuan: {{ $approvalRequest->id }}</li>
        <li>Subjek: {{ $subjectType }} #{{ $subjectId }}</li>
        <li>Peran langkah berjalan: {{ $role }}</li>
        <li>Tanggal pengajuan: {{ $submittedAt }}</li>
    </ul>
    <p>Silakan tindak lanjuti pengajuan tersebut pada aplikasi.</p>
</body>
</html>
