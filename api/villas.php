<?php
/**
 * API: Daftar Tipe Villa (JSON) — Villa Joglo Masayu
 * Kebutuhan: F-14
 * Mengirimkan data master tipe villa dari database MySQL
 */

require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

try {
    $pdo = get_db();
    $stmt = $pdo->query("SELECT * FROM `tipe_villa` ORDER BY `id_tipe` ASC");
    $rows = $stmt->fetchAll();

    $villas = [];
    $num = 1;

    // Foto fallback sesuai aset frontend
    $defaultPhotos = [
        'joglo-wulung' => [
            'assets/images/villa/KamarTidurKasurKingQueenSize.webp',
            'assets/images/villa/KamarMandiToiletDudukShowerTertutupDenganKaca.webp',
            'assets/images/villa/KamarMandiWastafelShowerTertutupDenganKaca.webp',
            'assets/images/villa/DiluarTerasDuaKursiDudukDepanKebun.webp'
        ],
        'joglo-saren' => [
            'assets/images/villa/KamarTidurKasurMejaKursi.webp',
            'assets/images/villa/KamarTidurTvDapurKasur2MejaKursi.webp',
            'assets/images/villa/KamarTidurTvDapurKasur2MejaKursi(CloseUp).webp',
            'assets/images/villa/KamarTidurTvDapurKasur2MejaKursi(GambarMirip).webp'
        ],
        'joglo-agung' => [
            'assets/images/villa/Dapur.webp',
            'assets/images/villa/DapurPintuTerbukaDiluarAdaKebun.webp',
            'assets/images/villa/DapurPosisiKameraBerbeda.webp',
            'assets/images/villa/TerasDenganPosisiKameraBeda.webp'
        ]
    ];

    foreach ($rows as $row) {
        $slug = $row['slug'];
        $fasilitasArrId = json_decode($row['fasilitas'] ?? '[]', true) ?: [];
        $fasilitasArrEn = json_decode($row['fasilitas_en'] ?? '[]', true) ?: $fasilitasArrId;
        $descId = $row['deskripsi'] ?? '';
        $descEn = !empty($row['deskripsi_en']) ? $row['deskripsi_en'] : $descId;

        $numStr = str_pad((string)$num, 2, '0', STR_PAD_LEFT);
        $villas[] = [
            'id'          => $slug,
            'slug'        => $slug,
            'num'         => $numStr,
            'name'        => $row['nama'],
            'code'        => 'Villa ' . $numStr,
            'photos'      => $defaultPhotos[$slug] ?? $defaultPhotos['joglo-wulung'],
            'price'       => [
                'weekday'  => [
                    'id' => 'Rp ' . number_format($row['harga_weekday'], 0, ',', '.'),
                    'en' => 'IDR ' . number_format($row['harga_weekday'], 0, '.', ',')
                ],
                'weekend'  => [
                    'id' => 'Rp ' . number_format($row['harga_weekend'], 0, ',', '.'),
                    'en' => 'IDR ' . number_format($row['harga_weekend'], 0, '.', ',')
                ],
                'extrabed' => [
                    'id' => 'Rp ' . number_format($row['harga_extrabed'], 0, ',', '.'),
                    'en' => 'IDR ' . number_format($row['harga_extrabed'], 0, '.', ',')
                ],
            ],
            'priceFrom'   => [
                'id' => 'Rp ' . number_format($row['harga_weekday'], 0, ',', '.'),
                'en' => 'IDR ' . number_format($row['harga_weekday'], 0, '.', ',')
            ],
            'capacity'    => [
                'std' => (int)$row['kapasitas_standar'],
                'max' => (int)$row['kapasitas_maks']
            ],
            'meta'        => [
                'id' => "{$row['kapasitas_standar']} tamu · fasilitas lengkap",
                'en' => "{$row['kapasitas_standar']} guests · full facilities"
            ],
            'tagline'     => [
                'id' => "Keindahan arsitektur autentik {$row['nama']}.",
                'en' => "Authentic architectural beauty of {$row['nama']}."
            ],
            'description' => [
                'id' => $descId,
                'en' => $descEn
            ],
            'facilities'  => [
                'id' => $fasilitasArrId,
                'en' => $fasilitasArrEn
            ]
        ];
        $num++;
    }

    echo json_encode($villas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'error' => true,
        'message' => 'Gagal memuat data tipe villa dari basis data.'
    ]);
}

