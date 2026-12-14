<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Peringatan jaminan kontrak</title>
</head>
<body>
    <p>Peringatan jaminan kontrak</p>
    <p>Jaminan kontrak berikut memerlukan perhatian:</p>
    <ul>
        <li>Nomor jaminan: {{ $guarantee->id }}</li>
        <li>Jenis jaminan: {{ $guaranteeType }}</li>
        <li>Tanggal berakhir: {{ $expiresOn }}</li>
        <li>Status: {{ $status }}</li>
    </ul>
    <p>Silakan tindak lanjuti jaminan tersebut pada aplikasi.</p>
</body>
</html>
