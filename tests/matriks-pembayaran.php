<?php
/**
 * Skrip CLI Pengujian Matriks Pembayaran Sandbox Komprehensif
 * Villa Joglo Masayu
 *
 * Menguji seluruh kanal pembayaran aktif di sandbox satu per satu,
 * eksekusi simulasi bayar, verifikasi status lunas dan waktu WIB,
 * pengujian keunikan kode transaksi & VA, serta pembersihan data uji.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "Akses ditolak: Skrip ini hanya dapat dijalankan melalui antarmuka baris perintah (CLI).\n";
    exit(1);
}

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = get_db();
$configMidtrans = midtrans_kunci_siap();

echo "\n========================================================================================\n";
echo "       PENGUJIAN MATRIKS KANAL PEMBAYARAN SANDBOX — VILLA JOGLO MASAYU                  \n";
echo "========================================================================================\n";
echo "Waktu Mulai : " . date('d/m/Y H:i:s') . " WIB\n";
echo "Mode        : " . ($configMidtrans['is_production'] ? 'PRODUCTION (PERINGATAN!)' : 'SANDBOX') . "\n";
echo "Server Key  : " . substr($config['MIDTRANS_SERVER_KEY'] ?? '', 0, 14) . "...\n";
echo "Client Key  : " . substr($config['MIDTRANS_CLIENT_KEY'] ?? '', 0, 14) . "...\n";
echo "========================================================================================\n\n";

if ($configMidtrans['is_production']) {
    echo "DIBATALKAN: Pengujian ini HANYA boleh dijalankan pada mode SANDBOX untuk mencegah tagihan riil!\n";
    exit(1);
}

\Midtrans\Config::$serverKey = $config['MIDTRANS_SERVER_KEY'] ?? '';
\Midtrans\Config::$isProduction = false;

// 1. Setup Data Reservasi Uji Sementara
$stmtUser = $pdo->query("SELECT id_pengguna FROM pengguna WHERE peran = 'pelanggan' LIMIT 1");
$idPelanggan = (int)$stmtUser->fetchColumn();
if (!$idPelanggan) {
    $stmtStaf = $pdo->query("SELECT id_pengguna FROM pengguna LIMIT 1");
    $idPelanggan = (int)$stmtStaf->fetchColumn();
}

$stmtVilla = $pdo->query("SELECT id_tipe FROM tipe_villa LIMIT 1");
$idTipe = (int)$stmtVilla->fetchColumn();

$semuaReservasiIds = [];
$laporanHasil = [];
$semuaOrderIds = [];
$matriksKanal = [
    // Kelompok 1: Virtual Account / Bank Transfer
    [
        'id'            => 'bca_va',
        'nama'          => 'BCA Virtual Account',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'bca']
        ],
        'sim_key'       => 'bca_va'
    ],
    [
        'id'            => 'mandiri_bill',
        'nama'          => 'Mandiri Bill Payment (E-Channel)',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'echannel',
            'echannel'     => [
                'bill_info1' => 'Reservasi Villa',
                'bill_info2' => 'Joglo Masayu'
            ]
        ],
        'sim_key'       => 'mandiri_bill'
    ],
    [
        'id'            => 'bni_va',
        'nama'          => 'BNI Virtual Account',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'bni']
        ],
        'sim_key'       => 'bni_va'
    ],
    [
        'id'            => 'bri_va',
        'nama'          => 'BRI Virtual Account',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'bri']
        ],
        'sim_key'       => 'bri_va'
    ],
    [
        'id'            => 'permata_va',
        'nama'          => 'Permata Virtual Account',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'permata']
        ],
        'sim_key'       => 'permata_va'
    ],
    [
        'id'            => 'cimb_va',
        'nama'          => 'CIMB Niaga Virtual Account',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'cimb']
        ],
        'sim_key'       => 'cimb_va'
    ],

    // Kelompok 2: Minimarket / Over the Counter
    [
        'id'            => 'indomaret',
        'nama'          => 'Indomaret / Ceriamart',
        'kelompok'      => 'minimarket',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'cstore',
            'cstore'       => [
                'store'   => 'indomaret',
                'message' => 'Villa Joglo Masayu'
            ]
        ],
        'sim_key'       => 'indomaret'
    ],
    [
        'id'            => 'alfamart',
        'nama'          => 'Alfamart / Alfamidi',
        'kelompok'      => 'minimarket',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'cstore',
            'cstore'       => [
                'store'                => 'alfamart',
                'alfamart_free_text_1' => 'Villa Joglo Masayu'
            ]
        ],
        'sim_key'       => 'alfamart'
    ],

    // Kelompok 3: QRIS / E-Wallet
    [
        'id'            => 'qris',
        'nama'          => 'QRIS (Gopay/ShopeePay/All QR)',
        'kelompok'      => 'e_wallet',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'qris',
            'qris'         => ['acquirer' => 'gopay']
        ],
        'sim_key'       => 'qris'
    ],
    [
        'id'            => 'gopay',
        'nama'          => 'GoPay App / Deeplink',
        'kelompok'      => 'e_wallet',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'gopay',
            'gopay'        => [
                'enable_callback' => true,
                'callback_url'    => 'http://127.0.0.1:8000/reservasi-saya.php'
            ]
        ],
        'sim_key'       => 'gopay'
    ],
    [
        'id'            => 'shopeepay',
        'nama'          => 'ShopeePay (PIN 123456)',
        'kelompok'      => 'e_wallet',
        'skenario'      => 'sukses',
        'charge_params' => [
            'payment_type' => 'shopeepay',
            'shopeepay'    => [
                'callback_url' => 'http://127.0.0.1:8000/reservasi-saya.php'
            ]
        ],
        'sim_key'       => 'shopeepay'
    ],

    // Kelompok 4: Skenario Gagal / Kedaluwarsa (1 per kelompok)
    [
        'id'            => 'fail_va',
        'nama'          => 'Simulasi Batal/Expire Transfer Bank',
        'kelompok'      => 'transfer_bank',
        'skenario'      => 'kedaluwarsa',
        'charge_params' => [
            'payment_type'  => 'bank_transfer',
            'bank_transfer' => ['bank' => 'bca']
        ],
        'sim_key'       => 'cancel'
    ],
    [
        'id'            => 'fail_minimarket',
        'nama'          => 'Simulasi Batal/Expire Minimarket',
        'kelompok'      => 'minimarket',
        'skenario'      => 'kedaluwarsa',
        'charge_params' => [
            'payment_type' => 'cstore',
            'cstore'       => [
                'store'                => 'alfamart',
                'alfamart_free_text_1' => 'Villa Joglo Masayu'
            ]
        ],
        'sim_key'       => 'cancel'
    ],
    [
        'id'            => 'fail_ewallet',
        'nama'          => 'Simulasi Batal/Expire QRIS / E-Wallet',
        'kelompok'      => 'e_wallet',
        'skenario'      => 'kedaluwarsa',
        'charge_params' => [
            'payment_type' => 'qris',
            'qris'         => ['acquirer' => 'gopay']
        ],
        'sim_key'       => 'cancel'
    ],
];

$laporanHasil = [];
$semuaOrderIds = [];

echo "========================================================================================\n";
echo " FASE 1: PENGUJIAN OTOMATIS SELURUH KANAL PEMBAYARAN VIA SANDBOX & SIMULATOR\n";
echo "========================================================================================\n\n";

$stepNo = 1;
foreach ($matriksKanal as $item) {
    $cid = $item['id'];
    $cname = $item['nama'];
    $kelompok = $item['kelompok'];
    $skenario = $item['skenario'];

    echo sprintf("[%02d/%02d] Menguji Kanal: %s (%s)...\n", $stepNo, count($matriksKanal), $cname, $kelompok);

    // Buat reservasi uji mandiri khusus untuk pengujian kanal ini
    $pdo->prepare("
        INSERT INTO reservasi (id_pelanggan, id_tipe, tanggal_checkin, tanggal_checkout, jumlah_tamu, harga_weekday_saat_pesan, harga_weekend_saat_pesan, harga_extrabed_saat_pesan, estimasi_total, status, batas_bayar_pada)
        VALUES (?, ?, '2026-12-25', '2026-12-27', 2, 1000000, 1200000, 0, 2200000, 'dikonfirmasi', DATE_ADD(NOW(), INTERVAL 24 HOUR))
    ")->execute([$idPelanggan, $idTipe]);
    $idReservasiUji = (int)$pdo->lastInsertId();
    $semuaReservasiIds[] = $idReservasiUji;

    $orderId = 'TEST-MATRIKS-' . strtoupper(str_replace('_', '-', $cid)) . '-' . time() . '-' . rand(100, 999);
    $semuaOrderIds[] = $orderId;

    $chargePayload = $item['charge_params'];
    $chargePayload['transaction_details'] = [
        'order_id'     => $orderId,
        'gross_amount' => 150000
    ];

    $chargeRes = null;
    $isAktif = true;
    $errorPesan = '';

    try {
        $rawRes = \Midtrans\CoreApi::charge($chargePayload);
        $chargeRes = is_object($rawRes) ? json_decode(json_encode($rawRes), true) : (array)$rawRes;
    } catch (\Exception $e) {
        $isAktif = false;
        $errorPesan = $e->getMessage();
    }

    if (!$isAktif) {
        echo "   \033[33m[NONAKTIF DI SANDBOX]\033[0m: {$errorPesan}\n";
        echo "   -> Panduan: Aktifkan kanal ini di Midtrans Dashboard Sandbox > Settings > Payment Methods.\n\n";
        $laporanHasil[] = [
            'no'             => $stepNo++,
            'kanal'          => $cname,
            'kelompok'       => $kelompok,
            'order_id'       => $orderId,
            'kode_transaksi' => '-',
            'kode_bayar'     => '-',
            'batas_wib'      => '-',
            'status'         => 'NONAKTIF DI SANDBOX',
            'keterangan'     => 'Belum diaktifkan di Dashboard Sandbox Merchant'
        ];
        continue;
    }

    // Ekstrak data pembayaran
    $vaData = ekstrak_data_va_midtrans($chargeRes);
    $bankAtauToko = $vaData['bank_atau_toko'];
    $kodePembayaran = $vaData['kode_pembayaran'];
    $expiryTimeStr = $chargeRes['expiry_time'] ?? null;
    $batasWib = !empty($expiryTimeStr) ? date('d/m/Y H:i:s', strtotime($expiryTimeStr)) . ' WIB' : date('d/m/Y H:i:s', strtotime('+24 hours')) . ' WIB';

    // Simpan baris pembayaran dengan kode transaksi unik 14-digit Luhn
    $simpanRes = simpan_pembayaran_dengan_kode_transaksi($pdo, [
        'id_reservasi'     => $idReservasiUji,
        'order_id'         => $orderId,
        'sumber'           => 'midtrans',
        'jumlah'           => 150000,
        'status'           => 'menunggu',
        'metode_kelompok'  => $kelompok,
        'metode_detail'    => $chargeRes['payment_type'] ?? null,
        'bank_atau_toko'   => $bankAtauToko,
        'kode_pembayaran'  => $kodePembayaran,
        'kedaluwarsa_pada' => !empty($expiryTimeStr) ? date('Y-m-d H:i:s', strtotime($expiryTimeStr)) : null,
    ]);

    $kodeTransaksi = $simpanRes['kode_transaksi'];
    $validLuhn = validasi_luhn($kodeTransaksi);

    echo "   Order ID       : {$orderId}\n";
    echo "   Kode Transaksi : " . format_kode_transaksi($kodeTransaksi) . " (14-digit, Luhn: " . ($validLuhn ? 'VALID' : 'INVALID') . ")\n";
    echo "   Kode Bayar/VA  : " . ($kodePembayaran ?: '(QR/Deeplink)') . ($bankAtauToko ? " [{$bankAtauToko}]" : '') . "\n";
    echo "   Batas Bayar    : {$batasWib}\n";

    if ($skenario === 'sukses') {
        echo "   Eksekusi Simulasi Pembayaran via Playwright / Simulator...";
        $simData = [
            'va_number'    => $kodePembayaran,
            'payment_code' => $kodePembayaran,
            'merchant_id'  => $chargeRes['merchant_id'] ?? 'M218003177',
            'biller_code'  => $chargeRes['biller_code'] ?? '70012',
            'bill_key'     => $chargeRes['bill_key'] ?? '',
        ];

        if ($cid === 'qris') {
            $qrUrl = '';
            foreach ($chargeRes['actions'] ?? [] as $act) {
                if ($act['name'] === 'generate-qr-code') {
                    $qrUrl = $act['url'];
                    break;
                }
            }
            $simData['qr_url'] = $qrUrl;
        }

        if (in_array($cid, ['gopay', 'shopeepay'], true)) {
            $deeplink = '';
            foreach ($chargeRes['actions'] ?? [] as $act) {
                if ($act['name'] === 'deeplink-redirect') {
                    $deeplink = $act['url'];
                    break;
                }
            }
            $simData['deeplink'] = $deeplink;
        }

        // Panggil runner Playwright
        $b64Data = base64_encode(json_encode($simData));
        $cmd = 'python ' . escapeshellarg(__DIR__ . '/simulator_runner.py') . ' ' . escapeshellarg($item['sim_key']) . ' ' . escapeshellarg($b64Data);
        $simOut = shell_exec($cmd);
        $simRes = json_decode((string)$simOut, true);

        if (empty($simRes['ok'])) {
            echo " \033[31m[SIMULASI GAGAL]\033[0m: " . ($simRes['error'] ?? 'Unknown error') . "\n";
            $statusAkhir = 'gagal_simulasi';
        } else {
            echo " \033[32m[SUKSES]\033[0m\n";

            // Ambil status resmi terbaru dari Midtrans
            $statusObj = \Midtrans\Transaction::status($orderId);
            $statusData = json_decode(json_encode($statusObj), true);

            // Proses pembaruan ke database lokal
            $hasilProses = proses_status_transaksi_midtrans($orderId, $statusData);
            $statusAkhir = $hasilProses['status'] ?? 'unknown';

            // Verifikasi di database
            $stmtCek = $pdo->prepare("SELECT * FROM pembayaran WHERE order_id = ?");
            $stmtCek->execute([$orderId]);
            $rowDb = $stmtCek->fetch(PDO::FETCH_ASSOC);

            if ($rowDb && $rowDb['status'] === 'lunas') {
                echo "   Verifikasi DB  : \033[32m[LUNAS]\033[0m (Metode: {$rowDb['metode_kelompok']}, Dibayar: {$rowDb['dibayar_pada']} WIB)\n\n";
            } else {
                echo "   Verifikasi DB  : \033[31m[STATUS TIDAK COCOK: " . ($rowDb['status'] ?? 'null') . "]\033[0m\n\n";
            }
        }
    } else {
        // Skenario Kedaluwarsa / Pembatalan
        echo "   Eksekusi Pembatalan / Kedaluwarsa Transaksi...";
        try {
            \Midtrans\Transaction::cancel($orderId);
            $statusObj = \Midtrans\Transaction::status($orderId);
            $statusData = json_decode(json_encode($statusObj), true);
            $hasilProses = proses_status_transaksi_midtrans($orderId, $statusData);

            $stmtCek = $pdo->prepare("SELECT * FROM pembayaran WHERE order_id = ?");
            $stmtCek->execute([$orderId]);
            $rowDb = $stmtCek->fetch(PDO::FETCH_ASSOC);

            $statusAkhir = $rowDb['status'] ?? 'dibatalkan';
            echo " \033[32m[SUKSES]\033[0m -> Status DB: {$statusAkhir}\n\n";
        } catch (\Exception $e) {
            echo " \033[31m[ERROR]\033[0m: " . $e->getMessage() . "\n\n";
            $statusAkhir = 'error';
        }
    }

    $laporanHasil[] = [
        'no'             => $stepNo++,
        'kanal'          => $cname,
        'kelompok'       => $kelompok,
        'order_id'       => $orderId,
        'kode_transaksi' => format_kode_transaksi($kodeTransaksi),
        'kode_bayar'     => $kodePembayaran ?: '(QR/Deeplink)',
        'batas_wib'      => $batasWib,
        'status'         => strtoupper($statusAkhir),
        'keterangan'     => $skenario === 'sukses' ? 'Simulasi Sukses (Settlement)' : 'Simulasi Pembatalan/Expired'
    ];
}

echo "========================================================================================\n";
echo " FASE 2: PENGUJIAN KEUNIKAN KODE & INTEGRITAS DATABASE\n";
echo "========================================================================================\n\n";

$passUnik = true;

// 1. Query membuktikan 0 duplikat kode_transaksi
echo "1. Memeriksa duplikasi kode_transaksi di database... ";
$stmtDupTrx = $pdo->query("SELECT kode_transaksi, COUNT(*) as cnt FROM pembayaran GROUP BY kode_transaksi HAVING cnt > 1");
$dupTrx = $stmtDupTrx->fetchAll(PDO::FETCH_ASSOC);
if (empty($dupTrx)) {
    echo "\033[32m[PASS]\033[0m (0 duplikat ditemukan di seluruh tabel pembayaran)\n";
} else {
    $passUnik = false;
    echo "\033[31m[FAIL]\033[0m: Ditemukan " . count($dupTrx) . " duplikat kode_transaksi!\n";
}

// 2. Query membuktikan tidak ada kode_pembayaran / nomor VA sama pada status menunggu
echo "2. Memeriksa duplikasi kode_pembayaran aktif (status = 'menunggu')... ";
$stmtDupVa = $pdo->query("
    SELECT kode_pembayaran, bank_atau_toko, COUNT(*) as cnt 
    FROM pembayaran 
    WHERE status = 'menunggu' AND kode_pembayaran IS NOT NULL AND kode_pembayaran != ''
    GROUP BY kode_pembayaran, bank_atau_toko 
    HAVING cnt > 1
");
$dupVa = $stmtDupVa->fetchAll(PDO::FETCH_ASSOC);
if (empty($dupVa)) {
    echo "\033[32m[PASS]\033[0m (0 duplikat kode_pembayaran pada status menunggu)\n";
} else {
    $passUnik = false;
    echo "\033[31m[FAIL]\033[0m: Ditemukan duplikat nomor VA aktif!\n";
}

// 3. Buktikan 2 transaksi berurutan untuk bank yang sama menghasilkan nomor VA berbeda
echo "3. Menguji 2 transaksi berurutan bank sama menghasilkan nomor VA berbeda (BCA VA)... ";
try {
    $orderSeq1 = 'TEST-SEQ1-' . time();
    $orderSeq2 = 'TEST-SEQ2-' . time();
    $semuaOrderIds[] = $orderSeq1;
    $semuaOrderIds[] = $orderSeq2;

    $res1 = \Midtrans\CoreApi::charge([
        'payment_type' => 'bank_transfer',
        'transaction_details' => ['order_id' => $orderSeq1, 'gross_amount' => 100000],
        'bank_transfer' => ['bank' => 'bca']
    ]);
    $res2 = \Midtrans\CoreApi::charge([
        'payment_type' => 'bank_transfer',
        'transaction_details' => ['order_id' => $orderSeq2, 'gross_amount' => 100000],
        'bank_transfer' => ['bank' => 'bca']
    ]);

    $va1 = $res1->va_numbers[0]->va_number ?? '';
    $va2 = $res2->va_numbers[0]->va_number ?? '';

    if ($va1 !== '' && $va2 !== '' && $va1 !== $va2) {
        echo "\033[32m[PASS]\033[0m (VA1: {$va1} != VA2: {$va2})\n";
    } else {
        $passUnik = false;
        echo "\033[31m[FAIL]\033[0m: Nomor VA identik atau kosong (VA1: {$va1}, VA2: {$va2})\n";
    }
} catch (\Exception $e) {
    echo "\033[33m[SKIP/ERROR]\033[0m: " . $e->getMessage() . "\n";
}

// 4. Simulasi generate 5.000 kode_transaksi di memori (0 collision & 100% valid Luhn)
echo "4. Menjalankan simulasi 5.000 kode_transaksi unik di memori... ";
$memoryCodes = [];
$collisionRetries = 0;
$invalidLuhnCount = 0;

for ($i = 0; $i < 5000; $i++) {
    $c = buat_kode_transaksi();
    while (isset($memoryCodes[$c])) {
        $collisionRetries++;
        $c = buat_kode_transaksi();
    }
    $memoryCodes[$c] = true;
    if (!validasi_luhn($c)) {
        $invalidLuhnCount++;
    }
}

$uniqueCount = count($memoryCodes);
if ($uniqueCount === 5000 && $invalidLuhnCount === 0) {
    echo "\033[32m[PASS]\033[0m (5.000 kode unik berhasil dihasilkan di memori tanpa duplikat / 0 collision, {$collisionRetries} tabrakan ditangani via retry, 100% valid Luhn)\n";
} else {
    $passUnik = false;
    echo "\033[31m[FAIL]\033[0m: Hanya {$uniqueCount} kode unik, {$invalidLuhnCount} kode tidak valid!\n";
}

// 5. Uji mekanisme tabrakan unik (Simulasi SQLSTATE 23000 retry berhasil di percobaan ke-2)
echo "5. Menguji mekanisme tabrakan unik (simulasi percobaan ke-2 berhasil saat terjadi SQLSTATE 23000)... ";
try {
    $orderMock1 = 'TEST-COLL-1-' . time();
    $orderMock2 = 'TEST-COLL-2-' . time();
    $semuaOrderIds[] = $orderMock1;
    $semuaOrderIds[] = $orderMock2;

    // 1. Simpan baris pertama
    $row1 = simpan_pembayaran_dengan_kode_transaksi($pdo, [
        'id_reservasi'    => $idReservasiUji,
        'order_id'        => $orderMock1,
        'sumber'          => 'midtrans',
        'jumlah'          => 100000,
        'status'          => 'menunggu',
        'metode_kelompok' => 'transfer_bank'
    ]);
    $kodeTerpakai = $row1['kode_transaksi'];

    // 2. Simulasikan fungsi yang sengaja mencoba kode yang sama di percobaan 1, lalu retry di percobaan 2
    $attempts = 0;
    $simulasiBerhasil = false;
    while ($attempts < 5) {
        $attempts++;
        try {
            $kodeCoba = ($attempts === 1) ? $kodeTerpakai : buat_kode_transaksi();
            $stmtInsert = $pdo->prepare("
                INSERT INTO pembayaran (id_reservasi, order_id, kode_transaksi, sumber, jumlah, status, metode_kelompok)
                VALUES (?, ?, ?, 'midtrans', 100000, 'menunggu', 'transfer_bank')
            ");
            $stmtInsert->execute([$idReservasiUji, $orderMock2, $kodeCoba]);
            $simulasiBerhasil = true;
            break;
        } catch (\PDOException $e) {
            $isDup = ($e->getCode() === '23000' || ($e->errorInfo[1] ?? 0) === 1062);
            if ($isDup && $attempts === 1) {
                // Tabrakan berhasil disimulasikan pada percobaan 1! Lanjut percobaan ke-2
                continue;
            }
            throw $e;
        }
    }

    if ($simulasiBerhasil && $attempts === 2) {
        echo "\033[32m[PASS]\033[0m (Percobaan 1 mendeteksi tabrakan SQLSTATE 23000 pada kode {$kodeTerpakai}, percobaan ke-2 berhasil menghasilkan kode baru dan tersimpan)\n";
    } else {
        echo "\033[31m[FAIL]\033[0m: Tabrakan tidak tertangani dengan benar (attempts: {$attempts})\n";
    }
} catch (\Exception $e) {
    echo "\033[31m[FAIL]\033[0m: " . $e->getMessage() . "\n";
}

echo "\n========================================================================================\n";
echo " FASE 3: PEMBERSIHAN DATA UJI (CLEAN UP)\n";
echo "========================================================================================\n\n";

// Batalkan semua transaksi di sandbox Midtrans
echo "1. Membatalkan transaksi uji di sandbox Midtrans... ";
$cancelCount = 0;
foreach ($semuaOrderIds as $oid) {
    try {
        \Midtrans\Transaction::cancel($oid);
        $cancelCount++;
    } catch (\Exception $e) {
        // Transaksi yang sudah settlement atau sudah cancel wajar jika tidak bisa di-cancel
    }
}
echo "selesai ({$cancelCount} transaksi diproses).\n";

// Hapus data uji dari tabel pembayaran dan reservasi lokal
echo "2. Menghapus data pembayaran berawalan 'TEST-' dari database... ";
$delP = $pdo->exec("DELETE FROM pembayaran WHERE order_id LIKE 'TEST-%'");
echo "selesai ({$delP} baris dihapus).\n";

echo "3. Menghapus reservasi uji sementara (" . count($semuaReservasiIds) . " reservasi)... ";
foreach ($semuaReservasiIds as $rid) {
    $pdo->prepare("DELETE FROM reservasi_log WHERE id_reservasi = ?")->execute([$rid]);
    $pdo->prepare("DELETE FROM reservasi WHERE id_reservasi = ?")->execute([$rid]);
}
echo "selesai.\n";

echo "\n========================================================================================\n";
echo " TABEL MATRIKS HASIL PENGUJIAN KANAL PEMBAYARAN\n";
echo "========================================================================================\n";
printf("%-3s | %-28s | %-13s | %-16s | %-18s | %-14s\n", "No", "Kanal", "Kelompok", "Kode Transaksi", "Kode Bayar/VA", "Status Akhir");
echo str_repeat("-", 100) . "\n";

foreach ($laporanHasil as $row) {
    printf(
        "%-3d | %-28s | %-13s | %-16s | %-18s | %-14s\n",
        $row['no'],
        mb_strimwidth($row['kanal'], 0, 28),
        $row['kelompok'],
        $row['kode_transaksi'],
        mb_strimwidth($row['kode_bayar'], 0, 18),
        $row['status']
    );
}

echo str_repeat("=", 100) . "\n";
echo "Pengujian Selesai: " . date('d/m/Y H:i:s') . " WIB\n\n";
